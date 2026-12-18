import * as Turbo from '@hotwired/turbo';
import { Modal } from 'bootstrap';

/**
 * Ersetzt das Browser-confirm() für alle Elemente mit data-turbo-confirm durch ein Bootstrap-Popup.
 *
 * Optionale Attribute am Formular (oder Link):
 *   data-confirm-title   Überschrift des Popups (Standard: "Bitte bestätigen")
 *   data-confirm-button  Beschriftung der Bestätigen-Schaltfläche (Standard: "OK")
 *   data-confirm-variant Bootstrap-Farbe der Schaltfläche, z. B. danger, success (Standard: danger)
 */
function confirmDialog(message, element) {
    const options = element?.dataset ?? {};
    const theme = document.querySelector('[data-bs-theme]')?.getAttribute('data-bs-theme') ?? 'light';

    const wrapper = document.createElement('div');
    wrapper.className = 'modal fade';
    wrapper.tabIndex = -1;
    wrapper.setAttribute('data-bs-theme', theme);
    wrapper.setAttribute('aria-modal', 'true');
    wrapper.setAttribute('role', 'dialog');
    wrapper.innerHTML = `
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5"></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Schließen"></button>
                </div>
                <div class="modal-body"><p class="mb-0"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="button" class="btn" data-confirm-accept></button>
                </div>
            </div>
        </div>`;

    // Texte per textContent setzen (kein HTML aus Daten übernehmen).
    wrapper.querySelector('.modal-title').textContent = options.confirmTitle || 'Bitte bestätigen';
    wrapper.querySelector('.modal-body p').textContent = message;
    const accept = wrapper.querySelector('[data-confirm-accept]');
    accept.textContent = options.confirmButton || 'OK';
    accept.classList.add(`btn-${options.confirmVariant || 'danger'}`);

    document.body.appendChild(wrapper);
    const modal = new Modal(wrapper);

    return new Promise((resolve) => {
        let confirmed = false;
        accept.addEventListener('click', () => {
            confirmed = true;
            modal.hide();
        });
        wrapper.addEventListener('shown.bs.modal', () => accept.focus());
        wrapper.addEventListener('hidden.bs.modal', () => {
            modal.dispose();
            wrapper.remove();
            resolve(confirmed);
        });
        modal.show();
    });
}

Turbo.config.forms.confirm = confirmDialog;
