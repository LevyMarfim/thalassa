import { Controller } from '@hotwired/stimulus';

/**
 * Keeps the review toolbar in sync with the decision radios. The server renders
 * the initial counts; this controller only updates them while the user works,
 * so the progress bar answers "how many rows are done?" without a round trip.
 */
export default class extends Controller {
    static targets = ['waiting', 'approved', 'skipped', 'progress', 'bar'];

    connect() {
        this.update();
    }

    update() {
        const rows = this.element.querySelectorAll('.ofx-row');
        let waiting = 0;
        let approved = 0;
        let skipped = 0;

        rows.forEach((row) => {
            const decision = row.querySelector('input[type="radio"]:checked');
            if (!decision || decision.value === '') {
                waiting += 1;
            } else if (decision.value === 'approve') {
                approved += 1;
            } else if (decision.value === 'skip') {
                skipped += 1;
            } else {
                waiting += 1;
            }
        });

        this.waitingTarget.textContent = String(waiting);
        this.approvedTarget.textContent = String(approved);
        this.skippedTarget.textContent = String(skipped);

        const progress = rows.length === 0 ? 100 : Math.round(((approved + skipped) * 100) / rows.length);
        this.progressTarget.setAttribute('aria-valuenow', String(progress));
        this.barTarget.style.width = `${progress}%`;
    }
}
