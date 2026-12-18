import { Toast } from 'bootstrap';

/**
 * Zeigt Flash-Meldungen (templates/layout/_flashes.html.twig) als Bootstrap-Toasts oben rechts.
 * Läuft nach jedem Seitenaufruf und nach jedem Turbo-Frame-Wechsel (z. B. Speichern in der Zonenliste).
 *
 * Die Toasts werden in einen eigenen Container außerhalb von <body> verschoben:
 *   - Turbo entfernt beim Anlegen des Seiten-Caches (geschieht bei Frame-Navigationen mit
 *     "advance" erst nach dem Einfügen) sonst die frisch angezeigte Meldung sofort wieder;
 *   - alte Meldungen landen nicht im Cache und erscheinen beim Zurückblättern nicht erneut;
 *   - eine Meldung bleibt auch bei einem Seitenwechsel bis zum Ausblenden stehen.
 */
function flashHost() {
    let host = document.getElementById('app-flash-host');
    if (!host) {
        host = document.createElement('div');
        host.id = 'app-flash-host';
        host.className = 'toast-container position-fixed end-0 p-3 app-flash-container';
        host.setAttribute('aria-live', 'polite');
        document.documentElement.appendChild(host);
    }

    return host;
}

function showFlashToasts() {
    const toasts = document.body.querySelectorAll('[data-app-flash]');
    if (0 === toasts.length) {
        return;
    }

    const host = flashHost();
    // Bootstrap-Variablen (Farben) des dunklen Layouts übernehmen.
    host.setAttribute('data-bs-theme', document.querySelector('[data-bs-theme]')?.getAttribute('data-bs-theme') ?? 'light');

    toasts.forEach((element) => {
        host.appendChild(element);
        element.addEventListener('hidden.bs.toast', () => element.remove());
        Toast.getOrCreateInstance(element).show();
    });

    // Leere Server-Container entfernen.
    document.body.querySelectorAll('.app-flash-container').forEach((container) => container.remove());
}

document.addEventListener('turbo:load', showFlashToasts);
document.addEventListener('turbo:frame-load', showFlashToasts);
document.addEventListener('DOMContentLoaded', showFlashToasts);
