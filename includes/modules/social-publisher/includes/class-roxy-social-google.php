<?php
namespace RoxySocial;
if (!defined('ABSPATH')) exit;

final class Google {
    public const SCOPE = 'https://www.googleapis.com/auth/business.manage';
    public const BASE = 'https://mybusiness.googleapis.com/v4/';

    public static function option(string $key, $default = '') {
        return get_option('roxy_social_google_' . $key, $default);
    }

    public static function secret(string $key): string {
        return Secrets::decrypt((string) self::option($key));
    }

    public static function save_secret(string $key, string $value): void {
        $encrypted = Secrets::encrypt($value);
        update_option('roxy_social_google_' . $key, $encrypted, false);
        if ((string) self::option($key) !== $encrypted) throw new \RuntimeException('Google credentials could not be saved.');
    }

    public static function redirect_url(): string {
        return admin_url('admin-post.php?action=roxy_social_google_callback');
    }

    public static function valid_parent(string $parent): bool {
        return (bool) preg_match('~^accounts/[0-9]+/locations/[0-9]+$~D', $parent);
    }

    public static function valid_name(string $name, string $parent): bool {
        return self::valid_parent($parent) && (bool) preg_match('~^' . preg_quote($parent, '~') . '/localPosts/[A-Za-z0-9_-]+$~D', $name);
    }

    public static function ready(): bool {
        return self::option('enabled', false) && self::option('verified_parent') === self::option('parent')
            && self::valid_parent((string) self::option('parent')) && self::secret('refresh_token') !== '';
    }

    public static function date(string $value): ?\DateTimeImmutable {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', str_replace('T', ' ', strlen($value) === 16 ? $value . ':00' : $value), wp_timezone());
        $errors = \DateTimeImmutable::getLastErrors();
        return $date && ($errors === false || (!$errors['warning_count'] && !$errors['error_count'])) ? $date : null;
    }

    public static function public_url(string $url): bool {
        $parts = wp_parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && empty($parts['user']) && empty($parts['pass'])
            && (empty($parts['port']) || (int) $parts['port'] === 443) && (bool) wp_http_validate_url($url);
    }

    /** Validate again at send time; approval alone never makes a URL or date trusted. */
    public static function payload(array $row): array {
        $text = trim((string) ($row['post_text'] ?? ''));
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($text === '' || $length > 1500) throw new \RuntimeException('Google post text must be between 1 and 1,500 characters.');
        $topic = (string) ($row['topic_type'] ?? 'STANDARD');
        if (!in_array($topic, ['STANDARD', 'EVENT'], true)) throw new \RuntimeException('Choose an update or event.');
        $url = (string) ($row['link_url'] ?? '');
        $photo = (string) ($row['photo_url'] ?? '');
        if (!self::public_url($url)) throw new \RuntimeException('The ticket link must be a public HTTPS URL.');
        if (!self::public_url($photo) || !preg_match('~\.(jpe?g|png)(?:[?#]|$)~i', $photo)) throw new \RuntimeException('Choose a public JPG or PNG flyer for Google. Videos are not sent as Google post images.');
        $payload = ['languageCode' => 'en-US', 'summary' => $text, 'topicType' => $topic,
            'callToAction' => ['actionType' => 'LEARN_MORE', 'url' => $url],
            'media' => [['mediaFormat' => 'PHOTO', 'sourceUrl' => $photo]]];
        if ($topic === 'EVENT') {
            $title = trim((string) ($row['event_title'] ?? ''));
            $start = self::date((string) ($row['event_start'] ?? ''));
            $end = self::date((string) ($row['event_end'] ?? ''));
            if ($title === '' || (function_exists('mb_strlen') ? mb_strlen($title) : strlen($title)) > 58 || !$start || !$end || $end <= $start) {
                throw new \RuntimeException('Events need a title of up to 58 characters and an end after their start.');
            }
            $schedule = [];
            foreach (['start' => $start, 'end' => $end] as $prefix => $date) {
                $schedule[$prefix . 'Date'] = ['year' => (int) $date->format('Y'), 'month' => (int) $date->format('n'), 'day' => (int) $date->format('j')];
                $schedule[$prefix . 'Time'] = ['hours' => (int) $date->format('G'), 'minutes' => (int) $date->format('i'), 'seconds' => 0];
            }
            $payload['event'] = ['title' => $title, 'schedule' => $schedule];
        }
        return $payload;
    }

    private static function token_request(array $body): array {
        $response = wp_remote_post('https://oauth2.googleapis.com/token', ['timeout' => 30, 'redirection' => 0, 'body' => $body]);
        if (is_wp_error($response)) throw new \RuntimeException('Google authorization could not be reached. Try connecting again.');
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($data) || empty($data['access_token'])) {
            throw new \RuntimeException('Google authorization failed. Check the OAuth client and reconnect; no post was sent.');
        }
        return $data;
    }

    public static function exchange_code(string $code): void {
        $data = self::token_request(['client_id' => self::option('client_id'), 'client_secret' => self::secret('client_secret'),
            'code' => $code, 'redirect_uri' => self::redirect_url(), 'grant_type' => 'authorization_code']);
        if (!in_array(self::SCOPE, explode(' ', (string) ($data['scope'] ?? '')), true) || empty($data['refresh_token'])) {
            throw new \RuntimeException('Google did not grant offline Business Profile access. Reconnect and allow the Business Profile permission.');
        }
        // Access tokens are derived from this encrypted refresh credential, never stored in plain text.
        self::save_secret('refresh_token', (string) $data['refresh_token']);
        delete_transient('roxy_social_google_access');
        update_option('roxy_social_google_enabled', false, false);
        update_option('roxy_social_google_verified_parent', '', false);
    }

    private static function access_token(): string {
        $cached = get_transient('roxy_social_google_access');
        if (is_string($cached) && $cached !== '') {
            $plain = Secrets::decrypt($cached);
            if ($plain !== '') return $plain;
        }
        $refresh = self::secret('refresh_token');
        if ($refresh === '' || self::secret('client_secret') === '') throw new \RuntimeException('Connect Google before publishing. API approval and OAuth setup are required.');
        $data = self::token_request(['client_id' => self::option('client_id'), 'client_secret' => self::secret('client_secret'),
            'refresh_token' => $refresh, 'grant_type' => 'refresh_token']);
        set_transient('roxy_social_google_access', Secrets::encrypt((string) $data['access_token']), max(1, min(3300, (int) ($data['expires_in'] ?? 3600) - 60)));
        return (string) $data['access_token'];
    }

    /** No automatic retry for writes: a timeout can mean Google already accepted a post. */
    public static function request(string $method, string $url, ?array $body = null): array {
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!in_array($host, ['mybusiness.googleapis.com', 'mybusinessaccountmanagement.googleapis.com', 'mybusinessbusinessinformation.googleapis.com'], true)
            || wp_parse_url($url, PHP_URL_SCHEME) !== 'https') return ['error' => 'Invalid Google API destination.', 'ambiguous' => false];
        try { $token = self::access_token(); } catch (\Throwable $error) { return ['error' => $error->getMessage(), 'ambiguous' => false]; }
        $args = ['method' => $method, 'timeout' => 35, 'redirection' => 0, 'headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json']];
        if ($body !== null) $args['body'] = wp_json_encode($body);
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) return ['error' => 'Google did not return a conclusive response. Review the Business Profile before trying again.', 'ambiguous' => $method !== 'GET'];
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            if ($code === 401) delete_transient('roxy_social_google_access');
            $error = in_array($code, [403, 429], true) ? 'Google access is not ready or its quota is unavailable. Check API approval, enabled APIs, and the owner account.'
                : ($code === 401 ? 'Google authorization expired or was revoked. Reconnect Google.' : 'Google returned HTTP ' . $code . '. Review the post and connection.');
            return ['error' => $error, 'ambiguous' => $method !== 'GET' && ($code >= 500 || $code === 408 || ($code >= 300 && $code < 400)), 'http_code' => $code];
        }
        if ($method === 'DELETE') return ['success' => true];
        if (!is_array($data)) return ['error' => 'Google returned an unreadable response. Review before retrying.', 'ambiguous' => $method !== 'GET'];
        return ['data' => $data];
    }

    private static function pages(string $url, string $key): array {
        $items = []; $seen = []; $token = '';
        for ($page = 0; $page < 20; $page++) {
            $result = self::request('GET', $token !== '' ? add_query_arg('pageToken', $token, $url) : $url);
            if (!empty($result['error'])) throw new \RuntimeException($result['error']);
            $data = $result['data'];
            $items = array_merge($items, (array) ($data[$key] ?? []));
            $token = (string) ($data['nextPageToken'] ?? '');
            if ($token === '') return $items;
            if (isset($seen[$token])) break;
            $seen[$token] = true;
        }
        throw new \RuntimeException('Google returned too many pages. Narrow the connected account before selecting a profile.');
    }

    public static function discover(): array {
        $locations = [];
        foreach (self::pages('https://mybusinessaccountmanagement.googleapis.com/v1/accounts?pageSize=20', 'accounts') as $account) {
            $name = (string) ($account['name'] ?? '');
            if (!preg_match('~^accounts/[0-9]+$~D', $name)) continue;
            foreach (self::pages('https://mybusinessbusinessinformation.googleapis.com/v1/' . $name . '/locations?readMask=name,title,storefrontAddress,websiteUri&pageSize=100', 'locations') as $location) {
                $location_name = (string) ($location['name'] ?? '');
                if (!preg_match('~^locations/[0-9]+$~D', $location_name)) continue;
                $parent = $name . '/' . $location_name;
                $address = (array) ($location['storefrontAddress'] ?? []);
                $locations[$parent] = ['parent' => $parent, 'title' => (string) ($location['title'] ?? $parent),
                    'address' => implode(', ', array_filter(array_merge((array) ($address['addressLines'] ?? []), [(string) ($address['locality'] ?? ''), (string) ($address['administrativeArea'] ?? '')])))];
                if (count($locations) > 200) throw new \RuntimeException('Too many profiles for this single-business connection.');
            }
        }
        return $locations;
    }
}
