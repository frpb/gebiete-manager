import { Controller } from '@hotwired/stimulus';

/*
 * Autovervollständigung für mehrere Produkte in einem Feld, getrennt durch "|" (z. B. OEC08|OEC12).
 *
 * Der Browser schlägt aus einer <datalist> immer den ganzen Feldinhalt vor. Damit nach "OEC08|" das
 * nächste Produkt vorgeschlagen wird, baut dieser Controller die Vorschläge bei jeder Eingabe neu:
 * bisher Getipptes bis zum letzten "|" + Produktcode. Bereits gewählte Produkte werden nicht erneut angeboten.
 *
 * Verwendung: <input list="…" data-controller="product-suggest" data-product-suggest-list-value="…">
 */
export default class extends Controller {
    static values = { list: String };

    connect() {
        this.datalist = document.getElementById(this.listValue);
        if (!this.datalist) {
            return;
        }
        // Ursprüngliche Produkte merken (Wert = Code, label = Bezeichnung).
        this.products = [...this.datalist.options].map((option) => ({ code: option.value, label: option.label }));
        this.update = this.update.bind(this);
        this.element.addEventListener('input', this.update);
        this.element.addEventListener('focus', this.update);
        this.update();
    }

    disconnect() {
        this.element.removeEventListener('input', this.update);
        this.element.removeEventListener('focus', this.update);
    }

    update() {
        if (!this.datalist) {
            return;
        }
        const text = this.element.value.toUpperCase();
        const cut = text.lastIndexOf('|');
        const prefix = cut >= 0 ? text.slice(0, cut + 1) : '';
        const chosen = new Set(prefix.split('|').map((code) => code.trim()).filter(Boolean));

        this.datalist.replaceChildren(...this.products
            .filter((product) => !chosen.has(product.code))
            .map((product) => {
                const option = document.createElement('option');
                option.value = prefix + product.code;
                if (product.label && product.label !== product.code) {
                    option.label = product.label;
                }
                return option;
            }));
    }
}
