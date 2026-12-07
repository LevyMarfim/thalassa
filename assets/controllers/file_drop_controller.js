import { Controller } from '@hotwired/stimulus';

/**
 * Turns the native file input into a drop zone while keeping the input itself
 * in the form. Without JavaScript the hidden input is still reachable through
 * its label; with JavaScript, dropping a file writes it back to that input so
 * the normal browser submission carries it.
 */
export default class extends Controller {
    static targets = ['input', 'zone', 'name'];

    connect() {
        this.defaultLabel = this.nameTarget.textContent;
        this.syncLabel();
    }

    select() {
        this.syncLabel();
    }

    dragover(event) {
        event.preventDefault();
        this.zoneTarget.classList.add('file-drop__zone--active');

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'copy';
        }
    }

    dragleave(event) {
        if (event.relatedTarget instanceof Node && this.zoneTarget.contains(event.relatedTarget)) {
            return;
        }

        this.zoneTarget.classList.remove('file-drop__zone--active');
    }

    drop(event) {
        event.preventDefault();
        this.zoneTarget.classList.remove('file-drop__zone--active');

        const files = event.dataTransfer?.files;
        if (!files || files.length === 0) {
            return;
        }

        const transfer = new DataTransfer();
        transfer.items.add(files[0]);
        this.inputTarget.files = transfer.files;
        this.syncLabel();
        this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    syncLabel() {
        const file = this.inputTarget.files?.[0];
        if (file) {
            this.nameTarget.textContent = file.name;
            this.element.classList.add('file-drop--filled');
        } else {
            this.nameTarget.textContent = this.defaultLabel;
            this.element.classList.remove('file-drop--filled');
        }
    }
}
