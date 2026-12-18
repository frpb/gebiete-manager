/**
 * Schloss zum Umschalten zwischen Lese- und Bearbeiten-Modus (z. B. Zonenliste).
 *
 * Das Schloss ist ein Link mit data-lock-toggle auf dieselbe Liste im anderen Modus.
 *   - Ein einfacher Mausklick tut nichts – erst ein Doppelklick schaltet um.
 *   - Per Tastatur (Enter) schaltet der Link sofort um; solche Klicks haben event.detail === 0.
 * Ob bearbeitet werden darf, entscheidet der Server (ROLE_ZONE_EDIT); ohne Berechtigung wird
 * statt des Links nur ein gesperrtes Schloss angezeigt.
 */
const LOCK = 'a[data-lock-toggle]';

document.addEventListener('click', (event) => {
    if (event.target.closest(LOCK) && event.detail > 0) {
        event.preventDefault();
    }
}, true);

document.addEventListener('dblclick', (event) => {
    const lock = event.target.closest(LOCK);
    if (!lock) {
        return;
    }

    window.getSelection()?.removeAllRanges();
    lock.classList.add('app-lock-busy');
    // Programmatischer Klick (event.detail === 0): Turbo folgt dem Link wie bei einem normalen Klick.
    lock.click();
});
