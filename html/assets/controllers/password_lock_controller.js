import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'button', 'lockIcon', 'openIcon'];
    static values = { locked: Boolean };

    toggle() {
        if (this.lockedValue) {
            this.inputTarget.readOnly = false;
            this.lockedValue = false;
            this.inputTarget.focus();

            return;
        }

        this.inputTarget.value = '';
        this.inputTarget.readOnly = true;
        this.lockedValue = true;
    }

    lockedValueChanged() {
        this.lockIconTarget.classList.toggle('d-none', !this.lockedValue);
        this.openIconTarget.classList.toggle('d-none', this.lockedValue);
        this.buttonTarget.setAttribute('aria-pressed', String(!this.lockedValue));

        const label = this.lockedValue ? 'Passwort ändern' : 'Passwort wieder sperren';
        this.buttonTarget.setAttribute('aria-label', label);
        this.buttonTarget.setAttribute('title', label);
    }
}
