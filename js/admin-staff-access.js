// Admin: revoke or restore Staff access at any time (api/admin/staff-access.php).

function staffAccessBadge(status) {
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + (status === 'approved' ? 'cms-badge-success' : 'cms-badge-danger');
    badge.textContent = status === 'approved' ? 'Active' : 'No access';
    return badge;
}

function staffAccessRow(staff) {
    const row = document.createElement('tr');
    [staff.name, staff.username, staff.email].forEach(value => {
        const cell = document.createElement('td');
        cell.textContent = value;
        row.appendChild(cell);
    });
    const statusCell = document.createElement('td');
    statusCell.appendChild(staffAccessBadge(staff.approved_status));
    row.appendChild(statusCell);

    const actionCell = document.createElement('td');
    const button = document.createElement('button');
    button.type = 'button';
    const revoke = staff.approved_status === 'approved';
    button.className = revoke ? 'btn btn-sm btn-outline-danger' : 'btn btn-sm btn-outline-success';
    button.textContent = revoke ? 'Revoke access' : 'Restore access';
    button.dataset.staffAccessUser = String(staff.user_id);
    button.dataset.staffAccessAction = revoke ? 'revoke' : 'restore';
    button.dataset.staffAccessName = staff.name;
    actionCell.appendChild(button);
    row.appendChild(actionCell);
    return row;
}

// Replace the account table from the server's current access decisions.
async function staffAccessLoad() {
    const table = document.getElementById('staffAccessTable');
    const result = await cmsAuthRequest('api/admin/staff-access.php', 'GET');
    if (!Array.isArray(result.staff)) {
        throw new Error('The server returned an invalid Staff list.');
    }
    table.replaceChildren();
    if (result.staff.length === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 5;
        cell.className = 'text-center text-muted';
        cell.textContent = 'No Staff accounts yet.';
        row.appendChild(cell);
        table.appendChild(row);
        return;
    }
    result.staff.forEach(staff => table.appendChild(staffAccessRow(staff)));
}

// Confirm and submit one access change, then refresh both Staff views.
async function staffAccessChange(button) {
    const userId = Number(button.dataset.staffAccessUser);
    const action = button.dataset.staffAccessAction;
    const question = action === 'revoke'
        ? 'Revoke access for ' + button.dataset.staffAccessName + '? They will no longer be able to sign in.'
        : 'Restore access for ' + button.dataset.staffAccessName + '?';
    if (!window.confirm(question)) return;

    button.disabled = true;
    try {
        await cmsAuthRequest('api/admin/staff-access.php', 'PUT', { user_id: userId, action: action });
        cmsToast(action === 'revoke' ? 'Staff access revoked.' : 'Staff access restored.');
        await staffAccessLoad();
        // Keep the applications table and account directory (js/cms.js) in sync.
        if (typeof cmsRefreshAdminUsers === 'function') await cmsRefreshAdminUsers();
    } catch (error) {
        button.disabled = false;
        cmsToast(error.message || 'Could not update the Staff account.');
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const table = document.getElementById('staffAccessTable');
    if (!table) return;
    table.addEventListener('click', event => {
        const button = event.target.closest('[data-staff-access-user]');
        if (button && !button.disabled) staffAccessChange(button);
    });
    staffAccessLoad().catch(error => {
        console.error('Could not load Staff accounts.', error);
        cmsToast(error.message || 'Could not load Staff accounts.');
    });
});
