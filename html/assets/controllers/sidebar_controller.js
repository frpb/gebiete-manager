import { Controller } from '@hotwired/stimulus';

/*
 * Linkes Menü ein-/ausklappen (Button in der Kopfzeile). Eingeklappt zeigt das Menü nur die Symbole.
 * Der Zustand steht als Klasse app-sidebar-collapsed auf <html> und wird im Browser gemerkt (localStorage
 * "osl-sidebar"); das Inline-Skript in base.html.twig setzt ihn schon vor dem ersten Zeichnen.
 */
const STORAGE_KEY = 'osl-sidebar';
const CLASS_NAME = 'app-sidebar-collapsed';

export default class extends Controller {
    connect() {
        this.render();
    }

    toggle() {
        const collapsed = !document.documentElement.classList.contains(CLASS_NAME);
        document.documentElement.classList.toggle(CLASS_NAME, collapsed);
        try {
            localStorage.setItem(STORAGE_KEY, collapsed ? 'collapsed' : 'expanded');
        } catch (e) {
            // Ohne localStorage gilt die Wahl nur bis zum Neuladen.
        }
        this.render();
        // Karten u. Ä. auf die neue Breite einstellen lassen.
        window.dispatchEvent(new Event('resize'));
    }

    render() {
        const collapsed = document.documentElement.classList.contains(CLASS_NAME);
        const label = collapsed ? 'Menü ausklappen' : 'Menü einklappen';
        this.element.title = label;
        this.element.setAttribute('aria-label', label);
        this.element.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    }
}
