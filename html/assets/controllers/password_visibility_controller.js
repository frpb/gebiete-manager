import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'button'];

    toggle() {
        const visible = this.inputTarget.type === 'text';

        this.inputTarget.type = visible ? 'password' : 'text';
        this.buttonTarget.textContent = visible ? 'Anzeigen' : 'Verbergen';
        this.buttonTarget.setAttribute('aria-label', visible ? 'Passwort anzeigen' : 'Passwort verbergen');
    }
}
