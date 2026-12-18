/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Lädt einen Turbo-Frame in festen Abständen neu (z. B. Fortschritt der Entfernungsabfrage). Enthält der neu geladene
 * Inhalt kein [data-refresh-frame-active] mehr (Vorgang beendet) und ist reloadWhenGone gesetzt, wird die ganze Seite
 * neu geladen, damit Liste und Meldungen aktuell sind.
 */
export default class extends Controller {
    static values = { url: String, interval: { type: Number, default: 5000 }, reloadWhenGone: Boolean };

    connect() {
        this.onLoad = () => this.loaded();
        this.element.addEventListener('turbo:frame-load', this.onLoad);
        this.schedule();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.element.removeEventListener('turbo:frame-load', this.onLoad);
    }

    schedule() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.refresh(), this.intervalValue);
    }

    refresh() {
        if (document.hidden) {
            this.schedule();
            return;
        }
        if (this.element.getAttribute('src') === this.urlValue) {
            this.element.reload();
        } else {
            this.element.src = this.urlValue;
        }
    }

    loaded() {
        if (this.element.querySelector('[data-refresh-frame-active]')) {
            this.schedule();
        } else if (this.reloadWhenGoneValue) {
            window.Turbo ? window.Turbo.visit(window.location.href, { action: 'replace' }) : window.location.reload();
        }
    }
}
