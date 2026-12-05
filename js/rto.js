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
        + ' were declared. The delivery is stopped until the extra fee is paid.';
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
    [
        { resolution: 'resume', label: 'Pay ' + amountText + ' and continue delivery', style: 'btn btn-primary mr-2 mb-2' },
        { resolution: 'return', label: 'Pay ' + amountText + ' and return to sender', style: 'btn btn-outline-dark mb-2' }
    ].forEach(option => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = option.style;
        button.textContent = option.label;
        button.dataset.rtoIncident = String(hold.incident_id);
        button.dataset.rtoResolution = option.resolution;
        actions.appendChild(button);
    });
    card.appendChild(actions);
    return card;
}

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
    }
}

async function rtoPay(button) {
    const incidentId = Number(button.dataset.rtoIncident);
    const resolution = button.dataset.rtoResolution;
    if (!Number.isInteger(incidentId) || incidentId < 1 || !['resume', 'return'].includes(resolution)) return;

    const checkoutTab = cmsOpenPaymentCheckoutTab();
    if (!checkoutTab) {
        cmsToast('Allow pop-ups for this site to open the payment checkout in a new tab.');
        return;
    }
    document.querySelectorAll('[data-rto-incident]').forEach(item => { item.disabled = true; });
    try {
        const result = await cmsAuthRequest('api/payments/rto-start.php', 'POST', {
            incident_id: incidentId,
            resolution: resolution
        });
        const checkoutUrl = cmsMockGatewayCheckoutUrl(result.checkout_url);
        const paymentId = Number(result.payment_id);
        if (!Number.isInteger(paymentId) || paymentId < 1) {
            throw new Error('The payment service returned an invalid payment ID.');
        }
        cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl);
        const status = await cmsWaitForPaymentCheckout(checkoutTab, paymentId);
        cmsToast(status === 'confirmed'
            ? (resolution === 'return' ? 'Payment confirmed. Your parcel will be returned to the sender.'
                : 'Payment confirmed. The delivery will continue.')
            : cmsPaymentStatusMessage(status));
    } catch (error) {
        if (!checkoutTab.closed) checkoutTab.close();
        cmsToast('Could not complete the payment. ' + (error.message || 'Please try again.'));
    }
    try {
        await rtoLoadHolds();
        await cmsRefreshClientOrders();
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
