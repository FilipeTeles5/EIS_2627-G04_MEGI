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

function cmsNavigatePaymentCheckout(checkoutTab, checkoutUrl) {
    if (checkoutTab.closed) {
        throw new Error('The checkout tab was closed before it could be opened. You can retry from My Orders.');
    }
    checkoutTab.location.replace(checkoutUrl.href);
}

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

async function cmsWaitForPaymentCheckout(checkoutTab, paymentId) {
    while (!checkoutTab.closed) {
        await new Promise(resolve => window.setTimeout(resolve, 500));
    }
    return cmsVerifyPaymentStatus(paymentId);
}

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
                if (!field.matches?.('input, select, textarea') || !field.willValidate) return;
                field.classList.toggle('is-invalid', !cmsIsControlValid(field));
            });
        });
        form.dataset.cmsValidationBound = 'true';
    }
    return form.checkValidity() && controls.every(cmsIsControlValid);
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

// Sample delivery records used to populate the tracking preview by reference.
const cmsTrackingOrders = {
    '1042': {
        status: 'In progress',
        statusClass: 'cms-badge-info',
        route: '#R-88',
        attempt: '1',
        pickup: 'FEUP, Porto',
        destination: 'Porto, Portugal',
        lastUpdate: '03 Oct · 14:42',
        itemCount: '2 items',
        items: [
            {name: 'Laptop', category: 'Electronics', weight: '2.40 kg', volume: '0.030 m³'},
            {name: 'Documents', category: 'Documents', weight: '0.60 kg', volume: '0.004 m³'}
        ],
        timeline: [
            {title: 'Order placed', detail: '03 Oct · 14:20 · Courier #14', state: 'done'},
            {title: 'In progress', detail: '03 Oct · 14:42 · Courier #14', state: 'current'},
            {title: 'Delivered', detail: 'Waiting for delivery confirmation', state: ''}
        ],
        activeStep: 1
    },
    '1031': {
        status: 'Delivered',
        statusClass: 'cms-badge-success',
        route: '#R-81',
        attempt: '1',
        pickup: 'Not available in this preview',
        destination: 'Not available in this preview',
        lastUpdate: 'Delivery confirmed',
        itemCount: '1 item',
        items: [{name: 'Parcel', category: 'General', weight: 'Not provided', volume: 'Not provided'}],
        timeline: [
            {title: 'Order placed', detail: 'Recorded', state: 'done'},
            {title: 'In progress', detail: 'Delivery route #R-81', state: 'done'},
            {title: 'Delivered', detail: 'Delivery photo recorded', state: 'current'}
        ],
        activeStep: 2,
        proof: 'Photo'
    },
    '1028': {
        status: 'Awaiting courier assignment',
        statusClass: 'cms-badge-warning',
        route: 'Not assigned',
        attempt: '0',
        pickup: 'Provided with the order',
        destination: 'Provided with the order',
        lastUpdate: 'Awaiting route assignment',
        itemCount: '1 item',
        items: [{name: 'Parcel', category: 'General', weight: 'Not provided', volume: 'Not provided'}],
        timeline: [
            {title: 'Order placed', detail: 'Order received', state: 'current'},
            {title: 'Courier assigned', detail: 'Waiting for assignment', state: ''},
            {title: 'Delivered', detail: 'Not yet delivered', state: ''}
        ],
        activeStep: 0
    }
};

// Shared browser-only order records keep client order, courier, and tracking previews consistent.
const cmsDemoOrdersKey = 'movioDemoOrders';

// Seed shared browser-only sample orders used by client, courier, and tracking pages.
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
            products:[{description:'Parcel', category:'General', weight_kg:83, volume_m3:1.366, created_at:'2026-10-03T14:25:00Z'}]
        },
        {
            id:'1041', status:'completed', routeId:'R-86', pickup:'Braga', destination:'Porto',
            courier:'Ana Silva', vehicle:'Van · 22-CD-45', attempt:1,
            created_at:'2026-10-02T10:00:00Z', completedAt:'2026-10-03T12:00:00Z',
            products:[{description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-10-02T10:00:00Z'}],
            proofFile:'order-1041.jpg'
        },
        {
            id:'1040', status:'completed', routeId:'R-85', pickup:'Porto', destination:'Maia',
            courier:'João Costa', vehicle:'Van · 31-EF-77', attempt:1,
            created_at:'2026-09-30T08:00:00Z', completedAt:'2026-10-01T15:00:00Z',
            products:[{description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-09-30T08:00:00Z'}]
        },
        {
            id:'1031', status:'completed', routeId:'R-81', pickup:'Braga', destination:'Porto',
            attempt:1, created_at:'2026-09-27T10:00:00Z', completedAt:'2026-09-28T12:00:00Z',
            products:[{description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-09-27T10:00:00Z'}],
            proofFile:'order-1031.jpg'
        },
        {
            id:'1028', status:'pending', routeId:null, destination:'Not provided', pickup:'Not provided',
            attempt:0, created_at:'2026-10-04T09:00:00Z',
            products:[{description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-10-04T09:00:00Z'}]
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

// Synchronize courier order status and product details into the shared client/tracking preview.
function cmsSyncCourierOrders(operations) {
    const sharedOrders = cmsLoadDemoOrders();
    if (!sharedOrders) return;
    operations.orders.forEach(order => {
        let sharedOrder = sharedOrders.find(item => item.id === order.id);
        if (!sharedOrder) {
            sharedOrder = {
                id:order.id,
                destination:order.destination || 'Not provided',
                pickup:'FEUP',
                attempt:order.attempt || 1,
                products:Array.isArray(order.products) ? order.products : []
            };
            sharedOrders.push(sharedOrder);
        }
        sharedOrder.status = order.status;
        sharedOrder.routeId = order.routeId || null;
        sharedOrder.destination = order.destination || sharedOrder.destination;
        sharedOrder.products = Array.isArray(order.products) ? order.products : sharedOrder.products;
        if (order.courier) sharedOrder.courier = order.courier;
        if (order.vehicle) sharedOrder.vehicle = order.vehicle;
        if (order.proofFile) sharedOrder.proofFile = order.proofFile;
        if (order.proofType) sharedOrder.proofType = order.proofType;
        if (order.completedOn) sharedOrder.completedOn = order.completedOn;
        if (order.completedAt) sharedOrder.completedAt = order.completedAt;
    });
    cmsSaveDemoOrders(sharedOrders);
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
        const paymentCell = document.createElement('td');
        paymentCell.appendChild(cmsPaymentStatusBadge(order.paymentStatus));
        row.appendChild(paymentCell);
        const totalCell = document.createElement('td');
        totalCell.textContent = cmsFormatCurrency(order.totalPrice, 'EUR');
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

function cmsClientOrderValue(value, fallback) {
    if (value === null || value === undefined) return fallback;
    const text = String(value).trim();
    return !text || ['null', 'undefined'].includes(text.toLowerCase()) ? fallback : text;
}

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

    const createdAt = order.created_at ? new Date(order.created_at) : null;
    const createdDate = createdAt && !Number.isNaN(createdAt.getTime())
        ? createdAt.toLocaleDateString('en-GB', {day:'2-digit', month:'short', year:'numeric'})
        : '—';
    const meta = document.createElement('div');
    meta.className = 'cms-meta-grid mb-4';
    [
        ['Created', createdDate],
        ['Total', cmsFormatCurrency(order.totalPrice, 'EUR')],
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

function cmsShowPaymentReturnNotice() {
    const paymentStatus = new URLSearchParams(window.location.search).get('payment');
    const message = cmsPaymentStatusMessage(paymentStatus);
    if (message) {
        cmsToast(message);
    }
}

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

    const payment = document.createElement('small');
    payment.className = 'd-block mb-1';
    payment.textContent = 'Payment: ' + cmsPaymentStatusDisplay(order.paymentStatus).label;
    card.appendChild(payment);
    const total = document.createElement('small');
    total.className = 'd-block mb-2';
    total.textContent = 'Total: ' + cmsFormatCurrency(order.totalPrice, 'EUR');
    card.appendChild(total);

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
    detailsLink.href = 'client-orders.html#order' + order.id;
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

// Read the requested sample order and render its status, route details, and timeline.
function cmsInitTrackingPage() {
    const content = document.getElementById('trackingDetails');
    if (!content) return;

    const params = new URLSearchParams(window.location.search);
    const rawReference = params.get('order') || '';
    const reference = rawReference.trim().replace(/^#/, '');
    const searchInput = document.getElementById('trackingSearch');
    if (searchInput) searchInput.value = reference ? '#' + reference : '';
    const sharedOrder = /^\d+$/.test(reference)
        ? (cmsLoadDemoOrders() || []).find(item => item.id === reference)
        : null;
    let order = /^\d+$/.test(reference) ? cmsTrackingOrders[reference] : null;
    if (sharedOrder) {
        const statusDetails = {
            pending: {label:'Awaiting courier assignment', badge:'cms-badge-warning', step:0},
            initiated: {label:'Initiated', badge:'cms-badge-warning', step:0},
            'in-progress': {label:'In progress', badge:'cms-badge-info', step:1},
            completed: {label:'Delivered', badge:'cms-badge-success', step:2},
            cancelled: {label:'Cancelled', badge:'cms-badge-danger', step:2}
        }[sharedOrder.status] || {label:'Unknown', badge:'cms-badge-warning', step:0};
        const statusDetail = statusDetails;
        order = {
            status:statusDetail.label,
            statusClass:statusDetail.badge,
            route:sharedOrder.routeId ? '#' + sharedOrder.routeId : 'Not assigned',
            attempt:String(sharedOrder.attempt || 0),
            pickup:sharedOrder.pickup || 'Not provided',
            destination:sharedOrder.destination || 'Not provided',
            lastUpdate:sharedOrder.completedOn ? 'Completed ' + sharedOrder.completedOn : 'Order status recorded',
            itemCount:(sharedOrder.products || []).length + ((sharedOrder.products || []).length === 1 ? ' item' : ' items'),
            items:(sharedOrder.products || []).map(product => ({
                name:product.description,
                category:product.category,
                weight:cmsFormatProductMeasurement(product.weight_kg, 'kg', 2),
                volume:cmsFormatProductMeasurement(product.volume_m3, 'm³', 3)
            })),
            timeline:[
                {title:'Order placed', detail:'Order #' + sharedOrder.id, state:statusDetail.step > 0 ? 'done' : 'current'},
                {title:'In progress', detail:statusDetail.step > 0 ? 'Courier is handling this order' : 'Waiting for courier', state:statusDetail.step === 1 ? 'current' : ''},
                {title:sharedOrder.status === 'cancelled' ? 'Cancelled' : 'Delivered', detail:sharedOrder.proofFile || 'Final order status', state:statusDetail.step === 2 ? 'current' : ''}
            ],
            activeStep:statusDetail.step,
            proof:sharedOrder.proofFile ? 'File' : undefined
        };
    }
    const notFound = document.getElementById('trackingNotFound');

    if (!order) {
        content.classList.add('d-none');
        notFound.classList.remove('d-none');
        document.getElementById('trackingMessageTitle').textContent = reference
            ? 'We couldn’t find that sample order'
            : 'Enter an order reference';
        document.getElementById('trackingMessageBody').textContent = reference
            ? 'No preview order matches #' + reference + '. Try one of the example references: 1042, 1031 or 1028.'
            : 'Use the search above to view a sample delivery order. Try 1042, 1031 or 1028.';
        return;
    }

    content.classList.remove('d-none');
    notFound.classList.add('d-none');
    document.getElementById('trackingOrderNumber').textContent = '#' + reference;
    const badge = document.getElementById('trackingStatus');
    badge.textContent = order.status;
    badge.className = 'cms-badge ' + order.statusClass;

    document.getElementById('trackingLastUpdate').textContent = order.lastUpdate;
    document.getElementById('trackingPickup').textContent = order.pickup;
    document.getElementById('trackingDestination').textContent = order.destination;
    document.getElementById('trackingRoute').textContent = order.route;
    document.getElementById('trackingAttempt').textContent = order.attempt;
    document.getElementById('trackingItemCount').textContent = order.itemCount;

    const timeline = document.getElementById('trackingTimeline');
    order.timeline.forEach((step, index) => {
        const item = document.createElement('li');
        item.className = step.state;
        if (index > order.activeStep) item.classList.add('upcoming');
        const title = document.createElement('strong');
        title.textContent = step.title;
        const detail = document.createElement('small');
        detail.textContent = step.detail;
        item.append(title, detail);
        timeline.appendChild(item);
    });

    const itemList = document.getElementById('trackingItems');
    order.items.forEach(parcel => {
        const row = document.createElement('tr');
        [parcel.name, parcel.category, parcel.weight, parcel.volume || 'Not provided'].forEach(value => {
            const cell = document.createElement('td');
            cell.textContent = value;
            row.appendChild(cell);
        });
        itemList.appendChild(row);
    });

    const proof = document.getElementById('trackingProof');
    if (order.proof) {
        document.getElementById('trackingProofType').textContent = order.proof;
        proof.classList.remove('d-none');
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
            <option>Clothes</option>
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

    addLink('My workspace', cmsRoleHome(role), 'fa-th-large');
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

    if (protectedRole && (!role || role !== protectedRole)) {
        window.location.replace('login.html');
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

    if ((page === 'login.html' || page === 'register.html') && role) {
        window.location.replace(cmsRoleHome(role));
        return false;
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
            link.innerHTML = '<i class="fa fa-angle-right"></i>My workspace';
        }
    });
    document.querySelectorAll('[data-get-started]').forEach(link => {
        if (role) {
            link.href = cmsRoleHome(role);
            link.innerHTML = 'My workspace<i class="fa fa-arrow-right ml-2"></i>';
        }
    });

    if (role) {
        document.querySelectorAll('[data-role-content]').forEach(card => {
            const visible = card.dataset.roleContent === role;
            card.classList.toggle('d-none', !visible);
            if (visible) {
                const link = card.querySelector('a');
                if (link) link.href = cmsRoleHome(role);
            }
        });
    }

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
                'courier.html': 'Paid orders, route planning and dashboard indicators are loaded from the database. Active route progress is backend-confirmed.',
                'courier-route.html': 'Route progress is loaded from the backend. Confirm deliveries with a photo or digital signature e-POD.',
                'profile.html': 'Personal details are loaded and saved to the database. Sign-in email and account role cannot be changed here.'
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

/*
 * Courier dashboard data and behavior:
 * - Each courier sees a separate set of assigned orders, stored under their session email.
 * - A courier can have only one route in preparation or execution at a time.
 * - Pending orders can join a route only during preparation and become Initiated when added.
 * - Starting a route locks its membership; another route can be created after all its orders are terminal.
 * - Completed orders appear in a separate history; Active Route handles transitions and proof submission.
 */
const cmsCourierOperationsKey = 'movioDemoCourierOperations:';

// Only approved vehicles are available for assignment to a courier route.
let cmsApprovedCourierVehicles = [];
let cmsDatabaseCurrentRouteId = null;
let cmsDatabaseCourierData = null;
let cmsSelectedDatabaseVehicleId = null;

function cmsAvailableCourierVehicles() {
    return cmsApprovedCourierVehicles.map(vehicle => ({
        id: String(vehicle.vehicle_id),
        model: vehicle.model,
        type: vehicle.type_name,
        maxWeightKg: Number(vehicle.max_weight_kg),
        maxVolumeM3: Number(vehicle.max_vol_m3)
    }));
}

function cmsCourierVehicle(vehicleId) {
    return cmsAvailableCourierVehicles().find(vehicle => vehicle.id === vehicleId) ||
        cmsAvailableCourierVehicles()[0] ||
        {id:'', model:'No approved vehicle', type:'', maxWeightKg:0, maxVolumeM3:0};
}

function cmsCourierRouteCapacity(operations, route) {
    return route.orderIds.reduce((totals, orderId) => {
        const order = operations.orders.find(item => item.id === orderId);
        (order?.products || []).forEach(product => {
            const weight = Number(product.weight_kg);
            const volume = Number(product.volume_m3);
            totals.weight += Number.isFinite(weight) ? weight : 0;
            totals.volume += Number.isFinite(volume) ? volume : 0;
        });
        return totals;
    }, {weight:0, volume:0});
}

function cmsFormatCourierWeight(weight) {
    return Number(weight.toFixed(2)).toLocaleString('en-US');
}

function cmsFormatCourierVolume(volume) {
    return Number(volume.toFixed(2)).toLocaleString('en-US');
}

// Return a fresh sample dataset for a courier who has not used this dashboard before.
function cmsDefaultCourierOperations() {
    return {
        nextRouteNumber: 89,
        routes: [
            {id:'R-88', status:'planning', orderIds:['1042','1043'], vehicleId:'48-AB-22'},
            {id:'R-87', status:'completed', orderIds:['1039'], vehicleId:'48-AB-22'}
        ],
        orders: [
            {id:'1042', destination:'Boavista', parcels:2, status:'initiated', routeId:'R-88', products:[
                {description:'Laptop', category:'Electronics', weight_kg:2.4, volume_m3:0.03, created_at:'2026-10-03T14:20:00Z'},
                {description:'Documents', category:'Documents', weight_kg:0.6, volume_m3:0.004, created_at:'2026-10-03T14:20:00Z'}
            ]},
            {id:'1043', destination:'Matosinhos', parcels:1, status:'initiated', routeId:'R-88', products:[
                {description:'Parcel', category:'General', weight_kg:83, volume_m3:1.366, created_at:'2026-10-03T14:25:00Z'}
            ]},
            {id:'1044', destination:'Paranhos', parcels:1, status:'pending', routeId:null, products:[
                {description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-10-04T09:00:00Z'}
            ]},
            {id:'1039', destination:'Porto', parcels:1, status:'completed', routeId:'R-87', completedOn:'02 Oct', products:[
                {description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01, created_at:'2026-10-02T10:00:00Z'}
            ]}
        ]
    };
}

// Scope each browser-stored courier workflow to the signed-in demo email.
function cmsCourierOperationsStorageKey() {
    const email = (sessionStorage.getItem(cmsEmailKey) || 'courier@example.com').trim().toLowerCase();
    return cmsCourierOperationsKey + encodeURIComponent(email);
}

// Load a courier's operational preview and seed it once with assigned sample orders.
function cmsLoadCourierOperations() {
    const key = cmsCourierOperationsStorageKey();
    try {
        const stored = localStorage.getItem(key);
        if (stored === null) {
            const initial = cmsDefaultCourierOperations();
            localStorage.setItem(key, JSON.stringify(initial));
            cmsSyncCourierOrders(initial);
            return initial;
        }
        const operations = JSON.parse(stored);
        const valid = operations && Array.isArray(operations.routes) && Array.isArray(operations.orders) &&
            Number.isInteger(operations.nextRouteNumber) && operations.orders.every(order =>
                order && typeof order.id === 'string' &&
                ['pending','initiated','in-progress','completed','cancelled'].includes(order.status)
            );
        if (!valid) throw new Error('Stored Courier operations have an invalid format.');
        operations.routes.forEach(route => {
            if (!cmsAvailableCourierVehicles().some(vehicle => vehicle.id === route.vehicleId)) {
                route.vehicleId = cmsAvailableCourierVehicles()[0].id;
            }
        });
        const sharedOrders = cmsLoadDemoOrders() || [];
        const sampleOrders = cmsDefaultCourierOperations().orders;
        operations.orders.forEach(order => {
            const sharedOrder = sharedOrders.find(item => item.id === order.id);
            const sampleOrder = sampleOrders.find(item => item.id === order.id);
            if (!Array.isArray(order.products) || !order.products.length) {
                order.products = sharedOrder?.products || sampleOrder?.products || [{
                    description:'Parcel', category:'General', weight_kg:1, volume_m3:0.01,
                    created_at:new Date().toISOString()
                }];
            }
            order.parcels = order.products.length;
        });
        return operations;
    } catch (error) {
        console.error('Could not load demo Courier operations.', error);
        cmsToast('Could not load courier orders from this browser. Check browser storage and try again.');
        return null;
    }
}

// Persist a courier's current route and orders in this browser only.
function cmsSaveCourierOperations(operations) {
    try {
        localStorage.setItem(cmsCourierOperationsStorageKey(), JSON.stringify(operations));
        cmsSyncCourierOrders(operations);
        return true;
    } catch (error) {
        console.error('Could not save demo Courier operations.', error);
        cmsToast('Could not save courier route changes in this browser.');
        return false;
    }
}

// Find the courier's one route that is still being prepared or executed.
function cmsCurrentCourierRoute(operations) {
    return operations.routes.find(route => ['planning','active'].includes(route.status)) || null;
}

// Return an order's visible status label and matching dashboard badge style.
function cmsCourierOrderBadge(status) {
    const labels = {
        pending: 'Pending',
        initiated: 'Initiated',
        'in-progress': 'In Progress',
        completed: 'Completed',
        cancelled: 'Cancelled'
    };
    const styles = {
        pending: 'cms-badge-warning',
        initiated: 'cms-badge-warning',
        'in-progress': 'cms-badge-info',
        completed: 'cms-badge-success',
        cancelled: 'cms-badge-danger'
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

function cmsRenderDatabaseCourierCompletedOrders(orders) {
    const completedList = document.getElementById('courierCompletedOrders');
    if (!completedList) return;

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
        detail.textContent = order.destination + ' · Completed ' +
            cmsFormatCourierCompletionDateTime(order.completed_at) + ' · ' +
            order.product_count + ' ' + productLabel;
        card.append(header, detail);

        if (order.proof_type) {
            const proof = document.createElement('small');
            proof.className = 'd-block text-muted mt-1';
            proof.textContent = 'Proof: ' +
                (order.proof_type === 'photo' ? 'Photo' : 'Signature');
            card.appendChild(proof);
        }

        cmsAppendCourierProductDisclosure(card, order, 'completed');
        completedList.appendChild(card);
    });
}

// Close a route once every associated order is Completed or Cancelled.
function cmsCloseFinishedCourierRoutes(operations) {
    let changed = false;
    operations.routes.forEach(route => {
        const allOrdersAreFinal = route.orderIds.length > 0 && route.orderIds.every(id => {
            const order = operations.orders.find(item => item.id === id);
            return order && ['completed','cancelled'].includes(order.status);
        });
        if (['planning','active'].includes(route.status) && allOrdersAreFinal) {
            route.status = 'completed';
            changed = true;
        }
    });
    if (changed) cmsSaveCourierOperations(operations);
}

// Add selected Pending orders to a route and transition them to Initiated.
function cmsAddCourierOrdersToRoute(operations, route, orderIds) {
    if (!route || route.status !== 'planning') {
        cmsToast('Orders can only be added while the route is in preparation.');
        return false;
    }
    const orders = orderIds.map(id => operations.orders.find(order => order.id === id));
    if (!orders.length || orders.some(order => !order || order.status !== 'pending')) {
        cmsToast('Select one or more pending orders assigned to you.');
        return false;
    }
    orders.forEach(order => {
        order.status = 'initiated';
        order.routeId = route.id;
        route.orderIds.push(order.id);
    });
    if (!cmsSaveCourierOperations(operations)) return false;
    return true;
}

// Return an order to the pending list while its route is still being prepared.
function cmsRemoveCourierOrderFromRoute(operations, route, orderId) {
    if (!route || route.status !== 'planning') {
        cmsToast('Orders can only be removed while the route is in preparation.');
        return false;
    }
    const order = operations.orders.find(item => item.id === orderId);
    if (!order || order.routeId !== route.id || order.status !== 'initiated' ||
        !route.orderIds.includes(orderId)) {
        cmsToast('This order is not available to remove from the current route.');
        return false;
    }
    route.orderIds = route.orderIds.filter(id => id !== orderId);
    order.status = 'pending';
    order.routeId = null;
    if (!cmsSaveCourierOperations(operations)) return false;
    return true;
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
        option.textContent = vehicle.license_plate + ' · ' + vehicle.model;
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
        noRouteMessage.textContent = 'There is no open route. Assign selected paid orders to create a planning route.';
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
    if (cmsDatabaseCourierData) {
        cmsRenderDatabaseCourierRoute(cmsDatabaseCourierData);
        cmsUpdatePoolSelection(cmsDatabaseCourierData);
        return;
    }
    if (document.getElementById('courierAvailableOrders')) return;
    const pendingList = document.getElementById('courierPendingOrders');
    if (!pendingList) return;
    const operations = cmsLoadCourierOperations();
    if (!operations) return;
    cmsCloseFinishedCourierRoutes(operations);

    const route = cmsCurrentCourierRoute(operations);
    const routeOrders = route
        ? route.orderIds.map(id => operations.orders.find(order => order.id === id)).filter(Boolean)
        : [];
    const unroutedOrders = operations.orders.filter(order =>
        ['pending','cancelled'].includes(order.status) && !order.routeId
    );
    const routableOrders = unroutedOrders.filter(order => order.status === 'pending');
    const completedOrders = operations.orders.filter(order => order.status === 'completed');

    document.getElementById('courierActiveRouteCount').textContent = route ? '1' : '0';
    document.getElementById('courierRouteOrderCount').textContent = String(routeOrders.length);
    document.getElementById('courierCompletedOrderCount').textContent = String(completedOrders.length);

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
    const startRouteButton = document.getElementById('startCourierRoute');
    const createRouteButton = document.getElementById('createCourierRoute');

    const availableVehicles = cmsAvailableCourierVehicles();
    routeVehicle.replaceChildren(...availableVehicles.map(vehicle => {
        const option = document.createElement('option');
        option.value = vehicle.id;
        option.textContent = vehicle.id + ' · ' + vehicle.model;
        return option;
    }));

    if (route) {
        const preparing = route.status === 'planning';
        const assignedVehicle = cmsCourierVehicle(route.vehicleId);
        routeTitle.textContent = preparing ? 'Route in preparation' : 'Route in progress';
        routeReference.textContent = 'Route #' + route.id;
        routeStatus.textContent = preparing ? 'In preparation' : 'Active';
        routeStatus.className = 'cms-badge ' + (preparing ? 'cms-badge-warning' : 'cms-badge-info');
        routeStatus.classList.remove('d-none');
        routeDetails.classList.remove('d-none');
        noRouteMessage.classList.add('d-none');
        routeReferences.textContent = routeOrders.length
            ? routeOrders.map(order => '#' + order.id).join(' · ')
            : 'No orders yet';
        routeRule.textContent = preparing
            ? 'Orders can still be added'
            : 'Membership is locked during execution';
        routeVehicle.value = assignedVehicle.id;
        routeVehicleType.textContent = assignedVehicle.type;
        routeVehicle.disabled = !preparing;
        const totals = cmsCourierRouteCapacity(operations, route);
        const weightExceeded = totals.weight > assignedVehicle.maxWeightKg;
        const volumeExceeded = totals.volume > assignedVehicle.maxVolumeM3;
        const capacitySufficient = !weightExceeded && !volumeExceeded;
        capacityNotice.className = 'cms-alert mt-3 mb-0 ' +
            (capacitySufficient ? 'cms-alert-success' : 'cms-alert-danger');
        capacityNotice.textContent = capacitySufficient
            ? 'Vehicle capacity is sufficient: ' + cmsFormatCourierWeight(totals.weight) +
                ' / ' + cmsFormatCourierWeight(assignedVehicle.maxWeightKg) + ' kg; ' +
                cmsFormatCourierVolume(totals.volume) + ' / ' +
                cmsFormatCourierVolume(assignedVehicle.maxVolumeM3) + ' m³.'
            : 'Vehicle capacity exceeded: weight ' + cmsFormatCourierWeight(totals.weight) +
                ' / ' + cmsFormatCourierWeight(assignedVehicle.maxWeightKg) + ' kg (' +
                (weightExceeded ? 'weight limit exceeded' : 'within limit') + '); volume ' +
                cmsFormatCourierVolume(totals.volume) + ' / ' +
                cmsFormatCourierVolume(assignedVehicle.maxVolumeM3) + ' m³ (' +
                (volumeExceeded ? 'volume limit exceeded' : 'within limit') + ').';
        startRouteButton.classList.toggle('d-none', !preparing);
        startRouteButton.disabled = routeOrders.length === 0 || !capacitySufficient;
        createRouteButton.classList.add('d-none');
    } else {
        routeTitle.textContent = 'No active route';
        routeReference.textContent = 'Create a route, then add pending orders';
        routeStatus.classList.add('d-none');
        routeDetails.classList.add('d-none');
        noRouteMessage.classList.remove('d-none');
        startRouteButton.classList.add('d-none');
        routeVehicle.disabled = true;
        capacityNotice.classList.add('d-none');
        createRouteButton.classList.toggle('d-none', routableOrders.length === 0);
    }

    const routeOrderList = document.getElementById('courierRouteOrders');
    routeOrderList.replaceChildren();
    if (!routeOrders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = route ? 'No orders have been added to this route yet.' : 'There are no orders on a route.';
        routeOrderList.appendChild(empty);
    }
    routeOrders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between align-items-center';
        const reference = document.createElement('strong');
        reference.textContent = '#' + order.id;
        header.append(reference, cmsCourierOrderBadge(order.status));
        const detail = document.createElement('small');
        detail.textContent = order.destination + ' · ' + order.parcels + (order.parcels === 1 ? ' parcel' : ' parcels');
        card.append(header, detail, cmsBuildProductTable(order.products));
        if (route?.status === 'planning') {
            const actionContainer = document.createElement('div');
            actionContainer.className = 'text-right mt-2';
            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'btn btn-sm btn-outline-danger';
            removeButton.dataset.removeCourierOrder = order.id;
            removeButton.textContent = 'Remove from route';
            actionContainer.appendChild(removeButton);
            card.appendChild(actionContainer);
        }
        routeOrderList.appendChild(card);
    });

    pendingList.replaceChildren();
    if (!unroutedOrders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'There are no pending or returned orders assigned to you.';
        pendingList.appendChild(empty);
    }
    unroutedOrders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between align-items-center';
        const reference = document.createElement('strong');
        reference.textContent = '#' + order.id;
        header.append(reference, cmsCourierOrderBadge(order.status));
        const detail = document.createElement('small');
        detail.textContent = order.destination + ' · ' + order.parcels + (order.parcels === 1 ? ' parcel' : ' parcels');
        card.append(header, detail);

        if (order.status === 'cancelled') {
            const note = document.createElement('small');
            note.className = 'd-block text-muted mt-2';
            note.textContent = 'Cancelled and returned to your order list; it cannot be added to a route.';
            card.appendChild(note);
        } else if (route?.status === 'planning') {
            const actionContainer = document.createElement('div');
            actionContainer.className = 'text-right mt-2';
            const addButton = document.createElement('button');
            addButton.type = 'button';
            addButton.className = 'btn btn-sm btn-outline-primary';
            addButton.dataset.addCourierOrder = order.id;
            addButton.textContent = 'Add to current route';
            actionContainer.appendChild(addButton);
            card.appendChild(actionContainer);
        } else if (route?.status === 'active') {
            const note = document.createElement('small');
            note.className = 'd-block text-muted mt-2';
            note.textContent = 'Available for the next route';
            card.appendChild(note);
        } else {
            const note = document.createElement('small');
            note.className = 'd-block text-muted mt-2';
            note.textContent = 'Create a route to add this order.';
            card.appendChild(note);
        }
        cmsAppendCourierProductDisclosure(card, order, 'unrouted');
        pendingList.appendChild(card);
    });
    const completedList = document.getElementById('courierCompletedOrders');
    completedList.replaceChildren();
    if (!completedOrders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'No completed orders yet.';
        completedList.appendChild(empty);
    }
    completedOrders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between align-items-center';
        const reference = document.createElement('strong');
        reference.textContent = '#' + order.id;
        header.append(reference, cmsCourierOrderBadge(order.status));
        const detail = document.createElement('small');
        detail.textContent = order.destination + (order.completedOn ? ' · Completed ' + order.completedOn : '');
        card.append(header, detail);
        cmsAppendCourierProductDisclosure(card, order, 'completed');
        completedList.appendChild(card);
    });
}

// Bind route creation and order association controls on the courier dashboard only.
function cmsInitCourierDashboard() {
    const pendingList = document.getElementById('courierPendingOrders');
    if (!pendingList) return;
    const routeOrderList = document.getElementById('courierRouteOrders');
    const routeVehicle = document.getElementById('courierRouteVehicle');
    document.getElementById('courierCompletedOrders')?.addEventListener('click', event => {
        const productToggle = event.target.closest('[data-courier-product-toggle]');
        if (productToggle) cmsToggleCourierProductDisclosure(event.currentTarget, productToggle);
    });

    if (document.getElementById('courierAvailableOrders')) {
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

        routeVehicle.addEventListener('change', async () => {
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
                cmsUpdatePoolSelection(cmsDatabaseCourierData);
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
                cmsToast('Route vehicle updated to ' + vehicle.license_plate + '.');
            } catch (error) {
                console.error('Could not update the route vehicle.', error);
                cmsToast(error.message || 'Could not update the route vehicle.');
                cmsRenderCourierDashboard();
            }
        });
        return;
    }

    cmsRenderCourierDashboard();

    routeVehicle.addEventListener('change', async () => {
        const operations = cmsLoadCourierOperations();
        const route = operations && cmsCurrentCourierRoute(operations);
        const vehicle = cmsAvailableCourierVehicles().find(item => item.id === routeVehicle.value);
        if (!operations || !route || route.status !== 'planning' || !vehicle) {
            cmsToast('Choose an available vehicle while the route is in preparation.');
            cmsRenderCourierDashboard();
            return;
        }
        if (cmsDatabaseCurrentRouteId !== null) {
            try {
                const result = await cmsAuthRequest('api/courier/orders.php', 'POST', {
                    action: 'set_route_vehicle',
                    route_id: cmsDatabaseCurrentRouteId,
                    vehicle_id: Number(vehicle.id)
                });
                route.vehicleId = vehicle.id;
                cmsSaveCourierOperations(operations);
                cmsRenderCourierDashboard();
                await cmsRefreshCourierAvailableOrders();
                cmsToast('Route vehicle updated to ' + result.vehicle.license_plate + '.');
            } catch (error) {
                cmsToast(error.message || 'Could not update the route vehicle.');
                cmsRenderCourierDashboard();
            }
        } else {
            route.vehicleId = vehicle.id;
            if (cmsSaveCourierOperations(operations)) {
                cmsRenderCourierDashboard();
                cmsToast('Vehicle selected for the next route.');
            }
        }
    });

    routeOrderList.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-courier-order]');
        if (!button) return;
        const operations = cmsLoadCourierOperations();
        const route = operations && cmsCurrentCourierRoute(operations);
        const orderId = button.dataset.removeCourierOrder;
        if (operations && cmsRemoveCourierOrderFromRoute(operations, route, orderId)) {
            cmsRenderCourierDashboard();
            cmsToast('Order #' + orderId + ' returned to the pending orders list.');
        }
    });

    pendingList.addEventListener('click', event => {
        const productToggle = event.target.closest('[data-courier-product-toggle]');
        if (productToggle) {
            cmsToggleCourierProductDisclosure(pendingList, productToggle);
            return;
        }
        const button = event.target.closest('[data-add-courier-order]');
        if (!button) return;
        const operations = cmsLoadCourierOperations();
        const route = operations && cmsCurrentCourierRoute(operations);
        if (operations && cmsAddCourierOrdersToRoute(operations, route, [button.dataset.addCourierOrder])) {
            cmsRenderCourierDashboard();
            cmsToast('Order #' + button.dataset.addCourierOrder + ' added to the route as Initiated.');
        }
    });

    document.getElementById('createCourierRoute')?.addEventListener('click', () => {
        const operations = cmsLoadCourierOperations();
        if (!operations || cmsCurrentCourierRoute(operations)) return;
        if (!operations.orders.some(order => order.status === 'pending' && !order.routeId)) {
            cmsToast('There are no pending orders available for a new route.');
            return;
        }
        const routeId = 'R-' + operations.nextRouteNumber++;
        const route = {id:routeId, status:'planning', orderIds:[], vehicleId:cmsAvailableCourierVehicles()[0].id};
        operations.routes.push(route);
        if (!cmsSaveCourierOperations(operations)) return;
        cmsRenderCourierDashboard();
        cmsToast('Route #' + routeId + ' created. Add pending orders from the list.');
    });

    document.getElementById('startCourierRoute')?.addEventListener('click', () => {
        const operations = cmsLoadCourierOperations();
        const route = operations && cmsCurrentCourierRoute(operations);
        if (!operations || !route || route.status !== 'planning' || !route.orderIds.length) return;
        const vehicle = cmsCourierVehicle(route.vehicleId);
        const totals = cmsCourierRouteCapacity(operations, route);
        const exceededLimits = [];
        if (totals.weight > vehicle.maxWeightKg) {
            exceededLimits.push('weight ' + cmsFormatCourierWeight(totals.weight) + ' kg exceeds ' +
                vehicle.id + ' limit of ' + cmsFormatCourierWeight(vehicle.maxWeightKg) + ' kg');
        }
        if (totals.volume > vehicle.maxVolumeM3) {
            exceededLimits.push('volume ' + cmsFormatCourierVolume(totals.volume) + ' m³ exceeds ' +
                vehicle.id + ' limit of ' + cmsFormatCourierVolume(vehicle.maxVolumeM3) + ' m³');
        }
        if (exceededLimits.length) {
            cmsToast('Cannot start route: ' + exceededLimits.join('; ') + '.');
            return;
        }
        route.status = 'active';
        if (!cmsSaveCourierOperations(operations)) return;
        cmsRenderCourierDashboard();
        cmsToast('Route started. No more orders can be added to it.');
    });

    // Keep this courier's dashboard current if another tab updates the same demo workflow.
    const storageKey = cmsCourierOperationsStorageKey();
    window.addEventListener('storage', event => {
        if (event.key === storageKey) cmsRenderCourierDashboard();
    });
}

async function cmsLoadCourierVehiclesPage() {
    const form = document.getElementById('vehicleForm');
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
            cell.colSpan = 10;
            cell.className = 'text-muted';
            cell.textContent = 'No vehicles registered yet.';
            row.appendChild(cell);
            tableBody.appendChild(row);
        } else {
            result.vehicles.forEach(vehicle => {
                const row = document.createElement('tr');
                const status = String(vehicle.approval_status).toLowerCase();
                const statusClass = status === 'approved'
                    ? 'cms-badge-success'
                    : status === 'rejected'
                        ? 'cms-badge-danger'
                        : 'cms-badge-warning';
                const statusLabel = status.charAt(0).toUpperCase() + status.slice(1);
                const formatDate = value => value
                    ? new Date(value + 'T00:00:00').toLocaleDateString('en-GB', {
                        day: '2-digit', month: 'short', year: 'numeric'
                    })
                    : 'Not provided';
                [
                    vehicle.license_plate,
                    vehicle.model,
                    vehicle.type_name,
                    Number(vehicle.max_weight_kg).toFixed(3) + ' kg',
                    Number(vehicle.max_vol_m3).toFixed(3) + ' m³',
                    formatDate(vehicle.insurance_expiry_date),
                    vehicle.insurance_expiry_doc || 'Not uploaded',
                    formatDate(vehicle.inspection_expiry_date),
                    vehicle.inspection_expiry_doc || 'Not uploaded'
                ].forEach(value => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    row.appendChild(cell);
                });
                const statusCell = document.createElement('td');
                const badge = document.createElement('span');
                badge.className = 'cms-badge ' + statusClass;
                badge.textContent = statusLabel;
                statusCell.appendChild(badge);
                row.appendChild(statusCell);
                tableBody.appendChild(row);
            });
        }

        const typeSelect = form.elements.type_id;
        typeSelect.disabled = false;
        typeSelect.replaceChildren();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select vehicle type';
        typeSelect.appendChild(placeholder);
        result.vehicle_types.forEach(type => {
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
        };
    } catch (error) {
        console.error('Could not load Courier vehicles.', error);
        tableBody.textContent = '';
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 10;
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

async function cmsSubmitCourierVehicle(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!cmsValidate(form)) return;

    const submitButton = form.querySelector('button[type="submit"]');
    if (submitButton) submitButton.disabled = true;
    try {
        const result = await cmsAuthRequest('api/courier/vehicles.php', 'POST', {
            license_plate: form.elements.license_plate.value.trim(),
            model: form.elements.model.value.trim(),
            type_id: Number(form.elements.type_id.value),
            insurance_expiry_date: form.elements.insurance_expiry_date.value,
            inspection_expiry_date: form.elements.inspection_expiry_date.value
        });
        cmsToast(result.message || 'Vehicle submitted for review.');
        form.reset();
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

function cmsCourierAssignmentBlockMessage(reason) {
    const messages = {
        active_route: 'Finish your active database route before assigning more orders.',
        multiple_planning_routes: 'More than one route is being prepared. Contact an Admin.',
        no_approved_vehicle: 'You need an approved vehicle to receive orders.'
    };
    return messages[reason] || 'Orders cannot currently be assigned to this Courier.';
}

function cmsSelectedPoolOrderIds() {
    return [...document.querySelectorAll('[data-select-paid-courier-order]:checked')]
        .map(input => Number(input.dataset.selectPaidCourierOrder))
        .filter(Number.isInteger);
}

function cmsUpdatePoolSelection(result) {
    const selectedIds = cmsSelectedPoolOrderIds();
    const selectedOrders = (result?.orders || [])
        .filter(order => selectedIds.includes(Number(order.id)));
    const selectedWeight = selectedOrders.reduce((total, order) =>
        total + (order.products || []).reduce((sum, product) =>
            sum + (Number(product.weight_kg) || 0), 0), 0);
    const selectedVolume = selectedOrders.reduce((total, order) =>
        total + (order.products || []).reduce((sum, product) =>
            sum + (Number(product.volume_m3) || 0), 0), 0);

    const routeWeight = Number(result?.route?.weight_kg || 0);
    const routeVolume = Number(result?.route?.volume_m3 || 0);
    const selectedVehicleId = document.getElementById('courierRouteVehicle')?.value;
    const vehicle = result?.route?.vehicle ||
        (result?.approved_vehicles || []).find(item =>
            String(item.vehicle_id) === String(selectedVehicleId)
        ) ||
        result?.vehicle ||
        null;
    const maxWeight = Number(vehicle?.max_weight_kg || 0);
    const maxVolume = Number(vehicle?.max_vol_m3 || 0);
    const totalWeight = routeWeight + selectedWeight;
    const totalVolume = routeVolume + selectedVolume;

    const count = document.getElementById('courierSelectedOrderCount');
    const totals = document.getElementById('courierSelectedOrderTotals');
    const warning = document.getElementById('courierPoolCapacityWarning');
    const assignButton = document.getElementById('assignSelectedCourierOrders');
    if (count) count.textContent = String(selectedIds.length);
    if (totals) {
        totals.textContent = selectedIds.length
            ? 'Selection: ' + selectedWeight.toFixed(3) + ' kg / ' +
                selectedVolume.toFixed(3) + ' m³'
            : 'No orders selected';
    }
    if (warning) {
        if (!selectedIds.length) {
            warning.textContent = 'Select one or more paid orders.';
            warning.className = 'cms-alert cms-alert-info mb-3';
        } else if (!vehicle) {
            warning.textContent = 'Select an approved vehicle before assigning the route.';
            warning.className = 'cms-alert cms-alert-warning mb-3';
        } else if (totalWeight > maxWeight || totalVolume > maxVolume) {
            warning.textContent = 'The cumulative selection exceeds capacity: ' +
                totalWeight.toFixed(3) + ' / ' + maxWeight.toFixed(3) + ' kg; ' +
                totalVolume.toFixed(3) + ' / ' + maxVolume.toFixed(3) + ' m³.';
            warning.className = 'cms-alert cms-alert-danger mb-3';
        } else {
            warning.textContent = 'Cumulative capacity is sufficient: ' +
                totalWeight.toFixed(3) + ' / ' + maxWeight.toFixed(3) + ' kg; ' +
                totalVolume.toFixed(3) + ' / ' + maxVolume.toFixed(3) + ' m³.';
            warning.className = 'cms-alert cms-alert-success mb-3';
        }
    }
    if (assignButton) {
        assignButton.disabled = selectedIds.length === 0 || !result?.can_assign ||
            !vehicle || totalWeight > maxWeight || totalVolume > maxVolume;
    }
}

async function cmsRefreshCourierAvailableOrders() {
    const list = document.getElementById('courierAvailableOrders');
    const notice = document.getElementById('courierAvailableOrdersNotice');
    if (!list || !notice) return;
    const requestId = ++cmsCourierDashboardRequestId;
    const routeVehicle = document.getElementById('courierRouteVehicle');
    list.replaceChildren();
    const loading = document.createElement('p');
    loading.className = 'text-muted mb-0';
    loading.textContent = 'Loading confirmed, unassigned orders...';
    list.appendChild(loading);

    try {
        const result = await cmsAuthRequest('api/courier/orders.php', 'GET');
        if (requestId !== cmsCourierDashboardRequestId) return;
        const dashboard = result.dashboard;
        if (!Array.isArray(result.orders) || !Array.isArray(result.completed_orders) ||
            result.completed_orders.some(order =>
                !order || !Number.isSafeInteger(Number(order.id)) || Number(order.id) < 1 ||
                order.status !== 'completed' || typeof order.destination !== 'string' ||
                (order.completed_at !== null && typeof order.completed_at !== 'string') ||
                !Number.isInteger(order.product_count) || order.product_count < 0 ||
                !Array.isArray(order.products) || order.product_count !== order.products.length ||
                ![null, 'photo', 'signature'].includes(order.proof_type)
            ) || typeof result.can_assign !== 'boolean' ||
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
        cmsDatabaseCurrentRouteId = result.current_route?.route_id
            ? Number(result.current_route.route_id)
            : null;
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

        if (result.assignment_block_reason) {
            notice.textContent = cmsCourierAssignmentBlockMessage(result.assignment_block_reason);
        } else if (result.current_route?.status === 'planning') {
            notice.textContent = 'New orders will be added to planning route #' +
                result.current_route.route_id + '.';
        } else {
            notice.textContent = 'Assign selected paid orders to create a planning route with the selected approved vehicle.';
        }

        list.replaceChildren();
        if (!result.orders.length) {
            const empty = document.createElement('p');
            empty.className = 'text-muted mb-0';
            empty.textContent = 'There are no paid, unassigned orders available.';
            list.appendChild(empty);
        }

        result.orders.forEach(order => {
            const card = document.createElement('div');
            card.className = 'cms-order-card mb-3';
            const header = document.createElement('div');
            header.className = 'd-flex justify-content-between align-items-center';
            const selection = document.createElement('label');
            selection.className = 'mb-0 mr-2';
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'mr-2';
            checkbox.dataset.selectPaidCourierOrder = String(order.id);
            checkbox.disabled = !result.can_assign;
            selection.appendChild(checkbox);
            const reference = document.createElement('strong');
            reference.textContent = '#' + order.id;
            selection.appendChild(reference);
            const badges = document.createElement('div');
            badges.className = 'd-flex align-items-center';
            badges.append(cmsCourierOrderBadge('pending'));
            const paymentBadge = document.createElement('span');
            paymentBadge.className = 'cms-badge cms-badge-success ml-2';
            paymentBadge.textContent = 'Payment confirmed';
            badges.appendChild(paymentBadge);
            header.append(selection, badges);

            const detail = document.createElement('small');
            detail.className = 'd-block mt-2';
            detail.textContent = (order.clientName || 'Client') + ' · ' +
                order.pickup + ' → ' + order.destination + ' · ' +
                cmsFormatCurrency(order.totalPrice, 'EUR');
            card.append(header, detail);
            cmsAppendCourierProductDisclosure(card, order, 'available');

            list.appendChild(card);
        });
    } catch (error) {
        if (requestId !== cmsCourierDashboardRequestId) return;
        console.error('Could not load paid Courier orders.', error);
        cmsDatabaseCourierData = null;
        cmsDatabaseCurrentRouteId = null;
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
        notice.textContent = 'Could not load paid orders.';
        const assignButton = document.getElementById('assignSelectedCourierOrders');
        const selectedCount = document.getElementById('courierSelectedOrderCount');
        const selectedTotals = document.getElementById('courierSelectedOrderTotals');
        if (assignButton) assignButton.disabled = true;
        if (selectedCount) selectedCount.textContent = '0';
        if (selectedTotals) selectedTotals.textContent = 'No orders selected';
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
        list.replaceChildren();
        const message = document.createElement('p');
        message.className = 'text-danger mb-0';
        message.textContent = error.message || 'Please refresh the page and try again.';
        list.appendChild(message);
    }
}

function cmsInitCourierAvailableOrders() {
    const list = document.getElementById('courierAvailableOrders');
    if (!list) return;
    cmsRefreshCourierAvailableOrders();
    window.addEventListener('focus', cmsRefreshCourierAvailableOrders);
    list.addEventListener('change', event => {
        if (event.target.matches('[data-select-paid-courier-order]')) {
            cmsUpdatePoolSelection(cmsDatabaseCourierData);
        }
    });
    document.getElementById('assignSelectedCourierOrders')?.addEventListener('click', async event => {
        const orderIds = cmsSelectedPoolOrderIds();
        if (!orderIds.length) {
            cmsToast('Select at least one paid order.');
            return;
        }
        const vehicleId = Number(document.getElementById('courierRouteVehicle')?.value ||
            cmsDatabaseCourierData?.vehicle?.vehicle_id ||
            cmsDatabaseCourierData?.route?.vehicle?.vehicle_id);
        const approvedVehicleSelected = cmsApprovedCourierVehicles.some(vehicle =>
            Number(vehicle.vehicle_id) === vehicleId
        );
        if (!Number.isInteger(vehicleId) || vehicleId < 1 || !approvedVehicleSelected) {
            cmsToast('Select an approved vehicle.');
            return;
        }
        event.currentTarget.disabled = true;
        try {
            const result = await cmsAuthRequest('api/courier/orders.php', 'POST', {
                action: 'assign_pool',
                order_ids: orderIds,
                vehicle_id: vehicleId
            });
            cmsToast(result.order_ids.length + ' orders assigned to route #' + result.route_id + '.');
            await cmsRefreshCourierAvailableOrders();
        } catch (error) {
            console.error('Could not assign the selected orders.', error);
            cmsToast(error.message || 'Could not assign the selected orders.');
            event.currentTarget.disabled = false;
        }
    });
    list.addEventListener('click', async event => {
        const productToggle = event.target.closest('[data-courier-product-toggle]');
        if (productToggle) {
            cmsToggleCourierProductDisclosure(list, productToggle);
        }
    });
}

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
        document.getElementById('courierAssignedVehicleRegistration').textContent =
            vehicle.license_plate || '—';
        document.getElementById('courierAssignedVehicle').textContent =
            (vehicle.license_plate || '—') + ' · ' + (vehicle.model || 'Unknown model') +
            (vehicle.type_name ? ' · ' + vehicle.type_name : '');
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
        cmsRenderCourierRouteProgress(route, payload);
    });
}

function cmsRenderCourierRouteProgress(route, payload) {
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

    confirmPickup.classList.toggle('d-none', !active || !next || next.type !== 'pickup');
    if (confirmPickup.dataset.confirming !== 'true') confirmPickup.disabled = false;
    confirmPickup.dataset.routeId = String(route.route_id);
    confirmPickup.dataset.orderId = next && next.type === 'pickup' ? String(next.order_id) : '';
    const proofOrderId = active && next && next.type === 'delivery'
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
        } catch (error) {
            console.error('Could not finish the route.', error);
            cmsToast(error.message || 'Could not finish the route.');
            button.disabled = false;
        }
    });
}

/*
 * The legacy preview helpers below are retained for non-database demo pages.
 */
function cmsCurrentCourierRouteOrder(operations, route) {
    if (!route) return null;
    return route.orderIds
        .map(id => operations.orders.find(order => order.id === id))
        .find(order => order && !['completed','cancelled'].includes(order.status)) || null;
}

function cmsClearCourierProof() {
    const fileInput = document.getElementById('deliveryPhoto');
    const canvas = document.getElementById('signaturePad');
    if (fileInput) fileInput.value = '';
    if (canvas) {
        canvas.clearSignature?.();
        canvas.dataset.signatureDrawn = 'false';
    }
}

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

// Render the current route, its order list, and controls for its first unfinished order.
function cmsRenderCourierRoute(operations) {
    const activeRoute = cmsCurrentCourierRoute(operations);
    const displayRoute = activeRoute || operations.routes[operations.routes.length - 1] || null;
    const routeOrders = displayRoute
        ? displayRoute.orderIds.map(id => operations.orders.find(order => order.id === id)).filter(Boolean)
        : [];
    const currentOrder = activeRoute?.status === 'active'
        ? cmsCurrentCourierRouteOrder(operations, activeRoute)
        : null;

    const title = document.getElementById('courierActiveRouteTitle');
    const stops = document.getElementById('courierRouteStops');
    const routeStatus = document.getElementById('courierActiveRouteStatus');
    const orderPanel = document.getElementById('activeOrderPanel');
    const unavailable = document.getElementById('courierRouteUnavailable');
    const proofPanel = document.getElementById('proofPanel');
    const advance = document.getElementById('advanceStatus');
    const cancel = document.getElementById('cancelDelivery');
    const previousOrderId = proofPanel.dataset.currentOrderId || '';
    const currentOrderId = currentOrder ? currentOrder.id : '';
    if (previousOrderId && previousOrderId !== currentOrderId) cmsClearCourierProof();
    proofPanel.dataset.currentOrderId = currentOrderId;

    title.textContent = activeRoute ? 'Active Route #' + activeRoute.id : 'No active route';
    stops.textContent = displayRoute
        ? ['FEUP', ...routeOrders.map(order => 'Order #' + order.id)].join(' → ')
        : 'No route selected';
    if (activeRoute) {
        routeStatus.textContent = activeRoute.status === 'active' ? 'Active' : 'In preparation';
        routeStatus.className = 'cms-badge ' + (activeRoute.status === 'active' ? 'cms-badge-info' : 'cms-badge-warning');
        routeStatus.classList.remove('d-none');
    } else {
        routeStatus.classList.add('d-none');
    }

    if (displayRoute) {
        const vehicle = cmsCourierVehicle(displayRoute.vehicleId);
        const totals = cmsCourierRouteCapacity(operations, displayRoute);
        const assignedVehicle = document.getElementById('courierAssignedVehicle');
        document.getElementById('courierAssignedVehicleRegistration').textContent = vehicle.id;
        assignedVehicle.textContent = vehicle.id + ' · ' + vehicle.model;
        document.getElementById('courierVehicleUsedWeight').textContent = cmsFormatCourierWeight(totals.weight);
        document.getElementById('courierVehicleMaxWeight').textContent = cmsFormatCourierWeight(vehicle.maxWeightKg);
        document.getElementById('courierVehicleUsedVolume').textContent = cmsFormatCourierVolume(totals.volume);
        document.getElementById('courierVehicleMaxVolume').textContent = cmsFormatCourierVolume(vehicle.maxVolumeM3);
        document.getElementById('courierVehicleWeightCapacity').style.width =
            Math.min(100, totals.weight / vehicle.maxWeightKg * 100) + '%';
        document.getElementById('courierVehicleVolumeCapacity').style.width =
            Math.min(100, totals.volume / vehicle.maxVolumeM3 * 100) + '%';
        const weightExceeded = totals.weight > vehicle.maxWeightKg;
        const volumeExceeded = totals.volume > vehicle.maxVolumeM3;
        const capacityNotice = document.getElementById('courierVehicleCapacityNotice');
        capacityNotice.className = 'cms-alert mb-0 ' +
            (weightExceeded || volumeExceeded ? 'cms-alert-danger' : 'cms-alert-success');
        document.getElementById('courierVehicleCapacityTitle').textContent =
            weightExceeded || volumeExceeded ? 'Vehicle capacity exceeded' : 'Vehicle capacity is suitable';
        document.getElementById('courierVehicleCapacityDetails').textContent =
            (weightExceeded ? 'Weight limit exceeded. ' : '') +
            (volumeExceeded ? 'Volume limit exceeded. ' : '') +
            'Route uses ' + cmsFormatCourierWeight(totals.weight) + ' of ' +
            cmsFormatCourierWeight(vehicle.maxWeightKg) + ' kg and ' +
            cmsFormatCourierVolume(totals.volume) + ' of ' +
            cmsFormatCourierVolume(vehicle.maxVolumeM3) + ' m³.';
    }

    const routeOrderList = document.getElementById('courierRouteOrderList');
    routeOrderList.replaceChildren();
    if (!routeOrders.length) {
        const empty = document.createElement('p');
        empty.className = 'text-muted mb-0';
        empty.textContent = 'There are no orders on this route.';
        routeOrderList.appendChild(empty);
    }
    routeOrders.forEach(order => {
        const card = document.createElement('div');
        card.className = 'cms-order-card mb-3';
        const header = document.createElement('div');
        header.className = 'd-flex justify-content-between align-items-center';
        const reference = document.createElement('strong');
        reference.textContent = '#' + order.id;
        header.append(reference, cmsCourierOrderBadge(order.status));
        const detail = document.createElement('small');
        detail.textContent = order.destination + ' · ' + order.parcels + (order.parcels === 1 ? ' parcel' : ' parcels');
        card.append(header, detail);
        cmsAppendCourierProductDisclosure(card, order, 'route');
        if (order.proofFile) {
            const proof = document.createElement('small');
            proof.className = 'd-block text-muted';
            proof.textContent = order.proofType === 'signature'
                ? 'Proof: Digital signature'
                : 'Proof file: ' + order.proofFile;
            card.appendChild(proof);
        }
        routeOrderList.appendChild(card);
    });

    if (!currentOrder) {
        orderPanel.classList.add('d-none');
        proofPanel.classList.add('d-none');
        unavailable.classList.remove('d-none');
        unavailable.textContent = activeRoute
            ? 'Start this route from the Courier Dashboard before updating its orders.'
            : 'There is no active route. Prepare and start a route from the Courier Dashboard.';
        return;
    }

    orderPanel.classList.remove('d-none');
    unavailable.classList.add('d-none');
    document.getElementById('currentOrderTitle').textContent = 'Current order #' + currentOrder.id;
    document.getElementById('currentOrderPickup').textContent = 'FEUP';
    document.getElementById('currentOrderDestination').textContent = currentOrder.destination;
    document.getElementById('currentOrderAttempt').textContent = String(currentOrder.attempt || 1);
    document.getElementById('currentOrderItems').textContent = String(currentOrder.parcels);
    cmsRenderProductRows(document.getElementById('currentOrderProducts'), currentOrder.products);

    const status = document.getElementById('orderStatus');
    const badge = cmsCourierOrderBadge(currentOrder.status);
    status.textContent = badge.textContent;
    status.className = badge.className;
    status.dataset.status = currentOrder.status;

    const proofRequired = Boolean(currentOrder.proofRequired);
    proofPanel.classList.toggle('d-none', !proofRequired);
    advance.disabled = proofRequired;
    advance.textContent = currentOrder.status === 'initiated'
        ? 'Start delivery'
        : proofRequired ? 'Proof required' : 'Request delivery proof';
    cancel.disabled = false;

    const currentStep = currentOrder.status === 'initiated' ? 0 : proofRequired ? 2 : 1;
    const timeline = document.getElementById('courierOrderTimeline');
    [...timeline.children].forEach((item, index) => {
        item.classList.toggle('current', index === currentStep);
        item.classList.toggle('upcoming', index > currentStep);
        item.classList.toggle('done', index < currentStep);
    });
}

// Attach persistent order controls and simulated proof submission on the Active Route page.
function cmsInitCourierRoute() {
    const advance = document.getElementById('advanceStatus');
    if (!advance) return;
    const operations = cmsLoadCourierOperations();
    if (!operations) return;
    cmsCloseFinishedCourierRoutes(operations);
    cmsRenderCourierRoute(operations);

    document.getElementById('courierRouteOrderList')?.addEventListener('click', event => {
        const productToggle = event.target.closest('[data-courier-product-toggle]');
        if (productToggle) cmsToggleCourierProductDisclosure(event.currentTarget, productToggle);
    });

    advance.addEventListener('click', () => {
        const currentOperations = cmsLoadCourierOperations();
        const route = currentOperations && cmsCurrentCourierRoute(currentOperations);
        const order = route && cmsCurrentCourierRouteOrder(currentOperations, route);
        if (!currentOperations || !route || route.status !== 'active' || !order) return;
        if (order.status === 'initiated') {
            order.status = 'in-progress';
            if (!cmsSaveCourierOperations(currentOperations)) return;
            cmsRenderCourierRoute(currentOperations);
            cmsToast('Order #' + order.id + ' is now In Progress.');
            return;
        }
        if (order.status === 'in-progress') {
            order.proofRequired = true;
            if (!cmsSaveCourierOperations(currentOperations)) return;
            cmsRenderCourierRoute(currentOperations);
            cmsToast('Choose a photo or draw a signature to complete order #' + order.id + '.');
        }
    });

    document.getElementById('cancelDelivery')?.addEventListener('click', () => {
        const currentOperations = cmsLoadCourierOperations();
        const route = currentOperations && cmsCurrentCourierRoute(currentOperations);
        const order = route && cmsCurrentCourierRouteOrder(currentOperations, route);
        if (!currentOperations || !route || route.status !== 'active' || !order) return;
        order.status = 'cancelled';
        order.routeId = null;
        route.orderIds = route.orderIds.filter(id => id !== order.id);
        if (!route.orderIds.length) route.status = 'completed';
        delete order.proofRequired;
        if (!cmsSaveCourierOperations(currentOperations)) return;
        cmsCloseFinishedCourierRoutes(currentOperations);
        cmsClearCourierProof();
        cmsRenderCourierRoute(currentOperations);
        cmsToast('Order #' + order.id + ' was cancelled and returned to your order list.');
    });

    document.getElementById('submitProof')?.addEventListener('click', () => {
        const fileInput = document.getElementById('deliveryPhoto');
        const file = fileInput?.files?.[0];
        const hasPhoto = Boolean(file && file.type.startsWith('image/'));
        const canvas = document.getElementById('signaturePad');
        const hasSignature = canvas?.dataset.signatureDrawn === 'true';
        if (!hasPhoto && !hasSignature) {
            cmsToast('Choose a valid photo or draw a signature before completing this order.');
            return;
        }
        const currentOperations = cmsLoadCourierOperations();
        const route = currentOperations && cmsCurrentCourierRoute(currentOperations);
        const order = route && cmsCurrentCourierRouteOrder(currentOperations, route);
        if (!currentOperations || !route || route.status !== 'active' || !order || !order.proofRequired) {
            cmsToast('The active order is not ready for proof submission.');
            return;
        }
        order.status = 'completed';
        order.proofType = hasPhoto ? 'photo' : 'signature';
        order.proofFile = hasPhoto ? file.name : 'Digital signature';
        order.completedAt = new Date().toISOString();
        order.completedOn = new Date().toLocaleDateString('en-GB', {day:'2-digit', month:'short'});
        delete order.proofRequired;
        if (!cmsSaveCourierOperations(currentOperations)) return;
        cmsCloseFinishedCourierRoutes(currentOperations);
        fileInput.value = '';
        canvas?.clearSignature?.();
        cmsRenderCourierRoute(currentOperations);
        cmsToast('Order #' + order.id + ' completed.');
    });

    // Synchronize route details if another browser tab updates the courier's demo orders.
    const storageKey = cmsCourierOperationsStorageKey();
    window.addEventListener('storage', event => {
        if (event.key !== storageKey) return;
        const updatedOperations = cmsLoadCourierOperations();
        if (updatedOperations) cmsRenderCourierRoute(updatedOperations);
    });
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
                window.location.assign(cmsRoleHome(user.role));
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
        const updateRoleHint = () => {
            if (roleHint && roleSelect) {
                const applyingForStaff = roleSelect.value === 'staff';
                roleHint.textContent = applyingForStaff
                    ? 'Staff registration submits a database application. An Admin must approve it before sign-in.'
                    : 'Client and Courier accounts are created in the database and signed in automatically.';
                if (submitButton) {
                    submitButton.textContent = applyingForStaff ? 'Submit Staff Application' : 'Create Account';
                }
            }
        };
        roleSelect?.addEventListener('change', updateRoleHint);
        updateRoleHint();
        registerForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (!cmsValidate(registerForm)) return;
            const role = registerForm.elements['role'].value;
            const profile = {
                name: registerForm.elements.name.value.trim(),
                username: registerForm.elements.username.value.trim(),
                email: registerForm.elements.email.value.trim(),
                phone: registerForm.elements.phone.value.trim(),
                nif: registerForm.elements.nif.value.trim(),
                role,
                password: registerForm.elements.password.value
            };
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
            validateUsername();
            validateNif();
            submitButton.disabled = false;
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
            if (!cmsValidate(accountProfileForm)) return;
            const updatedProfile = {
                name: accountProfileForm.elements.name.value.trim(),
                username: accountProfileForm.elements.username.value.trim(),
                phone: accountProfileForm.elements.phone.value.trim(),
                nif: accountProfileForm.elements.nif.value.trim()
            };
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
    const setVehicleExpiryDateMinimums = () => {
        const today = new Date();
        const todayValue = [
            today.getFullYear(),
            String(today.getMonth() + 1).padStart(2, '0'),
            String(today.getDate()).padStart(2, '0')
        ].join('-');
        ['insurance_expiry_date', 'inspection_expiry_date'].forEach(name => {
            vehicleForm.elements[name].min = todayValue;
        });
    };
    if (vehicleForm) setVehicleExpiryDateMinimums();
    // Submit vehicle registrations to the PHP/PDO backend.
    vehicleForm?.addEventListener('submit', cmsSubmitCourierVehicle);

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
