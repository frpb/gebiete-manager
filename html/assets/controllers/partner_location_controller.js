import { Controller } from '@hotwired/stimulus';

/*
 * Standort eines Partners im Partnerformular (Breiten-/Längengrad für die Karte-DE).
 * - Einfügen von „48.137154, 11.576124“ in das Feld Breitengrad verteilt die Werte auf beide Felder.
 * - „PLZ-Mittelpunkt“ übernimmt den Mittelpunkt der PLZ-Fläche (Lieferadresse, sonst Rechnungsadresse).
 */
export default class extends Controller {
    static targets = ['latitude', 'longitude', 'status'];
    static values = { centerUrl: String };

    paste(event) {
        const text = (event.clipboardData || window.clipboardData)?.getData('text') ?? '';
        const match = text.trim().match(/^(-?\d{1,3}(?:[.,]\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:[.,]\d+)?)$/);
        if (!match) {
            return;
        }
        event.preventDefault();
        this.set(parseFloat(match[1].replace(',', '.')), parseFloat(match[2].replace(',', '.')));
    }

    clear() {
        this.latitudeTarget.value = '';
        this.longitudeTarget.value = '';
        this.statusTarget.textContent = '';
    }

    async fromPostalCode() {
        const form = this.element.closest('form');
        const delivery = form.querySelector('input[type=checkbox][name$="[hasDeliveryAddress]"]');
        const pick = (prefix) => form.querySelector(`input[name$="[${prefix}][postcode]"]`)?.value.trim() ?? '';
        const postalCode = (delivery?.checked && pick('deliveryAddress')) || pick('billingAddress');
        if (!/^\d{5}$/.test(postalCode)) {
            this.showStatus('Bitte zuerst eine deutsche PLZ (5 Ziffern) in der Adresse angeben.', true);
            return;
        }
        try {
            const response = await fetch(this.centerUrlValue.replace('00000', postalCode), { headers: { Accept: 'application/json' } });
            if (response.status === 404) {
                this.showStatus(`Zur PLZ ${postalCode} gibt es keine Fläche.`, true);
                return;
            }
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const center = await response.json();
            this.set(center.lat, center.lng);
            this.showStatus(`Mittelpunkt PLZ ${postalCode} übernommen.`);
        } catch (error) {
            this.showStatus(`Nicht möglich: ${error.message}`, true);
        }
    }

    set(lat, lng) {
        this.latitudeTarget.value = lat.toFixed(6);
        this.longitudeTarget.value = lng.toFixed(6);
    }

    showStatus(text, error = false) {
        this.statusTarget.textContent = text;
        this.statusTarget.className = `small mt-1 ${error ? 'text-danger' : 'text-body-secondary'}`;
    }
}
