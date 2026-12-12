// Display a temporary message in the shared preview notification area.
function cmsToast(message) {
    let t = document.getElementById('cmsToast');
    if (!t) {
        t = document.createElement('div');
        t.id = 'cmsToast';
        document.body.appendChild(t);
    }
    t.textContent = message;
    t.style.display = 'block';
    clearTimeout(window.cmsToastTimer);
    window.cmsToastTimer = setTimeout(() => t.style.display = 'none', 2600);
}

// Open hosted checkout safely and ask the backend to verify payment after checkout closes.
function cmsOpenPaymentCheckoutTab() {
    const checkoutTab = window.open('about:blank', '_blank');
    if (checkoutTab) {
        checkoutTab.opener = null;
        checkoutTab.document.title = 'Movio payment checkout';
        checkoutTab.document.body.textContent = 'Opening secure payment checkout...';
    }
    return checkoutTab;
}

// Navigate the pre-opened tab only after confirming it is still available.
function cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl) {
    if (checkoutTab.closed) {
        throw new Error('The checkout tab was closed before it could be opened. You can retry from My Orders.');
    }
    checkoutTab.location.replace(checkoutUrl.href);
}

// Ask the authenticated endpoint for a payment's final status and validate its response.
async function cmsVerifyPaymentStatus(paymentId) {
    if (!Number.isInteger(paymentId) || paymentId < 1) {
        throw new Error('The payment service returned an invalid payment ID.');
    }
    const result = await cmsAuthRequest(
        'api/payments/return.php?movio_payment_id=' + encodeURIComponent(paymentId) + '&format=json',
        'GET'
    );
    if (Number(result.payment_id) !== paymentId ||
        !['confirmed', 'failed', 'cancelled', 'pending'].includes(result.status)) {
        throw new Error('The server returned an invalid payment status.');
    }
    return result.status;
}

// Wait for checkout to close, then reconcile the payment with the server.
async function cmsWaitForPaymentCheckout(checkoutTab, paymentId) {
    while (!checkoutTab.closed) {
        await new Promise(resolve => window.setTimeout(resolve, 500));
    }
    return cmsVerifyPaymentStatus(paymentId);
}

// Add whitespace-aware required checks for control types the browser treats differently.
function cmsIsControlValid(field) {
    if (!field.willValidate) return true;
    let requiredValueMissing = false;
    if (field.required) {
        if (field.type === 'file') {
            requiredValueMissing = !field.files?.length;
        } else if (field.type === 'radio') {
            const controls = field.form ? [...field.form.elements] : [field];
            requiredValueMissing = !controls.some(control =>
                control.type === 'radio' &&
                (!field.name || control.name === field.name) &&
                control.checked
            );
        } else if (field.type === 'checkbox') {
            requiredValueMissing = !field.checked;
        } else {
            requiredValueMissing = String(field.value).trim() === '';
        }
    }
    return !requiredValueMissing && field.validity.valid;
}

// Apply browser-native form validation styling and reject whitespace-only required values.
function cmsValidate(form) {
    const controls = [...form.elements]
        .filter(field => field.matches('input, select, textarea') && field.willValidate);
    form.classList.add('was-validated');
    controls.forEach(field => field.classList.toggle('is-invalid', !cmsIsControlValid(field)));
    if (form.dataset.cmsValidationBound !== 'true') {
        ['input', 'change'].forEach(eventName => {
            form.addEventListener(eventName, event => {
                const field = event.target;
                if (!form.classList.contains('was-validated') ||
                    !field.matches?.('input, select, textarea') ||
                    !field.willValidate) return;
                field.classList.toggle('is-invalid', !cmsIsControlValid(field));
            });
        });
        form.dataset.cmsValidationBound = 'true';
    }
    return form.checkValidity() && controls.every(cmsIsControlValid);
}

function cmsClearFormValidation(form) {
    form.classList.remove('was-validated');
    form.querySelectorAll('.is-invalid, .is-valid').forEach(field => {
        field.classList.remove('is-invalid', 'is-valid');
    });
}

// Match the backend's NIF format and checksum check; this does not verify official assignment.
function cmsIsValidPortugueseNif(value) {
    if (!/^[1235689][0-9]{8}$/.test(value)) return false;
    const weightedSum = [...value.slice(0, 8)].reduce(
        (sum, digit, index) => sum + Number(digit) * (9 - index),
        0
    );
    const checkDigit = 11 - (weightedSum % 11);
    return Number(value[8]) === (checkDigit >= 10 ? 0 : checkDigit);
}

// Keep tracking-reference feedback accessible and block submission until the reference is valid.
function cmsBindOrderReferenceValidation(form) {
    const input = form.elements.order;
    const feedback = document.getElementById(input.getAttribute('aria-describedby'));
    const validate = () => {
        const valid = input.value.trim() !== '' && input.validity.valid;
        input.classList.toggle('is-invalid', !valid);
        input.setAttribute('aria-invalid', String(!valid));
        if (feedback) {
            feedback.textContent = valid
                ? ''
                : input.value.trim()
                    ? 'Use digits only, optionally prefixed with #.'
                    : 'Enter an order reference.';
            feedback.classList.toggle('d-block', !valid);
        }
        return valid;
    };

    form.addEventListener('submit', event => {
        if (validate()) return;
        event.preventDefault();
        form.dataset.validationAttempted = 'true';
        input.focus();
    });
    input.addEventListener('input', () => {
        if (form.dataset.validationAttempted === 'true') validate();
    });
}

// Validate one form control and keep its Bootstrap error state synchronized.
function cmsValidateOrderField(field) {
    const valid = field.value.trim() !== '' &&
        field.validity.valid &&
        !(field.matches('.product-category') && field.value === 'Select category');
    field.classList.toggle('is-invalid', !valid);
    return valid;
}

// Return every invalid browser-validatable control, including added product-row fields.
function cmsGetInvalidOrderFields(form) {
    return [...form.elements]
        .filter(field => field.matches('input, select, textarea') && field.willValidate)
        .filter(field => !cmsValidateOrderField(field));
}

// Shared browser-only order records keep Client and Courier previews consistent.
const cmsDemoOrdersKey = 'movioDemoOrders';

// Seed shared browser-only sample orders used by Client and Courier pages.
function cmsDefaultDemoOrders() {
    return [
        {
            id:'1042', status:'in-progress', routeId:'R-88', pickup:'FEUP', destination:'Matosinhos',
            courier:'Miguel Costa', vehicle:'Van · 48-AB-22', attempt:1, created_at:'2026-10-05T14:20:00Z',
            products:[
                {description:'Laptop', category:'Electronics', weight_kg:2.4, volume_m3:0.03, created_at:'2026-10-03T14:20:00Z'},
                {description:'Documents', category:'Documents', weight_kg:0.6, volume_m3:0.004, created_at:'2026-10-03T14:20:00Z'}
            ]
        },
        {
            id:'1043', status:'initiated', routeId:'R-88', pickup:'Porto', destination:'Braga',
            attempt:0, created_at:'2026-10-06T09:00:00Z',
            products:[{description:'Parcel', category:'Other', weight_kg:83, volume_m3:1.366, created_at:'2026-10-03T14:25:00Z'}]
        },
        {
            id:'1041', status:'completed', routeId:'R-86', pickup:'Braga', destination:'Porto',
            courier:'Ana Silva', vehicle:'Van · 22-CD-45', attempt:1,
            created_at:'2026-10-02T10:00:00Z', completedAt:'2026-10-03T12:00:00Z',
            products:[{description:'Parcel', category:'Other', weight_kg:1, volume_m3:0.01, created_at:'2026-10-02T10:00:00Z'}],
            proofFile:'order-1041.jpg'
        },
        {
            id:'1040', status:'completed', routeId:'R-85', pickup:'Porto', destination:'Maia',
            courier:'João Costa', vehicle:'Van · 31-EF-77', attempt:1,
            created_at:'2026-09-30T08:00:00Z', completedAt:'2026-10-01T15:00:00Z',
            products:[{description:'Parcel', category:'Other', weight_kg:1, volume_m3:0.01, created_at:'2026-09-30T08:00:00Z'}]
        },
        {
            id:'1031', status:'completed', routeId:'R-81', pickup:'Braga', destination:'Porto',
            attempt:1, created_at:'2026-09-27T10:00:00Z', completedAt:'2026-09-28T12:00:00Z',
            products:[{description:'Parcel', category:'Other', weight_kg:1, volume_m3:0.01, created_at:'2026-09-27T10:00:00Z'}],
            proofFile:'order-1031.jpg'
        },
        {
            id:'1028', status:'pending', routeId:null, destination:'Not provided', pickup:'Not provided',
            attempt:0, created_at:'2026-10-04T09:00:00Z',
            products:[{description:'Parcel', category:'Other', weight_kg:1, volume_m3:0.01, created_at:'2026-10-04T09:00:00Z'}]
        }
    ];
}

// Load shared demo orders and seed the browser once when no records exist yet.
function cmsLoadDemoOrders() {
    try {
        const stored = localStorage.getItem(cmsDemoOrdersKey);
        if (stored === null) {
            const initial = cmsDefaultDemoOrders();
            localStorage.setItem(cmsDemoOrdersKey, JSON.stringify(initial));
            return initial;
        }
        const orders = JSON.parse(stored);
        if (!Array.isArray(orders) || !orders.every(order =>
            order && typeof order.id === 'string' && Array.isArray(order.products)
        )) throw new Error('Stored demo orders have an invalid format.');
        let updated = false;
        cmsDefaultDemoOrders().forEach(sampleOrder => {
            let order = orders.find(item => item.id === sampleOrder.id);
            if (!order) {
                orders.push(sampleOrder);
                updated = true;
                return;
            }
            ['courier','vehicle','created_at','completedAt'].forEach(field => {
                if ((order[field] === undefined || order[field] === null || order[field] === '') &&
                    sampleOrder[field] !== undefined) {
                    order[field] = sampleOrder[field];
                    updated = true;
                }
            });
            ['pickup','destination'].forEach(field => {
                if ((!order[field] || order[field] === 'Not provided') && sampleOrder[field] &&
                    sampleOrder[field] !== 'Not provided') {
                    order[field] = sampleOrder[field];
                    updated = true;
                }
            });
        });
        if (updated) localStorage.setItem(cmsDemoOrdersKey, JSON.stringify(orders));
        return orders;
    } catch (error) {
        console.error('Could not load demo orders.', error);
        cmsToast('Could not load order data from this browser. Check browser storage and try again.');
        return null;
    }
}

// Return the shared demo orders that are still active in the delivery workflow.
function cmsGetActiveOrders(orders) {
    return orders.filter(order =>
        ['pending', 'initiated', 'in-progress'].includes(order.status)
    );
}

// Save shared browser-only demo orders without uploading product files or data to a server.
function cmsSaveDemoOrders(orders) {
    try {
        localStorage.setItem(cmsDemoOrdersKey, JSON.stringify(orders));
        return true;
    } catch (error) {
        console.error('Could not save demo orders.', error);
        cmsToast('Could not save order data in this browser.');
        return false;
    }
}

// Format numeric product measurements for the client, courier, and tracking views.
function cmsFormatProductMeasurement(value, unit, digits) {
    const number = Number(value);
    return Number.isFinite(number) ? number.toFixed(digits) + ' ' + unit : 'Not provided';
}

// Render one table body with the visible product attributes for an order.
function cmsRenderProductRows(body, products) {
    body.replaceChildren();
    (products || []).forEach(product => {
        const row = document.createElement('tr');
        [
            product.description || 'Not provided',
            product.category || 'Not provided',
            cmsFormatProductMeasurement(product.weight_kg, 'kg', 2),
            cmsFormatProductMeasurement(product.volume_m3, 'm³', 3)
        ].forEach(value => {
            const cell = document.createElement('td');
            cell.textContent = value;
            row.appendChild(cell);
        });
        body.appendChild(row);
    });
    if (!(products || []).length) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 4;
        cell.textContent = 'No product details recorded.';
        row.appendChild(cell);
        body.appendChild(row);
    }
}

// Build a product table using the public product fields while keeping created_at internal.
function cmsBuildProductTable(products) {
    const wrapper = document.createElement('div');
    wrapper.className = 'table-responsive';
    const table = document.createElement('table');
    table.className = 'table cms-table mb-0';
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    ['Description','Category','Weight','Volume'].forEach(label => {
        const cell = document.createElement('th');
        cell.textContent = label;
        headRow.appendChild(cell);
    });
    head.appendChild(headRow);
    const body = document.createElement('tbody');
    cmsRenderProductRows(body, products);
    table.append(head, body);
    wrapper.appendChild(table);
    return wrapper;
}

// Add a collapsed, accessible product disclosure to a Courier order summary card.
function cmsAppendCourierProductDisclosure(card, order, scope) {
    const disclosureId = 'courier-products-' + scope + '-' + order.id;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm btn-outline-dark d-block w-100 mt-3';
    button.dataset.courierProductToggle = disclosureId;
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('aria-controls', disclosureId);
    button.textContent = 'View products (' + (order.products || []).length + ')';

    const panel = document.createElement('div');
    panel.id = disclosureId;
    panel.dataset.courierProductPanel = disclosureId;
    panel.className = 'd-none mt-2';
    panel.appendChild(cmsBuildProductTable(order.products));
    card.append(button, panel);
}

// Toggle one Courier product disclosure without navigating away from the order list.
function cmsToggleCourierProductDisclosure(container, button) {
    const panel = [...container.querySelectorAll('[data-courier-product-panel]')]
        .find(item => item.dataset.courierProductPanel === button.dataset.courierProductToggle);
    if (!panel) return;
    const expanded = panel.classList.toggle('d-none') === false;
    button.setAttribute('aria-expanded', String(expanded));
    button.textContent = expanded
        ? 'Hide products'
        : 'View products (' + panel.querySelectorAll('tbody tr').length + ')';
}

let cmsClientOrdersCurrentPage = 1;
const cmsClientOrdersPageSize = 10;
let cmsClientOrdersSelectedId = null;
let cmsClientOrders = [];

// Keep list ordering and filtering separate so the same newest-first order drives paging and details.
function cmsSortClientOrdersByCreatedAt(orders) {
    return [...orders].sort((first, second) => {
        const firstCreated = Date.parse(first.created_at);
        const secondCreated = Date.parse(second.created_at);
        const firstTimestamp = Number.isNaN(firstCreated) ? -Infinity : firstCreated;
        const secondTimestamp = Number.isNaN(secondCreated) ? -Infinity : secondCreated;
        return secondTimestamp - firstTimestamp;
    });
}

function cmsNormalizeClientOrderNumber(value) {
    return String(value || '').replace(/\s+/g, '').replace(/^#/, '');
}

// Apply the order-number, status, and inclusive date filters selected by the Client.
function cmsFilterClientOrders(orders) {
    const search = cmsNormalizeClientOrderNumber(
        document.getElementById('clientOrdersSearch')?.value
    ).toLowerCase();
    const status = document.getElementById('clientOrdersStatus')?.value || '';
    const from = document.getElementById('clientOrdersFrom')?.value || '';
    const to = document.getElementById('clientOrdersTo')?.value || '';
    const fromTimestamp = from ? new Date(from + 'T00:00:00').getTime() : null;
    const toDate = to ? new Date(to + 'T00:00:00') : null;
    if (toDate) toDate.setDate(toDate.getDate() + 1);
    const toTimestamp = toDate ? toDate.getTime() : null;

    return orders.filter(order => {
        if (search && !String(order.id).toLowerCase().includes(search)) return false;
        if (status && order.status !== status) return false;
        if (from || to) {
            const createdTimestamp = Date.parse(order.created_at);
            if (Number.isNaN(createdTimestamp)) return false;
            if (fromTimestamp !== null && createdTimestamp < fromTimestamp) return false;
            if (toTimestamp !== null && createdTimestamp >= toTimestamp) return false;
        }
        return true;
    });
}

// Keep pagination compact for long lists while retaining previous/next and current-page state.
function cmsRenderClientOrdersPagination(totalPages) {
    const pagination = document.getElementById('clientOrdersPagination');
    if (!pagination) return;
    pagination.replaceChildren();
    pagination.classList.toggle('d-none', totalPages <= 1);
    if (totalPages <= 1) return;

    const addPageButton = (label, page, {active = false, disabled = false, ellipsis = false} = {}) => {
        if (ellipsis) {
            const gap = document.createElement('span');
            gap.className = 'px-2 align-self-center';
            gap.textContent = '…';
            pagination.appendChild(gap);
            return;
        }
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm mx-1 ' +
            (active ? 'btn-primary active' : 'btn-outline-primary');
        button.textContent = label;
        button.disabled = disabled;
        button.dataset.clientOrdersPage = String(page);
        if (active) button.setAttribute('aria-current', 'page');
        button.setAttribute('aria-label', label === '←'
            ? 'Previous page'
            : label === '→' ? 'Next page' : 'Page ' + page);
        pagination.appendChild(button);
    };

    addPageButton('←', cmsClientOrdersCurrentPage - 1, {
        disabled: cmsClientOrdersCurrentPage === 1
    });

    let pages = Array.from({length:totalPages}, (_, index) => index + 1);
    if (totalPages > 7) {
        pages = [...new Set([
            1,
            cmsClientOrdersCurrentPage - 1,
            cmsClientOrdersCurrentPage,
            cmsClientOrdersCurrentPage + 1,
            totalPages
        ].filter(page => page >= 1 && page <= totalPages))];
    }
    pages.forEach((page, index) => {
        if (index > 0 && page - pages[index - 1] > 1) {
            addPageButton('…', null, {ellipsis:true});
        }
        addPageButton(String(page), page, {active: page === cmsClientOrdersCurrentPage});
    });

    addPageButton('→', cmsClientOrdersCurrentPage + 1, {
        disabled: cmsClientOrdersCurrentPage === totalPages
    });
}

// Convert server payment states into consistent customer-facing labels and badge styles.
function cmsPaymentStatusDisplay(status) {
    const statuses = {
        confirmed: {label: 'Paid', style: 'cms-badge-success'},
        pending: {label: 'Pending', style: 'cms-badge-warning'},
        failed: {label: 'Failed', style: 'cms-badge-danger'},
        cancelled: {label: 'Cancelled', style: 'cms-badge-danger'}
    };
    return statuses[status] || (status ? {
        label: 'Unknown',
        style: 'cms-badge-warning'
    } : {
        label: 'Unpaid',
        style: 'cms-badge-warning'
    });
}

function cmsPaymentStatusBadge(status) {
    const display = cmsPaymentStatusDisplay(status);
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + display.style;
    badge.textContent = display.label;
    return badge;
}

function cmsFormatCurrency(value, currency) {
    const amount = Number(value);
    return Number.isFinite(amount)
        ? new Intl.NumberFormat('pt-PT', {style: 'currency', currency}).format(amount)
        : '—';
}

// Restrict checkout navigation to the configured mock-gateway origin.
function cmsMockGatewayCheckoutUrl(value) {
    if (typeof value !== 'string') {
        throw new Error('The payment service returned no checkout URL.');
    }
    const checkoutUrl = new URL(value);
    if (checkoutUrl.origin !== 'https://mockgateway.com') {
        throw new Error('The payment service returned an untrusted checkout URL.');
    }
    return checkoutUrl;
}

// Render one page of filtered orders and expose expandable product rows.
function cmsRenderClientOrdersTable(orders) {
    const tableBody = document.getElementById('clientOrdersTableBody');
    if (!tableBody) return;
    const totalPages = Math.ceil(orders.length / cmsClientOrdersPageSize);
    cmsClientOrdersCurrentPage = Math.min(Math.max(cmsClientOrdersCurrentPage, 1), Math.max(totalPages, 1));
    const startIndex = (cmsClientOrdersCurrentPage - 1) * cmsClientOrdersPageSize;
    const visibleOrders = orders.slice(startIndex, startIndex + cmsClientOrdersPageSize);
    tableBody.replaceChildren();

    if (!orders.length) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 10;
        cell.className = 'text-center py-4';
        cell.textContent = 'No orders match your filters.';
        row.appendChild(cell);
        tableBody.appendChild(row);
    }

    visibleOrders.forEach(order => {
        const row = document.createElement('tr');
        const createdAt = order.created_at ? new Date(order.created_at) : null;
        const createdDate = createdAt && !Number.isNaN(createdAt.getTime())
            ? createdAt.toLocaleDateString('en-GB', {
                day:'2-digit', month:'short', year:'numeric'
            })
            : '—';
        const cells = [
            '#' + order.id,
            createdDate,
            String((order.products || []).length),
            order.routeId ? '#' + order.routeId : 'Not assigned'
        ];
        cells.forEach((value, index) => {
            const cell = document.createElement('td');
            cell.textContent = value;
            if (index === 1) cell.classList.add('text-nowrap');
            row.appendChild(cell);
        });
        const statusCell = document.createElement('td');
        statusCell.appendChild(cmsCourierOrderBadge(order.status));
        row.appendChild(statusCell);
        const rtoSummary = cmsClientOrderRtoSummary(order);
        const paymentCell = document.createElement('td');
        paymentCell.appendChild(cmsPaymentStatusBadge(order.paymentStatus));
        if (rtoSummary) {
            rtoSummary.incidents.forEach((incident, index) => {
                const paymentAttempts = incident.paymentAttempts;
                const latestPayment = paymentAttempts[paymentAttempts.length - 1];
                const rtoPayment = document.createElement('small');
                rtoPayment.className = 'd-block mt-1';
                rtoPayment.textContent = 'RTO ' + (index + 1) + ': ' +
                    cmsPaymentStatusDisplay(latestPayment && latestPayment.status).label;
                paymentCell.appendChild(rtoPayment);
            });
        }
        row.appendChild(paymentCell);
        const totalCell = document.createElement('td');
        if (rtoSummary) {
            const originalPrice = document.createElement('small');
            originalPrice.className = 'd-block text-muted';
            originalPrice.textContent = 'Original: ' +
                cmsFormatCurrency(rtoSummary.originalPrice, 'EUR');
            const finalTotal = document.createElement('strong');
            finalTotal.className = 'd-block text-success';
            finalTotal.textContent = 'Final: ' +
                cmsFormatCurrency(rtoSummary.finalTotal, 'EUR');
            totalCell.append(originalPrice, finalTotal);
        } else {
            totalCell.textContent = cmsFormatCurrency(order.totalPrice, 'EUR');
        }
        row.appendChild(totalCell);
        const attemptsCell = document.createElement('td');
        attemptsCell.textContent = String(order.attempt || 0);
        row.appendChild(attemptsCell);
        const proofCell = document.createElement('td');
        proofCell.textContent = order.proofFile || '—';
        row.appendChild(proofCell);
        const actions = document.createElement('td');
        const actionGroup = document.createElement('div');
        actionGroup.className = 'd-flex flex-column align-items-start';
        if (order.status === 'pending' && !order.routeId && order.paymentStatus !== 'confirmed') {
            const payButton = document.createElement('button');
            payButton.type = 'button';
            payButton.className = 'btn btn-sm btn-primary mb-2';
            payButton.dataset.payClientOrder = order.id;
            payButton.textContent = order.paymentStatus === 'pending'
                ? 'Continue payment'
                : 'Pay now';
            actionGroup.appendChild(payButton);
        }
        const productsButton = document.createElement('button');
        productsButton.type = 'button';
        productsButton.className = 'btn btn-sm btn-outline-dark';
        productsButton.style.width = '11rem';
        productsButton.dataset.toggleClientProducts = order.id;
        productsButton.dataset.productCount = String((order.products || []).length);
        productsButton.setAttribute('aria-expanded', 'false');
        productsButton.setAttribute('aria-controls', 'client-products-' + order.id);
        productsButton.textContent = 'View products (' + productsButton.dataset.productCount + ')';
        actionGroup.appendChild(productsButton);
        const secondaryActions = document.createElement('div');
        secondaryActions.className = 'd-flex justify-content-between align-items-center mt-2 w-100';
        const detailsButton = document.createElement('button');
        detailsButton.type = 'button';
        detailsButton.className = 'btn btn-sm btn-outline-primary';
        detailsButton.dataset.selectClientOrder = order.id;
        detailsButton.textContent = 'Details';
        secondaryActions.appendChild(detailsButton);
        actionGroup.appendChild(secondaryActions);
        actions.appendChild(actionGroup);
        row.appendChild(actions);
        tableBody.appendChild(row);

        const productsRow = document.createElement('tr');
        productsRow.id = 'client-products-' + order.id;
        productsRow.dataset.clientProductsFor = order.id;
        productsRow.className = 'd-none';
        const productsCell = document.createElement('td');
        productsCell.colSpan = 10;
        productsCell.appendChild(cmsBuildProductTable(order.products));
        productsRow.appendChild(productsCell);
        tableBody.appendChild(productsRow);
    });

    cmsRenderClientOrdersPagination(totalPages);
}

// Treat empty and stringified null values as missing when building order details.
function cmsClientOrderValue(value, fallback) {
    if (value === null || value === undefined) return fallback;
    const text = String(value).trim();
    return !text || ['null', 'undefined'].includes(text.toLowerCase()) ? fallback : text;
}

// Sum the stored RTO charges and confirmed payments without counting failed or pending attempts.
function cmsClientOrderRtoSummary(order) {
    if (!Array.isArray(order.rtoIncidents) || order.rtoIncidents.length === 0) return null;

    const originalPrice = Number(order.totalPrice);
    let finalTotal = originalPrice;
    let effectivelyPaid = 0;
    const originalPaymentAttempts = Array.isArray(order.originalPaymentAttempts)
        ? order.originalPaymentAttempts
        : [];
    originalPaymentAttempts.forEach(payment => {
        if (payment.status === 'confirmed') {
            effectivelyPaid += Number(payment.amount) || 0;
        }
    });
    const incidents = order.rtoIncidents.map(incident => {
        const paidPrice = Number(incident.paidPrice);
        const recalculatedPrice = Number(incident.recalculatedPrice);
        const distanceFee = Number(incident.distanceFee);
        const extraAmount = Number(incident.extraAmount);
        const weightBasedIncrease = Math.max(0, recalculatedPrice - paidPrice);
        const paymentAttempts = Array.isArray(incident.paymentAttempts)
            ? incident.paymentAttempts
            : [];

        finalTotal += extraAmount;
        paymentAttempts.forEach(payment => {
            if (payment.status === 'confirmed') {
                effectivelyPaid += Number(payment.amount) || 0;
            }
        });

        return {
            id: incident.id,
            recalculatedPrice,
            distanceFee,
            weightBasedIncrease,
            extraAmount,
            paymentAttempts
        };
    });

    return {originalPrice, finalTotal, effectivelyPaid, incidents, originalPaymentAttempts};
}

// Build the selected order's metadata, lifecycle timeline, products, and adjacent-order controls.
function cmsRenderClientOrderDetails(order, sortedOrders) {
    const details = document.getElementById('clientOrderDetails');
    if (!details) return;
    details.replaceChildren();

    const section = document.createElement('section');
    section.className = 'cms-panel p-4 mb-4 border-top';
    if (!order) {
        const heading = document.createElement('h4');
        heading.textContent = 'Order Details';
        const message = document.createElement('p');
        message.className = 'mb-3';
        message.textContent = 'Select an order from the list above to view its delivery details and tracking information.';
        const backButton = document.createElement('button');
        backButton.type = 'button';
        backButton.className = 'btn btn-outline-dark';
        backButton.dataset.backToClientOrders = '';
        backButton.textContent = 'Back to order list';
        section.append(heading, message, backButton);
        details.appendChild(section);
        return;
    }

    const title = document.createElement('div');
    title.className = 'cms-panel-title';
    const titleGroup = document.createElement('div');
    const heading = document.createElement('h4');
    heading.textContent = 'Order #' + order.id;
    const subtitle = document.createElement('small');
    subtitle.textContent = 'Delivery details and tracking information';
    titleGroup.append(heading, subtitle);
    title.append(titleGroup, cmsCourierOrderBadge(order.status));
    if (order.reassignmentRequired) {
        const reassignmentNotice = document.createElement('p');
        reassignmentNotice.className = 'cms-alert cms-alert-danger mt-3';
        reassignmentNotice.textContent =
            'The vehicle capacity was exceeded. After any extra payment is settled, another Courier will be assigned. Keep the parcel at its original pickup location.';
        section.append(title, reassignmentNotice);
    } else {
        section.appendChild(title);
    }

    const createdAt = order.created_at ? new Date(order.created_at) : null;
    const createdDate = createdAt && !Number.isNaN(createdAt.getTime())
        ? createdAt.toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'})
        : '—';
    const rtoSummary = cmsClientOrderRtoSummary(order);
    const meta = document.createElement('div');
    meta.className = 'cms-meta-grid mb-4';
    [
        ['Created', createdDate],
        ...(!rtoSummary ? [['Total', cmsFormatCurrency(order.totalPrice, 'EUR')]] : []),
        ['Payment status', cmsPaymentStatusDisplay(order.paymentStatus).label],
        ['Pickup location', cmsClientOrderValue(order.pickup, 'Not provided')],
        ['Delivery location', cmsClientOrderValue(order.destination, 'Not provided')],
        ['Courier', cmsClientOrderValue(order.courier, 'Not assigned')],
        ['Vehicle', cmsClientOrderValue(order.vehicle, 'Not assigned')],
        ['Route', cmsClientOrderValue(order.routeId, '') ? '#' + order.routeId : 'Not assigned'],
        ['Delivery attempts', String(Number(order.attempt) || 0)]
    ].forEach(([label, value]) => {
        const item = document.createElement('div');
        const name = document.createElement('span');
        name.className = 'cms-meta-label';
        name.textContent = label;
        const content = document.createElement('span');
        content.className = 'cms-meta-value';
        content.textContent = value;
        item.append(name, content);
        meta.appendChild(item);
    });

    let priceBreakdown = null;
    if (rtoSummary) {
        priceBreakdown = document.createElement('section');
        priceBreakdown.className = 'mb-4';
        const priceHeading = document.createElement('h5');
        priceHeading.className = 'mb-3';
        priceHeading.textContent = 'Price breakdown after RTO';
        const priceTable = document.createElement('table');
        priceTable.className = 'table cms-table';
        const priceBody = document.createElement('tbody');
        const appendPriceRow = (label, value, emphasized = false) => {
            const row = document.createElement('tr');
            const name = document.createElement('th');
            name.scope = 'row';
            name.textContent = label;
            const amount = document.createElement('td');
            amount.className = 'text-right';
            amount.textContent = value;
            if (emphasized) {
                name.classList.add('font-weight-bold');
                amount.classList.add('font-weight-bold');
            }
            row.append(name, amount);
            priceBody.appendChild(row);
        };

        appendPriceRow('Original price', cmsFormatCurrency(rtoSummary.originalPrice, 'EUR'));
        if (rtoSummary.originalPaymentAttempts.length) {
            rtoSummary.originalPaymentAttempts.forEach((payment, index) => {
                appendPriceRow(
                    'Original payment attempt ' + (index + 1),
                    cmsPaymentStatusDisplay(payment.status).label + ' · ' +
                        cmsFormatCurrency(payment.amount, payment.currency || 'EUR')
                );
            });
        } else {
            appendPriceRow('Original payment', 'Unpaid');
        }
        rtoSummary.incidents.forEach((incident, index) => {
            appendPriceRow(
                'RTO ' + (index + 1) + ' — recalculated price',
                cmsFormatCurrency(incident.recalculatedPrice, 'EUR')
            );
            appendPriceRow(
                'RTO ' + (index + 1) + ' — distance adjustment',
                cmsFormatCurrency(incident.distanceFee, 'EUR')
            );
            appendPriceRow(
                'RTO ' + (index + 1) + ' — weight-based increase',
                cmsFormatCurrency(incident.weightBasedIncrease, 'EUR')
            );
            appendPriceRow(
                'RTO ' + (index + 1) + ' — additional fee (includes distance adjustment)',
                cmsFormatCurrency(incident.extraAmount, 'EUR')
            );

            if (incident.paymentAttempts.length) {
                incident.paymentAttempts.forEach((payment, paymentIndex) => {
                    const status = cmsPaymentStatusDisplay(payment.status).label;
                    appendPriceRow(
                        'RTO ' + (index + 1) + ' — payment attempt ' + (paymentIndex + 1),
                        status + ' · ' + cmsFormatCurrency(payment.amount, payment.currency || 'EUR')
                    );
                });
            } else {
                appendPriceRow('RTO ' + (index + 1) + ' — payment', 'Not paid');
            }
        });
        appendPriceRow('Final total', cmsFormatCurrency(rtoSummary.finalTotal, 'EUR'), true);
        appendPriceRow(
            'Total effectively paid',
            cmsFormatCurrency(rtoSummary.effectivelyPaid, 'EUR'),
            true
        );
        priceTable.appendChild(priceBody);
        priceBreakdown.append(priceHeading, priceTable);
    }

    const progressHeading = document.createElement('h5');
    progressHeading.className = 'mb-3';
    progressHeading.textContent = 'Order Progress';
    const progress = document.createElement('ul');
    progress.className = 'cms-timeline mb-4';
    const steps = [
        ['pending', 'Pending'],
        ['initiated', 'Initiated'],
        ['in-progress', 'In Progress'],
        ['completed', 'Completed']
    ];
    const currentStep = order.status === 'cancelled'
        ? 0
        : steps.findIndex(([status]) => status === order.status);
    steps.forEach(([, label], index) => {
        const item = document.createElement('li');
        if (order.status === 'cancelled') {
            if (index === 0) item.className = 'done';
        } else if (currentStep >= 0 && index < currentStep) {
            item.className = 'done';
        } else if (index === currentStep) {
            item.className = 'current';
        }
        const stepLabel = document.createElement('strong');
        stepLabel.textContent = label;
        item.appendChild(stepLabel);
        progress.appendChild(item);
    });

    const productsHeading = document.createElement('h5');
    productsHeading.className = 'mb-3';
    productsHeading.textContent = 'Products in this order';
    const orderIndex = sortedOrders.findIndex(item => item.id === order.id);
    const navigation = document.createElement('div');
    navigation.className = 'd-flex justify-content-between align-items-center flex-wrap mt-4';
    const previousButton = document.createElement('button');
    previousButton.type = 'button';
    previousButton.className = 'btn btn-outline-primary mb-2';
    previousButton.dataset.clientOrderNavigation = 'previous';
    previousButton.textContent = 'Previous order';
    previousButton.disabled = orderIndex <= 0;
    const backButton = document.createElement('button');
    backButton.type = 'button';
    backButton.className = 'btn btn-outline-dark mb-2';
    backButton.dataset.backToClientOrders = '';
    backButton.textContent = 'Back to order list';
    const nextButton = document.createElement('button');
    nextButton.type = 'button';
    nextButton.className = 'btn btn-outline-primary mb-2';
    nextButton.dataset.clientOrderNavigation = 'next';
    nextButton.textContent = 'Next order';
    nextButton.disabled = orderIndex < 0 || orderIndex >= sortedOrders.length - 1;
    navigation.append(previousButton, backButton, nextButton);

    section.append(
        title,
        meta,
        ...(priceBreakdown ? [priceBreakdown] : []),
        progressHeading,
        progress,
        productsHeading,
        cmsBuildProductTable(order.products),
        navigation
    );
    details.appendChild(section);
}

// Render the filtered order list and the currently selected order details.
function cmsRenderClientOrders() {
    const details = document.getElementById('clientOrderDetails');
    if (!details) return;
    const sortedOrders = cmsSortClientOrdersByCreatedAt(cmsClientOrders);
    cmsRenderClientOrdersTable(cmsFilterClientOrders(sortedOrders));
    const selectedOrder = sortedOrders.find(order => order.id === cmsClientOrdersSelectedId) || null;
    cmsRenderClientOrderDetails(selectedOrder, sortedOrders);
}

// Reconcile interrupted checkouts in parallel and update each order's cached payment state.
async function cmsVerifyPendingClientPayments(orders) {
    const pendingOrders = orders.filter(order =>
        order.paymentStatus === 'pending' &&
        Number.isInteger(order.paymentId) &&
        order.paymentId > 0
    );
    if (!pendingOrders.length) return;

    const results = await Promise.allSettled(pendingOrders.map(async order => {
        order.paymentStatus = await cmsVerifyPaymentStatus(order.paymentId);
    }));
    const failures = results.filter(result => result.status === 'rejected');
    if (failures.length) {
        failures.forEach(result => console.error('Could not verify a pending payment.', result.reason));
        cmsToast('Could not verify one or more pending payments. You can retry from My Orders.');
    }
}

// Reload the signed-in Client's orders, normalize records, and optionally reconcile pending payments.
async function cmsRefreshClientOrders({verifyPendingPayments = false} = {}) {
    const result = await cmsAuthRequest('api/orders/mine.php', 'GET');
    if (!Array.isArray(result.orders)) {
        throw new Error('The server returned an invalid order list.');
    }
    cmsClientOrders = result.orders.map(order => {
        if (!order || !Number.isInteger(Number(order.id)) || !Array.isArray(order.products)) {
            throw new Error('The server returned an invalid order record.');
        }
        return {
            ...order,
            id: String(order.id),
            completedAt: order.completedAt || order.completed_at || null
        };
    });
    if (verifyPendingPayments) {
        await cmsVerifyPendingClientPayments(cmsClientOrders);
    }
    cmsRenderClientOrders();
}

function cmsPaymentStatusMessage(paymentStatus) {
    const messages = {
        confirmed: 'Payment confirmed.',
        failed: 'Payment failed. You can try again from My Orders.',
        cancelled: 'Payment was cancelled. You can try again from My Orders.',
        pending: 'Payment is still pending. Check its status in My Orders.',
        verification_error: 'We could not verify the payment. Check its status in My Orders.'
    };
    return messages[paymentStatus] || null;
}

// Display the payment result supplied when the gateway returns to this page.
function cmsShowPaymentReturnNotice() {
    const paymentStatus = new URLSearchParams(window.location.search).get('payment');
    const message = cmsPaymentStatusMessage(paymentStatus);
    if (message) {
        cmsToast(message);
    }
}

// Bind order-list actions, filters, tracking lookup, and initial payment reconciliation.
async function cmsInitClientOrders() {
    // Load Client orders and handle payment retries from the order list.
    const tableBody = document.getElementById('clientOrdersTableBody');
    if (!tableBody) return;
    tableBody.addEventListener('click', async event => {
        const payButton = event.target.closest('[data-pay-client-order]');
        if (payButton) {
            const orderId = Number(payButton.dataset.payClientOrder);
            if (!Number.isInteger(orderId) || orderId < 1 || payButton.disabled) return;
            const checkoutTab = cmsOpenPaymentCheckoutTab();
            if (!checkoutTab) {
                cmsToast('Allow pop-ups for this site to open the payment checkout in a new tab.');
                return;
            }
            payButton.disabled = true;
            let checkoutOpened = false;
            try {
                const result = await cmsAuthRequest('api/payments/start.php', 'POST', {
                    order_id: orderId
                });
                const checkoutUrl = cmsMockGatewayCheckoutUrl(result.checkout_url);
                const paymentId = Number(result.payment_id);
                if (!Number.isInteger(paymentId) || paymentId < 1) {
                    throw new Error('The payment service returned an invalid payment ID.');
                }
                cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl);
                checkoutOpened = true;
                const paymentStatus = await cmsWaitForPaymentCheckout(checkoutTab, paymentId);
                await cmsRefreshClientOrders();
                cmsToast(cmsPaymentStatusMessage(paymentStatus));
            } catch (error) {
                if (!checkoutTab.closed) checkoutTab.close();
                payButton.disabled = false;
                cmsToast((checkoutOpened ? 'Could not verify the payment. ' : 'Could not start payment. ') +
                    (error.message || 'Please try again.'));
                try {
                    await cmsRefreshClientOrders();
                } catch (refreshError) {
                    cmsToast('Could not refresh your order payment status. Reload the page to try again.');
                    console.error('Could not refresh client orders after a payment error.', refreshError);
                }
            }
            return;
        }
        const productsButton = event.target.closest('[data-toggle-client-products]');
        if (productsButton) {
            const productsRow = [...tableBody.querySelectorAll('[data-client-products-for]')]
                .find(row => row.dataset.clientProductsFor === productsButton.dataset.toggleClientProducts);
            if (!productsRow) return;
            const expanded = productsRow.classList.toggle('d-none') === false;
            productsButton.setAttribute('aria-expanded', String(expanded));
            productsButton.textContent = expanded ? 'Hide products' : 'View products (' +
                productsButton.dataset.productCount + ')';
            return;
        }
        const detailsButton = event.target.closest('[data-select-client-order]');
        if (detailsButton) {
            const sortedOrders = cmsSortClientOrdersByCreatedAt(cmsClientOrders);
            const order = sortedOrders.find(item => item.id === detailsButton.dataset.selectClientOrder);
            if (!order) return;
            cmsClientOrdersSelectedId = order.id;
            cmsRenderClientOrderDetails(order, sortedOrders);
            document.getElementById('clientOrderDetails')?.scrollIntoView({behavior:'smooth', block:'start'});
        }
    });
    document.getElementById('clientOrdersPagination')?.addEventListener('click', event => {
        const button = event.target.closest('[data-client-orders-page]');
        if (!button || button.disabled) return;
        const page = Number(button.dataset.clientOrdersPage);
        if (!Number.isInteger(page)) return;
        cmsClientOrdersCurrentPage = page;
        cmsRenderClientOrdersTable(cmsFilterClientOrders(
            cmsSortClientOrdersByCreatedAt(cmsClientOrders)
        ));
        document.getElementById('clientOrdersPanel')?.scrollIntoView({
            behavior:'smooth',
            block:'start'
        });
    });
    ['clientOrdersSearch', 'clientOrdersStatus', 'clientOrdersFrom', 'clientOrdersTo'].forEach(id => {
        const control = document.getElementById(id);
        const eventName = control && control.tagName === 'INPUT' && control.type === 'search'
            ? 'input'
            : 'change';
        control?.addEventListener(eventName, () => {
            cmsClientOrdersCurrentPage = 1;
            cmsRenderClientOrders();
        });
    });
    document.getElementById('clearClientOrderFilters')?.addEventListener('click', () => {
        document.getElementById('clientOrdersSearch').value = '';
        document.getElementById('clientOrdersStatus').value = '';
        document.getElementById('clientOrdersFrom').value = '';
        document.getElementById('clientOrdersTo').value = '';
        cmsClientOrdersCurrentPage = 1;
        cmsRenderClientOrders();
    });
    const trackInput = document.getElementById('trackOrderNumber');
    const trackError = document.getElementById('trackOrderError');
    trackInput?.addEventListener('input', () => {
        trackInput.classList.remove('is-invalid');
        trackError?.classList.remove('d-block');
        if (trackError) trackError.textContent = "We couldn't find an order with that number.";
    });
    document.getElementById('trackOrderForm')?.addEventListener('submit', event => {
        event.preventDefault();
        if (!trackInput) return;
        if (!trackInput.reportValidity()) {
            trackInput.classList.add('is-invalid');
            if (trackError) {
                trackError.textContent = trackInput.validity.valueMissing
                    ? 'Enter an order number.'
                    : 'Enter a numeric order number, optionally prefixed with #.';
                trackError.classList.add('d-block');
            }
            return;
        }
        const orderNumber = cmsNormalizeClientOrderNumber(trackInput?.value);
        const sortedOrders = cmsSortClientOrdersByCreatedAt(cmsClientOrders);
        const order = sortedOrders.find(item => item.id === orderNumber);
        if (!order) {
            trackInput.classList.add('is-invalid');
            trackError?.classList.add('d-block');
            return;
        }
        trackInput.classList.remove('is-invalid');
        trackError?.classList.remove('d-block');
        cmsClientOrdersSelectedId = order.id;
        cmsRenderClientOrderDetails(order, sortedOrders);
        document.getElementById('clientOrderDetails')?.scrollIntoView({behavior:'smooth', block:'start'});
    });
    document.getElementById('clientOrderDetails')?.addEventListener('click', event => {
        const backButton = event.target.closest('[data-back-to-client-orders]');
        if (backButton) {
            cmsClientOrdersSelectedId = null;
            cmsRenderClientOrderDetails(null, []);
            document.getElementById('clientOrdersPanel')?.scrollIntoView({behavior:'smooth', block:'start'});
            return;
        }
        const navigationButton = event.target.closest('[data-client-order-navigation]');
        if (!navigationButton || navigationButton.disabled) return;
        const sortedOrders = cmsSortClientOrdersByCreatedAt(cmsClientOrders);
        const currentIndex = sortedOrders.findIndex(order => order.id === cmsClientOrdersSelectedId);
        const offset = navigationButton.dataset.clientOrderNavigation === 'previous' ? -1 : 1;
        const nextOrder = sortedOrders[currentIndex + offset];
        if (!nextOrder) return;
        cmsClientOrdersSelectedId = nextOrder.id;
        cmsRenderClientOrderDetails(nextOrder, sortedOrders);
        document.getElementById('clientOrderDetails')?.scrollIntoView({behavior:'smooth', block:'start'});
    });
    try {
        await cmsRefreshClientOrders({
            verifyPendingPayments: !new URLSearchParams(window.location.search).has('payment')
        });
    } catch (error) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 10;
        cell.className = 'text-center py-4 text-danger';
        cell.textContent = 'Could not load your orders.';
        row.appendChild(cell);
        tableBody.replaceChildren(row);
        cmsToast('Could not load your orders. ' + (error.message || 'Please reload the page.'));
        return;
    }

    // Open a dashboard-selected order after the complete order list has loaded.
    const requestedOrder = new URLSearchParams(window.location.search).get('order');
    const requestedOrderId = Number(cmsNormalizeClientOrderNumber(requestedOrder));
    if (Number.isSafeInteger(requestedOrderId) && requestedOrderId > 0) {
        const selectedOrder = cmsClientOrders.find(order => order.id === String(requestedOrderId));
        if (selectedOrder) {
            cmsClientOrdersSelectedId = selectedOrder.id;
            cmsRenderClientOrders();
            document.getElementById('clientOrderDetails')?.scrollIntoView({
                behavior: 'smooth',
                block: 'start'
            });
        }
    }
    cmsShowPaymentReturnNotice();
}

// Build a dashboard card from the shared client order record.
function cmsBuildClientDashboardOrderCard(order, isRecent) {
    const column = document.createElement('div');
    column.className = isRecent ? 'col-lg-4 col-md-6 mb-3' : 'col-md-6 mb-3';
    const card = document.createElement('div');
    card.className = 'cms-order-card';

    const header = document.createElement('div');
    header.className = 'd-flex justify-content-between align-items-start mb-2';
    const title = document.createElement('h5');
    title.textContent = 'Order #' + order.id;
    header.append(title, cmsCourierOrderBadge(order.status));

    const locations = document.createElement('p');
    locations.className = 'mb-2';
    locations.textContent = (order.pickup || 'Pickup not provided') + ' → ' +
        (order.destination || 'Destination not provided');
    card.append(header, locations);

    const rtoSummary = cmsClientOrderRtoSummary(order);
    const payment = document.createElement('small');
    payment.className = 'd-block mb-1';
    payment.textContent = 'Payment: ' + cmsPaymentStatusDisplay(order.paymentStatus).label;
    card.appendChild(payment);
    if (rtoSummary) {
        rtoSummary.incidents.forEach((incident, index) => {
            const paymentAttempts = incident.paymentAttempts;
            const latestPayment = paymentAttempts[paymentAttempts.length - 1];
            const rtoPayment = document.createElement('small');
            rtoPayment.className = 'd-block mb-1';
            rtoPayment.textContent = 'RTO ' + (index + 1) + ' payment: ' +
                cmsPaymentStatusDisplay(latestPayment && latestPayment.status).label;
            card.appendChild(rtoPayment);
        });
    }
    if (order.reassignmentRequired) {
        const reassignmentNotice = document.createElement('p');
        reassignmentNotice.className = 'cms-alert cms-alert-danger mt-2 mb-2';
        reassignmentNotice.textContent =
            'The vehicle capacity was exceeded. This parcel must stay at the original pickup location and will be assigned to another Courier.';
        card.appendChild(reassignmentNotice);
    }
    if (rtoSummary) {
        const originalPrice = document.createElement('small');
        originalPrice.className = 'd-block';
        originalPrice.textContent = 'Original price: ' +
            cmsFormatCurrency(rtoSummary.originalPrice, 'EUR');
        const finalTotal = document.createElement('strong');
        finalTotal.className = 'd-block text-success';
        finalTotal.textContent = 'Final total: ' +
            cmsFormatCurrency(rtoSummary.finalTotal, 'EUR');
        const amountPaid = document.createElement('small');
        amountPaid.className = 'd-block';
        amountPaid.textContent = 'Paid: ' +
            cmsFormatCurrency(rtoSummary.effectivelyPaid, 'EUR');
        const outstanding = document.createElement('small');
        outstanding.className = 'd-block mb-2';
        outstanding.textContent = 'Outstanding: ' +
            cmsFormatCurrency(Math.max(0, rtoSummary.finalTotal - rtoSummary.effectivelyPaid), 'EUR');
        card.append(originalPrice, finalTotal, amountPaid, outstanding);
    } else {
        const total = document.createElement('small');
        total.className = 'd-block mb-2';
        total.textContent = 'Total: ' + cmsFormatCurrency(order.totalPrice, 'EUR');
        card.appendChild(total);
    }

    if (isRecent) {
        const completedDate = order.completedAt || order.completedOn;
        if (completedDate) {
            const delivered = document.createElement('small');
            delivered.className = 'd-block mb-2';
            const parsedDate = new Date(completedDate);
            const displayDate = /^\d{4}-\d{2}-\d{2}/.test(String(completedDate)) &&
                !Number.isNaN(parsedDate.getTime())
                ? parsedDate.toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'})
                : completedDate;
            delivered.textContent = 'Delivered: ' + displayDate;
            card.appendChild(delivered);
        }
    } else {
        const assignments = [
            ['Courier', order.courier],
            ['Vehicle', order.vehicle],
            ['Route', order.routeId]
        ].filter(([, value]) => value !== null && value !== undefined &&
            !['', 'null', 'undefined'].includes(String(value).trim().toLowerCase()));

        if (order.status === 'pending') {
            const waiting = document.createElement('p');
            waiting.className = 'mb-2';
            waiting.textContent = 'Waiting for courier assignment';
            card.appendChild(waiting);
        }
        assignments.forEach(([label, value]) => {
            const detail = document.createElement('small');
            detail.className = 'd-block';
            detail.textContent = label + ': ' + value;
            card.appendChild(detail);
        });
    }

    const detailsLink = document.createElement('a');
    detailsLink.href = 'client-orders.html?order=' + encodeURIComponent(order.id);
    detailsLink.className = 'btn btn-outline-primary btn-sm mt-2';
    detailsLink.textContent = 'View details';
    card.appendChild(detailsLink);
    column.appendChild(card);
    return column;
}

// Render every Client dashboard section from the signed-in Client's database orders.
function cmsRenderClientDashboard(orders) {
    const description = document.getElementById('clientDashboardActiveOrdersDescription');
    const activeContainer = document.getElementById('clientDashboardActiveDeliveries');
    const recentContainer = document.getElementById('clientDashboardRecentDeliveries');
    if (!description || !activeContainer || !recentContainer) return;

    const activeOrders = cmsGetActiveOrders(orders);
    const pendingCount = orders.filter(order => order.status === 'pending').length;
    const initiatedCount = orders.filter(order => order.status === 'initiated').length;
    const inProgressCount = orders.filter(order => order.status === 'in-progress').length;
    const completedOrders = orders.filter(order => order.status === 'completed');
    const numberOfActiveOrders = activeOrders.length;

    description.textContent = numberOfActiveOrders === 0
        ? 'You currently have no active orders. Create a new delivery when you\'re ready.'
        : numberOfActiveOrders === 1
            ? 'You currently have 1 active order. Track its progress or create a new delivery.'
            : 'You currently have ' + numberOfActiveOrders + ' active orders. Track their progress or create a new delivery.';

    document.getElementById('clientDashboardPendingOrders').textContent = String(pendingCount);
    document.getElementById('clientDashboardInitiatedOrders').textContent = String(initiatedCount);
    document.getElementById('clientDashboardInProgressOrders').textContent = String(inProgressCount);
    document.getElementById('clientDashboardCompletedOrders').textContent = String(completedOrders.length);

    activeContainer.replaceChildren();
    if (activeOrders.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'col-12 mb-0';
        empty.textContent = 'You have no active deliveries right now.';
        activeContainer.appendChild(empty);
    } else {
        activeOrders.forEach(order => activeContainer.appendChild(cmsBuildClientDashboardOrderCard(order, false)));
    }

    recentContainer.replaceChildren();
    const recentOrders = completedOrders
        .slice()
        .sort((first, second) => {
            const firstDate = first.completedAt || first.created_at ||
                (first.products && first.products[0] && first.products[0].created_at) || first.completedOn || '';
            const secondDate = second.completedAt || second.created_at ||
                (second.products && second.products[0] && second.products[0].created_at) || second.completedOn || '';
            return (Date.parse(secondDate) || 0) - (Date.parse(firstDate) || 0);
        })
        .slice(0, 3);
    if (recentOrders.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'col-12 mb-2';
        empty.textContent = 'No completed deliveries yet.';
        recentContainer.appendChild(empty);
    } else {
        recentOrders.forEach(order => recentContainer.appendChild(cmsBuildClientDashboardOrderCard(order, true)));
    }
}

// Show a consistent unavailable state across the Client dashboard when its order request fails.
function cmsRenderClientDashboardError(error) {
    const description = document.getElementById('clientDashboardActiveOrdersDescription');
    if (description) description.textContent = 'Your order information could not be loaded.';

    [
        'clientDashboardPendingOrders',
        'clientDashboardInitiatedOrders',
        'clientDashboardInProgressOrders',
        'clientDashboardCompletedOrders'
    ].forEach(id => {
        const counter = document.getElementById(id);
        if (counter) counter.textContent = '—';
    });

    const message = document.createElement('p');
    message.className = 'col-12 text-danger mb-0';
    message.textContent = error.message || 'Please refresh the page and try again.';
    ['clientDashboardActiveDeliveries', 'clientDashboardRecentDeliveries'].forEach(id => {
        const container = document.getElementById(id);
        if (container) container.replaceChildren(message.cloneNode(true));
    });
}

// Keep the dashboard current when it opens or returns to the foreground.
function cmsInitClientDashboard() {
    if (!document.getElementById('clientDashboardActiveDeliveries')) return;
    let refreshing = false;
    const updateDashboard = async () => {
        if (refreshing) return;
        refreshing = true;
        try {
            await cmsRefreshClientOrders();
            cmsRenderClientDashboard(cmsClientOrders);
        } catch (error) {
            console.error('Could not load Client dashboard orders.', error);
            cmsRenderClientDashboardError(error);
        } finally {
            refreshing = false;
        }
    };
    updateDashboard();
    window.addEventListener('focus', updateDashboard);
}

// Align the tracking API's underscore spelling with the dashboard's display status.
function cmsTrackingNormalizeStatus(status) {
    return status === 'in_progress' ? 'in-progress' : status;
}

// Reject incomplete tracking payloads before any server data is rendered.
function cmsTrackingValidateResponse(result) {
    const validStatuses = [
        'pending', 'initiated', 'in-progress', 'completed',
        'cancelled', 'rto_hold', 'returned'
    ];
    return result &&
        result.order &&
        Number.isSafeInteger(Number(result.order.id)) &&
        validStatuses.includes(result.order.status) &&
        (result.order.route_id === null ||
            (Number.isSafeInteger(Number(result.order.route_id)) && Number(result.order.route_id) > 0)) &&
        Number.isInteger(Number(result.order.attempt)) &&
        Number(result.order.attempt) >= 0 &&
        typeof result.order.pickup === 'string' &&
        typeof result.order.destination === 'string' &&
        Array.isArray(result.products) &&
        result.products.every(product =>
            product &&
            typeof product.description === 'string' &&
            typeof product.category === 'string' &&
            Number.isFinite(Number(product.weight_kg)) &&
            Number.isFinite(Number(product.volume_m3))
        ) &&
        Array.isArray(result.status_history) &&
        result.status_history.every(event =>
            event &&
            typeof event.status === 'string' &&
            typeof event.changed_at === 'string'
        ) &&
        result.proof &&
        typeof result.proof.available === 'boolean' &&
        (result.proof.available
            ? typeof result.proof.type === 'string' && typeof result.proof.submitted_at === 'string'
            : result.proof.type === null && result.proof.submitted_at === null);
}

// Populate the tracking view from the validated order, history, products, and proof payload.
function cmsRenderTrackingOrder(result) {
    const order = result.order;
    document.getElementById('trackingDetails').classList.remove('d-none');
    document.getElementById('trackingNotFound').classList.add('d-none');
    document.getElementById('trackingOrderNumber').textContent = '#' + order.id;

    const status = cmsCourierOrderBadge(order.status);
    const badge = document.getElementById('trackingStatus');
    badge.textContent = status.textContent;
    badge.className = status.className;

    const latestEvent = result.status_history[result.status_history.length - 1];
    document.getElementById('trackingLastUpdate').textContent = latestEvent
        ? cmsFormatCourierCompletionDateTime(latestEvent.changed_at)
        : 'No status changes recorded';
    document.getElementById('trackingPickup').textContent = order.pickup;
    document.getElementById('trackingDestination').textContent = order.destination;
    document.getElementById('trackingRoute').textContent = order.route_id === null
        ? 'Not assigned'
        : '#' + order.route_id;
    document.getElementById('trackingAttempt').textContent = String(order.attempt);
    document.getElementById('trackingItemCount').textContent =
        result.products.length + (result.products.length === 1 ? ' item' : ' items');

    const timeline = document.getElementById('trackingTimeline');
    timeline.replaceChildren();
    if (result.status_history.length === 0) {
        const empty = document.createElement('li');
        empty.className = 'text-muted';
        empty.textContent = 'No status history is recorded for this order.';
        timeline.appendChild(empty);
    } else {
        result.status_history.forEach((event, index) => {
            const item = document.createElement('li');
            if (index === result.status_history.length - 1) {
                item.className = 'current';
            }
            const title = document.createElement('strong');
            const eventStatus = cmsCourierOrderBadge(cmsTrackingNormalizeStatus(event.status));
            title.textContent = eventStatus.textContent;
            const detail = document.createElement('small');
            detail.textContent = cmsFormatCourierCompletionDateTime(event.changed_at);
            item.append(title, detail);
            timeline.appendChild(item);
        });
    }

    const itemList = document.getElementById('trackingItems');
    itemList.replaceChildren();
    if (result.products.length === 0) {
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 4;
        cell.className = 'text-muted';
        cell.textContent = 'No products recorded for this order.';
        row.appendChild(cell);
        itemList.appendChild(row);
    } else {
        result.products.forEach(product => {
            const row = document.createElement('tr');
            [
                product.description,
                product.category,
                cmsFormatProductMeasurement(product.weight_kg, 'kg', 2),
                cmsFormatProductMeasurement(product.volume_m3, 'm³', 3)
            ].forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value;
                row.appendChild(cell);
            });
            itemList.appendChild(row);
        });
    }

    const proofPanel = document.getElementById('trackingProof');
    proofPanel.classList.toggle('d-none', !result.proof.available);
    if (result.proof.available) {
        const proofType = result.proof.type === 'photo'
            ? 'Photo'
            : result.proof.type === 'signature'
                ? 'Signature'
                : 'Proof recorded';
        const submittedAt = cmsFormatCourierCompletionDateTime(result.proof.submitted_at);
        document.getElementById('trackingProofType').textContent =
            proofType + ' · ' + submittedAt;
    }
}

// Load the authenticated Client's real order data and render its recorded history.
async function cmsInitTrackingPage() {
    const content = document.getElementById('trackingDetails');
    if (!content) return;

    const params = new URLSearchParams(window.location.search);
    const reference = cmsNormalizeClientOrderNumber(params.get('order') || '');
    const searchInput = document.getElementById('trackingSearch');
    const notFound = document.getElementById('trackingNotFound');
    const loading = document.getElementById('trackingLoading');
    const setMessage = (title, message) => {
        document.getElementById('trackingMessageTitle').textContent = title;
        document.getElementById('trackingMessageBody').textContent = message;
        notFound.classList.remove('d-none');
    };

    content.classList.add('d-none');
    loading.classList.add('d-none');
    if (searchInput) searchInput.value = reference ? '#' + reference : '';
    if (!reference) {
        setMessage('Enter an order number', 'Use the search above to view your order status and recorded delivery details.');
        return;
    }
    if (!/^\d+$/.test(reference) || !Number.isSafeInteger(Number(reference)) || Number(reference) < 1) {
        setMessage('Invalid order number', 'Enter a valid order number to view tracking details.');
        return;
    }

    notFound.classList.add('d-none');
    loading.classList.remove('d-none');
    try {
        const result = await cmsAuthRequest(
            'api/orders/tracking.php?order=' + encodeURIComponent(reference),
            'GET'
        );
        if (!cmsTrackingValidateResponse(result)) {
            throw new Error('The server returned invalid tracking details.');
        }
        cmsRenderTrackingOrder(result);
    } catch (error) {
        if (error.status === 401) {
            const loginParams = new URLSearchParams({
                return_to: 'tracking',
                order: reference
            });
            window.location.replace('login.html?' + loginParams.toString());
            return;
        }
        if (error.status === 403) {
            setMessage('Client sign-in required', 'Sign in with a Client account to view order tracking details.');
        } else if (error.status === 404) {
            setMessage('Order not found', 'No order matching that number is available to this Client account.');
        } else {
            console.error('Could not load tracking details.', error);
            setMessage('Tracking unavailable', error.message || 'Could not load tracking details. Please try again.');
        }
    } finally {
        loading.classList.add('d-none');
    }
}

// Create a Leaflet map with valid markers and fit its view to the supplied points.
const cmsOsmTileUrl = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const cmsOsmAttribution = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const cmsCourierRouteMaps = new Map();
let cmsCourierDashboardRequestId = 0;
let cmsCourierRoutePageRequestId = 0;

function cmsCreateMap(id, points, options = {}) {
    const node = document.getElementById(id);
    if (!node) return null;
    if (!window.L) {
        node.textContent = 'Map unavailable. Check the Leaflet library connection.';
        return null;
    }

    const map = L.map(node);
    L.tileLayer(cmsOsmTileUrl, {
        maxZoom: 19,
        attribution: cmsOsmAttribution,
        referrerPolicy: 'strict-origin-when-cross-origin'
    }).addTo(map);

    const valid = points.filter(p => Array.isArray(p.coords));
    valid.forEach((p, i) => {
        L.marker(p.coords).addTo(map).bindPopup(p.label || ('Point ' + (i + 1)));
    });

    if (valid.length > 1) {
        const line = valid.map(p => p.coords);
        L.polyline(line, { color: '#FF4800', weight: 5, opacity: .85 }).addTo(map);
        map.fitBounds(line, { padding: [30, 30] });
    } else {
        map.setView(valid[0]?.coords || [41.1779, -8.5980], options.zoom || 14);
    }
    const refreshMapSize = () => map.invalidateSize({pan:false});
    requestAnimationFrame(refreshMapSize);
    window.addEventListener('resize', refreshMapSize);
    return map;
}

// Reuse one Leaflet instance per route view so refreshes can replace its layers in place.
function cmsEnsureCourierRouteMap(id) {
    const node = document.getElementById(id);
    if (!node) return null;
    if (!window.L) {
        node.textContent = 'Map unavailable. Check the Leaflet library connection.';
        return null;
    }

    let state = cmsCourierRouteMaps.get(id);
    if (state) return state;

    const map = L.map(node);
    L.tileLayer(cmsOsmTileUrl, {
        maxZoom: 19,
        attribution: cmsOsmAttribution,
        referrerPolicy: 'strict-origin-when-cross-origin'
    }).addTo(map);
    const layers = L.layerGroup().addTo(map);
    map.setView([0, 0], 2);
    state = {
        map,
        layers,
        stopMarkers: [],
        requestToken: 0,
        loadedSignature: null,
        pendingSignature: null,
        pendingPromise: null,
        payload: null
    };
    cmsCourierRouteMaps.set(id, state);
    requestAnimationFrame(() => map.invalidateSize({pan:false}));
    window.addEventListener('resize', () => map.invalidateSize({pan:false}));
    return state;
}

function cmsFormatRouteDuration(seconds) {
    const totalMinutes = Math.round(Number(seconds) / 60);
    if (!Number.isFinite(totalMinutes) || totalMinutes < 0) return 'Unavailable';
    if (totalMinutes < 1) return 'Less than 1 min';
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    return hours ? hours + ' h ' + minutes + ' min' : minutes + ' min';
}

function cmsCourierStopStateLabel(stop) {
    const stopName = stop.type === 'pickup' ? 'Pickup' : 'Delivery';
    if (stop.status === 'completed') return stopName + ' completed';
    if (stop.status === 'awaiting_pickup') return 'Delivery waiting for pickup';
    if (stop.status === 'cancelled') return stopName + ' cancelled (return unresolved)';
    return stop.is_next ? 'Next: ' + stopName.toLowerCase() + ' pending' : stopName + ' pending';
}

function cmsCourierStopPopup(stop) {
    const popup = document.createElement('div');
    const title = document.createElement('strong');
    title.textContent = (stop.type === 'pickup' ? 'Pickup' : 'Delivery') +
        ' · Order #' + Number(stop.order_id);
    const status = document.createElement('div');
    status.textContent = 'Stop ' + Number(stop.sequence) + ' · ' + cmsCourierStopStateLabel(stop);
    popup.append(title, status);
    return popup;
}

// Replace map layers with the returned road geometry and validated, sequenced stop markers.
function cmsRenderCourierRouteMap(state, payload) {
    state.layers.clearLayers();
    state.stopMarkers = [];
    if (!payload.stops.length) {
        state.map.setView([0, 0], 2);
        return;
    }
    if (!payload.geometry || payload.geometry.type !== 'LineString') {
        throw new Error('The server did not return a road route geometry.');
    }

    const routeLayer = L.geoJSON(payload.geometry, {
        style: {color:'#FF4800', weight:5, opacity:.85}
    }).addTo(state.layers);
    const boundsLayers = [routeLayer];
    payload.stops.forEach(stop => {
        const latitude = Number(stop.latitude);
        const longitude = Number(stop.longitude);
        const sequence = Number(stop.sequence);
        const orderId = Number(stop.order_id);
        if (
            !Number.isInteger(sequence) || sequence < 1 ||
            !Number.isInteger(orderId) || orderId < 1 ||
            !Number.isFinite(latitude) || latitude < -90 || latitude > 90 ||
            !Number.isFinite(longitude) || longitude < -180 || longitude > 180 ||
            !['pickup', 'delivery'].includes(stop.type)
        ) {
            throw new Error('The server returned an invalid route stop.');
        }

        const icon = L.divIcon({
            html: '<span>' + sequence + '</span>',
            className: 'cms-route-stop-marker cms-route-stop-' + stop.type,
            iconSize: [32, 32],
            iconAnchor: [16, 16]
        });
        const marker = L.marker([latitude, longitude], {icon}).addTo(state.layers);
        marker.bindPopup(cmsCourierStopPopup(stop));
        state.stopMarkers[sequence - 1] = marker;
        boundsLayers.push(marker);
    });

    const bounds = L.featureGroup(boundsLayers).getBounds();
    if (bounds.isValid()) state.map.fitBounds(bounds, {padding:[30, 30]});
    requestAnimationFrame(() => state.map.invalidateSize({pan:false}));
}

// Refresh stop popups from lifecycle updates without rebuilding the route map.
function cmsUpdateCourierRouteMapProgress(mapId, payload) {
    const state = cmsCourierRouteMaps.get(mapId);
    if (!state || !state.payload || !payload ||
        Number(state.payload.route_id) !== Number(payload.route_id) ||
        !Array.isArray(payload.stops)) {
        return;
    }

    state.payload = {
        ...state.payload,
        status: payload.status,
        orders: payload.orders,
        stops: payload.stops,
        last_completed_delivery: payload.last_completed_delivery,
        progress: payload.progress
    };
    payload.stops.forEach(stop => {
        const marker = state.stopMarkers[Number(stop.sequence) - 1];
        if (marker) marker.setPopupContent(cmsCourierStopPopup(stop));
    });
}

// Recompute stop progress from the latest order states without refetching route geometry.
function cmsApplyCourierOrderStatesToRouteMap(state, orderStates, routeStatus) {
    if (!state.payload || !Array.isArray(state.payload.stops) || !Array.isArray(orderStates)) {
        return state.payload;
    }
    const ordersById = new Map(orderStates.map(order => [Number(order.order_id), order]));
    const stops = state.payload.stops.map(stop => {
        const order = ordersById.get(Number(stop.order_id));
        if (!order) return {...stop};
        const status = stop.type === 'pickup'
            ? (['in_progress', 'completed'].includes(order.status)
                ? 'completed'
                : order.status === 'cancelled' ? 'cancelled' : 'pending')
            : (order.status === 'completed'
                ? 'completed'
                : order.status === 'cancelled'
                    ? 'cancelled'
                    : order.status === 'initiated' ? 'awaiting_pickup' : 'pending');
        return {...stop, status, is_next: false};
    });
    let nextStopIndex = null;
    for (let index = 0; index < stops.length; index += 1) {
        if (stops[index].status === 'cancelled') break;
        if (stops[index].status !== 'completed') {
            nextStopIndex = index;
            break;
        }
    }
    stops.forEach((stop, index) => {
        stop.is_next = index === nextStopIndex;
    });
    const previousProgress = state.payload.progress || {};
    const payload = {
        ...state.payload,
        status: routeStatus || state.payload.status,
        orders: orderStates,
        stops,
        progress: {
            ...previousProgress,
            completed_stops: stops.filter(stop => stop.status === 'completed').length,
            total_stops: stops.length,
            next_stop: nextStopIndex === null ? null : stops[nextStopIndex],
            can_finish: false
        }
    };
    cmsUpdateCourierRouteMapProgress(state.map.getContainer().id, payload);
    return state.payload;
}

// Fetch itinerary geometry only when the route/order set changes; ignore superseded requests.
async function cmsLoadCourierRouteMap(mapId, routeId, orderIds, summaryId, orderStates = [], routeStatus = '') {
    const state = cmsEnsureCourierRouteMap(mapId);
    const summary = document.getElementById(summaryId);
    if (!state) {
        if (summary) summary.textContent = 'Map unavailable. Check the Leaflet library connection.';
        return null;
    }

    const numericRouteId = Number(routeId);
    const normalizedOrderIds = (Array.isArray(orderIds) ? orderIds : [])
        .map(Number)
        .filter(orderId => Number.isInteger(orderId) && orderId > 0)
        .sort((left, right) => left - right);
    if (!Number.isInteger(numericRouteId) || numericRouteId < 1) {
        state.requestToken += 1;
        state.pendingSignature = null;
        state.pendingPromise = null;
        state.loadedSignature = null;
        state.payload = null;
        state.layers.clearLayers();
        state.map.setView([0, 0], 2);
        if (summary) summary.textContent = 'No open route to display.';
        return null;
    }

    const signature = numericRouteId + ':' + normalizedOrderIds.join(',');
    if (state.loadedSignature === signature) {
        return cmsApplyCourierOrderStatesToRouteMap(state, orderStates, routeStatus);
    }
    if (state.pendingSignature === signature) {
        return state.pendingPromise.then(payload =>
            payload ? cmsApplyCourierOrderStatesToRouteMap(state, orderStates, routeStatus) : null
        );
    }
    state.requestToken += 1;
    const requestToken = state.requestToken;
    state.pendingSignature = signature;
    state.pendingPromise = null;
    state.loadedSignature = null;
    state.payload = null;
    state.layers.clearLayers();
    state.map.setView([0, 0], 2);

    if (!normalizedOrderIds.length) {
        const emptyPayload = {
            route_id: numericRouteId,
            stops: [],
            geometry: null,
            distance_km: 0,
            duration_seconds: 0
        };
        state.loadedSignature = signature;
        state.pendingSignature = null;
        state.payload = emptyPayload;
        if (summary) summary.textContent = 'Route has no associated orders or stops.';
        return emptyPayload;
    }

    if (summary) summary.textContent = 'Loading road itinerary from OSRM...';
    const request = cmsAuthRequest(
        'api/courier/route-map.php?route_id=' + encodeURIComponent(String(numericRouteId)),
        'GET'
    ).then(payload => {
        if (requestToken !== state.requestToken) return null;
        if (
            Number(payload.route_id) !== numericRouteId ||
            !Array.isArray(payload.stops) ||
            !Number.isFinite(Number(payload.distance_km)) ||
            !Number.isFinite(Number(payload.duration_seconds))
        ) {
            throw new Error('The server returned an invalid route itinerary.');
        }
        cmsRenderCourierRouteMap(state, payload);
        state.loadedSignature = signature;
        state.payload = payload;
        cmsApplyCourierOrderStatesToRouteMap(state, orderStates, routeStatus);
        if (summary) {
            summary.textContent = payload.stops.length
                ? Number(payload.distance_km).toFixed(2) + ' km · estimated ' +
                    cmsFormatRouteDuration(payload.duration_seconds) + ' · ' +
                    payload.stops.length + ' stops'
                : 'Route has no associated orders or stops.';
        }
        return state.payload;
    }).catch(error => {
        if (requestToken === state.requestToken) {
            state.layers.clearLayers();
            state.loadedSignature = null;
            state.payload = null;
            if (summary) summary.textContent = error.message || 'Could not load the road itinerary.';
            console.error('Could not load the Courier road itinerary.', error);
        }
        return null;
    }).finally(() => {
        if (requestToken === state.requestToken) {
            state.pendingSignature = null;
            state.pendingPromise = null;
        }
    });
    state.pendingPromise = request;
    return request;
}

// Parse a named form field only when its numeric value is within the given bounds.
function cmsReadCoordinate(form, name, min, max) {
    const el = form.elements[name];
    const value = el?.value.trim();
    if (!value) return null;
    const n = Number(value);
    return Number.isFinite(n) && n >= min && n <= max ? n : null;
}

// Show pickup and delivery markers connected by a visual line.
function cmsShowOrderLocations(map, layers, pickup, delivery) {
    layers.clearLayers();
    L.marker(pickup).addTo(layers).bindPopup('Pickup location');
    L.marker(delivery).addTo(layers).bindPopup('Delivery location');
    L.polyline([pickup, delivery], { color: '#FF4800', weight: 5, opacity: .85 }).addTo(layers);
    map.invalidateSize({pan:false});
    map.fitBounds([pickup, delivery], {padding:[30, 30]});
}

// Show the illustrative FEUP marker before order coordinates are previewed.
function cmsShowOrderExampleLocation(map, layers, location) {
    layers.clearLayers();
    L.marker(location).addTo(layers).bindPopup('FEUP');
    map.setView(location, 14);
    map.invalidateSize({pan:false});
}

// Preview pickup and delivery coordinates as markers connected by a visual line.
function cmsPreviewOrderLocations(form, map, layers) {
    if (!form || !map || !layers || !window.L) return;

    const pickup = [
        cmsReadCoordinate(form, 'originLat', -90, 90),
        cmsReadCoordinate(form, 'originLng', -180, 180)
    ];
    const delivery = [
        cmsReadCoordinate(form, 'destLat', -90, 90),
        cmsReadCoordinate(form, 'destLng', -180, 180)
    ];
    if ([...pickup, ...delivery].some(value => value === null)) {
        const coordinateFields = ['originLat', 'originLng', 'destLat', 'destLng']
            .map(name => form.elements[name]);
        coordinateFields.forEach(cmsValidateOrderField);
        document.getElementById('orderFormAlert')?.classList.remove('d-none');
        const firstInvalid = coordinateFields.find(field => !field.validity.valid);
        if (firstInvalid) {
            firstInvalid.scrollIntoView({behavior:'smooth', block:'center'});
            firstInvalid.focus({preventScroll:true});
        }
        cmsToast('Enter valid pickup and delivery coordinates before previewing the locations.');
        return;
    }

    cmsShowOrderLocations(map, layers, pickup, delivery);

    document.getElementById('clientOrderMap')
        ?.closest('.cms-panel')
        ?.scrollIntoView({behavior:'smooth', block:'start'});
}

// Validate fields on blur and clear errors as existing or dynamically added fields are corrected.
function cmsBindOrderFormValidation(form) {
    const alert = document.getElementById('orderFormAlert');
    form.addEventListener('blur', event => {
        const field = event.target;
        if (field.willValidate) cmsValidateOrderField(field);
    }, true);
    ['input', 'change'].forEach(eventName => {
        form.addEventListener(eventName, event => {
            const field = event.target;
            if (field.willValidate && field.classList.contains('is-invalid')) {
                cmsValidateOrderField(field);
            }
            if (alert && !alert.classList.contains('d-none') &&
                cmsGetInvalidOrderFields(form).length === 0) {
                alert.classList.add('d-none');
            }
        });
    });
}

// Add a product-entry row and connect its controls to removal and total updates.
function cmsAddProductRow() {
    const list = document.getElementById('productRows');
    if (!list) return;
    const index = list.querySelectorAll('.cms-product-row').length + 1;
    const row = document.createElement('div');
    row.className = 'cms-product-row';
    row.innerHTML = `
      <div class="d-flex justify-content-between align-items-center mb-2">
        <strong>Product ${index}</strong>
        <button type="button" class="btn btn-sm btn-outline-danger cms-remove-product">Remove</button>
      </div>
      <div class="form-row">
        <div class="form-group col-md-5">
          <label>Description</label>
          <input class="form-control product-description" required placeholder="e.g. Laptop">
          <div class="invalid-feedback">Enter an item description.</div>
        </div>
        <div class="form-group col-md-3">
          <label>Category</label>
          <select class="form-control product-category" required>
            <option value="" selected disabled>Select category</option>
            <option>Electronics</option>
            <option>Food</option>
            <option>Furniture</option>
            <option>Clothing</option>
            <option>Books</option>
            <option>Documents</option>
            <option>Home appliances</option>
            <option>Home</option>
            <option>Sports</option>
            <option>Other</option>
          </select>
          <div class="invalid-feedback">Enter an item category.</div>
        </div>
        <div class="form-group col-md-2">
          <label>Weight (kg)</label>
          <input class="form-control product-weight" required type="number" min="0.01" step="0.01">
          <div class="invalid-feedback">Enter a weight greater than zero.</div>
        </div>
        <div class="form-group col-md-2">
          <label>Volume (m³)</label>
          <input class="form-control product-volume" required type="number" min="0.001" step="0.001">
          <div class="invalid-feedback">Enter a volume greater than zero.</div>
        </div>
      </div>`;
    list.appendChild(row);
    // Remove this row and recalculate the totals when its remove control is used.
    row.querySelector('.cms-remove-product').addEventListener('click', () => {
        row.remove();
        cmsUpdateProductTotals();
    });
    // Refresh totals as the user edits any field in the newly added row.
    row.querySelectorAll('input').forEach(i => i.addEventListener('input', cmsUpdateProductTotals));
    cmsUpdateProductTotals();
}

// Recalculate and display combined product weight and volume values.
function cmsUpdateProductTotals() {
    const weights = [...document.querySelectorAll('.product-weight')]
        .map(i => Number(i.value) || 0);
    const volumes = [...document.querySelectorAll('.product-volume')]
        .map(i => Number(i.value) || 0);
    const tw = document.getElementById('totalWeight');
    const tv = document.getElementById('totalVolume');
    if (tw) tw.textContent = weights.reduce((a,b) => a+b, 0).toFixed(2) + ' kg';
    if (tv) tv.textContent = volumes.reduce((a,b) => a+b, 0).toFixed(3) + ' m³';
}

// Configure the signature canvas for pointer and touch drawing.
function cmsInitSignature() {
    const canvas = document.getElementById('signaturePad');
    if (!canvas) return;

    const ctx = canvas.getContext('2d');
    let drawing = false;
    let lastPosition = null;
    canvas.dataset.signatureDrawn = 'false';

    // Match the canvas backing resolution to its displayed size and device scale.
    function resize() {
        const r = canvas.getBoundingClientRect();
        const ratio = window.devicePixelRatio || 1;
        const width = Math.max(1, Math.round(r.width * ratio));
        const height = Math.max(1, Math.round(r.height * ratio));
        if (canvas.width === width && canvas.height === height) return;
        canvas.width = width;
        canvas.height = height;
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        canvas.dataset.signatureDrawn = 'false';
        canvas.dispatchEvent(new Event('signaturechange'));
    }
    resize();

    // Convert a mouse or touch position from viewport coordinates to canvas space.
    function pos(e) {
        const r = canvas.getBoundingClientRect();
        const p = e.touches ? e.touches[0] : e;
        return {x: p.clientX - r.left, y: p.clientY - r.top};
    }
    // Begin a new signature stroke at the pointer's current position.
    function start(e) {
        resize();
        drawing = true;
        lastPosition = pos(e);
        ctx.beginPath();
        ctx.moveTo(lastPosition.x, lastPosition.y);
    }
    // Extend and render the active stroke while the pointer moves.
    function move(e) {
        if (!drawing) return;
        e.preventDefault();
        const p = pos(e);
        if (p.x === lastPosition.x && p.y === lastPosition.y) return;
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
        canvas.dataset.signatureDrawn = 'true';
        canvas.dispatchEvent(new Event('signaturechange'));
        lastPosition = p;
    }
    // End the active stroke when the pointer is released.
    function stop() {
        drawing = false;
        lastPosition = null;
    }

    // Reset the canvas and notify the delivery-proof form that the signature is empty.
    function clear() {
        ctx.save();
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.restore();
        canvas.dataset.signatureDrawn = 'false';
        canvas.dispatchEvent(new Event('signaturechange'));
    }

    // Begin a signature stroke when the mouse button is pressed on the canvas.
    canvas.addEventListener('mousedown', start);
    // Extend the current signature stroke as the mouse moves over the canvas.
    canvas.addEventListener('mousemove', move);
    // Stop drawing when the mouse button is released anywhere in the window.
    window.addEventListener('mouseup', stop);
    // Begin a signature stroke when a finger touches the canvas.
    canvas.addEventListener('touchstart', start, {passive:false});
    // Extend the current signature stroke as a finger moves across the canvas.
    canvas.addEventListener('touchmove', move, {passive:false});
    // Stop drawing when the finger is lifted from the canvas.
    canvas.addEventListener('touchend', stop);
    window.addEventListener('resize', resize);

    // Clear the signature canvas when the user selects its clear control.
    document.getElementById('clearSignature')?.addEventListener('click', () => {
        clear();
    });

    canvas.clearSignature = clear;
}

// Map each demo role to its landing page and the pages protected by that role.
const cmsRoles = {
    client: {
        label: 'Client',
        home: 'client.html',
        pages: ['client.html', 'client-order.html', 'client-orders.html']
    },
    courier: {
        label: 'Courier',
        home: 'courier.html',
        pages: ['courier.html', 'courier-route.html', 'courier-vehicles.html']
    },
    staff: {
        label: 'Staff',
        home: 'staff.html',
        pages: ['staff.html', 'staff-approvals.html', 'staff-notifications.html']
    },
    admin: {
        label: 'Admin',
        home: 'admin.html',
        pages: ['admin.html', 'admin-users.html']
    }
};
// Session-storage keys keep the active demo identity scoped to this browser tab.
const cmsRoleKey = 'movioDemoRole';
const cmsEmailKey = 'movioDemoEmail';
const cmsNameKey = 'movioDemoName';
const cmsProfilesKey = 'movioDemoProfiles';
// Local-storage key and initial sample records for the Staff application workflow.
const cmsStaffApplicationsKey = 'movioDemoStaffApplications';
const cmsSeedProfiles = [
    {name:'Ana Silva', username:'ana.silva', email:'ana@example.com', phone:'', role:'client'},
    {name:'Miguel Costa', username:'mcosta', email:'miguel@example.com', phone:'', role:'courier'},
    {name:'Rui Alves', username:'ralves', email:'rui@example.com', phone:'', role:'courier'},
    {name:'Carla Sousa', username:'csousa', email:'carla@example.com', phone:'+351 913 *** ***', role:'staff'},
    {name:'Admin Demo', username:'admin', email:'admin@example.com', phone:'+351 910 000 000', role:'admin'}
];
// Default applications used when this browser has no saved demo decisions yet.
const cmsDefaultStaffApplications = [
    {name:'Inês Martins', username:'ines.martins', email:'ines@example.com', phone:'+351 912 *** ***', created:'02 Oct', status:'pending'},
    {name:'Pedro Reis', username:'pedro.reis', email:'pedro@example.com', phone:'+351 914 *** ***', created:'01 Oct', status:'pending'},
    {name:'Carla Sousa', username:'csousa', email:'carla@example.com', phone:'+351 913 *** ***', created:'10 Sep', status:'approved'}
];

// Read locally stored demo profiles and reject malformed browser data.
function cmsLoadProfiles() {
    try {
        const stored = localStorage.getItem(cmsProfilesKey);
        if (stored === null) return [];
        const profiles = JSON.parse(stored);
        const valid = Array.isArray(profiles) && profiles.every(profile =>
            profile && typeof profile.name === 'string' &&
            typeof profile.email === 'string' && typeof profile.role === 'string'
        );
        if (!valid) throw new Error('Stored demo profiles have an invalid format.');
        return profiles;
    } catch (error) {
        console.error('Could not load demo profiles.', error);
        cmsToast('Could not load profile information from this browser.');
        return null;
    }
}

// Save a profile locally without storing passwords or tax identifiers.
function cmsSaveProfile(profile, previousEmail = '') {
    const profiles = cmsLoadProfiles();
    if (!profiles) return false;
    const email = profile.email.trim().toLowerCase();
    const previous = previousEmail.trim().toLowerCase();
    if (previous && previous !== email) {
        const previousIndex = profiles.findIndex(item => item.email.toLowerCase() === previous);
        if (previousIndex >= 0) profiles.splice(previousIndex, 1);
    }
    const existingIndex = profiles.findIndex(item => item.email.toLowerCase() === email);
    const savedProfile = {
        name: profile.name.trim(),
        username: (profile.username || '').trim(),
        email,
        phone: (profile.phone || '').trim(),
        role: profile.role
    };
    if (existingIndex >= 0) profiles[existingIndex] = savedProfile;
    else profiles.push(savedProfile);

    try {
        localStorage.setItem(cmsProfilesKey, JSON.stringify(profiles));
        return true;
    } catch (error) {
        console.error('Could not save demo profile.', error);
        cmsToast('Could not save your profile in this browser.');
        return false;
    }
}

// Resolve a display name from saved profiles, sample identities, or a readable email label.
function cmsResolveDisplayName(role, email) {
    const normalizedEmail = (email || '').trim().toLowerCase();
    const profiles = cmsLoadProfiles();
    const savedProfile = profiles && profiles.find(profile =>
        profile.email.toLowerCase() === normalizedEmail
    );
    if (savedProfile) return savedProfile.name;
    const seededProfile = cmsSeedProfiles.find(profile =>
        profile.email === normalizedEmail && profile.role === role
    );
    if (seededProfile) return seededProfile.name;

    const applications = role === 'staff' ? cmsLoadStaffApplications() : null;
    const staffApplication = role === 'staff' && applications && applications.find(application =>
        application.email.toLowerCase() === normalizedEmail
    );
    if (staffApplication) return staffApplication.name;

    const localPart = normalizedEmail.split('@')[0] || '';
    const readableName = localPart
        .replace(/[._-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/\b\p{L}/gu, letter => letter.toLocaleUpperCase());
    return readableName || cmsRoles[role].label;
}

// Find the saved local profile or return its corresponding demo identity.
function cmsGetProfile(role, email) {
    const normalizedEmail = (email || '').trim().toLowerCase();
    const profiles = cmsLoadProfiles();
    const savedProfile = profiles && profiles.find(profile =>
        profile.email.toLowerCase() === normalizedEmail
    );
    if (savedProfile) {
        return {
            ...savedProfile,
            username: savedProfile.username || '',
            phone: savedProfile.phone || ''
        };
    }

    const seededProfile = cmsSeedProfiles.find(profile =>
        profile.email === normalizedEmail && profile.role === role
    );
    if (seededProfile) return {...seededProfile};

    const applications = role === 'staff' ? cmsLoadStaffApplications() : null;
    const staffApplication = role === 'staff' && applications && applications.find(application =>
        application.email.toLowerCase() === normalizedEmail
    );
    return {
        name: staffApplication?.name || cmsResolveDisplayName(role, normalizedEmail),
        username: staffApplication?.username || normalizedEmail.split('@')[0].replace(/[._-]+/g, '.'),
        email: normalizedEmail,
        phone: staffApplication?.phone || '',
        role
    };
}

// Add the role-aware account menu, including profile, workspace, and useful page links.
function cmsCreateAccountMenu(role, displayName, logoutButton) {
    const dropdown = document.createElement('div');
    dropdown.className = 'dropdown cms-account-dropdown';

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn btn-light dropdown-toggle cms-account-toggle';
    toggle.dataset.toggle = 'dropdown';
    toggle.setAttribute('aria-haspopup', 'true');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.innerHTML = '<i class="fa fa-user-circle mr-2" aria-hidden="true"></i>';
    toggle.appendChild(document.createTextNode(displayName));
    dropdown.appendChild(toggle);

    const menu = document.createElement('div');
    menu.className = 'dropdown-menu dropdown-menu-right cms-account-menu';
    const header = document.createElement('h6');
    header.className = 'dropdown-header cms-account-menu-header';
    header.textContent = displayName + ' · ' + cmsRoles[role].label;
    menu.appendChild(header);
    menu.appendChild(document.createElement('div')).className = 'dropdown-divider';

    const addLink = (label, href, icon) => {
        const link = document.createElement('a');
        link.className = 'dropdown-item';
        link.href = href;
        link.innerHTML = '<i class="fa ' + icon + ' mr-2" aria-hidden="true"></i>' + label;
        menu.appendChild(link);
    };

    addLink('My Workspace', cmsRoleHome(role), 'fa-th-large');
    if (role === 'client') {
        addLink('My orders', 'client-orders.html', 'fa-box');
        addLink('Create an order', 'client-order.html', 'fa-plus');
    } else if (role === 'courier') {
        addLink('My route', 'courier-route.html', 'fa-route');
        addLink('My vehicles', 'courier-vehicles.html', 'fa-truck');
    } else if (role === 'staff') {
        addLink('Reviews', 'staff-approvals.html', 'fa-clipboard-check');
        addLink('Notifications', 'staff-notifications.html', 'fa-bell');
    } else if (role === 'admin') {
        addLink('Users and staff', 'admin-users.html', 'fa-users');
    }
    menu.appendChild(document.createElement('div')).className = 'dropdown-divider';
    addLink('My profile', 'profile.html', 'fa-user-edit');
    menu.appendChild(document.createElement('div')).className = 'dropdown-divider';

    logoutButton.className = 'dropdown-item cms-account-logout';
    logoutButton.type = 'button';
    logoutButton.textContent = 'Sign out';
    const logoutIcon = document.createElement('i');
    logoutIcon.className = 'fa fa-sign-out-alt mr-2';
    logoutIcon.setAttribute('aria-hidden', 'true');
    logoutButton.prepend(logoutIcon);
    menu.appendChild(logoutButton);

    dropdown.appendChild(menu);
    return dropdown;
}

// Keep the account dropdown label synchronized after a profile name is changed.
function cmsUpdateAccountDisplayName(displayName, role) {
    const toggle = document.querySelector('.cms-account-toggle');
    if (toggle) {
        const icon = document.createElement('i');
        icon.className = 'fa fa-user-circle mr-2';
        icon.setAttribute('aria-hidden', 'true');
        toggle.replaceChildren(icon, document.createTextNode(displayName));
    }
    const header = document.querySelector('.cms-account-menu-header');
    if (header) header.textContent = displayName + ' · ' + cmsRoles[role].label;
}

// Load and validate saved applications, seeding browser storage on first use.
function cmsLoadStaffApplications() {
    try {
        const stored = localStorage.getItem(cmsStaffApplicationsKey);
        if (stored === null) {
            localStorage.setItem(cmsStaffApplicationsKey, JSON.stringify(cmsDefaultStaffApplications));
            return cmsDefaultStaffApplications.map(application => ({...application}));
        }

        const applications = JSON.parse(stored);
        const valid = Array.isArray(applications) && applications.every(application =>
            application && typeof application.name === 'string' &&
            typeof application.email === 'string' &&
            ['pending', 'approved', 'rejected'].includes(application.status)
        );
        if (!valid) throw new Error('Stored Staff applications have an invalid format.');
        return applications;
    } catch (error) {
        console.error('Could not load demo Staff applications.', error);
        cmsToast('Could not load Staff applications from this browser. Check browser storage and try again.');
        return null;
    }
}

// Persist the current application list and surface storage failures to the user.
function cmsSaveStaffApplications(applications) {
    try {
        localStorage.setItem(cmsStaffApplicationsKey, JSON.stringify(applications));
        return true;
    } catch (error) {
        console.error('Could not save demo Staff applications.', error);
        cmsToast('Could not save the Staff application decision in this browser.');
        return false;
    }
}

// Find an applicant by email and return the current status or not-applied state.
function cmsStaffApplicationStatus(email) {
    const applications = cmsLoadStaffApplications();
    if (!applications) return null;
    const application = applications.find(item =>
        item.email.toLowerCase() === email.trim().toLowerCase()
    );
    return application ? application.status : 'not-applied';
}

// Build a status badge whose text and style reflect an application's decision.
function cmsStaffStatusBadge(status) {
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + (
        status === 'approved' ? 'cms-badge-success' :
        status === 'rejected' ? 'cms-badge-danger' : 'cms-badge-warning'
    );
    badge.textContent = status === 'approved' ? 'Approved' :
        status === 'rejected' ? 'Rejected' : 'Pending';
    return badge;
}

// Update Admin account KPIs, the staff-application queue, and the full account directory.
function cmsRenderAdminUsers(users) {
    const applicationTable = document.getElementById('staffApplicationsTable');
    const staffApplications = users.filter(user => user.role === 'staff');
    const pendingCount = staffApplications.filter(user => user.approved_status === 'pending').length;
    const countLabel = document.getElementById('staffApplicationsCount');
    if (countLabel) {
        countLabel.textContent = pendingCount + (pendingCount === 1
            ? ' application awaiting your decision'
            : ' applications awaiting your decision');
    }
    const dashboardCount = document.getElementById('pendingStaffApplicationCount');
    if (dashboardCount) dashboardCount.textContent = pendingCount;
    const accountCount = document.getElementById('kpiUserAccounts');
    if (accountCount) accountCount.textContent = users.length;
    const clientCount = document.getElementById('kpiClients');
    if (clientCount) clientCount.textContent = users.filter(user => user.role === 'client').length;
    const courierCount = document.getElementById('kpiCouriers');
    if (courierCount) {
        courierCount.textContent = users.filter(user =>
            user.role === 'courier' && user.approved_status === 'approved'
        ).length;
    }
    const staffCount = document.getElementById('kpiStaff');
    if (staffCount) {
        staffCount.textContent = users.filter(user =>
            user.role === 'staff' && user.approved_status === 'approved'
        ).length;
    }

    if (applicationTable) {
        applicationTable.replaceChildren();
        staffApplications.forEach(user => {
            const row = document.createElement('tr');
            [user.name, user.email, user.phone || 'Not provided', String(user.created_at).slice(0, 10)]
                .forEach(value => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    row.appendChild(cell);
                });

            const statusCell = document.createElement('td');
            statusCell.className = 'decision-cell';
            statusCell.appendChild(cmsStaffStatusBadge(user.approved_status));
            row.appendChild(statusCell);

            const decisionCell = document.createElement('td');
            if (user.approved_status === 'pending') {
                ['approved', 'rejected'].forEach(decision => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = decision === 'approved'
                        ? 'btn btn-sm btn-success mr-1'
                        : 'btn btn-sm btn-danger';
                    button.dataset.staffDecision = decision;
                    button.dataset.userId = user.user_id;
                    button.textContent = decision === 'approved' ? 'Approve' : 'Reject';
                    decisionCell.appendChild(button);
                });
            } else {
                decisionCell.textContent = '—';
            }
            row.appendChild(decisionCell);
            applicationTable.appendChild(row);
        });
    }

    const accounts = document.getElementById('adminUserAccounts');
    if (accounts) {
        accounts.replaceChildren();
        users.forEach(user => {
            const row = document.createElement('tr');
            [
                user.name,
                user.username,
                user.role === 'staff' && user.approved_status !== 'approved'
                    ? 'Staff applicant'
                    : cmsRoles[user.role]?.label || user.role,
                user.email
            ].forEach(value => {
                const cell = document.createElement('td');
                cell.textContent = value;
                row.appendChild(cell);
            });

            const statusCell = document.createElement('td');
            statusCell.appendChild(cmsStaffStatusBadge(user.approved_status));
            row.appendChild(statusCell);
            const createdCell = document.createElement('td');
            createdCell.textContent = String(user.created_at).slice(0, 10);
            row.appendChild(createdCell);
            accounts.appendChild(row);
        });
    }
}

// Fetch the current account list before repainting Admin metrics and tables.
async function cmsRefreshAdminUsers() {
    const response = await cmsAuthRequest('api/admin/users.php', 'GET');
    if (!Array.isArray(response.users)) {
        throw new Error('The server returned an invalid user list.');
    }
    cmsRenderAdminUsers(response.users);
}

// Normalize the current URL's final path segment for page access checks.
function cmsPageName() {
    return window.location.pathname.split('/').pop().toLowerCase();
}

// Read a recognized demo role and discard stale or unsupported session values.
function cmsGetRole() {
    const role = sessionStorage.getItem(cmsRoleKey);
    if (!Object.prototype.hasOwnProperty.call(cmsRoles, role)) {
        sessionStorage.removeItem(cmsRoleKey);
        sessionStorage.removeItem(cmsEmailKey);
        sessionStorage.removeItem(cmsNameKey);
        return null;
    }
    return role;
}

// Share same-origin JSON/FormData requests and attach HTTP status to server errors.
async function cmsAuthRequest(url, method = 'POST', payload = null) {
    const options = {
        method,
        credentials: 'same-origin',
        headers: {Accept: 'application/json'}
    };
    if (payload !== null) {
        if (payload instanceof FormData) {
            options.body = payload;
        } else {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }
    }

    const response = await fetch(url, options);
    let result;
    try {
        result = await response.json();
    } catch (error) {
        throw new Error('The server returned an invalid response.');
    }
    if (!response.ok) {
        const requestError = new Error(result.error || 'The request could not be completed.');
        requestError.status = response.status;
        throw requestError;
    }
    return result;
}

function cmsClearRoleSession() {
    sessionStorage.removeItem(cmsRoleKey);
    sessionStorage.removeItem(cmsEmailKey);
    sessionStorage.removeItem(cmsNameKey);
}

// Cache the server-authorized identity for display; protected APIs authorize from PHP session.
function cmsSetRole(role, email, displayName) {
    if (
        !Object.prototype.hasOwnProperty.call(cmsRoles, role) ||
        typeof email !== 'string' || typeof displayName !== 'string'
    ) {
        cmsToast('The server returned an unsupported account type.');
        return false;
    }
    sessionStorage.setItem(cmsRoleKey, role);
    sessionStorage.setItem(cmsEmailKey, email.trim());
    sessionStorage.setItem(cmsNameKey, displayName || cmsResolveDisplayName(role, email));
    return true;
}

// Return the landing page configured for a recognized demo role.
function cmsRoleHome(role) {
    return cmsRoles[role].home;
}

// Reveal the post-registration notice with a link back to sign-in.
function cmsShowRegisterMessage(message) {
    const notice = document.getElementById('registerMessage');
    if (!notice) return;
    notice.replaceChildren(document.createTextNode(message + ' '));
    const link = document.createElement('a');
    link.href = 'login.html';
    link.textContent = 'Go to sign in';
    notice.appendChild(link);
    notice.classList.remove('d-none');
}

// Restore the identity from the PHP session before applying page-level navigation.
async function cmsInitRoleAccess() {
    const page = cmsPageName();
    const loginAccessDenied = page === 'login.html' &&
        new URLSearchParams(window.location.search).get('access') === 'denied';
    let role = null;
    try {
        const response = await cmsAuthRequest('api/auth/session.php', 'GET');
        const user = response.user;
        if (!user) {
            cmsClearRoleSession();
        } else if (!cmsSetRole(user.role, user.email, user.name)) {
            cmsClearRoleSession();
        } else {
            role = user.role;
        }
    } catch (error) {
        cmsClearRoleSession();
        if (error.status !== 401) {
            console.error('Could not restore the authenticated session.', error);
        }
    }
    const protectedRole = Object.keys(cmsRoles).find(key =>
        cmsRoles[key].pages.includes(page)
    );

    if (protectedRole && !role) {
        window.location.replace('login.html');
        return false;
    }

    if (protectedRole && role !== protectedRole) {
        window.location.replace('login.html?access=denied');
        return false;
    }

    if (page === 'workspace.html') {
        window.location.replace(role ? cmsRoleHome(role) : 'login.html');
        return false;
    }

    if (page === 'profile.html' && !role) {
        window.location.replace('login.html');
        return false;
    }

    if ((page === 'login.html' || page === 'register.html') && role && !loginAccessDenied) {
        window.location.replace(cmsRoleHome(role));
        return false;
    }

    if (loginAccessDenied) {
        document.getElementById('loginAccessNotice')?.classList.remove('d-none');
    }

    document.querySelectorAll('[data-demo-logout]').forEach(button => {
        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                await cmsAuthRequest('api/auth/logout.php');
                cmsClearRoleSession();
                window.location.assign('index.html');
            } catch (error) {
                console.error('Could not sign out.', error);
                cmsToast(error.message || 'Could not sign out. Please try again.');
                button.disabled = false;
            }
        });
    });

    document.querySelectorAll('[data-demo-user]').forEach(label => {
        label.classList.toggle('d-none', !role);
        if (role) {
            const email = sessionStorage.getItem(cmsEmailKey) || '';
            const displayName = sessionStorage.getItem(cmsNameKey) ||
                cmsResolveDisplayName(role, email);
            sessionStorage.setItem(cmsNameKey, displayName);
            const logoutButton = document.querySelector('[data-demo-logout]');
            if (logoutButton) {
                label.replaceWith(cmsCreateAccountMenu(role, displayName, logoutButton));
            } else {
                label.textContent = displayName;
            }
        }
    });
    document.querySelectorAll('[data-demo-logout]').forEach(button => {
        button.classList.toggle('d-none', !role);
    });

    document.querySelectorAll('.navbar [href="login.html"], .navbar [href="register.html"]').forEach(link => {
        link.classList.toggle('d-none', Boolean(role));
    });
    document.querySelectorAll('[data-workspace-link]').forEach(link => {
        link.classList.toggle('d-none', !role);
        if (role) link.href = cmsRoleHome(role);
    });
    document.querySelectorAll('.cms-hero-actions').forEach(actions => {
        actions.classList.toggle('d-none', Boolean(role));
    });
    document.querySelectorAll('[data-dashboard-link]').forEach(link => {
        if (role) {
            link.href = cmsRoleHome(role);
            link.innerHTML = '<i class="fa fa-angle-right"></i>My Workspace';
        }
    });
    document.querySelectorAll('[data-get-started]').forEach(link => {
        if (role) {
            link.href = cmsRoleHome(role);
            link.innerHTML = 'My Workspace<i class="fa fa-arrow-right ml-2"></i>';
        }
    });

    window.addEventListener('storage', event => {
        if (event.key !== cmsProfilesKey || !role) return;
        const email = sessionStorage.getItem(cmsEmailKey) || '';
        const displayName = cmsResolveDisplayName(role, email);
        sessionStorage.setItem(cmsNameKey, displayName);
        cmsUpdateAccountDisplayName(displayName, role);
    });

    const previewPages = [
        'client.html', 'client-order.html', 'client-orders.html',
        'courier.html', 'courier-route.html', 'courier-vehicles.html',
        'staff.html', 'staff-approvals.html', 'staff-notifications.html',
        'profile.html'
    ];
    if (previewPages.includes(page) || page === 'admin.html') {
        const hero = document.querySelector('.cms-page-hero .container');
        if (hero) {
            const notices = {
                'admin.html': 'Account, order, route and payment summaries and pricing are loaded from the database.',
                'client-order.html': 'New orders and order history are stored in the database; courier workflow remains in preview mode.',
                'client-orders.html': 'Your orders and payment statuses are loaded from the database; courier workflow remains in preview mode.',
                'client.html': 'Your order and payment summary is loaded from the database.',
                'courier.html': 'Your assigned routes, vehicles and delivery history are loaded from the database. Active route progress is backend-confirmed.',
                'courier-route.html': 'Route progress is loaded from the backend. Confirm deliveries with a photo or digital signature e-POD.',
                'courier-vehicles.html': 'Your vehicles are loaded and updated through the database; changed details are submitted for Staff review.',
                'staff.html': 'Courier applications, vehicle reviews and document alerts are loaded from the database.',
                'staff-approvals.html': 'Courier applications and vehicle decisions are loaded and saved through the Staff API.',
                'profile.html': 'Personal details are saved to the database. Couriers can manage their starting location and driving licence details; sign-in email and account role cannot be changed here.'
            };
            const notice = document.createElement('p');
            notice.className = 'cms-demo-notice';
            notice.textContent = notices[page] ||
                'Preview mode: this page uses sample data and is not connected to the backend.';
            hero.appendChild(notice);
        }
    }

    return true;
}

let cmsApprovedCourierVehicles = [];
let cmsDatabaseCourierData = null;
let cmsSelectedDatabaseVehicleId = null;
const cmsCourierCompletedOrderMapData = new Map();
const cmsCourierCompletedOrderMaps = new Map();

function cmsFormatCourierWeight(weight) {
    return Number(weight.toFixed(2)).toLocaleString('en-US');
}

function cmsFormatCourierVolume(volume) {
    return Number(volume.toFixed(2)).toLocaleString('en-US');
}

// Return an order's visible status label and matching dashboard badge style.
function cmsCourierOrderBadge(status) {
    const labels = {
        pending: 'Pending',
        initiated: 'Initiated',
        'in-progress': 'In Progress',
        completed: 'Completed',
        cancelled: 'Cancelled',
        rto_hold: 'On hold (RTO)',
        returned: 'Returned'
    };
    const styles = {
        pending: 'cms-badge-warning',
        initiated: 'cms-badge-warning',
        'in-progress': 'cms-badge-info',
        completed: 'cms-badge-success',
        cancelled: 'cms-badge-danger',
        rto_hold: 'cms-badge-danger',
        returned: 'cms-badge-warning'
    };
    const badge = document.createElement('span');
    badge.className = 'cms-badge ' + (styles[status] || 'cms-badge-warning');
    badge.textContent = labels[status] || status;
    return badge;
}

function cmsFormatCourierCompletionDateTime(value) {
    if (typeof value !== 'string' || value === '') return 'Time unavailable';
    const parsedDate = new Date(value.replace(' ', 'T'));
    if (Number.isNaN(parsedDate.getTime())) return 'Time unavailable';
    return parsedDate.toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false
    });
}

// Render completed-order history with expandable product, proof, and location details.
function cmsRenderDatabaseCourierCompletedOrders(orders) {
    const completedList = document.getElementById('courierCompletedOrders');
    if (!completedList) return;

    cmsCourierCompletedOrderMapData.clear();
    cmsCourierCompletedOrderMaps.forEach(map => map.remove());
    cmsCourierCompletedOrderMaps.clear();
    completedList.replaceChildren();
    if (!orders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No completed deliveries yet.';
        completedList.appendChild(empty);
        return;
    }

    orders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between align-items-center';
        const reference = document.createElement('strong');
        reference.textContent = '#' + order.id;
        header.append(reference, cmsCourierOrderBadge('completed'));

        const detail = document.createElement('small');
        detail.className = 'd-block mt-2';
        const productLabel = order.product_count === 1 ? 'product' : 'products';
        detail.textContent = 'Origin: ' + order.origin + ' · Destination: ' +
            order.destination + ' · Completed ' +
            cmsFormatCourierCompletionDateTime(order.completed_at) + ' · ' +
            order.product_count + ' ' + productLabel;
        card.append(header, detail);

        const disclosureId = 'courier-completed-details-' + order.id;
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'btn btn-sm btn-outline-dark d-block w-100 mt-3';
        toggle.dataset.courierCompletedDetailsToggle = disclosureId;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', disclosureId);
        toggle.textContent = 'View details';

        const panel = document.createElement('div');
        panel.id = disclosureId;
        panel.dataset.courierCompletedDetailsPanel = disclosureId;
        panel.className = 'd-none mt-3';

        const metadata = document.createElement('div');
        metadata.className = 'cms-meta-grid';
        const metadataItems = [
            ['Order weight', Number(order.weight_kg).toFixed(3) + ' kg'],
            ['Order volume', Number(order.volume_m3).toFixed(3) + ' m³'],
            ['Route', 'Route #' + order.route.id + ' · ' + order.route.status +
                ' · Started ' + cmsFormatCourierCompletionDateTime(order.route.created_at)],
            ['Vehicle', order.vehicle
                ? order.vehicle.model +
                    (order.vehicle.license_plate ? ' · ' + order.vehicle.license_plate : '') +
                    (order.vehicle.type_name ? ' · ' + order.vehicle.type_name : '')
                : 'Not available'],
            ['Proof of delivery', order.proof_type
                ? (order.proof_type === 'photo' ? 'Photo' : 'Signature') +
                    ' · Submitted ' +
                    cmsFormatCourierCompletionDateTime(order.proof_submitted_at)
                : 'Not recorded']
        ];
        metadataItems.forEach(([label, value]) => {
            const item = document.createElement('div');
            const itemLabel = document.createElement('span');
            itemLabel.className = 'cms-meta-label';
            itemLabel.textContent = label;
            const itemValue = document.createElement('span');
            itemValue.className = 'cms-meta-value';
            itemValue.textContent = value;
            item.append(itemLabel, itemValue);
            metadata.appendChild(item);
        });

        const productHeading = document.createElement('h6');
        productHeading.className = 'mt-3 mb-2';
        productHeading.textContent = 'Delivered products';
        const proofContent = document.createElement('div');
        if (order.proof_type) {
            const proofHeading = document.createElement('h6');
            proofHeading.className = 'mt-3 mb-2';
            proofHeading.textContent = 'Saved proof of delivery';
            const proofUrl = 'api/courier/proof.php?order_id=' + encodeURIComponent(order.id);
            const proofImage = document.createElement('img');
            proofImage.className = 'cms-epod-preview mb-2';
            proofImage.src = proofUrl;
            proofImage.alt = (order.proof_type === 'photo' ? 'Photo' : 'Signature') +
                ' proof of delivery for order ' + order.id;
            proofImage.loading = 'lazy';
            proofImage.decoding = 'async';
            const proofLink = document.createElement('a');
            proofLink.href = proofUrl;
            proofLink.target = '_blank';
            proofLink.rel = 'noopener';
            proofLink.textContent = 'Open proof in a new tab';
            proofContent.append(proofHeading, proofImage, proofLink);
        }
        const mapId = 'courier-completed-map-' + order.id;
        const map = document.createElement('div');
        map.id = mapId;
        map.className = 'cms-map cms-map-sm mt-3';
        map.setAttribute('role', 'img');
        map.setAttribute('aria-label', 'Map showing the origin and destination for order ' + order.id);
        panel.append(metadata, productHeading, cmsBuildProductTable(order.products), proofContent, map);
        cmsCourierCompletedOrderMapData.set(disclosureId, {
            mapId,
            points: [
                {
                    coords: [order.origin_lat, order.origin_long],
                    label: 'Origin · ' + order.origin
                },
                {
                    coords: [order.destination_lat, order.destination_long],
                    label: 'Destination · ' + order.destination
                }
            ]
        });
        card.append(toggle, panel);
        completedList.appendChild(card);
    });
}

// Expand one completed order and create its location map only when first opened.
function cmsToggleCourierCompletedDetails(container, button) {
    const panel = [...container.querySelectorAll('[data-courier-completed-details-panel]')]
        .find(item => item.dataset.courierCompletedDetailsPanel ===
            button.dataset.courierCompletedDetailsToggle);
    if (!panel) return;

    const expanded = panel.classList.toggle('d-none') === false;
    button.setAttribute('aria-expanded', String(expanded));
    button.textContent = expanded ? 'Hide details' : 'View details';
    if (!expanded) return;

    const mapData = cmsCourierCompletedOrderMapData.get(panel.id);
    if (!mapData) return;
    if (!cmsCourierCompletedOrderMaps.has(mapData.mapId)) {
        const map = cmsCreateMap(mapData.mapId, mapData.points, {zoom: 14});
        if (map) cmsCourierCompletedOrderMaps.set(mapData.mapId, map);
    }
    requestAnimationFrame(() => {
        cmsCourierCompletedOrderMaps.get(mapData.mapId)?.invalidateSize({pan:false});
    });
}

// Render route state, routed orders, pending assignments, summary counts, and completed history.
function cmsRenderDatabaseCourierRoute(result) {
    if (!result) return;
    cmsRenderDatabaseCourierCompletedOrders(result.completed_orders || []);
    const route = result.route;
    const routeOrders = Array.isArray(result.route_orders) ? result.route_orders : [];
    const routeTitle = document.getElementById('courierRouteTitle');
    const routeReference = document.getElementById('courierRouteReference');
    const routeStatus = document.getElementById('courierRouteStatus');
    const routeDetails = document.getElementById('courierRouteDetails');
    const noRouteMessage = document.getElementById('courierNoRouteMessage');
    const routeReferences = document.getElementById('courierRouteOrderReferences');
    const routeRule = document.getElementById('courierRouteRule');
    const routeVehicle = document.getElementById('courierRouteVehicle');
    const routeVehicleType = document.getElementById('courierRouteVehicleType');
    const capacityNotice = document.getElementById('courierRouteCapacityNotice');
    const createRouteButton = document.getElementById('createCourierRoute');
    const startRouteButton = document.getElementById('startCourierRoute');
    const previewList = document.getElementById('courierRouteOrders');

    routeVehicle.replaceChildren(...(result.approved_vehicles || []).map(vehicle => {
        const option = document.createElement('option');
        option.value = String(vehicle.vehicle_id);
        option.textContent = cmsVehicleDisplayLabel(vehicle);
        return option;
    }));
    const assignedVehicleId = route?.vehicle?.vehicle_id;
    const selectedVehicleId = assignedVehicleId !== undefined && assignedVehicleId !== null
        ? String(assignedVehicleId)
        : String(cmsSelectedDatabaseVehicleId || result.vehicle?.vehicle_id || '');
    if ([...routeVehicle.options].some(option => option.value === selectedVehicleId)) {
        routeVehicle.value = selectedVehicleId;
    }

    if (!route) {
        const selectedVehicle = (result.approved_vehicles || []).find(vehicle =>
            String(vehicle.vehicle_id) === String(routeVehicle.value)
        );
        routeTitle.textContent = 'No route in preparation';
        routeReference.textContent = 'No database route is currently open';
        routeStatus.classList.add('d-none');
        routeDetails.classList.remove('d-none');
        noRouteMessage.classList.remove('d-none');
        noRouteMessage.textContent = 'There is no open route assigned to this Courier.';
        routeVehicle.disabled = (result.approved_vehicles || []).length === 0;
        routeVehicleType.textContent = selectedVehicle?.type_name || 'No approved vehicle';
        capacityNotice.className = 'cms-alert mt-3 mb-0 cms-alert-info';
        capacityNotice.textContent = selectedVehicle
            ? 'Selected vehicle capacity: ' + Number(selectedVehicle.max_weight_kg).toFixed(3) +
                ' kg / ' + Number(selectedVehicle.max_vol_m3).toFixed(3) + ' m³. ' +
                'A planning route will be created by the backend when orders are assigned.'
            : 'Register and obtain approval for a vehicle before assigning orders.';
        createRouteButton.classList.add('d-none');
        startRouteButton.classList.add('d-none');
        previewList.replaceChildren();
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No orders are associated with a real route.';
        previewList.appendChild(empty);
        return;
    }

    const vehicle = route.vehicle;
    routeTitle.textContent = route.status === 'planning' ? 'Route in preparation' : 'Route in progress';
    routeReference.textContent = 'Route #' + route.route_id;
    routeStatus.textContent = route.status === 'planning' ? 'Planning' : 'Active';
    routeStatus.className = 'cms-badge ' + (route.status === 'planning'
        ? 'cms-badge-warning'
        : 'cms-badge-info');
    routeStatus.classList.remove('d-none');
    routeDetails.classList.remove('d-none');
    noRouteMessage.classList.add('d-none');
    routeReferences.textContent = routeOrders.length
        ? routeOrders.map(order => '#' + order.order_id).join(' · ')
        : 'No orders yet';
    routeRule.textContent = route.status === 'planning'
        ? 'Orders can still be added or removed'
        : 'Membership is locked during execution';
    routeVehicle.value = vehicle ? String(vehicle.vehicle_id) : '';
    routeVehicle.disabled = route.status !== 'planning';
    routeVehicleType.textContent = vehicle?.type_name || 'Not available';

    const usedWeight = Number(route.weight_kg || 0);
    const usedVolume = Number(route.volume_m3 || 0);
    const maxWeight = Number(vehicle?.max_weight_kg || 0);
    const maxVolume = Number(vehicle?.max_vol_m3 || 0);
    const remainingWeight = Math.max(0, maxWeight - usedWeight);
    const remainingVolume = Math.max(0, maxVolume - usedVolume);
    const exceeded = usedWeight > maxWeight || usedVolume > maxVolume;
    capacityNotice.className = 'cms-alert mt-3 mb-0 ' +
        (exceeded ? 'cms-alert-danger' : 'cms-alert-success');
    capacityNotice.textContent = (exceeded ? 'Vehicle capacity exceeded. ' : 'Vehicle capacity is sufficient. ') +
        usedWeight.toFixed(3) + '/' + maxWeight.toFixed(3) + ' kg; ' +
        usedVolume.toFixed(3) + '/' + maxVolume.toFixed(3) + ' m³. ' +
        'Remaining: ' + remainingWeight.toFixed(3) + ' kg / ' +
        remainingVolume.toFixed(3) + ' m³.';

    startRouteButton.classList.toggle('d-none', route.status !== 'planning' || route.can_start !== true);
    startRouteButton.disabled = route.status !== 'planning' || route.can_start !== true;
    createRouteButton.classList.add('d-none');
    const viewRouteLink = document.getElementById('courierViewRouteLink');
    viewRouteLink?.classList.remove('d-none');
    if (route.status === 'planning' && route.start_block_reason) {
        capacityNotice.textContent += ' Start blocked: ' + route.start_block_reason;
    }

    previewList.replaceChildren();
    if (!routeOrders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No orders are associated with this route.';
        previewList.appendChild(empty);
    } else {
        routeOrders.forEach(order => {
            const card = document.createElement('div');
            card.className = 'cms-order-card mb-3';
            const header = document.createElement('strong');
            header.textContent = '#' + order.order_id;
            card.appendChild(header);
            const detail = document.createElement('small');
            detail.className = 'd-block mt-1';
            detail.textContent = Number(order.weight_kg).toFixed(3) + ' kg · ' +
                Number(order.volume_m3).toFixed(3) + ' m³ · ' + order.status;
            card.appendChild(detail);
            if (route.status === 'planning') {
                const removeButton = document.createElement('button');
                removeButton.type = 'button';
                removeButton.className = 'btn btn-sm btn-outline-danger mt-2';
                removeButton.dataset.removeDatabaseRouteOrder = String(order.order_id);
                removeButton.textContent = 'Remove from route';
                card.appendChild(removeButton);
            }
            previewList.appendChild(card);
        });
    }
}

function cmsRenderCourierDashboard() {
    if (!cmsDatabaseCourierData) return;
    cmsRenderDatabaseCourierRoute(cmsDatabaseCourierData);
}

// Bind database-backed route and order controls on the Courier dashboard.
function cmsInitCourierDashboard() {
    if (!document.getElementById('courierRouteOrders')) return;
    const routeOrderList = document.getElementById('courierRouteOrders');
    const routeVehicle = document.getElementById('courierRouteVehicle');
    document.getElementById('courierCompletedOrders')?.addEventListener('click', event => {
        const detailsToggle = event.target.closest('[data-courier-completed-details-toggle]');
        if (detailsToggle) {
            cmsToggleCourierCompletedDetails(event.currentTarget, detailsToggle);
            return;
        }
        const productToggle = event.target.closest('[data-courier-product-toggle]');
        if (productToggle) cmsToggleCourierProductDisclosure(event.currentTarget, productToggle);
    });

    const createRouteButton = document.getElementById('createCourierRoute');
    const startRouteButton = document.getElementById('startCourierRoute');
    const viewRouteLink = document.getElementById('courierViewRouteLink');
    createRouteButton?.classList.add('d-none');
    startRouteButton?.classList.add('d-none');
    if (startRouteButton) startRouteButton.disabled = true;
    viewRouteLink?.classList.add('d-none');

    routeOrderList?.addEventListener('click', async event => {
        const button = event.target.closest('[data-remove-database-route-order]');
        if (!button || !cmsDatabaseCourierData?.route) return;
        button.disabled = true;
        try {
            await cmsAuthRequest('api/courier/orders.php', 'POST', {
                action: 'remove_route_order',
                route_id: cmsDatabaseCourierData.route.route_id,
                order_id: Number(button.dataset.removeDatabaseRouteOrder)
            });
            cmsToast('Order #' + button.dataset.removeDatabaseRouteOrder +
                ' removed from the planning route.');
            await cmsRefreshCourierAvailableOrders();
        } catch (error) {
            console.error('Could not remove the route order.', error);
            cmsToast(error.message || 'Could not remove the order.');
            button.disabled = false;
        }
    });

    startRouteButton?.addEventListener('click', async event => {
        const route = cmsDatabaseCourierData?.route;
        if (!route || route.status !== 'planning' || route.can_start !== true) return;
        event.currentTarget.disabled = true;
        try {
            await cmsAuthRequest('api/courier/route-lifecycle.php', 'POST', {
                action: 'start_route',
                route_id: Number(route.route_id)
            });
            cmsToast('Route #' + route.route_id + ' started.');
            await cmsRefreshCourierAvailableOrders();
        } catch (error) {
            console.error('Could not start the route.', error);
            cmsToast(error.message || 'Could not start the route.');
            event.currentTarget.disabled = false;
        }
    });

    routeVehicle?.addEventListener('change', async () => {
        const selectedVehicleId = Number(routeVehicle.value);
        const vehicle = cmsApprovedCourierVehicles.find(item =>
            Number(item.vehicle_id) === selectedVehicleId
        );
        if (!vehicle) {
            cmsToast('Select an approved vehicle belonging to your account.');
            cmsRenderCourierDashboard();
            return;
        }

        const route = cmsDatabaseCourierData?.route;
        if (!route) {
            cmsSelectedDatabaseVehicleId = selectedVehicleId;
            cmsRenderDatabaseCourierRoute(cmsDatabaseCourierData);
            return;
        }
        if (route.status !== 'planning') {
            cmsToast('The vehicle cannot be changed after route execution starts.');
            cmsRenderCourierDashboard();
            return;
        }

        try {
            await cmsAuthRequest('api/courier/orders.php', 'POST', {
                action: 'set_route_vehicle',
                route_id: Number(route.route_id),
                vehicle_id: selectedVehicleId
            });
            cmsSelectedDatabaseVehicleId = selectedVehicleId;
            await cmsRefreshCourierAvailableOrders();
            cmsToast('Route vehicle updated to ' + cmsVehicleDisplayLabel(vehicle) + '.');
        } catch (error) {
            console.error('Could not update the route vehicle.', error);
            cmsToast(error.message || 'Could not update the route vehicle.');
            cmsRenderCourierDashboard();
        }
    });
}

// Update required fields and document guidance to match the selected vehicle type.
function cmsSetVehicleRequirements(form, typeName) {
    const isBike = typeName === 'Bike';
    const requiresVehicleDetails = typeName !== '' && !isBike;
    const licensePlateField = form.querySelector('[data-vehicle-license-plate-field]');
    const licensePlateInput = form.elements.license_plate;
    if (licensePlateField) {
        licensePlateField.hidden = !requiresVehicleDetails;
        licensePlateField.classList.toggle('d-none', !requiresVehicleDetails);
    }
    if (licensePlateInput) {
        licensePlateInput.required = requiresVehicleDetails;
        if (!requiresVehicleDetails) {
            licensePlateInput.value = '';
            licensePlateInput.classList.remove('is-invalid', 'is-valid');
        }
    }

    const requiresDocuments = typeName !== '' && typeName !== 'Bike';
    form.querySelectorAll('[data-vehicle-document-field]').forEach(field => {
        field.hidden = !requiresDocuments;
        field.classList.toggle('d-none', !requiresDocuments);
    });
    form.querySelectorAll('[data-required-for-motorized]').forEach(input => {
        input.required = requiresDocuments;
        if (!requiresDocuments) {
            input.value = '';
            input.classList.remove('is-invalid', 'is-valid');
        }
    });

    if (!requiresDocuments) {
        form.querySelectorAll('[data-vehicle-document-field] input[type="file"]').forEach(input => {
            input.value = '';
            input.classList.remove('is-invalid', 'is-valid');
        });
    }

    const note = form.querySelector('[data-vehicle-document-note]');
    if (note) {
        note.textContent = !typeName
            ? 'Select a vehicle type to see its document requirements.'
            : isBike
                ? 'Bikes do not require a license plate, insurance or inspection.'
                : 'Motorized vehicles require a valid license plate and both insurance and inspection documents; Staff approval is required.';
        if (form.id === 'vehicleDocumentsForm') {
            note.textContent += ' Any changed field or document returns the vehicle to Staff review.';
        }
    }
}

function cmsVehicleDisplayLabel(vehicle) {
    const identifier = vehicle.license_plate ||
        (vehicle.type_name === 'Bike'
            ? 'Bike #' + vehicle.vehicle_id
            : 'Vehicle #' + vehicle.vehicle_id);
    return identifier + ' · ' + (vehicle.model || 'Unknown model');
}

// Load the Courier's vehicles and configure registration and document-edit controls.
async function cmsLoadCourierVehiclesPage() {
    const form = document.getElementById('vehicleForm');
    const updateForm = document.getElementById('vehicleDocumentsForm');
    const tableBody = document.getElementById('courierVehiclesTableBody');
    if (!form || !tableBody) return;

    try {
        const result = await cmsAuthRequest('api/courier/vehicles.php', 'GET');
        if (!Array.isArray(result.vehicles) || !Array.isArray(result.vehicle_types)) {
            throw new Error('The server returned an invalid vehicle list.');
        }

        tableBody.replaceChildren();
        if (!result.vehicles.length) {
            const row = document.createElement('tr');
            const cell = document.createElement('td');
            cell.colSpan = 12;
            cell.className = 'text-muted';
            cell.textContent = 'No vehicles registered yet.';
            row.appendChild(cell);
            tableBody.appendChild(row);
        } else {
            result.vehicles.forEach(vehicle => {
                const row = document.createElement('tr');
                const status = String(vehicle.approval_status).toLowerCase();
                const statusClass = status === 'approved' && vehicle.documents_eligible
                    ? 'cms-badge-success'
                    : status === 'rejected'
                        ? 'cms-badge-danger'
                        : 'cms-badge-warning';
                const statusLabel = status === 'approved' && !vehicle.documents_eligible
                    ? 'Documents invalid'
                    : status.charAt(0).toUpperCase() + status.slice(1);
                const formatDate = value => value
                    ? new Date(String(value).replace(' ', 'T')).toLocaleDateString('en-GB', {
                        day: '2-digit', month: 'short', year: 'numeric'
                    })
                    : 'Not provided';
                const appendDocumentCell = (documentStatus, expiryDate) => {
                    const cell = document.createElement('td');
                    const labels = {
                        valid: ['Valid', 'cms-badge-success'],
                        expiring: ['Expiring soon', 'cms-badge-warning'],
                        expired: ['Expired', 'cms-badge-danger'],
                        missing: ['Missing', 'cms-badge-danger'],
                        invalid: ['Invalid file', 'cms-badge-danger'],
                        not_required: ['Not required', 'cms-badge-success']
                    };
                    const [label, badgeClass] = labels[documentStatus] || labels.invalid;
                    const badge = document.createElement('span');
                    badge.className = 'cms-badge ' + badgeClass;
                    badge.textContent = label;
                    cell.appendChild(badge);
                    if (documentStatus !== 'not_required') {
                        cell.appendChild(document.createElement('br'));
                        const details = document.createElement('small');
                        details.className = 'text-muted';
                        details.textContent = formatDate(expiryDate);
                        cell.appendChild(details);
                    }
                    return cell;
                };
                [
                    vehicle.license_plate ||
                        (vehicle.type_name === 'Bike' ? 'Not required' : '—'),
                    vehicle.model,
                    vehicle.type_name,
                    Number(vehicle.max_weight_kg).toFixed(3) + ' kg',
                    Number(vehicle.max_vol_m3).toFixed(3) + ' m³'
                ].forEach(value => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    row.appendChild(cell);
                });
                row.appendChild(appendDocumentCell(
                    vehicle.insurance_document_status,
                    vehicle.insurance_expiry_date
                ));
                const insuranceFile = document.createElement('td');
                insuranceFile.textContent = vehicle.insurance_document_status === 'not_required'
                    ? 'Not required'
                    : ['valid', 'expiring', 'expired'].includes(vehicle.insurance_document_status)
                        ? 'Document on file'
                        : 'Unavailable';
                row.appendChild(insuranceFile);
                row.appendChild(appendDocumentCell(
                    vehicle.inspection_document_status,
                    vehicle.inspection_expiry_date
                ));
                const inspectionFile = document.createElement('td');
                inspectionFile.textContent = vehicle.inspection_document_status === 'not_required'
                    ? 'Not required'
                    : ['valid', 'expiring', 'expired'].includes(vehicle.inspection_document_status)
                        ? 'Document on file'
                        : 'Unavailable';
                row.appendChild(inspectionFile);
                const statusCell = document.createElement('td');
                const badge = document.createElement('span');
                badge.className = 'cms-badge ' + statusClass;
                badge.textContent = statusLabel;
                statusCell.appendChild(badge);
                const drivingEligibility = document.createElement('span');
                drivingEligibility.className = 'cms-badge ml-1 ' +
                    (vehicle.driving_licence_eligible ? 'cms-badge-success' : 'cms-badge-danger');
                drivingEligibility.textContent = vehicle.driving_licence_eligible
                    ? 'Eligible to drive'
                    : 'Licence restriction';
                statusCell.appendChild(drivingEligibility);
                if (!vehicle.driving_licence_eligible && vehicle.driving_licence_ineligibility_reason) {
                    const reason = document.createElement('small');
                    reason.className = 'd-block text-danger mt-1';
                    reason.textContent = vehicle.driving_licence_ineligibility_reason;
                    statusCell.appendChild(reason);
                }
                row.appendChild(statusCell);
                const updatedCell = document.createElement('td');
                updatedCell.textContent = formatDate(vehicle.documents_updated_at);
                row.appendChild(updatedCell);
                const actionsCell = document.createElement('td');
                const editButton = document.createElement('button');
                editButton.type = 'button';
                editButton.className = 'btn btn-sm btn-outline-primary';
                editButton.textContent = 'Edit';
                editButton.setAttribute('aria-label', 'Edit vehicle ' + cmsVehicleDisplayLabel(vehicle));
                editButton.addEventListener('click', () => {
                    if (!updateForm) return;
                    const select = updateForm.elements.vehicle_id;
                    select.value = String(vehicle.vehicle_id);
                    select.dispatchEvent(new Event('change'));
                    updateForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    updateForm.elements.license_plate.focus({ preventScroll: true });
                });
                actionsCell.appendChild(editButton);
                row.appendChild(actionsCell);
                tableBody.appendChild(row);
            });
        }

        [document.getElementById('vehicleLicenceEligibilityNotice'),
            document.getElementById('vehicleEditLicenceEligibilityNotice')]
            .filter(Boolean)
            .forEach(notice => {
                if (typeof result.eligibility_notice === 'string' && result.eligibility_notice !== '') {
                    notice.textContent = result.eligibility_notice;
                    notice.classList.remove('d-none');
                } else {
                    notice.textContent = '';
                    notice.classList.add('d-none');
                }
            });

        const typeSelect = form.elements.type_id;
        typeSelect.disabled = false;
        typeSelect.replaceChildren();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select vehicle type';
        typeSelect.appendChild(placeholder);
        result.vehicle_types.filter(type => type.eligible).forEach(type => {
            const option = document.createElement('option');
            option.value = String(type.type_id);
            option.textContent = type.type_name;
            option.dataset.maxWeight = String(type.max_weight_kg);
            option.dataset.maxVolume = String(type.max_vol_m3);
            typeSelect.appendChild(option);
        });

        typeSelect.onchange = () => {
            const selected = typeSelect.options[typeSelect.selectedIndex];
            form.elements.max_weight_kg.value = selected?.dataset.maxWeight || '';
            form.elements.max_vol_m3.value = selected?.dataset.maxVolume || '';
            cmsSetVehicleRequirements(
                form,
                selected?.value ? selected.textContent.trim() : ''
            );
        };
        cmsSetVehicleRequirements(form, '');

        if (updateForm) {
            const vehicleSelect = updateForm.elements.vehicle_id;
            const editTypeSelect = updateForm.elements.type_id;
            const previousVehicleId = vehicleSelect.value;
            editTypeSelect.onchange = () => {
                const selected = editTypeSelect.options[editTypeSelect.selectedIndex];
                updateForm.elements.max_weight_kg.value = selected?.dataset.maxWeight || '';
                updateForm.elements.max_vol_m3.value = selected?.dataset.maxVolume || '';
                cmsSetVehicleRequirements(
                    updateForm,
                    selected?.value ? selected.textContent.split(' (')[0].trim() : ''
                );
            };
            cmsSetVehicleRequirements(updateForm, '');
            vehicleSelect.replaceChildren();
            const updatePlaceholder = document.createElement('option');
            updatePlaceholder.value = '';
            updatePlaceholder.textContent = result.vehicles.length ? 'Select a vehicle' : 'No vehicles registered';
            vehicleSelect.appendChild(updatePlaceholder);
            result.vehicles.forEach(vehicle => {
                const option = document.createElement('option');
                option.value = String(vehicle.vehicle_id);
                option.textContent = cmsVehicleDisplayLabel(vehicle);
                vehicleSelect.appendChild(option);
            });
            vehicleSelect.disabled = result.vehicles.length === 0;
            if (result.vehicles.some(vehicle => String(vehicle.vehicle_id) === previousVehicleId)) {
                vehicleSelect.value = previousVehicleId;
            }
            const fillEditForm = () => {
                const vehicle = result.vehicles.find(item =>
                    String(item.vehicle_id) === vehicleSelect.value
                );
                updateForm.elements.license_plate.value = vehicle?.license_plate || '';
                updateForm.elements.model.value = vehicle?.model || '';
                editTypeSelect.replaceChildren();
                const editTypePlaceholder = document.createElement('option');
                editTypePlaceholder.value = '';
                editTypePlaceholder.textContent = vehicle ? 'Select an eligible vehicle type' : 'Select a vehicle first';
                editTypeSelect.appendChild(editTypePlaceholder);
                result.vehicle_types.forEach(type => {
                    const isCurrentType = vehicle &&
                        Number(vehicle.type_id) === Number(type.type_id);
                    if (!type.eligible && !isCurrentType) return;
                    const option = document.createElement('option');
                    option.value = String(type.type_id);
                    option.textContent = type.eligible
                        ? type.type_name
                        : type.type_name + ' (not eligible for your driving licence)';
                    option.disabled = !type.eligible;
                    option.dataset.maxWeight = String(type.max_weight_kg);
                    option.dataset.maxVolume = String(type.max_vol_m3);
                    editTypeSelect.appendChild(option);
                });
                editTypeSelect.disabled = !vehicle ||
                    !result.vehicle_types.some(type => type.eligible);
                editTypeSelect.value = vehicle ? String(vehicle.type_id) : '';
                editTypeSelect.dispatchEvent(new Event('change'));
                updateForm.elements.insurance_expiry_date.value = vehicle?.insurance_expiry_date || '';
                updateForm.elements.inspection_expiry_date.value = vehicle?.inspection_expiry_date || '';
                updateForm.elements.insurance_document.value = '';
                updateForm.elements.inspection_document.value = '';
            };
            vehicleSelect.onchange = fillEditForm;
            fillEditForm();
        }
    } catch (error) {
        console.error('Could not load Courier vehicles.', error);
        tableBody.textContent = '';
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 12;
        cell.className = 'text-danger';
        cell.textContent = error.message || 'Could not load vehicles.';
        row.appendChild(cell);
        tableBody.appendChild(row);

        const typeSelect = form.elements.type_id;
        if (typeSelect) {
            typeSelect.replaceChildren();
            const unavailable = document.createElement('option');
            unavailable.value = '';
            unavailable.textContent = 'Vehicle types unavailable';
            unavailable.disabled = true;
            unavailable.selected = true;
            typeSelect.appendChild(unavailable);
            typeSelect.disabled = true;
            form.elements.max_weight_kg.value = '';
            form.elements.max_vol_m3.value = '';
        }
    }
}

// Submit a new vehicle and its documents, then reload the review status.
async function cmsSubmitCourierVehicle(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!cmsValidate(form)) return;

    const submitButton = form.querySelector('button[type="submit"]');
    if (submitButton) submitButton.disabled = true;
    try {
        const payload = new FormData();
        [
            'license_plate',
            'model',
            'type_id',
            'insurance_expiry_date',
            'inspection_expiry_date'
        ].forEach(name => {
            payload.append(name, form.elements[name].value.trim());
        });
        ['insurance_document', 'inspection_document'].forEach(name => {
            const file = form.elements[name].files[0];
            if (file) payload.append(name, file);
        });
        const result = await cmsAuthRequest('api/courier/vehicles.php', 'POST', payload);
        cmsToast(result.message || 'Vehicle submitted for review.');
        form.reset();
        cmsClearFormValidation(form);
        form.elements.max_weight_kg.value = '';
        form.elements.max_vol_m3.value = '';
        await cmsLoadCourierVehiclesPage();
    } catch (error) {
        console.error('Could not register the vehicle.', error);
        cmsToast(error.message || 'Could not register the vehicle.');
    } finally {
        if (submitButton) submitButton.disabled = false;
    }
}

// Submit edited vehicle details or replacement documents for Staff re-review.
async function cmsSubmitCourierVehicleDocuments(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!cmsValidate(form)) return;

    const submitButton = form.querySelector('button[type="submit"]');
    if (submitButton) submitButton.disabled = true;
    try {
        const payload = new FormData();
        [
            'vehicle_id',
            'license_plate',
            'model',
            'type_id',
            'insurance_expiry_date',
            'inspection_expiry_date'
        ].forEach(name => {
            payload.append(name, form.elements[name].value);
        });
        ['insurance_document', 'inspection_document'].forEach(name => {
            const file = form.elements[name].files[0];
            if (file) payload.append(name, file);
        });
        const result = await cmsAuthRequest('api/courier/vehicles.php', 'POST', payload);
        cmsToast(result.message || 'Updated documents submitted for review.');
        form.reset();
        cmsClearFormValidation(form);
        await cmsLoadCourierVehiclesPage();
    } catch (error) {
        console.error('Could not update vehicle documents.', error);
        cmsToast(error.message || 'Could not update vehicle documents.');
    } finally {
        if (submitButton) submitButton.disabled = false;
    }
}

// Refresh route, vehicle, and completed-order data while ignoring stale responses.
async function cmsRefreshCourierAvailableOrders() {
    if (!document.getElementById('courierRouteOrders')) return;
    const requestId = ++cmsCourierDashboardRequestId;
    const routeVehicle = document.getElementById('courierRouteVehicle');

    try {
        const result = await cmsAuthRequest('api/courier/orders.php', 'GET');
        if (requestId !== cmsCourierDashboardRequestId) return;
        const dashboard = result.dashboard;
        if (!Array.isArray(result.orders) || !Array.isArray(result.completed_orders) ||
            result.completed_orders.some(order =>
                !order || !Number.isSafeInteger(Number(order.id)) || Number(order.id) < 1 ||
                order.status !== 'completed' || typeof order.origin !== 'string' ||
                typeof order.destination !== 'string' ||
                ![
                    order.origin_lat,
                    order.origin_long,
                    order.destination_lat,
                    order.destination_long,
                    order.weight_kg,
                    order.volume_m3
                ].every(value => Number.isFinite(Number(value))) ||
                (order.completed_at !== null && typeof order.completed_at !== 'string') ||
                !Number.isInteger(order.product_count) || order.product_count < 0 ||
                !Array.isArray(order.products) || order.product_count !== order.products.length ||
                ![null, 'photo', 'signature'].includes(order.proof_type) ||
                (order.proof_submitted_at !== null &&
                    typeof order.proof_submitted_at !== 'string') ||
                !order.route || !Number.isSafeInteger(Number(order.route.id)) ||
                typeof order.route.status !== 'string' ||
                typeof order.route.created_at !== 'string' ||
                (order.vehicle !== null &&
                    (!order.vehicle || typeof order.vehicle.model !== 'string' ||
                        (order.vehicle.license_plate !== null &&
                            typeof order.vehicle.license_plate !== 'string') ||
                        (order.vehicle.type_name !== null &&
                            typeof order.vehicle.type_name !== 'string')))
            ) ||
            !dashboard || ![
                dashboard.open_routes,
                dashboard.orders_on_current_route,
                dashboard.approved_vehicles,
                dashboard.completed_deliveries
            ].every(value => Number.isInteger(value) && value >= 0)) {
            throw new Error('The server returned an invalid Courier order list.');
        }

        cmsApprovedCourierVehicles = Array.isArray(result.approved_vehicles)
            ? result.approved_vehicles
            : [];
        cmsDatabaseCourierData = result;
        cmsRenderCourierDashboard();

        document.getElementById('courierActiveRouteCount').textContent =
            String(dashboard.open_routes);
        document.getElementById('courierRouteOrderCount').textContent =
            String(dashboard.orders_on_current_route);
        document.getElementById('courierApprovedVehicleCount').textContent =
            String(dashboard.approved_vehicles);
        document.getElementById('courierCompletedOrderCount').textContent =
            String(dashboard.completed_deliveries);
        cmsLoadCourierRouteMap(
            'courierDashboardMap',
            result.current_route?.route_id || null,
            (result.route_orders || []).map(order => order.order_id),
            'courierDashboardRouteMapSummary',
            result.route_orders || [],
            result.current_route?.status || ''
        );
    } catch (error) {
        if (requestId !== cmsCourierDashboardRequestId) return;
        console.error('Could not load Courier orders.', error);
        cmsDatabaseCourierData = null;
        cmsApprovedCourierVehicles = [];
        cmsLoadCourierRouteMap(
            'courierDashboardMap',
            null,
            [],
            'courierDashboardRouteMapSummary'
        );
        const mapSummary = document.getElementById('courierDashboardRouteMapSummary');
        if (mapSummary) mapSummary.textContent = error.message || 'Could not load route information.';
        [
            'courierActiveRouteCount',
            'courierRouteOrderCount',
            'courierApprovedVehicleCount',
            'courierCompletedOrderCount'
        ].forEach(id => {
            document.getElementById(id).textContent = '—';
        });
        const routeTitle = document.getElementById('courierRouteTitle');
        const routeReference = document.getElementById('courierRouteReference');
        const routeStatus = document.getElementById('courierRouteStatus');
        const routeDetails = document.getElementById('courierRouteDetails');
        const noRouteMessage = document.getElementById('courierNoRouteMessage');
        const routeCapacity = document.getElementById('courierRouteCapacityNotice');
        const routeOrders = document.getElementById('courierRouteOrders');
        if (routeTitle) routeTitle.textContent = 'Route unavailable';
        if (routeReference) routeReference.textContent = 'Could not load route from database';
        routeStatus?.classList.add('d-none');
        routeDetails?.classList.add('d-none');
        if (noRouteMessage) {
            noRouteMessage.classList.remove('d-none');
            noRouteMessage.textContent = error.message || 'Could not load the route.';
        }
        routeCapacity?.classList.add('d-none');
        if (routeVehicle) {
            routeVehicle.disabled = true;
            routeVehicle.replaceChildren();
        }
        routeOrders?.replaceChildren();
        const completedList = document.getElementById('courierCompletedOrders');
        if (completedList) {
            completedList.replaceChildren();
            const historyError = document.createElement('p');
            historyError.className = 'text-danger mb-0';
            historyError.textContent = 'Could not load delivery history.';
            completedList.appendChild(historyError);
        }
    }
}

let cmsCourierProposalRequestId = 0;
let cmsCourierProposalActionPending = false;

// Disable expired offers and trigger one refresh so the server can advance dispatch.
function cmsUpdateCourierProposalCountdowns() {
    let refreshExpiredProposals = false;
    document.querySelectorAll('[data-courier-proposal-expiry]').forEach(card => {
        const expiresAt = Number(card.dataset.courierProposalExpiry) * 1000;
        const secondsRemaining = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
        const countdown = card.querySelector('[data-courier-proposal-countdown]');
        const buttons = card.querySelectorAll('[data-delivery-proposal-decision]');
        if (secondsRemaining === 0) {
            countdown.textContent = 'Expired — checking status...';
            buttons.forEach(button => {
                button.disabled = true;
            });
            if (card.dataset.expiryRefreshRequested !== 'true') {
                card.dataset.expiryRefreshRequested = 'true';
                refreshExpiredProposals = true;
            }
            return;
        }

        const minutes = Math.floor(secondsRemaining / 60);
        const seconds = secondsRemaining % 60;
        countdown.textContent = 'Time remaining: ' +
            String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
    });

    if (refreshExpiredProposals) {
        window.cmsCourierProposalExpiredNotice = true;
        const notice = document.getElementById('courierDeliveryProposalsNotice');
        if (notice) {
            notice.textContent = 'A proposal expired. Checking its server-side status and the next offer...';
        }
        void cmsRefreshCourierProposals();
    }
}

// Show unreserved orders that eligible Couriers can accept on a first-come basis.
function cmsRenderCourierGeneralAvailableOrders(orders) {
    const list = document.getElementById('courierGeneralAvailableOrders');
    const notice = document.getElementById('courierGeneralAvailableOrdersNotice');
    if (!list || !notice) return;

    list.replaceChildren();
    if (orders.length === 0) {
        notice.textContent = 'There are no generally available orders for your Courier account.';
        return;
    }

    notice.textContent = 'These orders have no response timer. The first eligible Courier to accept is assigned.';
    orders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const heading = document.createElement('strong');
        heading.textContent = 'Order #' + Number(order.order_id);
        const details = document.createElement('small');
        details.className = 'd-block mt-2';
        details.textContent = 'Pickup: ' + Number(order.origin_lat).toFixed(5) + ', ' +
            Number(order.origin_long).toFixed(5) + ' · Delivery: ' +
            Number(order.dest_lat).toFixed(5) + ', ' +
            Number(order.dest_long).toFixed(5) + ' · ' +
            Number(order.weight_kg).toFixed(3) + ' kg · ' +
            Number(order.volume_m3).toFixed(3) + ' m³ · ' +
            cmsFormatCurrency(order.total_price, 'EUR');
        const products = document.createElement('small');
        products.className = 'd-block';
        products.textContent = 'Products: ' + (order.product_descriptions || 'Not provided');
        const actions = document.createElement('div');
        actions.className = 'd-flex mt-3';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-primary';
        button.dataset.acceptGeneralOrder = String(order.order_id);
        button.textContent = 'Accept';
        actions.appendChild(button);
        card.append(heading, details, products, actions);
        list.appendChild(card);
    });
}

// Poll pending offers and public availability, validating payloads before rendering either list.
async function cmsRefreshCourierProposals() {
    const list = document.getElementById('courierDeliveryProposals');
    const notice = document.getElementById('courierDeliveryProposalsNotice');
    if (!list || !notice || cmsCourierProposalActionPending) return;
    const requestId = ++cmsCourierProposalRequestId;

    try {
        const result = await cmsAuthRequest('api/courier/delivery-proposals.php', 'GET');
        if (!Array.isArray(result.proposals) || result.proposals.some(proposal =>
            !proposal ||
            !Number.isSafeInteger(Number(proposal.proposal_id)) ||
            !Number.isSafeInteger(Number(proposal.order_id)) ||
            proposal.status !== 'pending' ||
            typeof proposal.expires_at !== 'string' ||
            !Number.isSafeInteger(Number(proposal.expires_at_epoch)) ||
            Number(proposal.expires_at_epoch) < 1
        ) || !Array.isArray(result.available_orders) || result.available_orders.some(order =>
            !order ||
            !Number.isSafeInteger(Number(order.order_id)) ||
            Number(order.order_id) < 1 ||
            ![
                order.origin_lat,
                order.origin_long,
                order.dest_lat,
                order.dest_long,
                order.weight_kg,
                order.volume_m3,
                order.total_price
            ].every(value => Number.isFinite(Number(value))) ||
            (order.product_descriptions !== null &&
                typeof order.product_descriptions !== 'string')
        )) {
            throw new Error('The server returned invalid dispatch availability data.');
        }
        if (requestId !== cmsCourierProposalRequestId) return;

        cmsRenderCourierGeneralAvailableOrders(result.available_orders);
        const currentProposalExpiries = Object.fromEntries(result.proposals.map(proposal => [
            String(proposal.proposal_id),
            Number(proposal.expires_at_epoch)
        ]));
        const previousProposalExpiries = window.cmsCourierProposalExpiries || {};
        const proposalExpiredSinceLastRefresh = Object.keys(previousProposalExpiries).some(
            proposalId => !Object.prototype.hasOwnProperty.call(currentProposalExpiries, proposalId) &&
                previousProposalExpiries[proposalId] * 1000 <= Date.now()
        );
        list.replaceChildren();
        const previousProposalExpired = window.cmsCourierProposalExpiredNotice === true ||
            proposalExpiredSinceLastRefresh;
        window.cmsCourierProposalExpiredNotice = previousProposalExpired &&
            result.proposals.length === 0;
        window.cmsCourierProposalExpiries = currentProposalExpiries;
        if (result.proposals.length === 0) {
            notice.textContent = previousProposalExpired
                ? 'The previous proposal expired. There are no pending delivery proposals for your account.'
                : 'There are no pending delivery proposals for your account.';
            return;
        }

        notice.textContent = previousProposalExpired
            ? 'The previous proposal expired. The server has refreshed the next eligible offer.'
            : 'Respond before the server-side expiry time; expired offers are reassigned automatically.';
        result.proposals.forEach(proposal => {
            const card = document.createElement('div');
            card.className = 'cms-order-card mb-3';
            card.dataset.courierProposalExpiry = String(Number(proposal.expires_at_epoch));
            const heading = document.createElement('strong');
            heading.textContent = 'Order #' + Number(proposal.order_id);
            const expiry = document.createElement('small');
            expiry.className = 'd-block mt-1';
            expiry.dataset.courierProposalCountdown = '';
            expiry.textContent = 'Expires at ' + proposal.expires_at;
            const details = document.createElement('small');
            details.className = 'd-block';
            details.textContent = 'Pickup: ' + Number(proposal.origin_lat).toFixed(5) + ', ' +
                Number(proposal.origin_long).toFixed(5) + ' · Delivery: ' +
                Number(proposal.dest_lat).toFixed(5) + ', ' +
                Number(proposal.dest_long).toFixed(5) + ' · ' +
                Number(proposal.weight_kg).toFixed(3) + ' kg · ' +
                Number(proposal.volume_m3).toFixed(3) + ' m³';
            const products = document.createElement('small');
            products.className = 'd-block';
            products.textContent = 'Products: ' + (proposal.product_descriptions || 'Not provided');
            const actions = document.createElement('div');
            actions.className = 'd-flex mt-3';
            ['accepted', 'rejected'].forEach(decision => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = decision === 'accepted'
                    ? 'btn btn-primary mr-2'
                    : 'btn btn-outline-danger';
                button.dataset.deliveryProposalDecision = decision;
                button.dataset.proposalId = String(proposal.proposal_id);
                button.textContent = decision === 'accepted' ? 'Accept' : 'Reject';
                actions.appendChild(button);
            });
            card.append(heading, expiry, details, products, actions);
            list.appendChild(card);
        });
        cmsUpdateCourierProposalCountdowns();
    } catch (error) {
        if (requestId !== cmsCourierProposalRequestId) return;
        console.error('Could not load delivery proposals.', error);
        notice.textContent = error.message || 'Could not load delivery proposals.';
        list.replaceChildren();
        const availableNotice = document.getElementById('courierGeneralAvailableOrdersNotice');
        const availableList = document.getElementById('courierGeneralAvailableOrders');
        if (availableNotice) availableNotice.textContent = 'Could not load generally available orders.';
        if (availableList) availableList.replaceChildren();
    }
}

// Start offer polling and delegate proposal and general-order decisions from their lists.
function cmsInitCourierAvailableOrders() {
    if (!document.getElementById('courierDeliveryProposals')) return;
    cmsRefreshCourierAvailableOrders();
    cmsRefreshCourierProposals();
    window.addEventListener('focus', cmsRefreshCourierAvailableOrders);
    window.addEventListener('focus', cmsRefreshCourierProposals);
    if (!window.cmsCourierProposalRefreshTimer) {
        window.cmsCourierProposalRefreshTimer = window.setInterval(
            cmsRefreshCourierProposals,
            5000
        );
    }
    if (!window.cmsCourierProposalCountdownTimer) {
        window.cmsCourierProposalCountdownTimer = window.setInterval(
            cmsUpdateCourierProposalCountdowns,
            1000
        );
    }
    document.getElementById('courierDeliveryProposals')?.addEventListener('click', async event => {
        const button = event.target.closest('[data-delivery-proposal-decision]');
        if (!button || cmsCourierProposalActionPending) return;
        const proposalCard = button.closest('[data-courier-proposal-expiry]');
        if (!proposalCard || Number(proposalCard.dataset.courierProposalExpiry) * 1000 <= Date.now()) {
            cmsUpdateCourierProposalCountdowns();
            return;
        }
        proposalCard.querySelectorAll('[data-delivery-proposal-decision]').forEach(actionButton => {
            actionButton.disabled = true;
        });
        cmsCourierProposalActionPending = true;
        ++cmsCourierProposalRequestId;
        let refreshProposals = false;
        try {
            const result = await cmsAuthRequest('api/courier/delivery-proposals.php', 'POST', {
                proposal_id: Number(button.dataset.proposalId),
                decision: button.dataset.deliveryProposalDecision
            });
            if (result.proposal.status === 'accepted') {
                const routeId = result.proposal.assignment?.route_id;
                cmsToast('Proposal accepted' + (routeId ? ' and assigned to route #' + routeId : '') + '.');
                await cmsRefreshCourierAvailableOrders();
                refreshProposals = true;
            } else {
                cmsToast(result.next_proposal
                    ? 'Proposal rejected. The next eligible Courier has been offered the order.'
                    : (result.available_to_all
                        ? 'Proposal rejected. The order is now in Available orders for eligible Couriers.'
                        : 'Proposal rejected. The order remains available for another dispatch attempt.'));
                refreshProposals = true;
            }
        } catch (error) {
            console.error('Could not respond to the delivery proposal.', error);
            cmsToast(error.message || 'Could not respond to the delivery proposal.');
            refreshProposals = error.status === 409 || error.status === 404;
            if (!refreshProposals) {
                proposalCard.querySelectorAll('[data-delivery-proposal-decision]').forEach(actionButton => {
                    actionButton.disabled = false;
                });
            }
        } finally {
            cmsCourierProposalActionPending = false;
        }
        if (refreshProposals) await cmsRefreshCourierProposals();
    });
    document.getElementById('courierGeneralAvailableOrders')?.addEventListener('click', async event => {
        const button = event.target.closest('[data-accept-general-order]');
        if (!button || cmsCourierProposalActionPending) return;
        button.disabled = true;
        cmsCourierProposalActionPending = true;
        ++cmsCourierProposalRequestId;
        let refreshOrders = false;
        try {
            const result = await cmsAuthRequest('api/courier/delivery-proposals.php', 'POST', {
                action: 'accept_available_order',
                order_id: Number(button.dataset.acceptGeneralOrder)
            });
            if (
                Number(result.order_id) !== Number(button.dataset.acceptGeneralOrder) ||
                !result.assignment ||
                !Number.isSafeInteger(Number(result.assignment.route_id))
            ) {
                throw new Error('The server returned an invalid order assignment.');
            }
            cmsToast('Order accepted and assigned to route #' + result.assignment.route_id + '.');
            await cmsRefreshCourierAvailableOrders();
            refreshOrders = true;
        } catch (error) {
            console.error('Could not accept the generally available order.', error);
            cmsToast(error.message || 'Could not accept the order.');
            refreshOrders = error.status === 409 || error.status === 404;
            if (!refreshOrders) button.disabled = false;
        } finally {
            cmsCourierProposalActionPending = false;
        }
        if (refreshOrders) await cmsRefreshCourierProposals();
    });
}

// Render route capacity and asynchronously combine its itinerary with persisted stop progress.
function cmsRenderCourierRoutePage(result, requestId) {
    const route = result.route;
    const routeOrders = Array.isArray(result.route_orders) ? result.route_orders : [];
    const title = document.getElementById('courierActiveRouteTitle');
    const stops = document.getElementById('courierRouteStops');
    const routeStatus = document.getElementById('courierActiveRouteStatus');
    const unavailable = document.getElementById('courierRouteUnavailable');
    const orderList = document.getElementById('courierRouteOrderList');
    const capacityNotice = document.getElementById('courierVehicleCapacityNotice');
    const approvalBadge = document.getElementById('courierAssignedVehicleApprovalStatus');

    orderList.replaceChildren();
    if (!route) {
        title.textContent = 'No open route';
        stops.textContent = 'No route stops to display.';
        routeStatus.classList.add('d-none');
        unavailable.textContent = 'There is no planning or active route associated with this Courier.';
        unavailable.classList.remove('d-none');
        document.getElementById('courierAssignedVehicleRegistration').textContent = '—';
        document.getElementById('courierAssignedVehicle').textContent = 'No vehicle assigned';
        document.getElementById('courierVehicleUsedWeight').textContent = '0.000';
        document.getElementById('courierVehicleMaxWeight').textContent = '—';
        document.getElementById('courierVehicleUsedVolume').textContent = '0.000';
        document.getElementById('courierVehicleMaxVolume').textContent = '—';
        document.getElementById('courierVehicleWeightCapacity').style.width = '0%';
        document.getElementById('courierVehicleVolumeCapacity').style.width = '0%';
        capacityNotice.className = 'cms-alert cms-alert-info mb-0';
        document.getElementById('courierVehicleCapacityTitle').textContent = 'No open route';
        document.getElementById('courierVehicleCapacityDetails').textContent =
            'Vehicle capacity is shown when a route is available.';
        approvalBadge.textContent = '—';
        approvalBadge.className = 'cms-badge cms-badge-muted';
        document.getElementById('courierRouteProgressPanel')?.classList.add('d-none');
        const epodPanel = document.getElementById('courierEpodPanel');
        if (epodPanel) {
            epodPanel.dataset.orderId = '';
            epodPanel.classList.add('d-none');
        }
        cmsClearDatabaseCourierProof();
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'There are no orders on an open route.';
        orderList.appendChild(empty);
        cmsLoadCourierRouteMap('courierRouteMap', null, [], 'courierRouteMapSummary');
        return;
    }

    title.textContent = 'Route #' + route.route_id;
    routeStatus.textContent = route.status === 'planning' ? 'Planning' : 'Active';
    routeStatus.className = 'cms-badge ' +
        (route.status === 'planning' ? 'cms-badge-warning' : 'cms-badge-info');
    routeStatus.classList.remove('d-none');
    unavailable.textContent = route.status === 'planning'
        ? 'Start this route from the Courier Dashboard before progressing its stops.'
        : 'Loading persisted route progress...';
    unavailable.classList.remove('d-none');

    const vehicle = route.vehicle;
    if (vehicle) {
        const vehicleRegistration = vehicle.license_plate ||
            (vehicle.type_name === 'Bike' ? 'Not required' : '—');
        document.getElementById('courierAssignedVehicleRegistration').textContent =
            vehicleRegistration;
        document.getElementById('courierAssignedVehicle').textContent =
            cmsVehicleDisplayLabel(vehicle);
        document.getElementById('courierVehicleMaxWeight').textContent =
            Number(vehicle.max_weight_kg || 0).toFixed(3);
        document.getElementById('courierVehicleMaxVolume').textContent =
            Number(vehicle.max_vol_m3 || 0).toFixed(3);
        approvalBadge.textContent = vehicle.approval_status || 'Assigned';
        approvalBadge.className = 'cms-badge ' +
            (vehicle.approval_status === 'approved' ? 'cms-badge-success' : 'cms-badge-info');
    }

    const usedWeight = Number(route.weight_kg || 0);
    const usedVolume = Number(route.volume_m3 || 0);
    const maxWeight = Number(vehicle?.max_weight_kg || 0);
    const maxVolume = Number(vehicle?.max_vol_m3 || 0);
    document.getElementById('courierVehicleUsedWeight').textContent = usedWeight.toFixed(3);
    document.getElementById('courierVehicleUsedVolume').textContent = usedVolume.toFixed(3);
    document.getElementById('courierVehicleWeightCapacity').style.width =
        maxWeight > 0 ? Math.min(100, usedWeight / maxWeight * 100) + '%' : '0%';
    document.getElementById('courierVehicleVolumeCapacity').style.width =
        maxVolume > 0 ? Math.min(100, usedVolume / maxVolume * 100) + '%' : '0%';
    const exceeded = usedWeight > maxWeight || usedVolume > maxVolume;
    capacityNotice.className = 'cms-alert mb-0 ' +
        (exceeded ? 'cms-alert-danger' : 'cms-alert-success');
    document.getElementById('courierVehicleCapacityTitle').textContent =
        exceeded ? 'Vehicle capacity exceeded' : 'Vehicle capacity is suitable';
    document.getElementById('courierVehicleCapacityDetails').textContent =
        'Route uses ' + usedWeight.toFixed(3) + ' of ' + maxWeight.toFixed(3) +
        ' kg and ' + usedVolume.toFixed(3) + ' of ' + maxVolume.toFixed(3) + ' m³.';

    orderList.replaceChildren();
    const loadingStops = document.createElement('p');
    loadingStops.className = 'text-muted mb-0';
    loadingStops.textContent = 'Loading route stops...';
    orderList.appendChild(loadingStops);

    const itineraryPromise = cmsLoadCourierRouteMap(
        'courierRouteMap',
        route.route_id,
        routeOrders.map(order => order.order_id),
        'courierRouteMapSummary',
        routeOrders,
        route.status
    );
    const progressPromise = route.status === 'active'
        ? cmsAuthRequest(
            'api/courier/route-lifecycle.php?route_id=' + encodeURIComponent(String(route.route_id)),
            'GET'
        ).catch(error => {
            console.error('Could not load persisted route progress.', error);
            return null;
        })
        : Promise.resolve(null);
    Promise.all([itineraryPromise, progressPromise]).then(([itinerary, progress]) => {
        if (requestId !== cmsCourierRoutePageRequestId) return;
        const payload = progress || itinerary;
        if (!payload) {
            stops.textContent = 'Road itinerary unavailable. See the map message for details.';
            return;
        }
        if (progress) cmsUpdateCourierRouteMapProgress('courierRouteMap', progress);
        stops.textContent = payload.stops.length
            ? payload.stops.map(stop =>
                (stop.type === 'pickup' ? 'Pickup' : 'Delivery') + ' #' + stop.order_id +
                ' — ' + cmsCourierStopStateLabel(stop)
            ).join(' → ')
            : 'No orders are associated with this route.';
        cmsRenderCourierRouteProgress(route, payload, routeOrders);
    });
}

// Derive stop controls and delivery-proof eligibility from the route's next persisted stop.
function cmsRenderCourierRouteProgress(route, payload, routeOrders = []) {
    const unavailable = document.getElementById('courierRouteUnavailable');
    const panel = document.getElementById('courierRouteProgressPanel');
    const completed = document.getElementById('courierRouteCompletedStops');
    const total = document.getElementById('courierRouteTotalStops');
    const progressBar = document.getElementById('courierRouteProgressBar');
    const nextStop = document.getElementById('courierNextStop');
    const confirmPickup = document.getElementById('courierConfirmPickup');
    const epodPanel = document.getElementById('courierEpodPanel');
    const finishRoute = document.getElementById('courierFinishRoute');
    if (!panel || !payload.progress || !epodPanel) return;

    completed.textContent = String(payload.progress.completed_stops);
    total.textContent = String(payload.progress.total_stops);
    const percent = payload.progress.total_stops
        ? Math.round(payload.progress.completed_stops / payload.progress.total_stops * 100)
        : 0;
    progressBar.style.width = percent + '%';

    const orderList = document.getElementById('courierRouteOrderList');
    orderList.replaceChildren();
    if (!payload.stops.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'This route has no stops.';
        orderList.appendChild(empty);
    }
    const ordersById = new Map((payload.orders || []).map(order => [
        Number(order.order_id),
        order
    ]));
    const routeOrdersById = new Map(routeOrders.map(order => [
        Number(order.order_id),
        order
    ]));
    const renderedReassignmentOrders = new Set();
    payload.stops.forEach(stop => {
        const item = document.createElement('div');
        item.className = 'cms-order-card mb-2';
        const heading = document.createElement('strong');
        heading.textContent = stop.sequence + '. ' +
            (stop.type === 'pickup' ? 'Pickup' : 'Delivery') + ' · Order #' + stop.order_id;
        const state = document.createElement('small');
        state.className = 'd-block mt-1';
        state.textContent = cmsCourierStopStateLabel(stop);
        item.append(heading, state);
        const order = ordersById.get(Number(stop.order_id));
        if (order) {
            const orderStatus = cmsCourierOrderBadge(
                order.status === 'in_progress' ? 'in-progress' : order.status
            );
            orderStatus.classList.add('mt-2');
            orderStatus.textContent = 'Order: ' + orderStatus.textContent;
            item.appendChild(orderStatus);
        }
        const routeOrder = routeOrdersById.get(Number(stop.order_id));
        if (
            routeOrder &&
            routeOrder.reassignment_required &&
            !renderedReassignmentOrders.has(Number(stop.order_id))
        ) {
            renderedReassignmentOrders.add(Number(stop.order_id));
            const warning = document.createElement('p');
            warning.className = 'cms-alert cms-alert-danger mt-2 mb-2';
            warning.textContent =
                'Vehicle capacity exceeded. Do not collect or deliver this order; keep it at the original pickup location for reassignment.';
            item.appendChild(warning);
            if (routeOrder.reassignment_ready) {
                const confirmationLabel = document.createElement('label');
                confirmationLabel.className = 'd-block small mb-2';
                const confirmation = document.createElement('input');
                confirmation.type = 'checkbox';
                confirmation.className = 'mr-2';
                confirmation.dataset.reassignmentLocationConfirmation = String(stop.order_id);
                confirmationLabel.append(
                    confirmation,
                    'I confirm the parcel is at its original pickup location (' +
                        Number(routeOrder.origin_lat).toFixed(6) + ', ' +
                        Number(routeOrder.origin_long).toFixed(6) + ').'
                );
                const release = document.createElement('button');
                release.type = 'button';
                release.className = 'btn btn-sm btn-warning';
                release.dataset.releaseReassignment = String(stop.order_id);
                release.dataset.routeId = String(route.route_id);
                release.textContent = 'Release order for reassignment';
                item.append(confirmationLabel, release);
            } else {
                const paymentNotice = document.createElement('p');
                paymentNotice.className = 'text-muted small mb-0';
                paymentNotice.textContent = 'Waiting for the additional payment to be confirmed.';
                item.appendChild(paymentNotice);
            }
        }
        orderList.appendChild(item);
    });

    const active = route.status === 'active';
    const next = payload.progress.next_stop;
    panel.classList.toggle('d-none', !active);
    unavailable.classList.toggle('d-none', active);
    if (!active) {
        unavailable.textContent = 'Start this route from the Courier Dashboard before progressing its stops.';
    }
    nextStop.textContent = next
        ? (next.type === 'pickup' ? 'Pickup' : 'Delivery') + ' order #' + next.order_id
        : (payload.progress.can_finish ? 'All stops are complete.' : 'No available next stop.');

    const nextRouteOrder = next ? routeOrdersById.get(Number(next.order_id)) : null;
    const nextNeedsReassignment = nextRouteOrder?.reassignment_required === true;
    confirmPickup.classList.toggle(
        'd-none',
        !active || !next || next.type !== 'pickup' || nextNeedsReassignment
    );
    if (confirmPickup.dataset.confirming !== 'true') confirmPickup.disabled = false;
    confirmPickup.dataset.routeId = String(route.route_id);
    confirmPickup.dataset.orderId = next && next.type === 'pickup' ? String(next.order_id) : '';
    const proofOrderId = active && next && next.type === 'delivery' && !nextNeedsReassignment
        ? String(next.order_id)
        : '';
    if (epodPanel.dataset.orderId && epodPanel.dataset.orderId !== proofOrderId) {
        cmsClearDatabaseCourierProof();
    }
    epodPanel.dataset.routeId = String(route.route_id);
    epodPanel.dataset.orderId = proofOrderId;
    epodPanel.classList.toggle('d-none', !proofOrderId);
    cmsUpdateDatabaseEpodSubmitButton();
    finishRoute.classList.toggle('d-none', !active);
    finishRoute.dataset.routeId = String(route.route_id);
    finishRoute.disabled = payload.progress.can_finish !== true;
    finishRoute.title = finishRoute.disabled
        ? 'All orders must be delivered with valid e-POD and no outstanding payment or return.'
        : '';
}

// Load the current Courier route and ignore responses superseded by a newer refresh.
async function cmsLoadCourierRoutePage() {
    const map = document.getElementById('courierRouteMap');
    if (!map) return;
    const requestId = ++cmsCourierRoutePageRequestId;
    cmsEnsureCourierRouteMap('courierRouteMap');
    try {
        const result = await cmsAuthRequest('api/courier/orders.php', 'GET');
        if (requestId !== cmsCourierRoutePageRequestId) return;
        if (!Array.isArray(result.route_orders)) {
            throw new Error('The server returned invalid route details.');
        }
        cmsRenderCourierRoutePage(result, requestId);
    } catch (error) {
        if (requestId !== cmsCourierRoutePageRequestId) return;
        console.error('Could not load the Courier route page.', error);
        document.getElementById('courierActiveRouteTitle').textContent = 'Route unavailable';
        document.getElementById('courierRouteStops').textContent = 'Could not load route stops.';
        document.getElementById('courierRouteUnavailable').textContent =
            error.message || 'Could not load the route from the database.';
        document.getElementById('courierRouteUnavailable').classList.remove('d-none');
        cmsLoadCourierRouteMap('courierRouteMap', null, [], '');
        document.getElementById('courierRouteMapSummary').textContent =
            error.message || 'Could not load the route from the database.';
    }
}

// Delegate weighing-list refreshes to the Return-to-Origin page module when it is loaded.
async function cmsRefreshCourierWeighList() {
    if (typeof window.rtoLoadCourierWeighList === 'function') {
        await window.rtoLoadCourierWeighList();
    }
}

// Bind route lifecycle actions and validate photo or signature proof before submission.
function cmsInitDatabaseCourierRoute() {
    const map = document.getElementById('courierRouteMap');
    if (!map) return;

    const epodPanel = document.getElementById('courierEpodPanel');
    const proofModeButtons = [...document.querySelectorAll('[data-epod-type]')];
    const photoInput = document.getElementById('courierEpodPhoto');
    const photoPreview = document.getElementById('courierEpodPhotoPreview');
    const removePhotoButton = document.getElementById('courierRemoveEpodPhoto');
    const signatureCanvas = document.getElementById('signaturePad');
    const clearSignatureButton = document.getElementById('clearSignature');
    const submitProofButton = document.getElementById('courierSubmitDeliveryProof');
    const photoPanel = document.getElementById('courierEpodPhotoPanel');
    const signaturePanel = document.getElementById('courierEpodSignaturePanel');
    document.getElementById('courierRouteOrderList')?.addEventListener('click', async event => {
        const button = event.target.closest('[data-release-reassignment]');
        if (!button || button.disabled) return;
        const orderId = Number(button.dataset.releaseReassignment);
        const routeId = Number(button.dataset.routeId);
        const confirmation = document.querySelector(
            '[data-reassignment-location-confirmation="' + orderId + '"]'
        );
        if (!Number.isInteger(orderId) || !Number.isInteger(routeId) || !confirmation?.checked) {
            cmsToast('Confirm that the parcel is at its original pickup location before releasing it.');
            return;
        }
        button.disabled = true;
        try {
            const result = await cmsAuthRequest('api/courier/route-lifecycle.php', 'POST', {
                action: 'release_order_for_reassignment',
                route_id: routeId,
                order_id: orderId,
                at_pickup_location: true
            });
            cmsToast('Order #' + result.order_id + ' released for reassignment.');
            await cmsLoadCourierRoutePage();
            await cmsRefreshCourierWeighList();
        } catch (error) {
            console.error('Could not release the order for reassignment.', error);
            cmsToast(error.message || 'Could not release the order for reassignment.');
            button.disabled = false;
        }
    });

    const setProofMode = proofType => {
        epodPanel.dataset.proofType = proofType;
        proofModeButtons.forEach(button => {
            const selected = button.dataset.epodType === proofType;
            button.classList.toggle('active', selected);
            button.setAttribute('aria-pressed', String(selected));
        });
        photoPanel.classList.toggle('d-none', proofType !== 'photo');
        signaturePanel.classList.toggle('d-none', proofType !== 'signature');
        cmsSetDatabaseEpodMessage('', false);
        cmsUpdateDatabaseEpodSubmitButton();
    };

    setProofMode('photo');
    proofModeButtons.forEach(button => {
        button.addEventListener('click', () => setProofMode(button.dataset.epodType));
    });
    photoInput.addEventListener('change', () => {
        if (photoPreview.dataset.objectUrl) {
            URL.revokeObjectURL(photoPreview.dataset.objectUrl);
            delete photoPreview.dataset.objectUrl;
        }
        photoPreview.removeAttribute('src');
        photoPreview.classList.add('d-none');
        removePhotoButton.classList.add('d-none');

        const file = photoInput.files?.[0];
        if (file) {
            if (!['image/jpeg', 'image/png'].includes(file.type)) {
                cmsSetDatabaseEpodMessage('Choose a JPEG or PNG photograph.', true);
            } else if (file.size < 1 || file.size > 5 * 1024 * 1024) {
                cmsSetDatabaseEpodMessage('The photograph must be larger than 0 bytes and no larger than 5 MB.', true);
            } else {
                const objectUrl = URL.createObjectURL(file);
                photoPreview.dataset.objectUrl = objectUrl;
                photoPreview.src = objectUrl;
                photoPreview.classList.remove('d-none');
                removePhotoButton.classList.remove('d-none');
                cmsSetDatabaseEpodMessage('', false);
            }
        } else {
            cmsSetDatabaseEpodMessage('', false);
        }
        cmsUpdateDatabaseEpodSubmitButton();
    });
    removePhotoButton.addEventListener('click', () => {
        photoInput.value = '';
        if (photoPreview.dataset.objectUrl) {
            URL.revokeObjectURL(photoPreview.dataset.objectUrl);
            delete photoPreview.dataset.objectUrl;
        }
        photoPreview.removeAttribute('src');
        photoPreview.classList.add('d-none');
        removePhotoButton.classList.add('d-none');
        cmsSetDatabaseEpodMessage('', false);
        cmsUpdateDatabaseEpodSubmitButton();
    });
    signatureCanvas.addEventListener('signaturechange', cmsUpdateDatabaseEpodSubmitButton);

    document.getElementById('courierConfirmPickup')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        if (button.disabled || button.dataset.confirming === 'true') return;
        const originalLabel = button.textContent;
        button.dataset.confirming = 'true';
        button.disabled = true;
        button.textContent = 'Confirming pickup...';
        try {
            const result = await cmsAuthRequest('api/courier/route-lifecycle.php', 'POST', {
                action: 'confirm_pickup',
                route_id: Number(button.dataset.routeId),
                order_id: Number(button.dataset.orderId)
            });
            cmsToast('Pickup confirmed for order #' + result.order_id + '.');
            await cmsLoadCourierRoutePage();
            await cmsRefreshCourierWeighList();
        } catch (error) {
            console.error('Could not confirm the pickup.', error);
            cmsToast(error.message || 'Could not confirm the pickup.');
        } finally {
            button.dataset.confirming = 'false';
            button.disabled = false;
            button.textContent = originalLabel;
        }
    });

    submitProofButton.addEventListener('click', async () => {
        if (submitProofButton.disabled || submitProofButton.dataset.submitting === 'true') return;
        const proofType = epodPanel.dataset.proofType;
        let proofFile;
        let filename;
        if (proofType === 'photo') {
            proofFile = photoInput.files?.[0];
            if (
                !proofFile ||
                !['image/jpeg', 'image/png'].includes(proofFile.type) ||
                proofFile.size < 1 ||
                proofFile.size > 5 * 1024 * 1024
            ) {
                cmsSetDatabaseEpodMessage('Choose a JPEG or PNG photograph before confirming delivery.', true);
                cmsUpdateDatabaseEpodSubmitButton();
                return;
            }
            filename = proofFile.type === 'image/png' ? 'delivery-photo.png' : 'delivery-photo.jpg';
        } else {
            if (signatureCanvas.dataset.signatureDrawn !== 'true') {
                cmsSetDatabaseEpodMessage('Draw a signature before confirming delivery.', true);
                cmsUpdateDatabaseEpodSubmitButton();
                return;
            }
            let signatureBlob;
            try {
                signatureBlob = await new Promise(resolve =>
                    signatureCanvas.toBlob(resolve, 'image/png')
                );
            } catch (error) {
                console.error('Could not encode the delivery signature.', error);
                cmsSetDatabaseEpodMessage('Could not create the signature image. Draw it again and retry.', true);
                return;
            }
            if (!signatureBlob || signatureBlob.size < 1) {
                cmsSetDatabaseEpodMessage('Could not create the signature image. Draw it again and retry.', true);
                return;
            }
            proofFile = new File([signatureBlob], 'delivery-signature.png', {type:'image/png'});
            filename = 'delivery-signature.png';
        }

        const formData = new FormData();
        formData.append('order_id', epodPanel.dataset.orderId);
        formData.append('proof_type', proofType);
        formData.append('proof_file', proofFile, filename);
        const controls = [...proofModeButtons, photoInput, removePhotoButton, clearSignatureButton];
        const previousPointerEvents = signatureCanvas.style.pointerEvents;
        submitProofButton.dataset.submitting = 'true';
        submitProofButton.disabled = true;
        submitProofButton.textContent = 'Submitting proof...';
        controls.forEach(control => {
            control.disabled = true;
        });
        signatureCanvas.style.pointerEvents = 'none';
        cmsSetDatabaseEpodMessage('Submitting proof and completing delivery...', false);
        try {
            const result = await cmsAuthRequest('api/courier/epod.php', 'POST', formData);
            if (
                Number(result.order_id) !== Number(epodPanel.dataset.orderId) ||
                result.status !== 'completed'
            ) {
                throw new Error('The server did not confirm delivery completion.');
            }
            cmsToast('Delivery completed for order #' + result.order_id + '.');
            cmsClearDatabaseCourierProof();
            await cmsLoadCourierRoutePage();
            await cmsRefreshCourierWeighList();
        } catch (error) {
            console.error('Could not submit the delivery proof.', error);
            cmsSetDatabaseEpodMessage(error.message || 'Could not complete the delivery.', true);
            cmsToast(error.message || 'Could not complete the delivery.');
        } finally {
            submitProofButton.dataset.submitting = 'false';
            submitProofButton.textContent = 'Confirm delivery';
            controls.forEach(control => {
                control.disabled = false;
            });
            signatureCanvas.style.pointerEvents = previousPointerEvents;
            cmsUpdateDatabaseEpodSubmitButton();
        }
    });

    clearSignatureButton.addEventListener('click', () => {
        cmsSetDatabaseEpodMessage('', false);
        cmsUpdateDatabaseEpodSubmitButton();
    });

    document.getElementById('courierFinishRoute')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            const result = await cmsAuthRequest('api/courier/route-lifecycle.php', 'POST', {
                action: 'finish_route',
                route_id: Number(button.dataset.routeId)
            });
            cmsToast('Route #' + result.route_id + ' completed.');
            await cmsLoadCourierRoutePage();
            await cmsRefreshCourierWeighList();
        } catch (error) {
            console.error('Could not finish the route.', error);
            cmsToast(error.message || 'Could not finish the route.');
            button.disabled = false;
        }
    });
}

// Enable delivery confirmation only when the selected proof is present and valid.
function cmsUpdateDatabaseEpodSubmitButton() {
    const panel = document.getElementById('courierEpodPanel');
    const submit = document.getElementById('courierSubmitDeliveryProof');
    if (!panel || !submit) return;

    const file = document.getElementById('courierEpodPhoto')?.files?.[0];
    const canvas = document.getElementById('signaturePad');
    const proofType = panel.dataset.proofType || 'photo';
    const hasPhoto = Boolean(
        file &&
        ['image/jpeg', 'image/png'].includes(file.type) &&
        file.size > 0 &&
        file.size <= 5 * 1024 * 1024
    );
    const hasSignature = canvas?.dataset.signatureDrawn === 'true';
    submit.disabled = submit.dataset.submitting === 'true' ||
        (proofType === 'photo' ? !hasPhoto : !hasSignature);
}

function cmsSetDatabaseEpodMessage(message, isError) {
    const notice = document.getElementById('courierEpodMessage');
    if (!notice) return;
    notice.textContent = message;
    notice.className = 'cms-alert mt-3 ' +
        (isError ? 'cms-alert-danger' : 'cms-alert-info') +
        (message ? '' : ' d-none');
}

// Release preview resources and reset both photo and signature proof controls.
function cmsClearDatabaseCourierProof() {
    const input = document.getElementById('courierEpodPhoto');
    if (input) input.value = '';
    const preview = document.getElementById('courierEpodPhotoPreview');
    if (preview) {
        if (preview.dataset.objectUrl) {
            URL.revokeObjectURL(preview.dataset.objectUrl);
            delete preview.dataset.objectUrl;
        }
        preview.removeAttribute('src');
        preview.classList.add('d-none');
    }
    document.getElementById('courierRemoveEpodPhoto')?.classList.add('d-none');
    document.getElementById('signaturePad')?.clearSignature?.();
    cmsSetDatabaseEpodMessage('', false);
    cmsUpdateDatabaseEpodSubmitButton();
}

// Initialize access control, account flows, counters, and page-specific preview controls.
document.addEventListener('DOMContentLoaded', async () => {
    document.querySelectorAll('#trackingForm, #trackingSearchForm')
        .forEach(cmsBindOrderReferenceValidation);

    document.querySelectorAll('input[type="tel"][inputmode="numeric"]').forEach(field => {
        const feedback = field.closest('.form-group')?.querySelector('.invalid-feedback');
        const defaultFeedback = feedback?.textContent || '';
        field.addEventListener('input', () => {
            const digits = field.value.replace(/[^0-9]/g, '');
            const removedCharacters = digits !== field.value;
            if (removedCharacters) field.value = digits;
            field.setCustomValidity(removedCharacters ? 'Use digits only.' : '');
            if (feedback) {
                feedback.textContent = removedCharacters
                    ? 'Phone numbers must contain 9 to 15 digits only.'
                    : defaultFeedback;
            }
            field.classList.toggle('is-invalid', !field.checkValidity());
        });
    });

    if (!await cmsInitRoleAccess()) return;

    // Load Courier vehicles only after role access has restored and authorized the session.
    if (cmsPageName() === 'courier-vehicles.html') {
        await cmsLoadCourierVehiclesPage();
    }
    if (cmsPageName() === 'courier-route.html') {
        cmsInitDatabaseCourierRoute();
        await cmsLoadCourierRoutePage();
        window.addEventListener('focus', cmsLoadCourierRoutePage);
    }

    // Public login/register flows
    const loginForm = document.getElementById('loginForm');
    if (loginForm) {
        const submitButton = loginForm.querySelector('button[type="submit"]');
        loginForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!cmsValidate(loginForm)) return;
            const email = loginForm.elements.email.value.trim();
            const password = loginForm.elements.password.value;
            if (submitButton) submitButton.disabled = true;
            try {
                const response = await cmsAuthRequest('api/auth/login.php', 'POST', {email, password});
                const user = response.user;
                if (!user || !cmsSetRole(user.role, user.email, user.name)) return;
                const loginParams = new URLSearchParams(window.location.search);
                const trackingOrder = cmsNormalizeClientOrderNumber(loginParams.get('order'));
                const returnToTracking = loginParams.get('return_to') === 'tracking' &&
                    user.role === 'client' &&
                    /^\d+$/.test(trackingOrder) &&
                    Number.isSafeInteger(Number(trackingOrder)) &&
                    Number(trackingOrder) > 0;
                window.location.assign(returnToTracking
                    ? 'tracking.html?order=' + encodeURIComponent(trackingOrder)
                    : cmsRoleHome(user.role));
            } catch (error) {
                console.error('Could not sign in.', error);
                cmsToast(error.message || 'Could not sign in. Please try again.');
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        });
    }

    const registerForm = document.getElementById('registerForm');
    if (registerForm) {
        const roleSelect = document.getElementById('registerRole');
        const roleHint = document.getElementById('registerRoleHint');
        const submitButton = registerForm.querySelector('button[type="submit"]');
        const nifInput = registerForm.elements.nif;
        const drivingLicenceQuestion = document.getElementById('drivingLicenceQuestion');
        const drivingLicenceDetails = document.getElementById('drivingLicenceDetails');
        const drivingLicenceBikeNotice = document.getElementById('drivingLicenceBikeNotice');
        const licenceAnswerError = document.getElementById('drivingLicenceAnswerError');
        const licenceCategoriesError = document.getElementById('drivingLicenceCategoriesError');
        const licenceNumberInput = registerForm.elements.driving_licence_number;
        const licenceExpiryInput = registerForm.elements.driving_licence_expiry;
        const licenceCategoryInputs = [...registerForm.querySelectorAll('.driving-licence-category')];
        const licenceAnswerInputs = [...registerForm.querySelectorAll('input[name="has_driving_licence"]')];
        const minimumLicenceDate = new Date();
        minimumLicenceDate.setMinutes(minimumLicenceDate.getMinutes() - minimumLicenceDate.getTimezoneOffset());
        licenceExpiryInput.min = minimumLicenceDate.toISOString().slice(0, 10);
        let licenceAnswerAttempted = false;
        let licenceCategoriesAttempted = false;
        const validateNif = () => {
            const value = nifInput.value.trim();
            nifInput.setCustomValidity(
                value && !cmsIsValidPortugueseNif(value)
                    ? 'Enter a valid 9-digit Portuguese NIF.'
                    : ''
            );
        };
        nifInput.addEventListener('input', validateNif);
        validateNif();
        const setLicenceFeedbackVisible = (feedback, visible) => {
            feedback.classList.toggle('d-none', !visible);
            feedback.classList.toggle('d-block', visible);
        };
        const clearDrivingLicenceDetails = () => {
            licenceNumberInput.value = '';
            licenceExpiryInput.value = '';
            licenceNumberInput.setCustomValidity('');
            licenceExpiryInput.setCustomValidity('');
            [licenceNumberInput, licenceExpiryInput].forEach(input => {
                input.classList.remove('is-invalid');
            });
            licenceCategoryInputs.forEach(input => {
                input.checked = false;
            });
            licenceCategoriesAttempted = false;
            setLicenceFeedbackVisible(licenceCategoriesError, false);
        };
        const clearDrivingLicence = () => {
            licenceAnswerInputs.forEach(input => {
                input.checked = false;
                input.required = false;
                input.classList.remove('is-invalid');
            });
            licenceAnswerAttempted = false;
            setLicenceFeedbackVisible(licenceAnswerError, false);
            clearDrivingLicenceDetails();
        };
        const updateDrivingLicenceFields = () => {
            const isCourier = roleSelect.value === 'courier';
            drivingLicenceQuestion.classList.toggle('d-none', !isCourier);
            licenceAnswerInputs.forEach(input => {
                input.required = isCourier;
            });
            const answer = licenceAnswerInputs.find(input => input.checked)?.value || '';
            const hasLicence = isCourier && answer === 'yes';
            const hasNoLicence = isCourier && answer === 'no';
            drivingLicenceDetails.classList.toggle('d-none', !hasLicence);
            drivingLicenceBikeNotice.classList.toggle('d-none', !hasNoLicence);
            setLicenceFeedbackVisible(
                licenceAnswerError,
                licenceAnswerAttempted && !answer
            );
            licenceAnswerInputs.forEach(input => {
                input.classList.toggle('is-invalid', licenceAnswerAttempted && !answer);
            });
            [
                licenceNumberInput,
                licenceExpiryInput
            ].forEach(input => {
                input.disabled = !hasLicence;
                input.required = hasLicence && input === licenceNumberInput;
            });
            licenceExpiryInput.required = hasLicence;
            licenceCategoryInputs.forEach(input => {
                input.disabled = !hasLicence;
            });
            if (!isCourier) clearDrivingLicence();
            if (isCourier && answer === 'no') clearDrivingLicenceDetails();
            updateLicenceCategoryValidity();
        };
        const updateLicenceCategoryValidity = () => {
            const hasCategory = licenceCategoryInputs.some(input => input.checked);
            const requiresCategory = roleSelect.value === 'courier' &&
                licenceAnswerInputs.some(input => input.checked && input.value === 'yes');
            const isInvalid = requiresCategory && !hasCategory;
            setLicenceFeedbackVisible(
                licenceCategoriesError,
                isInvalid && licenceCategoriesAttempted
            );
        };
        const validateLicenceNumber = () => {
            const value = licenceNumberInput.value.trim();
            const valid = /^[\p{L}\p{Nd}-]{4,20}$/u.test(value) && /\p{Nd}/u.test(value);
            licenceNumberInput.setCustomValidity(valid
                ? ''
                : 'Use 4 to 20 letters, numbers or hyphens, including at least one number.');
        };
        const updateLicenceFieldValidity = input => {
            if (input === licenceNumberInput) validateLicenceNumber();
            input.classList.toggle('is-invalid', !cmsIsControlValid(input));
        };
        const updateRoleHint = () => {
            if (roleHint && roleSelect) {
                const roleMessages = {
                    client: 'Client accounts are approved immediately and signed in automatically.',
                    courier: 'Courier applications are saved as pending until Staff approves them.',
                    staff: 'Staff applications are saved as pending until an Admin approves them.'
                };
                const roleLabels = {
                    courier: 'Courier',
                    staff: 'Staff'
                };
                const role = roleSelect.value;
                roleHint.textContent = roleMessages[role] || roleMessages.client;
                if (submitButton) {
                    submitButton.textContent = role === 'client'
                        ? 'Create Account'
                        : 'Submit ' + (roleLabels[role] || 'Account') + ' Application';
                }
            }
            updateDrivingLicenceFields();
        };
        roleSelect?.addEventListener('change', updateRoleHint);
        licenceAnswerInputs.forEach(input => input.addEventListener('change', event => {
            licenceAnswerAttempted = false;
            setLicenceFeedbackVisible(licenceAnswerError, false);
            licenceAnswerInputs.forEach(answerInput => answerInput.classList.remove('is-invalid'));
            if (event.currentTarget.value === 'yes') {
                clearDrivingLicenceDetails();
            }
            updateDrivingLicenceFields();
        }));
        licenceCategoryInputs.forEach(input => input.addEventListener('change', () => {
            licenceCategoriesAttempted = true;
            updateLicenceCategoryValidity();
        }));
        [licenceNumberInput, licenceExpiryInput].forEach(input => {
            ['input', 'change'].forEach(eventName => {
                input.addEventListener(eventName, () => updateLicenceFieldValidity(input));
            });
        });
        updateRoleHint();
        registerForm.addEventListener('submit', async e => {
            e.preventDefault();
            const role = registerForm.elements['role'].value;
            if (role === 'courier' && !licenceAnswerInputs.some(input => input.checked)) {
                licenceAnswerAttempted = true;
                setLicenceFeedbackVisible(licenceAnswerError, true);
                licenceAnswerInputs.forEach(input => input.classList.add('is-invalid'));
                licenceAnswerInputs[0].focus();
                return;
            }
            licenceCategoriesAttempted = role === 'courier' &&
                licenceAnswerInputs.some(input => input.checked && input.value === 'yes');
            updateLicenceCategoryValidity();
            licenceNumberInput.value = licenceNumberInput.value.trim();
            validateLicenceNumber();
            if (!cmsValidate(registerForm)) return;
            if (licenceCategoriesAttempted &&
                !licenceCategoryInputs.some(input => input.checked)) {
                return;
            }
            const profile = {
                name: registerForm.elements.name.value.trim(),
                username: registerForm.elements.username.value.trim(),
                email: registerForm.elements.email.value.trim(),
                phone: registerForm.elements.phone.value.trim(),
                nif: registerForm.elements.nif.value.trim(),
                role,
                password: registerForm.elements.password.value
            };
            const hasDrivingLicence = licenceAnswerInputs.find(input => input.checked)?.value;
            if (role === 'courier') {
                profile.has_driving_licence = hasDrivingLicence || '';
                if (hasDrivingLicence === 'yes') {
                    profile.driving_licence_number = licenceNumberInput.value.trim();
                    profile.driving_licence_expiry = licenceExpiryInput.value;
                    profile.driving_licence_categories = licenceCategoryInputs
                        .filter(input => input.checked)
                        .map(input => input.value);
                }
            }
            if (submitButton) submitButton.disabled = true;
            try {
                const response = await cmsAuthRequest('api/auth/register.php', 'POST', profile);
                if (response.pending) {
                    cmsShowRegisterMessage(response.message);
                    registerForm.classList.add('d-none');
                    return;
                }
                const user = response.user;
                const savedProfile = {
                    name: user.name,
                    username: user.username,
                    email: user.email,
                    phone: profile.phone,
                    role: user.role
                };
                cmsSaveProfile(savedProfile);
                if (cmsSetRole(user.role, user.email, user.name)) {
                    window.location.assign(cmsRoleHome(user.role));
                }
            } catch (error) {
                console.error('Could not create the account.', error);
                cmsToast(error.message || 'Could not create the account. Please try again.');
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        });
    }

    // Load and save editable profile fields through the authenticated profile API.
    const accountProfileForm = document.getElementById('accountProfileForm');
    if (accountProfileForm) {
        const status = document.getElementById('accountProfileStatus');
        const submitButton = accountProfileForm.querySelector('button[type="submit"]');
        const role = cmsGetRole();
        const profileLayout = document.getElementById('accountProfileLayout');
        const initialLocationSection = document.getElementById('courierInitialLocationSection');
        const initialLatitudeInput = accountProfileForm.elements.initial_latitude;
        const initialLongitudeInput = accountProfileForm.elements.initial_longitude;
        const drivingLicenceColumn = document.getElementById('courierDrivingLicenceColumn');
        const drivingLicenceSection = document.getElementById('courierDrivingLicenceSection');
        const drivingLicenceForm = document.getElementById('courierDrivingLicenceForm');
        let loadCourierDrivingLicence = null;
        const email = sessionStorage.getItem(cmsEmailKey) || '';
        const nifInput = accountProfileForm.elements.nif;
        const usernameInput = accountProfileForm.elements.username;
        const validateUsername = () => {
            const value = usernameInput.value.trim();
            usernameInput.setCustomValidity(
                value && !/^[a-z0-9._-]{3,80}$/i.test(value)
                    ? 'Use 3 to 80 letters, numbers, dots, underscores or hyphens.'
                    : ''
            );
        };
        const validateNif = () => {
            const value = nifInput.value.trim();
            nifInput.setCustomValidity(
                value && !cmsIsValidPortugueseNif(value)
                    ? 'Enter a valid 9-digit Portuguese NIF.'
                    : ''
            );
        };
        usernameInput.addEventListener('input', validateUsername);
        nifInput.addEventListener('input', validateNif);
        const validateInitialLocationPair = () => {
            if (!initialLatitudeInput || !initialLongitudeInput) return;
            const latitudeIsSet = initialLatitudeInput.value.trim() !== '';
            const longitudeIsSet = initialLongitudeInput.value.trim() !== '';
            const pairIsValid = latitudeIsSet === longitudeIsSet;
            const message = pairIsValid ? '' : 'Enter both starting-location coordinates or leave both blank.';
            initialLatitudeInput.setCustomValidity(message);
            initialLongitudeInput.setCustomValidity(message);
        };
        [initialLatitudeInput, initialLongitudeInput].filter(Boolean).forEach(input => {
            input.addEventListener('input', validateInitialLocationPair);
            input.addEventListener('change', validateInitialLocationPair);
        });

        if (drivingLicenceSection && role === 'courier') {
            const licenceNumber = drivingLicenceForm.elements.licence_number;
            const licenceExpiry = drivingLicenceForm.elements.expiry_date;
            const licenceCategories = [...drivingLicenceForm.querySelectorAll('.driving-licence-category')];
            const categoryError = document.getElementById('courierDrivingLicenceCategoriesError');
            const licenceNotice = document.getElementById('courierDrivingLicenceNotice');
            const routeLockNotice = document.getElementById('courierDrivingLicenceRouteLock');
            const noLicenceMessage = document.getElementById('courierNoDrivingLicence');
            const licenceDetails = document.getElementById('courierDrivingLicenceDetails');
            const licenceCategoriesDisplay = document.getElementById('courierDrivingLicenceCategories');
            const vehicleTypesDisplay = document.getElementById('courierDrivingLicenceVehicleTypes');
            const approvalDisplay = document.getElementById('courierDrivingLicenceApproval');
            const addButton = document.getElementById('courierDrivingLicenceAddButton');
            const editButton = document.getElementById('courierDrivingLicenceEditButton');
            const cancelButton = document.getElementById('courierDrivingLicenceCancelButton');
            const licenceStatus = document.getElementById('courierDrivingLicenceFormStatus');
            const licenceSubmitButton = drivingLicenceForm.querySelector('button[type="submit"]');
            let currentLicenceResponse = null;
            let categoriesAttempted = false;

            const minimumLicenceDate = new Date();
            minimumLicenceDate.setMinutes(minimumLicenceDate.getMinutes() - minimumLicenceDate.getTimezoneOffset());
            licenceExpiry.min = minimumLicenceDate.toISOString().slice(0, 10);

            const updateCategoriesValidity = () => {
                const hasCategory = licenceCategories.some(input => input.checked);
                categoryError.classList.toggle('d-none', !categoriesAttempted || hasCategory);
                categoryError.classList.toggle('d-block', categoriesAttempted && !hasCategory);
                return hasCategory;
            };
            const validateLicenceNumber = () => {
                const value = licenceNumber.value.trim();
                const valid = /^[\p{L}\p{Nd}-]{4,20}$/u.test(value) && /\p{Nd}/u.test(value);
                licenceNumber.setCustomValidity(valid
                    ? ''
                    : 'Use 4 to 20 letters, numbers or hyphens, including at least one number.');
            };
            const formatLicenceDate = value => {
                const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value));
                return match ? `${match[3]}/${match[2]}/${match[1]}` : String(value);
            };
            const renderChips = (container, values, className) => {
                container.textContent = '';
                values.forEach(value => {
                    const chip = document.createElement('span');
                    chip.className = className;
                    chip.textContent = value;
                    container.appendChild(chip);
                });
            };
            const resetLicenceValidation = () => {
                categoriesAttempted = false;
                drivingLicenceForm.classList.remove('was-validated');
                licenceNumber.setCustomValidity('');
                [licenceNumber, licenceExpiry, ...licenceCategories]
                    .forEach(input => input.classList.remove('is-invalid'));
                categoryError.classList.add('d-none');
                categoryError.classList.remove('d-block');
                licenceStatus.textContent = '';
                licenceStatus.classList.remove('text-danger', 'text-success');
            };
            const renderLicence = response => {
                if (
                    !response ||
                    !Array.isArray(response.allowed_vehicle_types) ||
                    typeof response.route_active !== 'boolean' ||
                    !(response.licence === null || typeof response.licence === 'object')
                ) {
                    throw new Error('The server returned invalid driving licence information.');
                }
                currentLicenceResponse = response;
                const licence = response.licence;
                const hasLicence = licence !== null;
                addButton.disabled = response.route_active;
                editButton.disabled = response.route_active;
                addButton.setAttribute('aria-disabled', String(response.route_active));
                editButton.setAttribute('aria-disabled', String(response.route_active));
                routeLockNotice.classList.toggle('d-none', !response.route_active);
                noLicenceMessage.classList.toggle('d-none', hasLicence);
                licenceDetails.classList.toggle('d-none', !hasLicence);
                addButton.classList.toggle('d-none', hasLicence);
                editButton.classList.toggle('d-none', !hasLicence);

                if (!hasLicence) {
                    licenceNotice.textContent = '';
                    licenceNotice.classList.add('d-none');
                    return;
                }

                document.getElementById('courierDrivingLicenceNumber').textContent = licence.licence_number;
                renderChips(licenceCategoriesDisplay, licence.categories, 'cms-driving-licence-chip');
                document.getElementById('courierDrivingLicenceExpiry').textContent =
                    formatLicenceDate(licence.expiry_date);
                const approvalStatus = String(licence.approval_status);
                const statusStyles = {
                    approved: 'cms-badge-success',
                    pending: 'cms-badge-warning',
                    rejected: 'cms-badge-danger'
                };
                approvalDisplay.className = 'cms-badge ' +
                    (licence.expired ? 'cms-badge-danger' : (statusStyles[approvalStatus] || 'cms-badge-muted'));
                approvalDisplay.textContent = approvalStatus.charAt(0).toUpperCase() + approvalStatus.slice(1) +
                    (licence.expired ? ' (expired)' : '');
                const allowedVehicleTypes = response.allowed_vehicle_types;
                renderChips(
                    vehicleTypesDisplay,
                    allowedVehicleTypes.length ? allowedVehicleTypes : ['None'],
                    'cms-driving-licence-chip'
                );
                if (typeof response.message === 'string' && response.message !== '') {
                    licenceNotice.textContent = response.message;
                    licenceNotice.classList.remove('d-none');
                } else {
                    licenceNotice.textContent = '';
                    licenceNotice.classList.add('d-none');
                }
            };
            const openLicenceEditor = () => {
                if (currentLicenceResponse?.route_active) return;
                const licence = currentLicenceResponse?.licence;
                licenceNumber.value = licence?.licence_number || '';
                licenceExpiry.value = licence?.expiry_date || '';
                licenceCategories.forEach(input => {
                    input.checked = Boolean(licence?.categories.includes(input.value));
                });
                resetLicenceValidation();
                drivingLicenceForm.classList.remove('d-none');
                licenceNumber.focus();
            };
            const closeLicenceEditor = () => {
                drivingLicenceForm.classList.add('d-none');
                resetLicenceValidation();
            };

            licenceCategories.forEach(input => input.addEventListener('change', () => {
                categoriesAttempted = true;
                updateCategoriesValidity();
            }));
            [licenceNumber, licenceExpiry].forEach(input => {
                ['input', 'change'].forEach(eventName => {
                    input.addEventListener(eventName, () => {
                        if (input === licenceNumber) validateLicenceNumber();
                        input.classList.toggle('is-invalid', !cmsIsControlValid(input));
                    });
                });
            });
            addButton.addEventListener('click', openLicenceEditor);
            editButton.addEventListener('click', openLicenceEditor);
            cancelButton.addEventListener('click', closeLicenceEditor);
            drivingLicenceForm.addEventListener('submit', async event => {
                event.preventDefault();
                categoriesAttempted = true;
                const hasCategory = updateCategoriesValidity();
                licenceNumber.value = licenceNumber.value.trim();
                validateLicenceNumber();
                const fieldsValid = cmsValidate(drivingLicenceForm);
                if (!fieldsValid || !hasCategory) return;

                const payload = {
                    licence_number: licenceNumber.value.trim(),
                    expiry_date: licenceExpiry.value,
                    categories: licenceCategories.filter(input => input.checked).map(input => input.value)
                };
                licenceSubmitButton.disabled = true;
                licenceStatus.textContent = 'Saving driving licence...';
                licenceStatus.classList.remove('text-danger', 'text-success');
                try {
                    const response = await cmsAuthRequest('api/courier/driving-licence.php', 'PUT', payload);
                    renderLicence(response);
                    const successMessage = response.submission_message ||
                        (response.changed
                            ? 'Driving licence submitted for Staff approval.'
                            : 'No changes were made; the existing approval status was preserved.');
                    licenceStatus.textContent = successMessage;
                    licenceStatus.classList.add('text-success');
                    if (!response.message) {
                        licenceNotice.textContent = successMessage;
                        licenceNotice.classList.remove('d-none');
                    }
                    closeLicenceEditor();
                    cmsToast(successMessage);
                } catch (error) {
                    console.error('Could not update the driving licence.', error);
                    licenceStatus.textContent = error.message || 'Could not save your driving licence.';
                    licenceStatus.classList.add('text-danger');
                    cmsToast(licenceStatus.textContent);
                } finally {
                    licenceSubmitButton.disabled = false;
                }
            });

            loadCourierDrivingLicence = () => cmsAuthRequest('api/courier/driving-licence.php', 'GET')
                .then(renderLicence)
                .catch(error => {
                    console.error('Could not load Courier driving licence information.', error);
                    licenceNotice.textContent = error.message || 'Could not load driving licence information.';
                    licenceNotice.classList.remove('d-none');
                });
        }

        try {
            const response = await cmsAuthRequest('api/auth/profile.php', 'GET');
            const profile = response.user;
            if (
                !profile || profile.role !== role || profile.email !== email ||
                typeof profile.name !== 'string' || typeof profile.username !== 'string'
            ) {
                throw new Error('The server returned an invalid profile.');
            }
            accountProfileForm.elements.name.value = profile.name;
            accountProfileForm.elements.username.value = profile.username;
            accountProfileForm.elements.email.value = profile.email;
            accountProfileForm.elements.phone.value = profile.phone || '';
            accountProfileForm.elements.nif.value = profile.nif || '';
            document.getElementById('accountProfileRole').textContent = cmsRoles[profile.role].label;
            if (initialLocationSection) {
                const isCourier = profile.role === 'courier';
                initialLocationSection.classList.toggle('d-none', !isCourier);
                if (isCourier) {
                    initialLatitudeInput.value = profile.initial_latitude ?? '';
                    initialLongitudeInput.value = profile.initial_longitude ?? '';
                    validateInitialLocationPair();
                }
            }
            validateUsername();
            validateNif();
            submitButton.disabled = false;
            if (profile.role === 'courier' && loadCourierDrivingLicence) {
                profileLayout.classList.add('cms-profile-layout--courier');
                drivingLicenceColumn.classList.remove('d-none');
                drivingLicenceSection.classList.remove('d-none');
                loadCourierDrivingLicence();
            } else if (drivingLicenceSection) {
                profileLayout.classList.remove('cms-profile-layout--courier');
                drivingLicenceColumn.classList.add('d-none');
                drivingLicenceSection.classList.add('d-none');
            }
        } catch (error) {
            console.error('Could not load the account profile.', error);
            status.textContent = error.message || 'Could not load your profile. Refresh the page to try again.';
            status.classList.add('text-danger');
            cmsToast(error.message || 'Could not load your profile.');
        }

        accountProfileForm.addEventListener('submit', async event => {
            event.preventDefault();
            validateUsername();
            validateNif();
            validateInitialLocationPair();
            if (!cmsValidate(accountProfileForm)) return;
            const updatedProfile = {
                name: accountProfileForm.elements.name.value.trim(),
                username: accountProfileForm.elements.username.value.trim(),
                phone: accountProfileForm.elements.phone.value.trim(),
                nif: accountProfileForm.elements.nif.value.trim()
            };
            if (role === 'courier') {
                updatedProfile.initial_latitude = initialLatitudeInput.value.trim();
                updatedProfile.initial_longitude = initialLongitudeInput.value.trim();
            }
            if (!updatedProfile.name || !updatedProfile.username) {
                cmsToast('Name and username are required.');
                return;
            }
            if (submitButton) submitButton.disabled = true;
            status.textContent = 'Saving profile...';
            status.classList.remove('text-danger', 'text-success');
            try {
                const response = await cmsAuthRequest('api/auth/profile.php', 'PUT', updatedProfile);
                const savedProfile = response.user;
                if (
                    !savedProfile || savedProfile.role !== role ||
                    savedProfile.email !== email ||
                    typeof savedProfile.name !== 'string' ||
                    typeof savedProfile.username !== 'string'
                ) {
                    throw new Error('The server returned an invalid updated profile.');
                }
                accountProfileForm.elements.name.value = savedProfile.name;
                accountProfileForm.elements.username.value = savedProfile.username;
                accountProfileForm.elements.phone.value = savedProfile.phone || '';
                accountProfileForm.elements.nif.value = savedProfile.nif || '';
                if (role === 'courier') {
                    initialLatitudeInput.value = savedProfile.initial_latitude ?? '';
                    initialLongitudeInput.value = savedProfile.initial_longitude ?? '';
                    validateInitialLocationPair();
                }
                const cachedProfile = {
                    name: savedProfile.name,
                    username: savedProfile.username,
                    email: savedProfile.email,
                    phone: savedProfile.phone || '',
                    role: savedProfile.role
                };
                cmsSaveProfile(cachedProfile, email);
                sessionStorage.setItem(cmsNameKey, savedProfile.name);
                cmsUpdateAccountDisplayName(savedProfile.name, role);
                status.textContent = 'Profile updated in the database.';
                status.classList.add('text-success');
                cmsToast('Profile updated.');
            } catch (error) {
                console.error('Could not update the account profile.', error);
                status.textContent = error.message || 'Could not save your profile. Please try again.';
                status.classList.add('text-danger');
                cmsToast(error.message || 'Could not save your profile.');
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        });
    }

    const staffApplicationsTable = document.getElementById('staffApplicationsTable');
    if (staffApplicationsTable) {
        staffApplicationsTable.addEventListener('click', async event => {
            const button = event.target.closest('[data-staff-decision]');
            if (!button) return;
            button.disabled = true;
            try {
                await cmsAuthRequest('api/admin/users.php', 'PUT', {
                    user_id: Number(button.dataset.userId),
                    decision: button.dataset.staffDecision
                });
                await cmsRefreshAdminUsers();
                cmsToast(button.dataset.staffDecision === 'approved'
                    ? 'Staff application approved.'
                    : 'Staff application rejected.');
            } catch (error) {
                console.error('Could not update the Staff application.', error);
                cmsToast(error.message || 'Could not update the Staff application.');
                button.disabled = false;
            }
        });
    }
    if (staffApplicationsTable || document.getElementById('pendingStaffApplicationCount')) {
        cmsRefreshAdminUsers().catch(error => {
            console.error('Could not load user accounts.', error);
            cmsToast(error.message || 'Could not load user accounts.');
        });
    }

    // Client dashboard
    cmsInitClientDashboard();

    // Client order creation
    // Show the illustrative FEUP marker until the user previews entered coordinates.
    if (document.getElementById('clientOrderMap')) {
        const orderMap = cmsCreateMap('clientOrderMap', [], {zoom:14});
        const previewLayers = orderMap && window.L ? L.layerGroup().addTo(orderMap) : null;
        const examplePickup = [41.1779, -8.5980];
        if (orderMap && previewLayers) {
            cmsShowOrderExampleLocation(orderMap, previewLayers, examplePickup);
        }
        const orderForm = document.getElementById('createOrderForm');
        if (orderForm) cmsBindOrderFormValidation(orderForm);
        // Restore the initial example map and a single empty product row after order submission.
        function resetOrderForm() {
            const productRows = orderForm.querySelector('#productRows');
            [...productRows.querySelectorAll('.cms-product-row')].slice(1).forEach(row => row.remove());
            orderForm.reset();
            orderForm.classList.remove('was-validated');
            orderForm.querySelectorAll('.is-invalid, .is-valid').forEach(field => {
                field.classList.remove('is-invalid', 'is-valid');
            });
            cmsUpdateProductTotals();

            if (orderMap && previewLayers) {
                cmsShowOrderExampleLocation(orderMap, previewLayers, examplePickup);
            }
            orderForm.dispatchEvent(new Event('input', {bubbles: true}));
        }
        // Validate and create the order through the authenticated PHP API.
        orderForm?.addEventListener('submit', async e => {
            e.preventDefault();
            const submitButton = orderForm.querySelector('button[type="submit"]');
            if (submitButton && submitButton.disabled) return;
            const invalidFields = cmsGetInvalidOrderFields(orderForm);
            const orderFormAlert = document.getElementById('orderFormAlert');
            if (invalidFields.length > 0) {
                orderFormAlert?.classList.remove('d-none');
                const firstInvalid = invalidFields[0];
                if (firstInvalid) {
                    firstInvalid.scrollIntoView({behavior:'smooth', block:'center'});
                    firstInvalid.focus({preventScroll:true});
                }
                return;
            }
            orderFormAlert?.classList.add('d-none');

            const olat = cmsReadCoordinate(orderForm,'originLat',-90,90);
            const olng = cmsReadCoordinate(orderForm,'originLng',-180,180);
            const dlat = cmsReadCoordinate(orderForm,'destLat',-90,90);
            const dlng = cmsReadCoordinate(orderForm,'destLng',-180,180);

            if ([olat,olng,dlat,dlng].some(v => v === null)) {
                cmsToast('Check the pickup and delivery coordinates. Latitude must be between -90 and 90; longitude between -180 and 180.');
                return;
            }
            const products = [...orderForm.querySelectorAll('.cms-product-row')].map(row => ({
                description:row.querySelector('.product-description').value.trim(),
                category:row.querySelector('.product-category').value.trim(),
                weight_kg:Number(row.querySelector('.product-weight').value),
                volume_m3:Number(row.querySelector('.product-volume').value)
            }));
            const checkoutTab = cmsOpenPaymentCheckoutTab();
            if (!checkoutTab) {
                cmsToast('Allow pop-ups for this site to open the payment checkout in a new tab.');
                return;
            }
            if (submitButton) submitButton.disabled = true;
            let createdOrderId = null;
            try {
                const result = await cmsAuthRequest('api/orders/create.php', 'POST', {
                    origin_lat: olat,
                    origin_long: olng,
                    dest_lat: dlat,
                    dest_long: dlng,
                    products
                });
                const orderId = Number(result.order_id);
                const totalPrice = Number(result.quote && result.quote.total_price);
                if (!Number.isInteger(orderId) || orderId < 1 || !Number.isFinite(totalPrice)) {
                    throw new Error('The server returned an invalid order confirmation.');
                }
                createdOrderId = orderId;

                const formattedPrice = new Intl.NumberFormat('pt-PT', {
                    style: 'currency',
                    currency: result.currency || 'EUR'
                }).format(totalPrice);
                document.getElementById('orderCreatedModalMessage').textContent =
                    'Your order #' + orderId + ' has been created. Total: ' + formattedPrice + '.';
                resetOrderForm();
                let checkoutOpened = false;
                try {
                    const payment = await cmsAuthRequest('api/payments/start.php', 'POST', {
                        order_id: orderId
                    });
                    const checkoutUrl = cmsMockGatewayCheckoutUrl(payment.checkout_url);
                    const paymentId = Number(payment.payment_id);
                    if (!Number.isInteger(paymentId) || paymentId < 1) {
                        throw new Error('The payment service returned an invalid payment ID.');
                    }
                    cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl);
                    checkoutOpened = true;
                    const paymentStatus = await cmsWaitForPaymentCheckout(checkoutTab, paymentId);
                    cmsToast(cmsPaymentStatusMessage(paymentStatus));
                } catch (paymentError) {
                    if (!checkoutTab.closed) checkoutTab.close();
                    document.getElementById('orderCreatedModalMessage').textContent = checkoutOpened
                        ? 'Your order #' + orderId + ' was created, but payment status could not be verified. Check My Orders.'
                        : 'Your order #' + orderId + ' was created, but checkout could not be opened. You can retry from My Orders.';
                    cmsToast((checkoutOpened
                        ? 'Could not verify payment for order #' + orderId + '. '
                        : 'Order #' + orderId + ' was created, but checkout could not be opened. ') +
                        (paymentError.message || 'Please try again from My Orders.'));
                    $('#orderCreatedModal').modal('show');
                }
            } catch (error) {
                if (!checkoutTab.closed) checkoutTab.close();
                const message = createdOrderId
                    ? 'Order #' + createdOrderId + ' was created, but its confirmation could not be completed. '
                    : 'Could not create the order. ';
                cmsToast(message + (error.message || 'Please try again.'));
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        });

        // Preview both locations without treating the button as a form validation action.
        document.getElementById('previewLocations')?.addEventListener('click', () => {
            cmsPreviewOrderLocations(orderForm, orderMap, previewLayers);
        });
    }

    // Dynamic products
    // Add a product row when the user requests another order item.
    document.getElementById('addProduct')?.addEventListener('click', cmsAddProductRow);
    // Remove existing rows and recalculate totals after each removal.
    document.querySelectorAll('.cms-remove-product').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.closest('.cms-product-row')?.remove();
            cmsUpdateProductTotals();
        });
    });
    // Keep displayed totals current as existing product weights or volumes change.
    document.querySelectorAll('.product-weight,.product-volume').forEach(i => i.addEventListener('input', cmsUpdateProductTotals));
    cmsUpdateProductTotals();

    // Courier dashboard uses the database-backed OSRM route map; no sample locations are added.
    cmsInitCourierDashboard();
    cmsInitCourierAvailableOrders();

    // The database-backed Active Route page handles persisted lifecycle operations above.
    await cmsInitClientOrders();
    cmsInitSignature();

    // Generic approvals / rejections
    // Update the selected row to show an approval and acknowledge the action.
    document.querySelectorAll('[data-approve]').forEach(btn => {
        btn.addEventListener('click', () => {
            const row = btn.closest('tr');
            const cell = row?.querySelector('.decision-cell');
            if (cell) cell.innerHTML = '<span class="cms-badge cms-badge-success">Approved</span>';
            cmsToast(btn.dataset.approve || 'Approval recorded.');
        });
    });
    // Update the selected row to show a rejection and acknowledge the action.
    document.querySelectorAll('[data-reject]').forEach(btn => {
        btn.addEventListener('click', () => {
            const row = btn.closest('tr');
            const cell = row?.querySelector('.decision-cell');
            if (cell) cell.innerHTML = '<span class="cms-badge cms-badge-danger">Rejected</span>';
            cmsToast(btn.dataset.reject || 'Rejection recorded.');
        });
    });

    // Notifications
    // Mark the selected notification as read and disable its action control.
    document.querySelectorAll('[data-mark-read]').forEach(btn => {
        btn.addEventListener('click', () => {
            const item = btn.closest('.cms-notification');
            item?.classList.remove('unread');
            item?.classList.add('read');
            btn.textContent = 'Read';
            btn.disabled = true;
            cmsToast('Notification marked as read.');
        });
    });

    // Vehicle registration
    const vehicleForm = document.getElementById('vehicleForm');
    const vehicleDocumentsForm = document.getElementById('vehicleDocumentsForm');
    const setVehicleExpiryDateMinimums = () => {
        const today = new Date();
        const todayValue = [
            today.getFullYear(),
            String(today.getMonth() + 1).padStart(2, '0'),
            String(today.getDate()).padStart(2, '0')
        ].join('-');
        [vehicleForm, vehicleDocumentsForm].filter(Boolean).forEach(form => {
            ['insurance_expiry_date', 'inspection_expiry_date'].forEach(name => {
                form.elements[name].min = todayValue;
            });
        });
    };
    if (vehicleForm || vehicleDocumentsForm) setVehicleExpiryDateMinimums();
    // Submit vehicle registrations to the PHP/PDO backend.
    vehicleForm?.addEventListener('submit', cmsSubmitCourierVehicle);
    vehicleDocumentsForm?.addEventListener('submit', cmsSubmitCourierVehicleDocuments);

    // Admin profile
    const profileForm = document.getElementById('adminProfileForm');
    if (profileForm) {
        const email = sessionStorage.getItem(cmsEmailKey) || '';
        const profile = cmsGetProfile('admin', email);
        profileForm.querySelector('#adminProfileName').value = profile.name;
        profileForm.querySelector('#adminProfileEmail').value = profile.email;
        profileForm.querySelector('#adminProfilePhone').value = profile.phone;
    }
    // Save administrator account details to the same local profile used by the account menu.
    profileForm?.addEventListener('submit', e => {
        e.preventDefault();
        if (!cmsValidate(profileForm)) return;
        const previousEmail = sessionStorage.getItem(cmsEmailKey) || '';
        const updatedProfile = {
            ...cmsGetProfile('admin', previousEmail),
            name: profileForm.querySelector('#adminProfileName').value.trim(),
            email: profileForm.querySelector('#adminProfileEmail').value.trim(),
            phone: profileForm.querySelector('#adminProfilePhone').value.trim()
        };
        if (!cmsSaveProfile(updatedProfile, previousEmail)) return;
        sessionStorage.setItem(cmsEmailKey, updatedProfile.email);
        sessionStorage.setItem(cmsNameKey, updatedProfile.name);
        cmsUpdateAccountDisplayName(updatedProfile.name, 'admin');
        cmsToast('Account details updated in this browser demo.');
    });
});

// Render a requested tracking order after the DOM is available, or immediately if ready.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', cmsInitTrackingPage);
} else {
    cmsInitTrackingPage();
}
