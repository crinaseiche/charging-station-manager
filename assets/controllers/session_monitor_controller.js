import { Controller } from '@hotwired/stimulus';
import { Chart, registerables } from 'chart.js';

Chart.register(...registerables);

/*
 * Live monitoring of one charging session (Task 022). Draws the energy chart from the series rendered by the server,
 * then polls the monitoring JSON every 5 seconds while the session is active. A 503 shows "Telemetry unavailable"
 * and polling continues, so the section recovers on its own. Polling stops when the session is no longer active.
 */
export default class extends Controller {
    static targets = ['chart', 'energy', 'power', 'age', 'history', 'stale', 'unavailable'];
    static values = { url: String, active: Boolean, series: Array, interval: { type: Number, default: 5000 } };

    connect() {
        this.chart = new Chart(this.chartTarget, {
            type: 'line',
            data: { datasets: [{ label: 'Energy so far (kWh)', data: this.points(this.seriesValue), borderColor: '#0b6e4f', backgroundColor: 'rgba(11, 110, 79, 0.12)', fill: true, pointRadius: (context) => (context.dataset.data.length < 2 ? 3 : 0), tension: 0.2 }] },
            options: {
                animation: false,
                maintainAspectRatio: false,
                parsing: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { title: (items) => new Date(items[0].parsed.x).toISOString().slice(11, 19) + ' UTC' } } },
                scales: {
                    // Seconds on the axis while the session is short (under 10 minutes), so the labels tell the ticks apart.
                    x: { type: 'linear', ticks: { callback: (value, index, ticks) => new Date(value).toISOString().slice(11, ticks.at(-1).value - ticks[0].value < 600000 ? 19 : 16), maxTicksLimit: 8 } },
                    y: { beginAtZero: true, title: { display: true, text: 'kWh' } },
                },
            },
        });
        this.toggleChart();
        if (this.activeValue) {
            this.timer = setInterval(() => this.refresh(), this.intervalValue);
        }
    }

    disconnect() {
        clearInterval(this.timer);
        this.chart?.destroy();
    }

    // No readings yet: hide the empty chart (its axis would show meaningless times); it appears with the first reading.
    // One reading: a window of one minute on each side, otherwise Chart.js spreads the axis over arbitrary times.
    toggleChart() {
        const data = this.chart.data.datasets[0].data;
        this.chartTarget.parentElement.hidden = data.length === 0;
        const x = this.chart.options.scales.x;
        x.min = data.length === 1 ? data[0].x - 60000 : undefined;
        x.max = data.length === 1 ? data[0].x + 60000 : undefined;
        this.chart.update();
    }

    points(series) {
        return series.map((point) => ({ x: Date.parse(point.t), y: point.kWh }));
    }

    async refresh() {
        let response;
        try {
            response = await fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        } catch (error) {
            this.unavailableTarget.hidden = false;
            return;
        }
        if (!response.ok) {
            this.unavailableTarget.hidden = false;
            return;
        }
        const monitor = await response.json();
        this.unavailableTarget.hidden = true;
        this.staleTarget.hidden = !monitor.stale;
        this.energyTarget.textContent = monitor.energySoFarWh === null ? '-' : `${(monitor.energySoFarWh / 1000).toFixed(3)} kWh`;
        this.powerTarget.textContent = monitor.powerKw === null ? '-' : `${monitor.powerKw.toFixed(1)} kW`;
        this.ageTarget.textContent = monitor.secondsSinceLastReading === null ? 'No reading yet' : `${monitor.secondsSinceLastReading} s ago`;
        this.renderHistory(monitor);
        this.chart.data.datasets[0].data = this.points(monitor.series);
        this.toggleChart();
        if (monitor.status !== 'active') {
            // Stopped meanwhile: reload once so the page shows the final values and the comparison.
            clearInterval(this.timer);
            window.location.reload();
        }
    }

    renderHistory(monitor) {
        const rows = monitor.readings.map((reading) => {
            const row = document.createElement('tr');
            const cells = [
                reading.measuredAt.replace('T', ' ').replace('Z', ''),
                String(reading.meterWh),
                `${((reading.meterWh - monitor.meterStartWh) / 1000).toFixed(3)} kWh`,
            ];
            cells.forEach((text, index) => {
                const cell = document.createElement('td');
                cell.textContent = text;
                if (index > 0) cell.className = 'number';
                row.append(cell);
            });
            return row;
        });
        if (rows.length === 0) {
            const row = document.createElement('tr');
            row.innerHTML = '<td colspan="3" class="empty">No readings yet.</td>';
            rows.push(row);
        }
        this.historyTarget.replaceChildren(...rows);
    }
}
