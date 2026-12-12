// Admin analytics: loads api/admin/analytics.php and fills the extra KPI cards and charts.

const adminMoneyFormat = new Intl.NumberFormat('pt-PT', { style: 'currency', currency: 'EUR' });
const adminMonthFormat = new Intl.DateTimeFormat('en-GB', { month: 'short', year: 'numeric' });

function adminAnalyticsIsCount(value) {
    return Number.isInteger(value) && value >= 0;
}

// Turn minutes into a short readable duration, e.g. "1 d 2 h" or "3 h 15 min".
function adminFormatDuration(minutes) {
    if (minutes === null) return 'No data';
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor((minutes % 1440) / 60);
    const rest = minutes % 60;
    if (days > 0) return days + ' d ' + hours + ' h';
    if (hours > 0) return hours + ' h ' + rest + ' min';
    return rest + ' min';
}

// One horizontal bar row: label on the left, value on the right, bar width relative to the maximum.
function adminAnalyticsBarRow(label, valueText, value, maximum) {
    const percentage = maximum > 0 ? Math.round((value / maximum) * 100) : 0;
    const row = document.createElement('div');
    row.className = 'mb-3';
    const header = document.createElement('div');
    header.className = 'd-flex justify-content-between';
    const name = document.createElement('span');
    name.textContent = label;
    const amount = document.createElement('strong');
    amount.textContent = valueText;
    header.appendChild(name);
    header.appendChild(amount);
    const bar = document.createElement('div');
    bar.className = 'cms-capacity';
    const fill = document.createElement('span');
    fill.style.width = percentage + '%';
    bar.appendChild(fill);
    row.appendChild(header);
    row.appendChild(bar);
    return row;
}

// Compare monthly revenue using a shared scale across all returned months.
function adminRenderRevenueByMonth(months) {
    const container = document.getElementById('revenueByMonth');
    container.replaceChildren();
    const maximum = Math.max(0, ...months.map(month => month.revenue));
    months.forEach(month => {
        const [year, monthNumber] = month.month.split('-').map(Number);
        const label = adminMonthFormat.format(new Date(year, monthNumber - 1, 1));
        container.appendChild(adminAnalyticsBarRow(
            label, adminMoneyFormat.format(month.revenue), month.revenue, maximum
        ));
    });
}

// Scale fleet counts against their own maximum so the bars show relative composition.
function adminRenderFleetByType(types) {
    const container = document.getElementById('fleetByType');
    container.replaceChildren();
    const maximum = Math.max(0, ...types.map(type => type.vehicle_count));
    types.forEach(type => {
        container.appendChild(adminAnalyticsBarRow(
            type.type_name, String(type.vehicle_count), type.vehicle_count, maximum
        ));
    });
}

// Validate the full analytics payload before updating any KPIs or charts.
async function adminLoadAnalytics() {
    const status = document.getElementById('adminAnalyticsStatus');
    try {
        const result = await cmsAuthRequest('api/admin/analytics.php', 'GET');
        const validMonths = Array.isArray(result.revenue_by_month) && result.revenue_by_month.every(
            month => typeof month.month === 'string' && typeof month.revenue === 'number' && month.revenue >= 0
        );
        const validTypes = Array.isArray(result.vehicles_by_type) && result.vehicles_by_type.every(
            type => typeof type.type_name === 'string' && adminAnalyticsIsCount(type.vehicle_count)
        );
        if (!adminAnalyticsIsCount(result.couriers_on_active_routes)
            || !adminAnalyticsIsCount(result.completed_orders)
            || typeof result.revenue_total !== 'number'
            || (result.avg_delivery_minutes !== null && !adminAnalyticsIsCount(result.avg_delivery_minutes))
            || !validMonths || !validTypes
            || !result.rto || typeof result.rto.rate_percent !== 'number'
            || !adminAnalyticsIsCount(result.rto.incidents)
            || !adminAnalyticsIsCount(result.rto.open_incidents)
            || !adminAnalyticsIsCount(result.rto.returned_orders)) {
            throw new Error('The server returned invalid analytics.');
        }

        document.getElementById('kpiRtoRate').textContent =
            result.rto.rate_percent.toLocaleString('en-GB', { maximumFractionDigits: 1 }) + '%';
        document.getElementById('kpiRtoIncidents').textContent = String(result.rto.incidents);
        document.getElementById('kpiRtoOpen').textContent = String(result.rto.open_incidents);
        document.getElementById('kpiRtoReturned').textContent = String(result.rto.returned_orders);

        document.getElementById('kpiRevenueTotal').textContent = adminMoneyFormat.format(result.revenue_total);
        document.getElementById('kpiAvgDelivery').textContent = adminFormatDuration(result.avg_delivery_minutes);
        document.getElementById('kpiCouriersOnRoute').textContent = String(result.couriers_on_active_routes);
        document.getElementById('kpiCompletedOrders').textContent = String(result.completed_orders);
        adminRenderRevenueByMonth(result.revenue_by_month);
        adminRenderFleetByType(result.vehicles_by_type);
        status.textContent = '';
    } catch (error) {
        console.error('Could not load Admin analytics.', error);
        status.textContent = error.message || 'Could not load the Admin analytics.';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    if (!document.getElementById('revenueByMonth')) return;
    adminLoadAnalytics();
    window.addEventListener('focus', adminLoadAnalytics);
});
