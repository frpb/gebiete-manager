import { Controller } from '@hotwired/stimulus';

/*
 * Umschalter Hell/Dunkel (Button in der Kopfzeile).
 * Setzt data-bs-theme auf <html> (Bootstrap 5.3) und merkt sich die Wahl im Browser (localStorage "osl-theme").
 * Standard ist dunkel; das Inline-Skript in base.html.twig setzt den gespeicherten Modus schon vor dem ersten Zeichnen.
 */
const STORAGE_KEY = 'osl-theme';

export default class extends Controller {
    connect() {
        this.render();
    }

    toggle() {
        const next = this.current() === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-bs-theme', next);
        try {
            localStorage.setItem(STORAGE_KEY, next);
        } catch (e) {
            // Ohne localStorage gilt die Wahl nur bis zum Neuladen.
        }
        this.render();
    }

    current() {
        return document.documentElement.getAttribute('data-bs-theme') === 'light' ? 'light' : 'dark';
    }

    render() {
        const label = this.current() === 'dark' ? 'Hellen Modus einschalten' : 'Dunklen Modus einschalten';
        this.element.title = label;
        this.element.setAttribute('aria-label', label);
    }
}
