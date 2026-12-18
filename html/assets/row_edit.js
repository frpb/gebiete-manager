/**
 * Zeilenweises Bearbeiten in Tabellen.
 *
 * Ansichtszeilen bekommen die Klasse "app-row-editable" und enthalten einen Link mit data-row-edit
 * (für Tastaturbedienung nur bei Fokus sichtbar). Ein Doppelklick klickt diesen Link – damit
 * gelten Turbo-Frame und -Aktion des Links wie bei einem normalen Klick.
 * Doppelklicks auf Schaltflächen, Links oder Eingabefelder in der Zeile lösen nichts aus.
 *
 * Eine Zeile im Bearbeiten-Modus trägt die Klasse "app-row-form" und enthält einen Abbrechen-Link
 * mit data-row-cancel sowie ein Formular mit data-row-form:
 *   - Ein Klick außerhalb dieser Zeile bricht ohne Speichern ab (Klick auf den Abbrechen-Link).
 *     Klicks auf Links, Schaltflächen und Felder außerhalb führen ihre eigene Aktion aus.
 *   - Escape in einem Eingabefeld der Zeile bricht ebenfalls ab.
 *   - Enter in einem Eingabefeld der Zeile speichert das Formular.
 */
const FORM_ROW = 'tr.app-row-form';

function cancelEdit(formRow) {
    const cancel = formRow.querySelector('a[data-row-cancel]');
    if (cancel) {
        window.getSelection()?.removeAllRanges();
        cancel.click();
    }
}

// Wo die Maustaste gedrückt wurde: Wer im Feld Text markiert und außerhalb loslässt,
// erzeugt einen Klick auf ein gemeinsames Elternelement – das soll nicht abbrechen.
let pointerDownTarget = null;
document.addEventListener('pointerdown', (event) => {
    pointerDownTarget = event.target;
}, true);

document.addEventListener('click', (event) => {
    const formRow = document.querySelector(FORM_ROW);
    if (!formRow || event.button !== 0 || formRow.contains(event.target)) {
        return;
    }
    if (pointerDownTarget && formRow.contains(pointerDownTarget)) {
        return;
    }
    // Links, Schaltflächen und Felder (Sortierung, Pager, Filter, Neue Zeile …) behalten ihre Aktion.
    if (event.target.closest('a, button, input, select, textarea, label, .modal')) {
        return;
    }

    // Bearbeiten-Modus aktiv: Klick außerhalb der Zeile verwirft die Änderungen.
    cancelEdit(formRow);
});

document.addEventListener('dblclick', (event) => {
    // Im Bearbeiten-Modus öffnet ein Doppelklick keine weitere Zeile
    // (der erste Klick hat das Abbrechen bereits ausgelöst).
    if (document.querySelector(FORM_ROW)) {
        return;
    }

    const row = event.target.closest('tr.app-row-editable');
    if (!row || event.target.closest('a, button, input, select, textarea, label, form')) {
        return;
    }

    const link = row.querySelector('a[data-row-edit]');
    if (link) {
        window.getSelection()?.removeAllRanges();
        link.click();
    }
});

document.addEventListener('keydown', (event) => {
    if (event.isComposing || event.altKey || event.ctrlKey || event.metaKey) {
        return;
    }

    const field = event.target.closest?.('input, select');
    const formRow = field?.closest(FORM_ROW);
    if (!formRow) {
        return;
    }

    if (event.key === 'Escape') {
        event.preventDefault();
        cancelEdit(formRow);
    } else if (event.key === 'Enter') {
        // Die Felder hängen per form-Attribut am Formular in der Aktionsspalte;
        // requestSubmit() löst die Browser-Validierung und den Turbo-Submit aus.
        const form = field.form ?? formRow.querySelector('form[data-row-form]');
        if (form) {
            event.preventDefault();
            form.requestSubmit();
        }
    }
});
