(function () {
    'use strict';
    var buttons = Array.from(document.querySelectorAll('.roxy-social-save-all'));
    var approveButtons = Array.from(document.querySelectorAll('.roxy-social-approve-all'));
    var bulkButtons = buttons.concat(approveButtons);
    if (!buttons.length) return;
    var forms = Array.from(document.querySelectorAll('form[id^="roxy-social-draft-"]'));
    var fields = ['post_text', 'scheduled_for', 'media_url', 'media_urls', 'media_type', 'media_changed', 'publish_facebook_story', 'send_facebook', 'send_instagram', 'send_google', 'customize_google', 'remote_review_confirmed'];
    var baseline = new Map();
    var busy = false;
    var allowLeave = false;
    function values(form) {
        var data = new FormData(form);
        return JSON.stringify(fields.map(function (key) {
            if (key !== 'publish_facebook_story') return data.get(key);
            var storyControl = form.elements.namedItem(key);
            return !!(storyControl && storyControl.checked);
        }));
    }
    function editable(form) { return !form.querySelector('button[type="submit"]').disabled; }
    function changed(form) { return editable(form) && baseline.get(form) !== values(form); }
    function message(text) {
        document.querySelectorAll('.roxy-social-save-message').forEach(function (node) { node.textContent = text; });
    }
    forms.forEach(function (form) {
        baseline.set(form, values(form));
        if (!editable(form)) Array.from(form.elements).forEach(function (field) { field.disabled = true; });
        form.addEventListener('submit', function (event) { event.preventDefault(); save(event.submitter && ['approve', 'unapprove'].includes(event.submitter.value) ? event.submitter.value : 'save', form); });
    });
    var filter = new URL(window.location.href).searchParams.get('status') || 'upcoming';
    document.querySelectorAll('a[href*="admin-post.php"], form[action*="admin-post.php"]').forEach(function (node) {
        if (node.tagName === 'A') {
            var url = new URL(node.href); url.searchParams.set('return_status', filter); node.href = url.href;
        } else if (!node.querySelector('[name="return_status"]')) {
            var field = document.createElement('input'); field.type = 'hidden'; field.name = 'return_status'; field.value = filter; node.appendChild(field);
        }
    });
    async function save(intent, target, approveAll) {
        if (busy) return;
        intent = ['approve', 'unapprove'].includes(intent) ? intent : 'save';
        var pending = approveAll ? forms.filter(function (form) {
            return editable(form) && form.closest('tr').dataset.bulkApprove === '1';
        }) : (intent !== 'save' ? [target] : forms.filter(changed));
        if (approveAll && !pending.length) { message('No eligible drafts to approve.'); return; }
        if (!pending.length) { message('No changes to save.'); return; }
        if (approveAll && !window.confirm('Approve all ' + pending.length + ' drafts in this view for their selected platforms? Current edits will be saved and existing publishing times kept. Drafts that fail validation will remain unapproved.')) return;
        var invalid = pending.find(function (form) { return !form.checkValidity(); });
        if (invalid) { invalid.reportValidity(); return; }
        busy = true;
        bulkButtons.forEach(function (button) { button.disabled = true; });
        var failures = 0, saved = 0;
        for (var form of pending) {
            message((intent === 'approve' ? 'Approving ' : 'Saving ') + (saved + failures + 1) + ' of ' + pending.length + '...');
            var submitted = values(form);
            var row = form.closest('tr');
            var data = new FormData(form);
            data.set('intent', intent);
            var notice = row.querySelector('.roxy-social-row-save-result');
            if (!notice) { notice = document.createElement('p'); notice.className = 'roxy-social-row-save-result'; form.appendChild(notice); }
            try {
                var response = await fetch(window.ajaxurl, {method: 'POST', body: data, credentials: 'same-origin'});
                var result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.data && result.data.message || 'Could not save this post. Your edits remain here.');
                baseline.set(form, submitted);
                form.querySelector('[name="draft_revision"]').value = result.data.revision;
                ['google_id', 'google_revision'].forEach(function (key) {
                    var control = form.elements.namedItem(key);
                    if (control && result.data[key] !== undefined) control.value = result.data[key];
                });
                notice.textContent = result.data.message || 'Saved. Changes need approval again.';
                notice.style.color = '#008a20';
                // Keep stale approval controls inactive after a partial save.
                row.querySelectorAll('a[href*="admin-post.php"]').forEach(function (link) { link.removeAttribute('href'); link.setAttribute('aria-disabled', 'true'); });
                row.querySelectorAll('form:not([id^="roxy-social-draft-"]) button').forEach(function (button) { button.disabled = true; });
                row.querySelectorAll('.roxy-unified-approve').forEach(function (button) { button.disabled = true; });
                if (intent === 'approve') row.dataset.bulkApprove = '0';
                saved++;
            } catch (error) {
                failures++; notice.textContent = error.message; notice.style.color = '#b32d2e';
            }
        }
        busy = false;
        bulkButtons.forEach(function (button) { button.disabled = false; });
        if (!failures && !forms.some(changed)) {
            allowLeave = true;
            var url = new URL(window.location.href); url.searchParams.set('status', filter); url.searchParams.delete('updated'); url.searchParams.delete('unified_approved'); url.searchParams.set(intent === 'approve' ? 'unified_approved' : 'updated', '1');
            window.location.assign(url.href);
        } else message(saved + (intent === 'approve' ? ' approved; ' : ' saved; ') + failures + ' could not be ' + (intent === 'approve' ? 'approved' : 'saved') + '. Unsaved edits remain on this page.');
    }
    buttons.forEach(function (button) { button.addEventListener('click', function () { save('save'); }); });
    approveButtons.forEach(function (button) { button.addEventListener('click', function () { save('approve', null, true); }); });
    window.addEventListener('beforeunload', function (event) {
        if (!allowLeave && (busy || forms.some(changed))) { event.preventDefault(); event.returnValue = ''; }
    });
}());
