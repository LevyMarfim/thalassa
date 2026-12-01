import { Controller } from '@hotwired/stimulus';
import Chart from 'chart.js/auto';

/**
 * Switches a group of per-currency chart panels between one visible currency.
 * The panels are all in the DOM so the page-wide period selection still reaches
 * every chart; the hidden canvas is resized explicitly when it becomes visible,
 * because a Chart.js instance created while display:none cannot measure its
 * container.
 */
export default class extends Controller {
    static targets = ['tab', 'panel'];

    connect() {
        const first = this.tabTargets[0];
        if (first) {
            this.select({ params: { currency: this.currencyOf(first) } });
        }
    }

    select(event) {
        const currency = event.params?.currency ?? this.currencyOf(this.tabTargets[0]);
        if (!currency) {
            return;
        }

        this.panelTargets.forEach((panel) => {
            panel.hidden = panel.dataset.currency !== currency;
        });
        this.tabTargets.forEach((tab) => {
            const active = this.currencyOf(tab) === currency;
            tab.setAttribute('aria-selected', String(active));
            tab.classList.toggle('chart-tabs__tab--active', active);
            tab.tabIndex = active ? 0 : -1;
        });

        // Let the browser apply `hidden` before Chart.js measures the canvases.
        // A panel now holds both its monthly and yearly chart.
        requestAnimationFrame(() => {
            const panel = this.panelTargets.find((item) => item.dataset.currency === currency);
            panel?.querySelectorAll('canvas').forEach((canvas) => {
                Chart.getChart(canvas)?.resize();
            });
        });
    }

    navigate(event) {
        if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) {
            return;
        }

        event.preventDefault();
        const index = this.tabTargets.indexOf(document.activeElement);
        if (index < 0) {
            return;
        }

        const step = event.key === 'ArrowRight' ? 1 : -1;
        const next = this.tabTargets[(index + step + this.tabTargets.length) % this.tabTargets.length];
        next.focus();
        this.select({ params: { currency: this.currencyOf(next) } });
    }

    currencyOf(tab) {
        return tab.dataset.chartCurrencyTabsCurrencyParam;
    }
}
