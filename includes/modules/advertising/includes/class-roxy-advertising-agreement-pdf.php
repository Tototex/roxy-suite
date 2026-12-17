<?php
namespace RoxyAdvertising;

if (!defined('ABSPATH')) exit;

final class AgreementPdf {
    public static function defaults(array $agreement): array {
        $campaign = Store::get((int) $agreement['campaign_id'], 'campaign');
        return [
            'start_date' => $campaign['start_date'] ?? '',
            'end_date' => $campaign['end_date'] ?? '',
            'total' => $campaign['total'] ?? '',
            'due_dates' => '',
        ];
    }

    public static function prepare(int $id, string $revision, array $input): string {
        $normalized = Store::clean('campaign', [
            'start_date' => $input['start_date'] ?? '',
            'end_date' => $input['end_date'] ?? '',
            'total' => $input['total'] ?? '',
        ]);
        if (!$normalized['start_date'] || !$normalized['end_date'] || trim((string) ($input['total'] ?? '')) === '') {
            throw new \RuntimeException('Enter the start date, end date, and total price.');
        }
        $proposal = [
            'start_date' => $normalized['start_date'], 'end_date' => $normalized['end_date'],
            'total' => $normalized['total'], 'due_dates' => sanitize_text_field((string) ($input['due_dates'] ?? '')),
        ];

        return Store::locked('agreement:'.$id, static function () use ($id, $revision, $proposal): string {
            $agreement = Store::get($id, 'agreement');
            if (!$agreement || $agreement['status'] !== 'draft' || $agreement['modified'] !== $revision) {
                throw new \RuntimeException('Reopen the current agreement draft before preparing a preview.');
            }
            $campaign = Store::get((int) $agreement['campaign_id'], 'campaign');
            $advertiser = Store::get((int) $agreement['advertiser_id'], 'advertiser');
            if (!$campaign || !$advertiser || (int) $campaign['advertiser_id'] !== (int) $advertiser['id']) {
                throw new \RuntimeException('Choose a campaign belonging to this advertiser.');
            }
            $template = Portal::template_path('agreement');
            $fields = self::fields($proposal, $advertiser, $campaign);
            $fingerprint = hash('sha256', wp_json_encode([$revision, hash_file('sha256', $template), $fields]));
            return Store::locked('files:'.$id, static function () use ($id, $revision, $proposal, $template, $fields, $fingerprint): string {
                $files = get_post_meta($id, '_roxy_ad_files', true);
                if (!is_array($files)) $files = [];
                foreach ($files as $token => $file) {
                    if (($file['preview_hash'] ?? '') === $fingerprint) {
                        Portal::agreement_pdf_path($id, $token);
                        return $token;
                    }
                }
                $token = bin2hex(random_bytes(24));
                $base = $token.'.pdf';
                $path = Portal::private_dir().'/'.$base;
                $pdf = self::render($template, $fields);
                $previous_umask = umask(0077);
                try {
                    if (file_put_contents($path, $pdf, LOCK_EX) !== strlen($pdf)) {
                        throw new \RuntimeException('The agreement PDF could not be saved.');
                    }
                    $files[$token] = [
                        'base' => $base,
                        'name' => 'Prepared agreement.pdf',
                        'mime' => 'application/pdf',
                        'uploaded_at' => current_time('mysql', true),
                        'user_id' => get_current_user_id(),
                        'preview_hash' => $fingerprint,
                        'agreement_revision' => $revision,
                        'proposal' => $proposal,
                    ];
                    if (!update_post_meta($id, '_roxy_ad_files', wp_slash($files))) {
                        throw new \RuntimeException('The agreement preview could not be recorded.');
                    }
                } catch (\Throwable $error) {
                    if (is_file($path)) unlink($path);
                    throw $error;
                } finally {
                    umask($previous_umask);
                }
                return $token;
            });
        });
    }

    private static function fields(array $proposal, array $advertiser, array $campaign): array {
        $in_full = $campaign['cadence'] === 'one_time';
        $has_installments = !$in_full && (float) $campaign['installment'] > 0;
        return [
            1 => [
                ['Business name', 147, 176, 253, $advertiser['name']],
                ['Contact name', 147, 199, 253, $advertiser['contact']],
                ['Phone', 147, 221, 253, $advertiser['phone']],
                ['Email', 142, 244, 253, $advertiser['email']],
                ['Mailing address', 151, 266, 253, sanitize_text_field($advertiser['address'])],
                ['Ad duration', 133, 385, 30, $campaign['seconds'] ? $campaign['seconds'].'s' : ''],
                ['Start date', 124, 407, 78, $proposal['start_date']],
                ['End date', 119, 430, 78, $proposal['end_date']],
                ['Total price', 129, 475, 95, $proposal['total']],
                ['Pay in full', 70, 513, 7, $in_full ? 'x' : ''],
                ['Full payment', 161, 512, 50, $in_full ? $proposal['total'] : ''],
                ['Payment plan', 70, 527, 7, $has_installments ? 'x' : ''],
                ['Installment amount', 154, 527, 50, $has_installments ? $campaign['installment'] : ''],
                ['Payment interval', 228, 527, 50, $has_installments ? ($campaign['cadence'] === 'monthly' ? 'month' : 'year') : ''],
                ['Placement', 311, 623, 132, $campaign['placement']],
                ['Frequency', 287, 645, 149, $campaign['frequency']],
            ],
            2 => [['Payment due dates', 145, 415, 426, $proposal['due_dates']]],
        ];
    }

    private static function render(string $template, array $fields): string {
        $library = Portal::private_dir().'/pdf-library';
        if (!is_readable($library.'/fpdf/fpdf.php') || !is_readable($library.'/fpdi/autoload.php')) {
            throw new \RuntimeException('The agreement PDF generator is unavailable.');
        }
        if (!class_exists('FPDF', false)) require_once $library.'/fpdf/fpdf.php';
        require_once $library.'/fpdi/autoload.php';
        $pdf = new \setasign\Fpdi\Fpdi('P', 'pt');
        $pdf->SetTitle('Newport Roxy Advertising Agreement');
        if ($pdf->setSourceFile($template) !== 2) throw new \RuntimeException('The agreement template must have two pages.');
        foreach ($fields as $page => $entries) {
            $imported = $pdf->importPage($page, 'CropBox', true, true);
            $size = $pdf->getTemplateSize($imported);
            if (abs($size['width'] - 612) > 0.1 || abs($size['height'] - 792) > 0.1) {
                throw new \RuntimeException('The agreement template layout has changed.');
            }
            $pdf->AddPage($size['orientation'], $size);
            $pdf->useTemplate($imported);
            foreach ($entries as [$label, $x, $y, $width, $value]) {
                if ($value === '') continue;
                $text = @iconv('UTF-8', 'Windows-1252', (string) $value);
                if ($text === false) throw new \RuntimeException($label.' contains characters this PDF template cannot display.');
                $pdf->SetFont('Helvetica', '', 10);
                $length = $pdf->GetStringWidth($text);
                if ($length > $width) {
                    $font_size = 10 * $width / $length;
                    if ($font_size < 7) throw new \RuntimeException($label.' is too long for the agreement PDF.');
                    $pdf->SetFontSize($font_size);
                }
                $pdf->Text($x + 2, $y - 1, $text);
            }
        }
        return $pdf->Output('S');
    }

    public static function preview(): void {
        if (!roxy_suite_user_can_access_admin()) wp_die('Staff access required.', '', ['response' => 403]);
        $id = absint($_GET['id'] ?? 0);
        $token = sanitize_key((string) ($_GET['pdf'] ?? ''));
        check_admin_referer('roxy_ad_pdf_preview:'.$id.':'.$token);
        $file = Portal::agreement_pdfs($id)[$token] ?? [];
        if (!Store::get($id, 'agreement') || empty($file['preview_hash'])) {
            wp_die('Preview unavailable.', '', ['response' => 404]);
        }
        try {
            $path = Portal::agreement_pdf_path($id, $token);
        } catch (\RuntimeException $error) {
            wp_die('Preview unavailable.', '', ['response' => 404]);
        }
        nocache_headers();
        header('X-Frame-Options: SAMEORIGIN');
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="Roxy advertising agreement.pdf"');
        header('Content-Length: '.filesize($path));
        readfile($path);
        exit;
    }
}
