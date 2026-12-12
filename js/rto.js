// WP4: Client view of orders on Return to Origin (RTO) hold and payment of the extra fee.
// Uses the shared helpers in js/cms.js (cmsAuthRequest, checkout tab and payment verification).

function rtoFormatWeight(value) {
    return Number(value).toLocaleString('en-GB', { maximumFractionDigits: 3 }) + ' kg';
}

function rtoAmountRow(label, value, strong) {
    const row = document.createElement('tr');
    const name = document.createElement('td');
    name.textContent = label;
    const amount = document.createElement('td');
    amount.className = 'text-right';
    if (strong) {
        const bold = document.createElement('strong');
        bold.textContent = value;
        amount.appendChild(bold);
    } else {
        amount.textContent = value;
    }
    row.appendChild(name);
    row.appendChild(amount);
    return row;
}

// Summarize the weight-triggered hold, extra charges, and client payment action.
function rtoHoldCard(hold) {
    const card = document.createElement('div');
    card.className = 'border rounded p-3 mb-3';

    const title = document.createElement('h5');
    title.className = 'mb-2';
    title.textContent = 'Order #' + hold.order_id + ' is on hold';
    card.appendChild(title);

    const reason = document.createElement('p');
    reason.className = 'mb-3';
    reason.textContent = 'The courier weighed your parcel at ' + rtoFormatWeight(hold.actual_weight_kg)
        + ', but ' + rtoFormatWeight(hold.declared_weight_kg)
        + ' were declared. The delivery is stopped until the extra fee is paid.'
        + (hold.reassignment_required
            ? ' The vehicle capacity was exceeded, so another Courier will be required after payment.'
            : '');
    card.appendChild(reason);

    const difference = Math.max(0, hold.recalculated_price - hold.paid_price);
    const table = document.createElement('table');
    table.className = 'table table-sm mb-3';
    const body = document.createElement('tbody');
    body.appendChild(rtoAmountRow('Price already paid', cmsFormatCurrency(hold.paid_price, 'EUR')));
    body.appendChild(rtoAmountRow('Price with the real weight', cmsFormatCurrency(hold.recalculated_price, 'EUR')));
    body.appendChild(rtoAmountRow('Remaining fee', cmsFormatCurrency(difference, 'EUR')));
    body.appendChild(rtoAmountRow(
        'Distance adjustment (' + Number(hold.distance_km).toLocaleString('en-GB', { maximumFractionDigits: 1 }) + ' km)',
        cmsFormatCurrency(hold.distance_fee, 'EUR')
    ));
    body.appendChild(rtoAmountRow('Total to pay', cmsFormatCurrency(hold.extra_amount, 'EUR'), true));
    table.appendChild(body);
    card.appendChild(table);

    if (hold.payment_status === 'pending') {
        const pending = document.createElement('p');
        pending.className = 'text-muted small';
        pending.textContent = 'A payment is in progress. If you closed the checkout, choose an option again to reopen it.';
        card.appendChild(pending);
    }

    const actions = document.createElement('div');
    const amountText = cmsFormatCurrency(hold.extra_amount, 'EUR');
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-primary mb-2';
    button.textContent = hold.reassignment_required
        ? 'Pay ' + amountText + ' and await another Courier'
        : 'Pay ' + amountText + ' and continue delivery';
    button.dataset.rtoIncident = String(hold.incident_id);
    button.dataset.reassignmentRequired = String(hold.reassignment_required);
    actions.appendChild(button);
    card.appendChild(actions);
    return card;
}

// Fetch and render all RTO holds visible to the signed-in Client.
async function rtoLoadHolds() {
    const panel = document.getElementById('rtoHoldPanel');
    const list = document.getElementById('rtoHoldList');
    const result = await cmsAuthRequest('api/orders/rto.php', 'GET');
    if (!Array.isArray(result.holds)) {
        throw new Error('The server returned invalid hold data.');
    }
    list.replaceChildren();
    result.holds.forEach(hold => list.appendChild(rtoHoldCard(hold)));
    panel.classList.toggle('d-none', result.holds.length === 0);
    return result.holds;
}

// If the Client closed the checkout earlier, ask the backend to verify pending extra payments.
async function rtoVerifyPendingPayments(holds) {
    let released = false;
    for (const hold of holds) {
        if (hold.payment_status !== 'pending' || !Number.isInteger(hold.payment_id)) continue;
        try {
            const status = await cmsVerifyPaymentStatus(hold.payment_id);
            if (status === 'confirmed') released = true;
        } catch (error) {
            console.error('Could not verify an RTO payment.', error);
        }
    }
    if (released) {
        await rtoLoadHolds();
        await cmsRefreshClientOrders();
        if (typeof window.cmsLoadCourierRoutePage === 'function') {
            await window.cmsLoadCourierRoutePage();
        }
        if (typeof window.rtoLoadCourierWeighList === 'function') {
            await window.rtoLoadCourierWeighList();
        }
    }
}

// Open checkout, verify the extra-fee payment, and refresh affected order views.
async function rtoPay(button) {
    const incidentId = Number(button.dataset.rtoIncident);
    if (!Number.isInteger(incidentId) || incidentId < 1) return;

    const checkoutTab = cmsOpenPaymentCheckoutTab();
    if (!checkoutTab) {
        cmsToast('Allow pop-ups for this site to open the payment checkout in a new tab.');
        return;
    }
    document.querySelectorAll('[data-rto-incident]').forEach(item => { item.disabled = true; });
    try {
        const result = await cmsAuthRequest('api/payments/rto-start.php', 'POST', {
            incident_id: incidentId
        });
        const checkoutUrl = cmsMockGatewayCheckoutUrl(result.checkout_url);
        const paymentId = Number(result.payment_id);
        if (!Number.isInteger(paymentId) || paymentId < 1) {
            throw new Error('The payment service returned an invalid payment ID.');
        }
        cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl);
        const status = await cmsWaitForPaymentCheckout(checkoutTab, paymentId);
        cmsToast(status === 'confirmed'
            ? (button.dataset.reassignmentRequired === 'true'
                ? 'Payment confirmed. Another Courier will be assigned to this order.'
                : 'Payment confirmed. The delivery will continue.')
            : cmsPaymentStatusMessage(status));
    } catch (error) {
        if (!checkoutTab.closed) checkoutTab.close();
        cmsToast('Could not complete the payment. ' + (error.message || 'Please try again.'));
    }
    try {
        await rtoLoadHolds();
        await cmsRefreshClientOrders();
        if (typeof window.cmsLoadCourierRoutePage === 'function') {
            await window.cmsLoadCourierRoutePage();
        }
        if (typeof window.rtoLoadCourierWeighList === 'function') {
            await window.rtoLoadCourierWeighList();
        }
    } catch (error) {
        console.error('Could not refresh orders after an RTO payment.', error);
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const list = document.getElementById('rtoHoldList');
    if (!list) return;
    list.addEventListener('click', event => {
        const button = event.target.closest('[data-rto-incident]');
        if (button && !button.disabled) rtoPay(button);
    });
    rtoLoadHolds()
        .then(rtoVerifyPendingPayments)
        .catch(error => {
            console.error('Could not load orders on hold.', error);
            cmsToast(error.message || 'Could not load your orders on hold.');
        });
});

// ---------------------------------------------------------------------------
// Courier view: weigh parcels on the active route (courier-route.html).
// ---------------------------------------------------------------------------

const rtoCourierStatusLabels = {
    initiated: 'Initiated',
    in_progress: 'In Progress',
    rto_hold: 'On hold (RTO)'
};

// Show weighing controls only for eligible parcels; holds and prior measurements are read-only.
function rtoCourierOrderRow(order) {
    const row = document.createElement('div');
    row.className = 'border rounded p-3 mb-3';

    const header = document.createElement('div');
    header.className = 'd-flex justify-content-between align-items-center mb-2';
    const title = document.createElement('strong');
    title.textContent = 'Order #' + order.order_id;
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + (order.status === 'rto_hold' ? 'cms-badge-danger' : 'cms-badge-info');
    badge.textContent = rtoCourierStatusLabels[order.status] || order.status;
    header.appendChild(title);
    header.appendChild(badge);
    row.appendChild(header);

    const declared = document.createElement('p');
    declared.className = 'mb-2 small';
    declared.textContent = 'Declared weight: ' + rtoFormatWeight(order.declared_weight_kg)
        + (order.actual_weight_kg === null ? '' : ' · Last measured: ' + rtoFormatWeight(order.actual_weight_kg));
    row.appendChild(declared);

    if (order.status === 'rto_hold') {
        const alert = document.createElement('p');
        alert.className = 'cms-alert cms-alert-danger mb-0';
        alert.textContent = order.reassignment_required
            ? (order.reassignment_ready
                ? 'Vehicle capacity exceeded. The extra payment is settled. Keep this parcel at the original pickup location and release it for reassignment.'
                : 'Vehicle capacity exceeded. Do not collect or deliver this parcel; another Courier is required after payment.')
            : 'Stop the delivery. Waiting for the client to pay the extra fee'
                + (order.extra_amount === null ? '' : ' of ' + cmsFormatCurrency(order.extra_amount, 'EUR')) + '.';
        row.appendChild(alert);
        return row;
    }

    if (order.reassignment_required) {
        const alert = document.createElement('p');
        alert.className = 'cms-alert cms-alert-danger mb-0';
        alert.textContent = 'Vehicle capacity exceeded. Do not collect or deliver this parcel; keep it at the original pickup location for reassignment.';
        row.appendChild(alert);
        return row;
    }

    if (order.actual_weight_kg !== null || order.weighed_at !== null) {
        const notice = document.createElement('p');
        notice.className = 'cms-alert cms-alert-info mb-0';
        notice.textContent = 'This order has already been weighed. A second weighing is not allowed.';
        row.appendChild(notice);
        return row;
    }

    const form = document.createElement('form');
    form.className = 'form-inline';
    form.noValidate = true;
    form.dataset.rtoWeighOrder = String(order.order_id);
    const inputId = 'rtoWeight' + order.order_id;
    const label = document.createElement('label');
    label.className = 'mr-2';
    label.htmlFor = inputId;
    label.textContent = 'Real weight (kg)';
    const input = document.createElement('input');
    input.id = inputId;
    input.type = 'number';
    input.min = '0.001';
    input.max = '5000';
    input.step = '0.001';
    input.required = true;
    input.className = 'form-control mr-2 mb-2';
    const button = document.createElement('button');
    button.type = 'submit';
    button.className = 'btn btn-primary mb-2';
    button.textContent = 'Submit weight';
    const feedback = document.createElement('div');
    feedback.className = 'invalid-feedback d-block w-100';
    feedback.setAttribute('role', 'alert');
    form.append(label, input, button, feedback);
    row.appendChild(form);
    return row;
}

// Fetch current route orders so each parcel's weighing state can be rendered.
async function rtoLoadCourierWeighList() {
    const list = document.getElementById('courierWeighList');
    if (!list) return;
    const result = await cmsAuthRequest('api/courier/reweigh.php', 'GET');
    if (!Array.isArray(result.orders)) {
        throw new Error('The server returned invalid orders.');
    }
    list.replaceChildren();
    if (result.orders.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No orders to weigh. Start a route to weigh its parcels.';
        list.appendChild(empty);
        return;
    }
    result.orders.forEach(order => list.appendChild(rtoCourierOrderRow(order)));
}

// Validate one parcel measurement and persist it for the Courier's current route.
async function rtoSubmitWeight(form) {
    const orderId = Number(form.dataset.rtoWeighOrder);
    const input = form.querySelector('input');
    const button = form.querySelector('button');
    const feedback = form.querySelector('.invalid-feedback');
    const weight = Number(input.value);

    // Client-side validation; the server validates again.
    feedback.textContent = '';
    input.classList.remove('is-invalid');
    if (input.value.trim() === '' || !Number.isFinite(weight) || weight <= 0 || weight > 5000) {
        input.classList.add('is-invalid');
        feedback.textContent = 'Enter a weight greater than 0 and up to 5000 kg.';
        input.focus();
        return;
    }

    button.disabled = true;
    try {
        const result = await cmsAuthRequest('api/courier/reweigh.php', 'POST', {
            order_id: orderId,
            actual_weight_kg: weight
        });
        cmsToast(result.rto
            ? 'Order #' + orderId + ' is on RTO hold. Extra fee: ' + cmsFormatCurrency(result.extra_amount, 'EUR') + '.'
            : (result.message || 'Weight confirmed.'));
        await rtoLoadCourierWeighList();
        if (typeof window.cmsLoadCourierRoutePage === 'function') {
            await window.cmsLoadCourierRoutePage();
        }
    } catch (error) {
        input.classList.add('is-invalid');
        feedback.textContent = error.message || 'Could not save the weight.';
        button.disabled = false;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const list = document.getElementById('courierWeighList');
    if (!list) return;
    list.addEventListener('submit', event => {
        const form = event.target.closest('[data-rto-weigh-order]');
        if (!form) return;
        event.preventDefault();
        rtoSubmitWeight(form);
    });
    rtoLoadCourierWeighList().catch(error => {
        console.error('Could not load the orders to weigh.', error);
        list.textContent = error.message || 'Could not load the orders to weigh.';
    });
    const refreshVisibleWeighList = () => {
        if (document.visibilityState !== 'visible') return;
        rtoLoadCourierWeighList().catch(error => {
            console.error('Could not refresh the orders to weigh.', error);
        });
    };
    window.addEventListener('focus', refreshVisibleWeighList);
    window.setInterval(refreshVisibleWeighList, 15000);
});
