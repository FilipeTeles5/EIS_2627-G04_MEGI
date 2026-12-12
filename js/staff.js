// Account and vehicle review decisions use the PHP API.

let staffCourierApplications = [];
let staffDrivingLicenceReviews = [];
let staffVehicles = [];
let staffVehicleApplications = [];
let staffVehicleDecisionHistory = [];

// Convert a YYYY-MM-DD string into a local Date object (no time zone shift).
function staffParseDate(value) {
    const parts = String(value).slice(0, 10).split('-');
    return new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
}

// Format a YYYY-MM-DD date as a short label such as "03 Oct".
function staffFormatDate(value) {
    if (!value) {
        return '-';
    }
    return staffParseDate(value).toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
}

// Format a YYYY-MM-DD date with the year, such as "03 Oct 2026".
function staffFormatFullDate(value) {
    if (!value) {
        return 'Missing';
    }
    return staffParseDate(value).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}

// Hide the middle digits of a NIF, for example 245118321 becomes 245***321.
function staffMaskNif(nif) {
    if (!nif || nif.length !== 9) {
        return '-';
    }
    return nif.slice(0, 3) + '***' + nif.slice(6);
}

// Create a table cell with plain text (textContent never interprets HTML).
function staffCell(text) {
    const cell = document.createElement('td');
    cell.textContent = text;
    return cell;
}

// Build a status badge using the shared cms-badge styles.
function staffStatusBadge(status) {
    const styles = {
        pending: 'cms-badge-warning',
        approved: 'cms-badge-success',
        rejected: 'cms-badge-danger',
        revalidation: 'cms-badge-danger'
    };
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + (styles[status] || 'cms-badge-warning');
    badge.textContent = status === 'revalidation'
        ? 'Revalidation required'
        : status.charAt(0).toUpperCase() + status.slice(1);
    return badge;
}

// Build an Approve or Reject button that remembers which record it belongs to.
function staffDecisionButton(action, id) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = action === 'approve' ? 'btn btn-sm btn-success mr-1' : 'btn btn-sm btn-danger';
    button.textContent = action === 'approve' ? 'Approve' : 'Reject';
    button.dataset.action = action;
    button.dataset.id = id;
    return button;
}

function staffActionButton(action, id, label, className) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = className;
    button.textContent = label;
    button.dataset.action = action;
    button.dataset.id = id;
    return button;
}

// Add a single full-width message row, used when a table has nothing to show.
function staffEmptyRow(body, message, columns) {
    const row = document.createElement('tr');
    const cell = staffCell(message);
    cell.colSpan = columns;
    cell.className = 'text-center text-muted';
    row.appendChild(cell);
    body.appendChild(row);
}

// Build the status cell and the decision cell shared by both review tables.
// When blockReason is given, the Approve button is disabled and the reason is shown.
function staffAppendDecisionCells(row, status, id, blockReason) {
    const statusCell = document.createElement('td');
    statusCell.appendChild(staffStatusBadge(status));
    row.appendChild(statusCell);

    const decisionCell = document.createElement('td');
    if (status === 'pending') {
        const approveButton = staffDecisionButton('approve', id);
        if (blockReason) {
            approveButton.disabled = true;
            approveButton.title = blockReason;
        }
        decisionCell.appendChild(approveButton);
        decisionCell.appendChild(staffDecisionButton('reject', id));

        if (blockReason) {
            const note = document.createElement('small');
            note.className = 'd-block text-danger mt-1';
            note.textContent = blockReason;
            decisionCell.appendChild(note);
        }
    } else {
        decisionCell.textContent = '-';
    }
    row.appendChild(decisionCell);
}

// ---------- Courier applications ----------

// Show actions allowed by the Courier's status, blocking suspension during an active route.
function staffAppendCourierAccessCells(row, courier) {
    const statusCell = document.createElement('td');
    statusCell.appendChild(staffStatusBadge(courier.approved_status));
    row.appendChild(statusCell);

    const decisionCell = document.createElement('td');
    decisionCell.appendChild(staffActionButton(
        'details',
        courier.user_id,
        'View details',
        'btn btn-sm btn-outline-primary mr-1 mb-1'
    ));
    if (courier.approved_status === 'pending') {
        decisionCell.appendChild(staffDecisionButton('approve', courier.user_id));
        decisionCell.appendChild(staffDecisionButton('reject', courier.user_id));
    } else if (courier.approved_status === 'approved') {
        const suspendButton = staffActionButton(
            'reject',
            courier.user_id,
            'Suspend access',
            'btn btn-sm btn-danger'
        );
        if (Number(courier.has_active_route) === 1) {
            suspendButton.disabled = true;
            suspendButton.title = 'Finish the active route before suspending access.';
        }
        decisionCell.appendChild(suspendButton);
        if (Number(courier.has_active_route) === 1) {
            const note = document.createElement('small');
            note.className = 'd-block text-danger mt-1';
            note.textContent = 'Cannot suspend while a route is active.';
            decisionCell.appendChild(note);
        }
    } else if (courier.approved_status === 'rejected') {
        decisionCell.appendChild(staffActionButton(
            'review',
            courier.user_id,
            'Return to review',
            'btn btn-sm btn-outline-primary'
        ));
    }
    row.appendChild(decisionCell);
}

function staffAppendCourierDetailField(list, label, value) {
    const term = document.createElement('dt');
    term.className = 'col-sm-4';
    term.textContent = label;
    const description = document.createElement('dd');
    description.className = 'col-sm-8';
    description.textContent = value || 'Not provided';
    list.append(term, description);
}

// Fill the detail modal's account, licence, and vehicle sections from one API record.
function staffRenderCourierDetails(details) {
    const account = document.getElementById('staffCourierDetailsAccount');
    const licence = document.getElementById('staffCourierDetailsLicence');
    const vehicles = document.getElementById('staffCourierDetailsVehicles');
    account.replaceChildren();
    staffAppendCourierDetailField(account, 'Full name', details.courier.name);
    staffAppendCourierDetailField(account, 'Username', details.courier.username);
    staffAppendCourierDetailField(account, 'Email', details.courier.email);
    staffAppendCourierDetailField(account, 'Phone', details.courier.phone);
    staffAppendCourierDetailField(account, 'NIF', details.courier.nif);
    staffAppendCourierDetailField(
        account,
        'Registered',
        staffFormatFullDate(details.courier.created_at)
    );
    staffAppendCourierDetailField(account, 'Account status', details.courier.approved_status);

    licence.replaceChildren();
    if (!details.driving_licence) {
        licence.textContent = 'No driving licence registered.';
    } else {
        const licenceDetails = document.createElement('dl');
        licenceDetails.className = 'row mb-0';
        staffAppendCourierDetailField(
            licenceDetails,
            'Licence number',
            details.driving_licence.licence_number
        );
        staffAppendCourierDetailField(
            licenceDetails,
            'Categories',
            details.driving_licence.categories.length
                ? details.driving_licence.categories.join(', ')
                : 'None recorded'
        );
        staffAppendCourierDetailField(
            licenceDetails,
            'Expiry date',
            staffFormatFullDate(details.driving_licence.expiry_date)
        );
        staffAppendCourierDetailField(
            licenceDetails,
            'Approval status',
            details.driving_licence.approval_status
        );
        licence.appendChild(licenceDetails);
    }

    vehicles.replaceChildren();
    if (details.vehicles.length === 0) {
        vehicles.textContent = 'No vehicles registered.';
    } else {
        const list = document.createElement('ul');
        list.className = 'list-group';
        details.vehicles.forEach(vehicle => {
            const item = document.createElement('li');
            item.className = 'list-group-item';
            const name = document.createElement('strong');
            name.textContent = vehicle.model + ' · ' + vehicle.type_name;
            const registration = document.createElement('span');
            registration.className = 'd-block';
            registration.textContent = 'Registration: ' + (
                vehicle.license_plate ||
                (vehicle.type_name === 'Bike' ? 'Not required' : 'Not provided')
            );
            const status = document.createElement('small');
            status.className = 'text-muted';
            status.textContent = 'Approval status: ' + vehicle.approval_status;
            item.append(name, registration, status);
            list.appendChild(item);
        });
        vehicles.appendChild(list);
    }
}

// Load and validate one Courier's related records before revealing the detail modal.
async function staffShowCourierDetails(userId) {
    const modal = document.getElementById('staffCourierDetailsModal');
    const loading = document.getElementById('staffCourierDetailsLoading');
    const content = document.getElementById('staffCourierDetailsContent');
    const error = document.getElementById('staffCourierDetailsError');
    if (!modal || !loading || !content || !error) {
        return;
    }

    loading.classList.remove('d-none');
    content.classList.add('d-none');
    error.classList.add('d-none');
    error.textContent = '';
    window.jQuery(modal).modal('show');

    try {
        const result = await cmsAuthRequest(
            'api/staff/courier-applications.php?user_id=' + encodeURIComponent(userId),
            'GET'
        );
        const validStatuses = ['pending', 'approved', 'rejected'];
        const courier = result.courier;
        const licence = result.driving_licence;
        if (
            !courier ||
            !Number.isSafeInteger(Number(courier.user_id)) ||
            typeof courier.name !== 'string' ||
            typeof courier.username !== 'string' ||
            typeof courier.email !== 'string' ||
            (courier.phone !== null && typeof courier.phone !== 'string') ||
            (courier.nif !== null && typeof courier.nif !== 'string') ||
            typeof courier.created_at !== 'string' ||
            !validStatuses.includes(courier.approved_status) ||
            (licence !== null && (
                typeof licence.licence_number !== 'string' ||
                !Array.isArray(licence.categories) ||
                licence.categories.some(category => typeof category !== 'string') ||
                typeof licence.expiry_date !== 'string' ||
                !validStatuses.includes(licence.approval_status)
            )) ||
            !Array.isArray(result.vehicles) ||
            result.vehicles.some(vehicle =>
                !vehicle ||
                typeof vehicle.model !== 'string' ||
                typeof vehicle.type_name !== 'string' ||
                (vehicle.license_plate !== null && typeof vehicle.license_plate !== 'string') ||
                !validStatuses.includes(vehicle.approval_status)
            )
        ) {
            throw new Error('The server returned invalid Courier details.');
        }

        staffRenderCourierDetails(result);
        document.getElementById('staffCourierDetailsTitle').textContent =
            'Courier details: ' + courier.name;
        content.classList.remove('d-none');
    } catch (requestError) {
        console.error('Could not load Courier details.', requestError);
        error.textContent = requestError.message || 'Could not load Courier details.';
        error.classList.remove('d-none');
    } finally {
        loading.classList.add('d-none');
    }
}

// Render Courier applications and decided Courier accounts returned by the Staff API.
function staffRenderCourierApplications() {
    const body = document.getElementById('courierApplicationsBody');
    if (!body) {
        return;
    }
    body.replaceChildren();

    if (staffCourierApplications.length === 0) {
        staffEmptyRow(body, 'No Courier accounts found.', 6);
        return;
    }

    staffCourierApplications.forEach(user => {
        const row = document.createElement('tr');
        row.dataset.courierId = String(user.user_id);
        row.appendChild(staffCell(user.name));
        row.appendChild(staffCell(user.email));
        row.appendChild(staffCell(staffMaskNif(user.nif)));
        row.appendChild(staffCell(staffFormatDate(user.created_at.slice(0, 10))));
        staffAppendCourierAccessCells(row, user);
        body.appendChild(row);
    });
}

// Load validated Courier accounts and refresh both the review table and pending KPI.
async function staffRefreshCourierApplications() {
    const body = document.getElementById('courierApplicationsBody');
    try {
        const result = await cmsAuthRequest('api/staff/courier-applications.php', 'GET');
        if (!Array.isArray(result.couriers) || result.couriers.some(courier =>
            !courier ||
            !Number.isSafeInteger(Number(courier.user_id)) ||
            typeof courier.name !== 'string' ||
            typeof courier.email !== 'string' ||
            (courier.nif !== null && typeof courier.nif !== 'string') ||
            typeof courier.created_at !== 'string' ||
            !['pending', 'approved', 'rejected'].includes(courier.approved_status)
        )) {
            throw new Error('The server returned an invalid Courier account list.');
        }

        staffCourierApplications = result.couriers.map(courier => ({
            ...courier,
            user_id: Number(courier.user_id)
        }));
        staffRenderCourierApplications();
        const pendingCount = document.getElementById('kpiPendingCouriers');
        if (pendingCount) {
            pendingCount.textContent = String(staffCourierApplications.filter(
                courier => courier.approved_status === 'pending'
            ).length);
        }
        if (document.getElementById('dashboardAlertsList')) staffRenderDashboard();
    } catch (error) {
        console.error('Could not load Courier accounts.', error);
        if (body) {
            body.replaceChildren();
            staffEmptyRow(body, 'Could not load Courier accounts.', 6);
        }
        const pendingCount = document.getElementById('kpiPendingCouriers');
        if (pendingCount) pendingCount.textContent = '—';
        cmsToast(error.message || 'Could not load Courier accounts.');
    }
}

// Route Courier approval, suspension and re-review actions to the Staff API.
function staffDecideCourier(userId, action) {
    const user = staffCourierApplications.find(item => item.user_id === userId);
    if (!user) {
        return;
    }
    if (action === 'details') {
        void staffShowCourierDetails(userId);
        return;
    }
    if (action === 'reject' &&
        ['pending', 'approved'].includes(user.approved_status)) {
        staffOpenRejectModal('courier', userId, 'Courier: ' + user.name + ' (' + user.email + ')');
        return;
    }
    if (action === 'approve' && user.approved_status === 'pending') {
        void staffApplyCourierDecision(userId, 'approved', '');
    } else if (action === 'review' && user.approved_status === 'rejected') {
        void staffApplyCourierDecision(userId, 'pending', '');
    }
}

// Submit a Courier access decision and restore controls if the API rejects it.
async function staffApplyCourierDecision(userId, status, comment) {
    const user = staffCourierApplications.find(item => item.user_id === userId);
    const previousStatus = user?.approved_status;
    const body = document.getElementById('courierApplicationsBody');
    const row = body?.querySelector('tr[data-courier-id="' + userId + '"]');
    row?.querySelectorAll('button[data-action]').forEach(button => {
        button.disabled = true;
    });

    try {
        const result = await cmsAuthRequest('api/staff/courier-applications.php', 'PUT', {
            user_id: userId,
            decision: status,
            review_comment: comment
        });
        if (user) {
            user.approved_status = result.approved_status;
            user.review_comment = comment;
        }
    } catch (error) {
        console.error('Could not update Courier access.', error);
        cmsToast(error.message || 'Could not update Courier access.');
        row?.querySelectorAll('button[data-action]').forEach(button => {
            button.disabled = false;
        });
        return false;
    }

    staffRenderCourierApplications();
    const pendingCount = document.getElementById('kpiPendingCouriers');
    if (pendingCount) {
        pendingCount.textContent = String(staffCourierApplications.filter(
            courier => courier.approved_status === 'pending'
        ).length);
    }
    if (document.getElementById('dashboardAlertsList')) staffRenderDashboard();
    const actionMessage = status === 'approved'
        ? ' approved as Courier.'
        : status === 'rejected'
            ? (previousStatus === 'approved' ? ' access suspended.' : ' application rejected.')
            : ' returned for review.';
    cmsToast((user?.name || 'Courier') + actionMessage);
    return true;
}

// ---------- Driving licence reviews ----------

function staffDrivingLicenceButton(action, userId) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = action === 'approved'
        ? 'btn btn-sm btn-success mr-1'
        : 'btn btn-sm btn-danger';
    button.textContent = action === 'approved' ? 'Approve licence' : 'Reject licence';
    button.dataset.action = action;
    button.dataset.id = userId;
    return button;
}

// Render licence records alongside account status and expiry-aware review actions.
function staffRenderDrivingLicenceReviews() {
    const body = document.getElementById('drivingLicenceReviewsBody');
    if (!body) {
        return;
    }
    body.replaceChildren();

    if (staffDrivingLicenceReviews.length === 0) {
        staffEmptyRow(body, 'No Courier accounts are available.', 5);
        return;
    }

    staffDrivingLicenceReviews.forEach(courier => {
        const row = document.createElement('tr');
        row.dataset.courierId = String(courier.user_id);

        const courierCell = document.createElement('td');
        const courierName = document.createElement('strong');
        courierName.textContent = courier.name;
        const courierEmail = document.createElement('small');
        courierEmail.className = 'd-block text-muted';
        courierEmail.textContent = courier.email;
        courierCell.append(courierName, courierEmail);
        row.appendChild(courierCell);

        const licenceCell = document.createElement('td');
        if (!courier.has_driving_licence) {
            licenceCell.textContent = 'No driving licence registered — bicycle deliveries only.';
        } else {
            licenceCell.textContent = 'Number: ' + courier.licence_number +
                ' | Categories: ' + courier.categories.join(', ') +
                ' | Expiry date: ' + staffFormatFullDate(courier.expiry_date);
        }
        row.appendChild(licenceCell);

        const statusCell = document.createElement('td');
        if (courier.has_driving_licence) {
            statusCell.appendChild(staffStatusBadge(courier.licence_approval_status));
        } else {
            statusCell.textContent = 'Not registered';
        }
        row.appendChild(statusCell);

        const accountCell = document.createElement('td');
        accountCell.appendChild(staffStatusBadge(courier.account_approval_status));
        row.appendChild(accountCell);

        const decisionCell = document.createElement('td');
        if (courier.licence_approval_status === 'pending') {
            const approveButton = staffDrivingLicenceButton('approved', courier.user_id);
            if (courier.licence_expired) {
                approveButton.disabled = true;
                approveButton.title = 'Expired licences cannot be approved.';
            }
            decisionCell.append(
                approveButton,
                staffDrivingLicenceButton('rejected', courier.user_id)
            );
            if (courier.licence_expired) {
                const note = document.createElement('small');
                note.className = 'd-block text-danger mt-1';
                note.textContent = 'Expired licences cannot be approved.';
                decisionCell.appendChild(note);
            }
        } else {
            decisionCell.textContent = '-';
        }
        row.appendChild(decisionCell);
        body.appendChild(row);
    });
}

// Validate the licence-review payload before replacing the current table data.
async function staffRefreshDrivingLicenceReviews() {
    const body = document.getElementById('drivingLicenceReviewsBody');
    try {
        const result = await cmsAuthRequest('api/staff/driving-licences.php', 'GET');
        const validStatuses = ['pending', 'approved', 'rejected'];
        if (!Array.isArray(result.couriers) || result.couriers.some(courier =>
            !courier ||
            !Number.isSafeInteger(Number(courier.user_id)) ||
            typeof courier.name !== 'string' ||
            typeof courier.email !== 'string' ||
            typeof courier.has_driving_licence !== 'boolean' ||
            !Array.isArray(courier.categories) ||
            courier.categories.some(category => typeof category !== 'string') ||
            typeof courier.account_approval_status !== 'string' ||
            (courier.has_driving_licence &&
                (typeof courier.licence_number !== 'string' ||
                    typeof courier.expiry_date !== 'string' ||
                    !validStatuses.includes(courier.licence_approval_status) ||
                    typeof courier.licence_expired !== 'boolean')) ||
            (!courier.has_driving_licence &&
                (courier.licence_number !== null ||
                    courier.expiry_date !== null ||
                    courier.licence_approval_status !== null ||
                    courier.categories.length !== 0))
        )) {
            throw new Error('The server returned invalid driving licence information.');
        }

        staffDrivingLicenceReviews = result.couriers.map(courier => ({
            ...courier,
            user_id: Number(courier.user_id)
        }));
        staffRenderDrivingLicenceReviews();
    } catch (error) {
        console.error('Could not load driving licence information.', error);
        if (body) {
            body.replaceChildren();
            staffEmptyRow(body, 'Could not load driving licence information.', 5);
        }
        cmsToast(error.message || 'Could not load driving licence information.');
    }
}

// Submit a licence decision and refresh the review queue after success.
async function staffApplyDrivingLicenceDecision(userId, decision) {
    const body = document.getElementById('drivingLicenceReviewsBody');
    const row = body?.querySelector('tr[data-courier-id="' + userId + '"]');
    row?.querySelectorAll('button[data-action]').forEach(button => {
        button.disabled = true;
    });

    try {
        await cmsAuthRequest('api/staff/driving-licences.php', 'PUT', {
            user_id: userId,
            decision
        });
    } catch (error) {
        console.error('Could not update the driving licence decision.', error);
        cmsToast(error.message || 'Could not update the driving licence decision.');
        row?.querySelectorAll('button[data-action]').forEach(button => {
            button.disabled = false;
        });
        return;
    }

    cmsToast(decision === 'approved' ? 'Driving licence approved.' : 'Driving licence rejected.');
    void staffRefreshDrivingLicenceReviews();
}

// Ignore stale clicks unless this Courier still has a pending licence decision.
function staffDecideDrivingLicence(userId, action) {
    if (!staffDrivingLicenceReviews.some(courier =>
        courier.user_id === userId && courier.licence_approval_status === 'pending'
    )) {
        return;
    }
    void staffApplyDrivingLicenceDecision(userId, action);
}

// ---------- Vehicle reviews ----------

const staffDocumentBadge = {
    valid: ['Valid', 'cms-badge-success'],
    expiring: ['Expiring soon', 'cms-badge-warning'],
    expired: ['Expired', 'cms-badge-danger'],
    missing: ['Missing', 'cms-badge-danger'],
    invalid: ['Invalid file', 'cms-badge-danger'],
    not_required: ['Not required', 'cms-badge-success']
};

// Show document validity, expiry, and a download link when the server allows access.
function staffDocumentCell(vehicle, documentType) {
    const isInsurance = documentType === 'insurance';
    const expiryDate = vehicle[isInsurance ? 'insurance_expiry_date' : 'inspection_expiry_date'];
    const status = vehicle[isInsurance ? 'insurance_document_status' : 'inspection_document_status'];
    const cell = document.createElement('td');
    const [label, style] = staffDocumentBadge[status] || staffDocumentBadge.invalid;
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + style;
    badge.textContent = label;
    cell.appendChild(badge);

    if (status !== 'not_required') {
        const date = document.createElement('small');
        date.className = 'd-block text-muted mt-1';
        date.textContent = staffFormatFullDate(expiryDate);
        cell.appendChild(date);
    }

    if (['valid', 'expiring', 'expired'].includes(status)) {
        const link = document.createElement('a');
        link.className = 'd-block small mt-1';
        link.href = 'api/staff/vehicle-document.php?vehicle_id=' +
            encodeURIComponent(vehicle.vehicle_id) + '&type=' + documentType;
        link.textContent = 'Download document';
        link.setAttribute('aria-label', 'Download ' + documentType + ' document for ' +
            staffVehicleDisplayLabel(vehicle));
        cell.appendChild(link);
    }
    return cell;
}

// Explain approval blockers for missing, expired, or invalid required documents.
function staffVehicleApprovalBlock(vehicle) {
    const problems = [];
    [['insurance', vehicle.insurance_document_status],
        ['inspection', vehicle.inspection_document_status]].forEach(([name, status]) => {
        if (status === 'not_required') {
            return;
        }
        if (!['valid', 'expiring'].includes(status)) {
            problems.push(name + ' ' + status);
        }
    });
    return problems.length ? 'Cannot approve: ' + problems.join(', ') + '.' : '';
}

function staffRefreshDashboardAfterVehicleLoad() {
    staffRenderNotifications();
    staffRenderDashboard();
}

// Render vehicle applications with document eligibility and available review actions.
function staffRenderVehicleReviews() {
    const body = document.getElementById('vehicleReviewsBody');
    if (!body) return;
    body.replaceChildren();

    if (staffVehicleApplications.length === 0) {
        staffEmptyRow(body, 'No registered vehicles found.', 8);
        return;
    }

    staffVehicleApplications.forEach(vehicle => {
        const row = document.createElement('tr');
        row.dataset.vehicleId = String(vehicle.vehicle_id);
        row.appendChild(staffCell(vehicle.courier_name + ' (' + vehicle.courier_email + ')'));
        row.appendChild(staffCell(staffVehicleDisplayLabel(vehicle)));
        row.appendChild(staffCell(vehicle.type_name));
        row.appendChild(staffDocumentCell(vehicle, 'insurance'));
        row.appendChild(staffDocumentCell(vehicle, 'inspection'));
        row.appendChild(staffCell(staffFormatFullDate(vehicle.documents_updated_at)));
        const displayStatus = vehicle.approval_status === 'approved' && !vehicle.documents_eligible
            ? 'revalidation'
            : vehicle.approval_status;
        const blockReason = staffVehicleApprovalBlock(vehicle);
        staffAppendVehicleAccessCells(row, vehicle, displayStatus, blockReason);
        body.appendChild(row);
    });
}

// Restrict vehicle actions by review status and prevent suspension during an active route.
function staffAppendVehicleAccessCells(row, vehicle, displayStatus, blockReason) {
    const statusCell = document.createElement('td');
    statusCell.appendChild(staffStatusBadge(displayStatus));
    row.appendChild(statusCell);

    const decisionCell = document.createElement('td');
    if (vehicle.approval_status === 'pending') {
        const approveButton = staffDecisionButton('approve', vehicle.vehicle_id);
        if (blockReason) {
            approveButton.disabled = true;
            approveButton.title = blockReason;
        }
        decisionCell.appendChild(approveButton);
        decisionCell.appendChild(staffDecisionButton('reject', vehicle.vehicle_id));
        if (blockReason) {
            const note = document.createElement('small');
            note.className = 'd-block text-danger mt-1';
            note.textContent = blockReason;
            decisionCell.appendChild(note);
        }
    } else if (vehicle.approval_status === 'approved') {
        const suspendButton = staffActionButton(
            'reject',
            vehicle.vehicle_id,
            'Suspend',
            'btn btn-sm btn-danger'
        );
        if (Number(vehicle.has_active_route) === 1) {
            suspendButton.disabled = true;
            suspendButton.title = 'Finish the active route before suspending this vehicle.';
        }
        decisionCell.appendChild(suspendButton);
        if (Number(vehicle.has_active_route) === 1) {
            const note = document.createElement('small');
            note.className = 'd-block text-danger mt-1';
            note.textContent = 'Cannot suspend while this vehicle is on an active route.';
            decisionCell.appendChild(note);
        }
    } else if (vehicle.approval_status === 'rejected') {
        decisionCell.appendChild(staffActionButton(
            'review',
            vehicle.vehicle_id,
            'Return to review',
            'btn btn-sm btn-outline-primary'
        ));
    }
    row.appendChild(decisionCell);
}

// Display the vehicle audit history returned by the Staff API.
function staffRenderDecisionHistory() {
    const body = document.getElementById('decisionHistoryBody');
    if (!body) return;
    body.replaceChildren();
    if (staffVehicleDecisionHistory.length === 0) {
        staffEmptyRow(body, 'No vehicle decisions recorded yet.', 6);
        return;
    }

    staffVehicleDecisionHistory.forEach(record => {
        const row = document.createElement('tr');
        row.appendChild(staffCell('#A-' + record.audit_id));
        row.appendChild(staffCell(staffVehicleDisplayLabel(record)));
        row.appendChild(staffCell(record.reviewer_name));
        row.appendChild(staffCell(staffFormatDate(record.audit_date)));
        const decisionCell = document.createElement('td');
        decisionCell.appendChild(staffStatusBadge(record.decision));
        row.appendChild(decisionCell);
        row.appendChild(staffCell(record.comments || '-'));
        body.appendChild(row);
    });
}

// Fetch vehicle reviews and history together, then refresh dependent Staff views.
async function staffRefreshVehicleApplications() {
    const body = document.getElementById('vehicleReviewsBody');
    try {
        const result = await cmsAuthRequest('api/staff/vehicle-applications.php', 'GET');
        if (!Array.isArray(result.vehicles) || !Array.isArray(result.applications) ||
            !Array.isArray(result.history) || result.vehicles.some(vehicle =>
                !vehicle ||
                !Number.isSafeInteger(Number(vehicle.vehicle_id)) ||
                typeof vehicle.approval_status !== 'string' ||
                typeof vehicle.insurance_document_status !== 'string' ||
                typeof vehicle.inspection_document_status !== 'string'
            )) {
            throw new Error('The server returned invalid vehicle review data.');
        }
        staffVehicles = result.vehicles;
        staffVehicleApplications = result.vehicles;
        staffVehicleDecisionHistory = result.history;
        staffRenderVehicleReviews();
        staffRenderDecisionHistory();
        staffRefreshDashboardAfterVehicleLoad();
        return true;
    } catch (error) {
        console.error('Could not load vehicle reviews.', error);
        staffVehicles = [];
        staffVehicleApplications = [];
        staffVehicleDecisionHistory = [];
        if (body) {
            body.replaceChildren();
            staffEmptyRow(body, 'Could not load vehicle reviews.', 8);
        }
        staffRenderDecisionHistory();
        staffRefreshDashboardAfterVehicleLoad();
        cmsToast(error.message || 'Could not load vehicle reviews.');
        return false;
    }
}

// Route each vehicle action to approval, rejection-reason, or re-review handling.
function staffDecideVehicle(vehicleId, action) {
    const vehicle = staffVehicleApplications.find(item =>
        Number(item.vehicle_id) === vehicleId
    );
    if (!vehicle) return;
    if (action === 'reject' &&
        ['pending', 'approved'].includes(vehicle.approval_status)) {
        staffOpenRejectModal(
            'vehicle',
            vehicleId,
            'Vehicle: ' + staffVehicleDisplayLabel(vehicle)
        );
        return;
    }
    if (action === 'approve' && vehicle.approval_status === 'pending') {
        void staffApplyVehicleDecision(vehicleId, 'approved', '');
    } else if (action === 'review' && vehicle.approval_status === 'rejected') {
        void staffApplyVehicleDecision(vehicleId, 'pending', '');
    }
}

function staffVehicleDisplayLabel(vehicle) {
    const identifier = vehicle.license_plate ||
        (vehicle.type_name === 'Bike'
            ? 'Bike #' + vehicle.vehicle_id
            : 'Vehicle #' + vehicle.vehicle_id);
    return identifier + ' - ' + (vehicle.model || 'Unknown model');
}

// Save the decision and reload all dependent vehicle-review and dashboard views.
async function staffApplyVehicleDecision(vehicleId, decision, comment) {
    const vehicle = staffVehicleApplications.find(item =>
        Number(item.vehicle_id) === vehicleId
    );
    const previousStatus = vehicle?.approval_status;
    const row = document.querySelector(
        '#vehicleReviewsBody tr[data-vehicle-id="' + vehicleId + '"]'
    );
    row?.querySelectorAll('button[data-action]').forEach(button => {
        button.disabled = true;
    });
    try {
        await cmsAuthRequest('api/staff/vehicle-applications.php', 'PUT', {
            vehicle_id: vehicleId,
            decision,
            review_comment: comment
        });
        const refreshed = await staffRefreshVehicleApplications();
        cmsToast(!refreshed
            ? 'Decision saved, but the vehicle list could not be refreshed.'
            : decision === 'approved'
                ? 'Vehicle approved.'
                : decision === 'pending'
                    ? 'Vehicle returned for review.'
                    : previousStatus === 'approved'
                        ? 'Vehicle suspended.'
                        : 'Vehicle rejected.');
        return true;
    } catch (error) {
        console.error('Could not save the vehicle decision.', error);
        cmsToast(error.message || 'Could not save the vehicle decision.');
        row?.querySelectorAll('button[data-action]').forEach(button => {
            button.disabled = false;
        });
        return false;
    }
}

// ---------- Rejection reason modal ----------

// Minimum length so the reason is a real explanation and not a single word.
const staffRejectReasonMinLength = 10;

// The record waiting for a rejection reason: { type: 'courier' or 'vehicle', id: number }.
let staffPendingReject = null;

// Open the modal for one courier or vehicle and clear any previous reason.
function staffOpenRejectModal(type, id, description) {
    staffPendingReject = { type: type, id: id };
    const input = document.getElementById('rejectReasonInput');
    const submitButton = document.querySelector('#rejectReasonForm button[type="submit"]');
    input.value = '';
    input.classList.remove('is-invalid');
    if (submitButton) submitButton.disabled = false;
    document.getElementById('rejectReasonTarget').textContent = description;
    $('#rejectReasonModal').modal('show');
}

// Validate the reason and apply the rejection to the courier or vehicle waiting for it.
async function staffSubmitRejectReason(event) {
    event.preventDefault();
    const input = document.getElementById('rejectReasonInput');
    const submitButton = document.querySelector('#rejectReasonForm button[type="submit"]');
    const reason = input.value.trim();

    if (reason.length < staffRejectReasonMinLength) {
        input.classList.add('is-invalid');
        input.focus();
        return;
    }
    input.classList.remove('is-invalid');

    if (staffPendingReject && staffPendingReject.type === 'courier') {
        if (submitButton) submitButton.disabled = true;
        const updated = await staffApplyCourierDecision(staffPendingReject.id, 'rejected', reason);
        if (!updated) {
            if (submitButton) submitButton.disabled = false;
            return;
        }
    } else if (staffPendingReject && staffPendingReject.type === 'vehicle') {
        if (submitButton) submitButton.disabled = true;
        const updated = await staffApplyVehicleDecision(
            staffPendingReject.id,
            'rejected',
            reason
        );
        if (!updated) {
            if (submitButton) submitButton.disabled = false;
            return;
        }
    }

    staffPendingReject = null;
    $('#rejectReasonModal').modal('hide');
    if (submitButton) submitButton.disabled = false;
}
// ---------- Staff notifications ----------

// Ids of notifications marked as read during this visit, for example 'vehicle-2-insurance'.
const staffReadNotificationIds = [];

// Order used to show the most urgent notifications first.
const staffSeverityOrder = { danger: 0, warning: 1, success: 2 };

// Build the notification list from the vehicle data (NOTIFICATION entity in the ER).
// Rules: expired or missing document = danger, expiring soon = warning, new upload = success.
function staffBuildNotifications() {
    const notifications = [];

    staffVehicles.filter(vehicle => vehicle.approval_status !== 'rejected').forEach(vehicle => {
        const vehicleLabel = staffVehicleDisplayLabel(vehicle);
        const documents = [
            {
                key: 'insurance',
                name: 'Insurance',
                date: vehicle.insurance_expiry_date,
                status: vehicle.insurance_document_status
            },
            {
                key: 'inspection',
                name: 'Inspection',
                date: vehicle.inspection_expiry_date,
                status: vehicle.inspection_document_status
            }
        ];

        documents.forEach(doc => {
            if (['expired', 'missing', 'invalid'].includes(doc.status)) {
                notifications.push({
                    id: 'vehicle-' + vehicle.vehicle_id + '-' + doc.key,
                    severity: 'danger',
                    title: doc.name + ' ' + doc.status + ' - Vehicle ' + vehicleLabel,
                    message: 'This vehicle cannot be assigned until Staff validates a current ' +
                        doc.key + ' document.',
                    date: doc.date || vehicle.documents_updated_at || vehicle.created_at
                });
            }
            if (doc.status === 'expiring') {
                notifications.push({
                    id: 'vehicle-' + vehicle.vehicle_id + '-' + doc.key,
                    severity: 'warning',
                    title: doc.name + ' expiring soon - Vehicle ' + vehicleLabel,
                    message: 'Ask the courier to upload a renewed certificate before it expires.',
                    date: doc.date
                });
            }
        });

        if (vehicle.approval_status === 'pending' && vehicle.documents_updated_at) {
            notifications.push({
                id: 'vehicle-' + vehicle.vehicle_id + '-upload',
                severity: 'warning',
                title: 'Vehicle documents awaiting review - ' + vehicleLabel,
                message: 'The courier submitted vehicle documents. Review them in Courier and vehicle reviews.',
                date: vehicle.documents_updated_at
            });
        }
    });

    // Unread first, then the most urgent, then the most recent.
    return notifications.sort((a, b) => {
        const readA = staffReadNotificationIds.includes(a.id) ? 1 : 0;
        const readB = staffReadNotificationIds.includes(b.id) ? 1 : 0;
        return readA - readB ||
            staffSeverityOrder[a.severity] - staffSeverityOrder[b.severity] ||
            b.date.localeCompare(a.date);
    });
}

// Render the notification cards and the unread counter.
function staffRenderNotifications() {
    const list = document.getElementById('staffNotificationsList');
    if (!list) {
        return;
    }
    list.innerHTML = '';

    const notifications = staffBuildNotifications();
    const unreadCount = notifications.filter(item => !staffReadNotificationIds.includes(item.id)).length;
    document.getElementById('staffNotificationsSummary').textContent =
        unreadCount + (unreadCount === 1 ? ' unread alert' : ' unread alerts');
    document.getElementById('markAllNotificationsRead').disabled = unreadCount === 0;

    if (notifications.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No alerts. All vehicle documents are valid.';
        list.appendChild(empty);
        return;
    }

    const severityLabels = { danger: 'Urgent', warning: 'Attention', success: 'Update' };

    notifications.forEach(item => {
        const isRead = staffReadNotificationIds.includes(item.id);
        const card = document.createElement('div');
        card.className = 'cms-notification ' + (isRead ? 'read' : 'unread');

        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between flex-wrap';
        const title = document.createElement('strong');
        const badge = document.createElement('span');
        badge.className = 'cms-badge cms-badge-' + item.severity + ' mr-2';
        badge.textContent = severityLabels[item.severity];
        title.appendChild(badge);
        title.appendChild(document.createTextNode(item.title));
        const date = document.createElement('small');
        date.textContent = staffFormatDate(item.date);
        header.appendChild(title);
        header.appendChild(date);
        card.appendChild(header);

        const message = document.createElement('p');
        message.className = isRead ? 'mb-0 mt-2' : 'mb-2 mt-2';
        message.textContent = item.message;
        card.appendChild(message);

        if (!isRead) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-primary';
            button.textContent = 'Mark as read';
            button.dataset.notificationId = item.id;
            card.appendChild(button);
        }
        list.appendChild(card);
    });
}

// Mark one notification as read and refresh the list.
function staffMarkNotificationRead(id) {
    if (!staffReadNotificationIds.includes(id)) {
        staffReadNotificationIds.push(id);
    }
    staffRenderNotifications();
    cmsToast('Notification marked as read.');
}

// Mark every current notification as read.
function staffMarkAllNotificationsRead() {
    staffBuildNotifications().forEach(item => {
        if (!staffReadNotificationIds.includes(item.id)) {
            staffReadNotificationIds.push(item.id);
        }
    });
    staffRenderNotifications();
    cmsToast('All notifications marked as read.');
}

// ---------- Staff dashboard ----------

// Number of alerts shown on the dashboard; the full list is on the Notifications page.
const staffDashboardAlertLimit = 3;

// Fill the four KPI cards and the latest alerts from the same data used by the other Staff pages.
function staffRenderDashboard() {
    const alertsList = document.getElementById('dashboardAlertsList');
    if (!alertsList) {
        return;
    }

    const pendingCouriers = staffCourierApplications.filter(courier =>
        courier.approved_status === 'pending'
    ).length;
    const pendingVehicles = staffVehicleApplications.filter(vehicle =>
        vehicle.approval_status === 'pending'
    ).length;

    // Count expired, missing or invalid documents reported by the backend.
    let invalidDocuments = 0;
    staffVehicles.filter(vehicle => vehicle.approval_status !== 'rejected').forEach(vehicle => {
        [vehicle.insurance_document_status, vehicle.inspection_document_status].forEach(status => {
            if (['expired', 'missing', 'invalid'].includes(status)) {
                invalidDocuments++;
            }
        });
    });

    const notifications = staffBuildNotifications();
    const unread = notifications.filter(item => !staffReadNotificationIds.includes(item.id));

    document.getElementById('kpiPendingCouriers').textContent = pendingCouriers;
    document.getElementById('kpiPendingVehicles').textContent = pendingVehicles;
    document.getElementById('kpiInvalidDocuments').textContent = invalidDocuments;
    document.getElementById('kpiUnreadNotifications').textContent = unread.length;

    alertsList.innerHTML = '';
    if (unread.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No alerts. All vehicle documents are valid.';
        alertsList.appendChild(empty);
        return;
    }

    // Reuse the shared cms-alert styles: red for danger, default for warning, green for updates.
    const alertStyles = { danger: 'cms-alert cms-alert-danger', warning: 'cms-alert', success: 'cms-alert cms-alert-success' };

    unread.slice(0, staffDashboardAlertLimit).forEach((item, index, shown) => {
        const alert = document.createElement('div');
        alert.className = alertStyles[item.severity] + (index === shown.length - 1 ? ' mb-0' : '');
        const title = document.createElement('strong');
        title.textContent = item.title;
        const details = document.createElement('small');
        details.textContent = item.message + ' (' + staffFormatDate(item.date) + ')';
        alert.appendChild(title);
        alert.appendChild(document.createElement('br'));
        alert.appendChild(details);
        alertsList.appendChild(alert);
    });
}
// ---------- Page start ----------

// Send clicks on Approve or Reject buttons inside a table body to the given handler.
function staffBindDecisionButtons(bodyId, handler) {
    const body = document.getElementById(bodyId);
    if (!body) {
        return;
    }
    // One listener on the table body handles every button, including rows rendered later.
    body.addEventListener('click', event => {
        const button = event.target.closest('button[data-action]');
        if (!button) {
            return;
        }
        handler(Number(button.dataset.id), button.dataset.action);
    });
}

// Start the page once the HTML is loaded.
document.addEventListener('DOMContentLoaded', () => {
    if (
        document.getElementById('courierApplicationsBody') ||
        document.getElementById('kpiPendingCouriers')
    ) {
        void staffRefreshCourierApplications();
    }
    if (document.getElementById('drivingLicenceReviewsBody')) {
        void staffRefreshDrivingLicenceReviews();
    }
    if (
        document.getElementById('vehicleReviewsBody') ||
        document.getElementById('kpiPendingVehicles') ||
        document.getElementById('staffNotificationsList')
    ) {
        void staffRefreshVehicleApplications();
    }
    staffRenderNotifications();
    staffRenderDashboard();
    staffBindDecisionButtons('courierApplicationsBody', staffDecideCourier);
    staffBindDecisionButtons('drivingLicenceReviewsBody', staffDecideDrivingLicence);
    staffBindDecisionButtons('vehicleReviewsBody', staffDecideVehicle);

    const rejectForm = document.getElementById('rejectReasonForm');
    if (rejectForm) {
        rejectForm.addEventListener('submit', staffSubmitRejectReason);
        // Remove the error message as soon as the reason becomes long enough.
        document.getElementById('rejectReasonInput').addEventListener('input', event => {
            if (event.target.value.trim().length >= staffRejectReasonMinLength) {
                event.target.classList.remove('is-invalid');
            }
        });
    }

    const notificationsList = document.getElementById('staffNotificationsList');
    if (notificationsList) {
        // One listener handles the "Mark as read" button of every card.
        notificationsList.addEventListener('click', event => {
            const button = event.target.closest('button[data-notification-id]');
            if (button) {
                staffMarkNotificationRead(button.dataset.notificationId);
            }
        });
        document.getElementById('markAllNotificationsRead').addEventListener('click', staffMarkAllNotificationsRead);
    }
});