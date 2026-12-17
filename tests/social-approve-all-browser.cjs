const fs = require('fs');
const path = require('path');
const assert = require('assert');
const { chromium } = require('playwright');
const script = fs.readFileSync(path.join(__dirname, '../includes/modules/social-publisher/assets/draft-bulk-editor.js'), 'utf8');
const row = (id, eligible) => `<tr data-bulk-approve="${eligible ? 1 : 0}" id="row-${id}"><td>
<form id="roxy-social-draft-${id}" action="https://example.test/wp-admin/admin-post.php">
<input name="id" value="${id}"><input name="draft_revision" value="original-${id}">
<input name="scheduled_for" value="2026-12-01T10:00"><textarea name="post_text">Caption ${id}</textarea>
<input name="send_facebook" type="checkbox" checked><input name="send_instagram" type="checkbox" checked>
<input name="send_google" type="checkbox" checked><button type="submit" hidden>Save</button>
<button class="roxy-unified-approve" type="submit" name="intent" value="approve">Approve</button>
</form></td></tr>`;
const html = `<button class="roxy-social-save-all">Save All</button><button class="roxy-social-approve-all">Approve All</button>
<span class="roxy-social-save-message"></span><table>${row(1, true)}${row(2, true)}${row(3, false)}${row(4, false)}</table>`;
(async () => {
    const browser = await chromium.launch({headless:true, channel:'chrome'});
    try {
        const page = await browser.newPage();
        let requests = [], fail = true, accept = false;
        await page.route('https://example.test/**', route => {
            if (!route.request().url().includes('admin-ajax.php')) return route.fulfill({contentType:'text/html', body:html});
            const body = route.request().postData();
            const id = /name="id"\r\n\r\n(\d+)/.exec(body)[1];
            requests.push({id,body});
            const failed = fail && id === '2';
            return route.fulfill({status:failed ? 409 : 200, contentType:'application/json', body:JSON.stringify({success:!failed,data:failed ? {message:'Choose a future publishing time.'} : {revision:'fresh-'+id,message:'Selected platforms approved.'}})});
        });
        page.on('dialog', dialog => accept ? dialog.accept() : dialog.dismiss());
        await page.goto('https://example.test/wp-admin/admin.php?status=draft');
        await page.evaluate(() => { window.ajaxurl = 'https://example.test/wp-admin/admin-ajax.php'; });
        await page.addScriptTag({content:script});
        await page.locator('.roxy-social-approve-all').click();
        assert.equal(requests.length, 0, 'Cancel must not approve anything');
        accept = true;
        await page.locator('#roxy-social-draft-1 textarea').fill('Edited caption');
        await page.locator('.roxy-social-approve-all').click();
        await page.locator('.roxy-social-save-message').filter({hasText:'1 approved; 1 could not be approved'}).waitFor();
        assert.deepEqual(requests.map(r => r.id), ['1','2'], 'Only draft rows should be submitted');
        assert(requests.every(r => /name="intent"\r\n\r\napprove/.test(r.body)));
        assert(requests[0].body.includes('Edited caption'), 'Current edits must be approved');
        assert(requests.every(r => r.body.includes('2026-12-01T10:00')), 'Schedules must stay unchanged');
        assert(requests.every(r => ['send_facebook','send_instagram','send_google'].every(key => r.body.includes(key))));
        assert.equal(await page.locator('#roxy-social-draft-1 [name="draft_revision"]').inputValue(), 'fresh-1');
        assert.equal(await page.locator('#row-1').getAttribute('data-bulk-approve'), '0', 'Successful rows must not be retried');
        assert.equal(await page.locator('#row-2').getAttribute('data-bulk-approve'), '1', 'Failed rows remain eligible');
        requests = []; fail = false;
        // Keep another edit unsaved so the successful retry does not navigate away.
        await page.locator('#roxy-social-draft-3 textarea').fill('Unsaved other row');
        await page.locator('.roxy-social-approve-all').click();
        await page.locator('#roxy-social-draft-2 .roxy-social-row-save-result').filter({hasText:'Selected platforms approved.'}).waitFor();
        assert.deepEqual(requests.map(r => r.id), ['2']);
        console.log('Approve All browser checks passed: confirmation, draft-only scope, shared edits, platforms, schedule preservation, partial failure, safe retry.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
