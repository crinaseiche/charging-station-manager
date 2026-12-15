import { Controller } from '@hotwired/stimulus';

/*
 * Live sessions overview (Task 022): refreshes the table from /sessions/live.json every 5 seconds. The sessions come
 * from MySQL; when the telemetry store is unavailable they are still listed and a notice explains the missing readings.
 */
export default class extends Controller {
    static targets = ['rows', 'unavailable'];
    static values = { url: String, sessionUrl: String, interval: { type: Number, default: 5000 } };

    connect() {
        this.timer = setInterval(() => this.refresh(), this.intervalValue);
    }

    disconnect() {
        clearInterval(this.timer);
    }

    async refresh() {
        let overview;
        try {
            const response = await fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) return; // e.g. signed out: keep the last table
            overview = await response.json();
        } catch (error) {
            return;
        }
        this.unavailableTarget.hidden = overview.telemetryAvailable;
        const rows = overview.rows.map((session) => this.row(session));
        if (rows.length === 0) {
            const row = document.createElement('tr');
            row.innerHTML = '<td colspan="5" class="empty">No session is charging right now.</td>';
            rows.push(row);
        }
        // Keep keyboard focus on the same session link across the refresh (the rows are rebuilt).
        const focused = this.rowsTarget.contains(document.activeElement) ? document.activeElement.dataset.sessionId : null;
        this.rowsTarget.replaceChildren(...rows);
        if (focused) this.rowsTarget.querySelector(`a[data-session-id="${focused}"]`)?.focus();
    }

    row(session) {
        const row = document.createElement('tr');
        const cell = (text, className) => {
            const td = document.createElement('td');
            td.textContent = text;
            if (className) td.className = className;
            row.append(td);
            return td;
        };
        cell(session.stationName);
        const link = document.createElement('a');
        link.href = this.sessionUrlValue.replace(/0$/, String(session.sessionId));
        link.textContent = `Session ${session.sessionId}`;
        link.dataset.sessionId = String(session.sessionId);
        cell('').append(link);
        cell(session.startedAt.replace('T', ' ').slice(0, 19));
        cell(session.energySoFarWh === null ? '-' : `${(session.energySoFarWh / 1000).toFixed(3)} kWh`, 'number');
        const last = cell(session.latestAt === null ? 'No reading yet' : `${session.secondsSinceLastReading} s ago`);
        if (session.stale) {
            const badge = document.createElement('span');
            badge.className = 'badge badge-stale';
            badge.title = 'No reading for more than 2 minutes';
            badge.textContent = 'No recent reading';
            last.append(' ', badge);
        }
        return row;
    }
}
