// Admin backoffice: CSV export links and CSV import with a list of row errors (spec section 6).

// Render import feedback as text and cap long row-error lists for readability.
function adminCsvShowResult(type, lines) {
    const result = document.getElementById('csvImportResult');
    result.replaceChildren();
    result.className = 'cms-alert mt-3 ' + (type === 'success' ? 'cms-alert-info' : 'cms-alert-danger');
    const title = document.createElement('strong');
    title.textContent = lines[0];
    result.appendChild(title);
    if (lines.length > 1) {
        const list = document.createElement('ul');
        list.className = 'mb-0 mt-2 small';
        lines.slice(1, 51).forEach(line => {
            const item = document.createElement('li');
            item.textContent = line;
            list.appendChild(item);
        });
        if (lines.length > 51) {
            const more = document.createElement('li');
            more.textContent = '... and ' + (lines.length - 51) + ' more.';
            list.appendChild(more);
        }
        result.appendChild(list);
    }
}

// Validate the selected file, submit it, and refresh Admin data affected by the import.
async function adminCsvImport(event) {
    event.preventDefault();
    const form = event.target;
    const typeSelect = document.getElementById('csvImportType');
    const fileInput = document.getElementById('csvImportFile');
    const button = form.querySelector('button[type="submit"]');
    const file = fileInput.files[0];

    // Client-side validation (the server checks everything again).
    typeSelect.classList.toggle('is-invalid', typeSelect.value === '');
    fileInput.classList.remove('is-invalid');
    let message = '';
    if (typeSelect.value === '') {
        message = 'Choose what to import.';
    } else if (!file) {
        message = 'Choose a CSV file.';
    } else if (!file.name.toLowerCase().endsWith('.csv')) {
        message = 'The file must have the .csv extension.';
    } else if (file.size > 1024 * 1024) {
        message = 'The file must be 1 MB or smaller.';
    }
    if (message) {
        if (typeSelect.value !== '') fileInput.classList.add('is-invalid');
        adminCsvShowResult('error', [message]);
        return;
    }

    const data = new FormData();
    data.append('type', typeSelect.value);
    data.append('file', file);
    button.disabled = true;
    try {
        const response = await fetch('api/admin/csv-import.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            body: data
        });
        const result = await response.json();
        if (!response.ok) {
            adminCsvShowResult('error', [result.error || 'Could not import the file.'].concat(
                Array.isArray(result.errors) ? result.errors : []
            ));
            return;
        }
        adminCsvShowResult('success', [result.imported + ' record(s) imported into ' + result.type + '.']);
        form.reset();
        // Refresh the dashboard figures that depend on the imported data.
        if (typeof adminLoadAnalytics === 'function') adminLoadAnalytics();
        if (typeof adminRefreshDashboard === 'function') adminRefreshDashboard();
        if (typeof cmsRefreshAdminUsers === 'function') cmsRefreshAdminUsers().catch(() => {});
    } catch (error) {
        adminCsvShowResult('error', ['Could not import the file. ' + (error.message || '')]);
    } finally {
        button.disabled = false;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('csvImportForm');
    if (form) form.addEventListener('submit', adminCsvImport);
});
