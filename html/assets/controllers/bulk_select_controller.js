/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Sammeländerung in der PLZ-Zuordnung: Zeilen per Häkchen auswählen (einzeln, ganze Seite oder alle Treffer der
 * Suche) und im Formular darüber Werte für alle setzen. Leere Felder bleiben unverändert, "leeren" löscht den Wert.
 * Vor dem Absenden fragt die Bestätigung mit Anzahl und Änderungen nach (data-turbo-confirm des Formulars).
 */
export default class extends Controller {
    static targets = ['row', 'pageToggle', 'bar', 'count', 'allButton', 'form', 'all', 'ids', 'field', 'clear', 'productsMode', 'productsClear'];
    static values = { total: Number };

    connect() {
        this.allMatches = false;
        this.update();
    }

    togglePage(event) {
        this.allMatches = false;
        this.rowTargets.forEach((checkbox) => { checkbox.checked = event.target.checked; });
        this.update();
    }

    selectAll() {
        this.allMatches = true;
        this.rowTargets.forEach((checkbox) => { checkbox.checked = true; });
        this.update();
    }

    clearSelection() {
        this.allMatches = false;
        this.rowTargets.forEach((checkbox) => { checkbox.checked = false; });
        this.update();
    }

    /** Häkchen einer Zeile geändert: "alle Treffer" gilt dann nicht mehr. */
    rowChanged() {
        this.allMatches = false;
        this.update();
    }

    update() {
        const checked = this.rowTargets.filter((checkbox) => checkbox.checked).length;
        const count = this.allMatches ? this.totalValue : checked;
        const pageComplete = checked > 0 && checked === this.rowTargets.length;

        if (this.hasPageToggleTarget) {
            this.pageToggleTarget.checked = pageComplete;
            this.pageToggleTarget.indeterminate = checked > 0 && !pageComplete;
        }
        this.barTarget.hidden = count === 0;
        this.formTarget.hidden = count === 0;
        this.countTarget.textContent = this.allMatches
            ? `Alle ${count.toLocaleString('de-DE')} Treffer der Suche ausgewählt`
            : `${count.toLocaleString('de-DE')} ${count === 1 ? 'Zeile' : 'Zeilen'} ausgewählt`;
        // "Alle Treffer" nur anbieten, wenn die Seite komplett ausgewählt ist und es mehr Treffer gibt.
        this.allButtonTarget.hidden = this.allMatches || !pageComplete || this.totalValue <= this.rowTargets.length;
        this.allTarget.value = this.allMatches ? '1' : '0';
        this.count = count;
        this.refreshForm();
    }

    /** Felder: "leeren" sperrt das Eingabefeld; "keine" gibt es nur beim Ersetzen des Produktausschlusses. */
    refreshForm() {
        this.clearTargets.forEach((checkbox) => {
            const input = this.formTarget.querySelector(`[name="bulk[${checkbox.dataset.field}]"]`);
            if (input) {
                input.disabled = checkbox.checked;
            }
        });
        const replace = this.productsModeTarget.value === 'replace';
        this.productsClearTarget.closest('.form-check').hidden = !replace;
        if (!replace) {
            this.productsClearTarget.checked = false;
        }
        this.formTarget.querySelector('[name="bulk[products]"]').disabled = replace && this.productsClearTarget.checked;
        this.formTarget.dataset.turboConfirm = this.confirmText();
    }

    confirmText() {
        const changes = [];
        this.fieldTargets.forEach((input) => {
            const clear = this.clearTargets.find((checkbox) => checkbox.dataset.field === input.dataset.field);
            if (clear?.checked) {
                changes.push(`${input.dataset.label} leeren`);
            } else if (input.value.trim() !== '') {
                changes.push(`${input.dataset.label} = ${input.value.trim().toUpperCase()}`);
            }
        });
        const products = this.formTarget.querySelector('[name="bulk[products]"]').value.trim().toUpperCase();
        const mode = this.productsModeTarget.value;
        if (mode === 'replace' && this.productsClearTarget.checked) {
            changes.push('Produktausschluss entfernen (keiner)');
        } else if (products !== '') {
            changes.push(`Produktausschluss ${{ add: 'hinzufügen', remove: 'entfernen', replace: 'ersetzen durch' }[mode]} ${products}`);
        }
        const rows = `${(this.count ?? 0).toLocaleString('de-DE')} ${this.count === 1 ? 'Zeile' : 'Zeilen'}`;

        return changes.length === 0
            ? `Für ${rows} ist noch kein Wert eingetragen.`
            : `Für ${rows} ändern: ${changes.join(', ')}?`;
    }

    /** Vor dem Absenden die angehakten Zeilen als ids[] mitgeben (bei "alle Treffer" nicht nötig). */
    prepare() {
        this.idsTarget.replaceChildren(...(this.allMatches ? [] : this.rowTargets.filter((checkbox) => checkbox.checked).map((checkbox) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'ids[]';
            input.value = checkbox.value;
            return input;
        })));
    }
}
