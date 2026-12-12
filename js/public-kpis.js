// Load the public service metrics on the home page from api/public/kpis.php.

function publicKpiTile(value, label) {
    const column = document.createElement('div');
    column.className = 'col-lg-3 col-6 mb-4';
    const panel = document.createElement('div');
    panel.className = 'cms-panel cms-kpi p-4';
    const valueElement = document.createElement('div');
    valueElement.className = 'value';
    valueElement.textContent = String(value);
    const labelElement = document.createElement('div');
    labelElement.className = 'label';
    labelElement.textContent = label;
    panel.appendChild(valueElement);
    panel.appendChild(labelElement);
    column.appendChild(panel);
    return column;
}

function publicKpiIsCount(value) {
    return Number.isInteger(value) && value >= 0;
}

// Accept only well-formed public metrics before replacing the displayed figures.
async function publicKpiLoad() {
    const status = document.getElementById('publicKpiStatus');
    const typeRow = document.getElementById('publicVehiclesByType');
    try {
        const response = await fetch('api/public/kpis.php', {
            headers: { Accept: 'application/json' }
        });
        const result = await response.json();
        if (!response.ok) {
            throw new Error(result.error || 'Could not load the service metrics.');
        }
        if (!publicKpiIsCount(result.routes_today) || !publicKpiIsCount(result.couriers)
            || !publicKpiIsCount(result.vehicles_total) || !Array.isArray(result.vehicles_by_type)) {
            throw new Error('The server returned invalid service metrics.');
        }

        document.getElementById('publicRoutesToday').textContent = String(result.routes_today);
        document.getElementById('publicCouriers').textContent = String(result.couriers);
        document.getElementById('publicVehiclesTotal').textContent = String(result.vehicles_total);

        typeRow.replaceChildren();
        result.vehicles_by_type.forEach(row => {
            if (typeof row.type_name !== 'string' || !publicKpiIsCount(row.vehicle_count)) return;
            typeRow.appendChild(publicKpiTile(row.vehicle_count, row.type_name));
        });
        status.textContent = '';
    } catch (error) {
        console.error('Could not load public metrics.', error);
        status.textContent = 'Service metrics are temporarily unavailable.';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    if (document.getElementById('publicRoutesToday')) publicKpiLoad();
});
