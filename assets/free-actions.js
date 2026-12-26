// Confirm potentially destructive administrator actions before submitting.
document.addEventListener('submit', function (event) {
    const button = event.submitter;
    if (button && button.dataset.confirm && !window.confirm(button.dataset.confirm)) {
        event.preventDefault();
    }
});

// Shared information dialog, scoped to the connection page.
document.addEventListener('click', function (event) {
    const page = event.target.closest('.fcpf-wrap');
    if (!page) return;
    const dialog = page.querySelector('#fcpf-info-dialog');
    if (!dialog) return;
    const info = event.target.closest('[data-info]');
    if (info) {
        event.preventDefault();
        dialog.querySelector('#fcpf-info-title').textContent =
            (info.getAttribute('aria-label') || 'Details').replace(/^About /, '');
        dialog.querySelector('[data-info-dialog-body]').textContent =
            info.getAttribute('data-info') || '';
        if (!dialog.open) dialog.showModal();
    } else if (event.target.closest('[data-dialog-close]') || event.target === dialog) {
        if (dialog.open) dialog.close();
    }
});

// Process catalog imports in batches and respect supplier cooldowns.
document.addEventListener('click', async function (event) {
    const button = event.target.closest('#fcpf-catalog-import-start');
    if (!button || button.disabled) return;
    const output = document.querySelector('#fcpf-catalog-import-status');
    button.disabled = true;
    const sleep = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));
    try {
        let action = 'fcpf_catalog_import_start';
        while (true) {
            const body = new URLSearchParams({ action, nonce: fcpfFreeCatalog.nonce });
            const response = await fetch(fcpfFreeCatalog.url, {
                method: 'POST',
                credentials: 'same-origin',
                body
            });
            const result = await response.json();
            const data = result.data || {};
            if (!result.success && !data.retry_after) {
                throw Error(data.message || 'Catalog request failed');
            }
            const progress = result.success
                ? `Processed ${data.processed}/${data.total} • Imported/updated ${data.done} • Unchanged ${data.unchanged} • Failed ${data.failed}`
                : 'Preparing catalog';
            output.textContent = progress;
            if (result.success && data.state !== 'running') {
                const url = new URL(location.href);
                url.searchParams.delete('fcpf_notice');
                url.searchParams.delete('fcpf_notice_type');
                location.replace(url.href);
                return;
            }
            if (result.success) action = 'fcpf_catalog_import_step';
            if (data.retry_after) {
                for (let remaining = Math.ceil(data.retry_after); remaining > 0; remaining--) {
                    output.textContent = progress +
                        ` • Printful cooldown: ${remaining}s. Resuming automatically.`;
                    await sleep(1000);
                }
            } else {
                await sleep(1200);
            }
        }
    } catch (error) {
        output.textContent = 'Import paused: ' + error.message + '. Click Import / Sync to resume.';
    } finally {
        button.disabled = false;
    }
});

// Print a plain-text diagnostic report without interpreting its content as HTML.
document.addEventListener('click', function (event) {
    const button = event.target.closest('.fcpf-print-report');
    if (!button) return;
    const reportWindow = window.open('', '_blank');
    if (!reportWindow) {
        alert('Allow popups to print the report.');
        return;
    }
    reportWindow.opener = null;
    const report = reportWindow.document.createElement('pre');
    report.textContent = button.dataset.report;
    reportWindow.document.body.appendChild(report);
    reportWindow.document.title = 'SyncFluently diagnostic report';
    reportWindow.print();
});
