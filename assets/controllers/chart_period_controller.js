import { Controller } from '@hotwired/stimulus';
import { REQUEST, applyPeriod, requestPeriod } from './chart_period_events.js';

/**
 * Attached to any page with more than one range-bearing chart (currently the
 * home dashboard and the Transactions page). It turns one chart's range click
 * into a page-wide period change. Pages without this controller let their
 * charts keep independent ranges.
 */
export default class extends Controller {
    static targets = ['rangeButton'];

    connect() {
        this.onRequest = (event) => this.relay(event);
        window.addEventListener(REQUEST, this.onRequest);
    }

    disconnect() {
        window.removeEventListener(REQUEST, this.onRequest);
    }

    /** Range buttons live in the card heading; they only need to broadcast. */
    showRange(event) {
        const months = Number(event.params.range);
        if (!Number.isInteger(months) || months < 0) {
            return;
        }

        requestPeriod(months);
    }

    relay(event) {
        const months = Number(event.detail?.months);
        if (!Number.isInteger(months) || months < 0) {
            return;
        }

        this.months = months;
        this.syncRangeButtons();
        applyPeriod(months);
    }

    /** Keep every currency's header selector showing the shared period. */
    syncRangeButtons() {
        if (undefined === this.months) {
            return;
        }

        this.rangeButtonTargets.forEach((button) => {
            const pressed = Number(button.dataset.chartPeriodRangeParam) === this.months;
            button.setAttribute('aria-pressed', String(pressed));
        });
    }
}
