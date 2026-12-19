/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as leaflet from 'leaflet';
import 'leaflet/dist/leaflet.min.css';

const L = leaflet.default ?? leaflet;
const UNASSIGNED = '#9aa0a6';
const LABEL_MIN_ZOOM = 7;
const POSTAL_CODE_LENGTH = 5;
const PLZ_LABEL_MIN_ZOOM = 10;
const VIEW_STORAGE_KEY = 'osl.postalAreaMap.view';
const BORDER_WEIGHTS = { off: 0, thin: 0.3, normal: 0.6, thick: 1.2 };

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));

/**
 * Eingabe wie "80331; 01000-01999; 8" (getrennt mit Semikolon, Komma oder Leerzeichen) in Bereiche [von, bis] zerlegen.
 * Kürzere Zahlen sind Anfänge: "8" = 80000–89999, "80-81" = 80000–81999. Leerzeichen um den Bindestrich und
 * Gedankenstriche (–, —) sind erlaubt: "01000 – 01999". Liefert null bei ungültiger Eingabe.
 */
export function parseRanges(input) {
    const ranges = [];
    const normalized = input.replace(/[\u2012-\u2015\u2212]/g, '-').replace(/\s*-\s*/g, '-');
    for (const token of normalized.split(/[,;\s]+/).filter(Boolean)) {
        const match = token.match(/^(\d{1,5})(?:-(\d{1,5}))?$/);
        if (!match) {
            return null;
        }
        let [start, end] = [match[1], match[2] ?? match[1]];
        if (start.padEnd(POSTAL_CODE_LENGTH, '0') > end.padEnd(POSTAL_CODE_LENGTH, '0')) {
            [start, end] = [end, start]; // verkehrt eingegeben
        }
        ranges.push([start.padEnd(POSTAL_CODE_LENGTH, '0'), end.padEnd(POSTAL_CODE_LENGTH, '9')]);
    }
    return ranges;
}

/*
 * Deutschlandkarte (Menü „Karte“): PLZ-Flächen aus /map/areas.json, eingefärbt nach der Zuordnung
 * PLZ → Partner aus /map/assignment.json?type=delivery|pickup. Die Flächen werden einmal geladen,
 * beim Umschalten Verteiler-/Abholgebiet ändern sich nur Farben, Partnerliste und Beschriftungen.
 *
 * Hervorheben: mehrere Partner (Klick in der Liste) und/oder PLZ-Bereiche (Eingabefeld); beides zusammen
 * zeigt die PLZ, die zu einem der Partner gehören und in einem der Bereiche liegen.
 * Klick auf eine Fläche lädt alle Angaben zur PLZ in die Seitenleiste (/map/postal-code/{plz}).
 */
export default class extends Controller {
    static targets = ['map', 'status', 'partners', 'filter', 'summary', 'clearPartners', 'ranges', 'rangeSummary', 'listView', 'detailsView', 'printHeader', 'printLegend', 'layout', 'fullscreenButton', 'view', 'viewPanel'];
    static values = { areasUrl: String, assignmentUrl: String, detailsUrl: String };

    async connect() {
        if (!this.hasMapTarget) {
            return;
        }
        this.type = 'delivery';
        this.version = '';
        this.selectedPartners = new Set();
        this.ranges = [];
        this.activePostalCode = null;
        this.layersByPostalCode = new Map();

        this.map = L.map(this.mapTarget, { preferCanvas: true, zoomSnap: 0.5 }).setView([51.2, 10.4], 6);
        this.tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 18,
            // OSM sperrt Kacheln ohne Referrer (403 „Access blocked“). Der Server setzt Referrer-Policy: same-origin
            // (docker/apache/security.conf); für die Kacheln deshalb nur die eigene Domain mitschicken.
            referrerPolicy: 'strict-origin-when-cross-origin',
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>-Mitwirkende',
        }).addTo(this.map);
        this.view = this.loadView();
        this.applyBasemapOpacity();
        this.labels = L.layerGroup().addTo(this.map);
        this.plzLabels = L.layerGroup();
        this.locations = L.layerGroup().addTo(this.map);
        this.hubs = L.layerGroup().addTo(this.map);
        this.map.on('zoomend', () => this.toggleLabels());
        this.map.on('moveend', () => this.renderPlzLabels());
        this.syncViewPanel();
        this.onDocumentClick = (event) => {
            if (this.hasViewTarget && !this.viewTarget.contains(event.target)) {
                this.toggleViewPanel(null, false);
            }
        };
        document.addEventListener('click', this.onDocumentClick);

        try {
            const [areas] = await Promise.all([this.fetchJson(this.areasUrlValue), this.loadAssignment()]);
            this.showAreas(areas);
            this.applyAssignment();
            this.renderPlzLabels();
            this.setStatus('');
        } catch (error) {
            this.setStatus(`Karte konnte nicht geladen werden: ${error.message}`, true);
        }
    }

    disconnect() {
        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('fullscreenchange', this.onFullscreenChange);
        document.removeEventListener('keydown', this.onFullscreenKey);
        this.detailsRequest?.abort();
        this.map?.remove();
        this.map = null;
    }

    /** Andere Version der PLZ-Bereiche (leer = aktueller Stand): Zuordnung neu laden, offene Details schließen. */
    async switchVersion(event) {
        this.version = event.target.value;
        this.closeDetails();
        await this.reloadAssignment();
    }

    async switchType(event) {
        this.type = event.target.value;
        await this.reloadAssignment();
    }

    async reloadAssignment() {
        this.setStatus('Zuordnung wird geladen …');
        try {
            await this.loadAssignment();
            // Ausgewählte Partner behalten, soweit sie auch in der anderen Gebietsart vorkommen.
            this.selectedPartners = new Set([...this.selectedPartners].filter((id) => this.partnersById.has(id)));
            this.applyAssignment();
            this.updateRangeSummary();
            this.setStatus('');
        } catch (error) {
            this.setStatus(`Zuordnung konnte nicht geladen werden: ${error.message}`, true);
        }
    }

    filterPartners() {
        this.renderPartners();
    }

    // --- Partner (Mehrfachauswahl) ----------------------------------------

    togglePartner(event) {
        const id = Number(event.currentTarget.dataset.partnerId);
        if (this.selectedPartners.has(id)) {
            this.selectedPartners.delete(id);
        } else {
            this.selectedPartners.add(id);
        }
        this.afterSelectionChange();
    }

    clearPartners() {
        this.selectedPartners.clear();
        this.afterSelectionChange();
    }

    afterSelectionChange() {
        this.restyle();
        this.renderPartners();
        this.renderLocations();
        this.updateRangeSummary();
        this.fitToHighlighted();
    }

    // --- PLZ-Bereiche -----------------------------------------------------

    showRanges(event) {
        event.preventDefault();
        const ranges = parseRanges(this.rangesTarget.value);
        if (ranges === null) {
            this.rangesTarget.classList.add('is-invalid');
            this.showRangeSummary('Bitte PLZ, Bereiche (von-bis) oder Anfänge mit Semikolon getrennt eingeben, z. B. 80331; 01000-01999; 8.', true);
            return;
        }
        this.rangesTarget.classList.remove('is-invalid');
        this.ranges = ranges;
        this.restyle();
        this.updateRangeSummary();
        this.fitToHighlighted();
        // Genau eine PLZ: gleich die Angaben dazu zeigen.
        if (ranges.length === 1 && ranges[0][0] === ranges[0][1] && this.layersByPostalCode.has(ranges[0][0])) {
            this.openDetails(ranges[0][0]);
        }
    }

    clearRanges() {
        this.rangesTarget.value = '';
        this.rangesTarget.classList.remove('is-invalid');
        this.ranges = [];
        this.restyle();
        this.updateRangeSummary();
    }

    inRanges(postalCode) {
        return this.ranges.some(([from, to]) => postalCode >= from && postalCode <= to);
    }

    /** Hervorgehoben = passt zu den gewählten Partnern (falls gewählt) und liegt in den Bereichen (falls angegeben). */
    isHighlighted(postalCode) {
        if (this.selectedPartners.size > 0 && !this.selectedPartners.has(this.zoneData.assignment[postalCode] ?? null)) {
            return false;
        }
        return this.ranges.length === 0 || this.inRanges(postalCode);
    }

    hasSelection() {
        return this.selectedPartners.size > 0 || this.ranges.length > 0;
    }

    updateRangeSummary() {
        if (this.ranges.length === 0) {
            this.showRangeSummary('');
            return;
        }
        const counts = new Map();
        let total = 0;
        let unassigned = 0;
        this.layersByPostalCode.forEach((layer, postalCode) => {
            if (!this.isHighlighted(postalCode)) {
                return;
            }
            total += 1;
            const partnerId = this.zoneData.assignment[postalCode] ?? null;
            if (partnerId === null) {
                unassigned += 1;
            } else {
                counts.set(partnerId, (counts.get(partnerId) ?? 0) + 1);
            }
        });
        if (total === 0) {
            this.showRangeSummary('Keine PLZ-Fläche in diesen Bereichen.', true);
            return;
        }
        const partners = [...counts.entries()]
            .sort((a, b) => b[1] - a[1])
            .map(([id, count]) => {
                const partner = this.partnersById.get(id);
                return `<span class="text-nowrap"><span class="app-map-swatch" style="background:${partner.color}"></span>${escapeHtml(partner.code || partner.relId)} ${count}</span>`;
            });
        if (unassigned > 0) {
            partners.push(`<span class="text-nowrap text-body-secondary">ohne Partner ${unassigned}</span>`);
        }
        this.showRangeSummary(`<strong>${total.toLocaleString('de-DE')} PLZ</strong>: ${partners.join(' · ')}`, false, true);
    }

    showRangeSummary(message, isError = false, isHtml = false) {
        this.rangeSummaryTarget.hidden = message === '';
        this.rangeSummaryTarget.classList.toggle('text-danger', isError);
        if (isHtml) {
            this.rangeSummaryTarget.innerHTML = message;
        } else {
            this.rangeSummaryTarget.textContent = message;
        }
    }

    fitToHighlighted() {
        if (!this.hasSelection()) {
            return;
        }
        const bounds = L.latLngBounds([]);
        this.layersByPostalCode.forEach((layer, postalCode) => {
            if (this.isHighlighted(postalCode)) {
                bounds.extend(layer.getBounds());
            }
        });
        if (bounds.isValid()) {
            this.map.fitBounds(bounds, { padding: [20, 20], maxZoom: 12 });
        }
    }

    // --- Vollbild ------------------------------------------------------------

    /**
     * Karte samt Seitenleiste im Vollbild (Fullscreen-API; ohne sie füllt die Karte das Browserfenster).
     * Esc oder erneuter Klick beendet das Vollbild.
     */
    async toggleFullscreen() {
        if (!this.hasLayoutTarget) {
            return;
        }
        if (this.layoutTarget.classList.contains('app-map-fullscreen')) {
            if (document.fullscreenElement) {
                await document.exitFullscreen().catch(() => {});
            }
            this.setFullscreen(false);
            return;
        }
        if (!this.onFullscreenChange) {
            this.onFullscreenChange = () => {
                if (!document.fullscreenElement && this.layoutTarget.classList.contains('app-map-fullscreen') && this.nativeFullscreen) {
                    this.setFullscreen(false);
                }
            };
            this.onFullscreenKey = (event) => {
                if (event.key === 'Escape' && this.layoutTarget.classList.contains('app-map-fullscreen') && !document.fullscreenElement) {
                    this.setFullscreen(false);
                }
            };
            document.addEventListener('fullscreenchange', this.onFullscreenChange);
            document.addEventListener('keydown', this.onFullscreenKey);
        }
        this.nativeFullscreen = false;
        this.setFullscreen(true);
        if (this.layoutTarget.requestFullscreen) {
            try {
                await this.layoutTarget.requestFullscreen({ navigationUI: 'hide' });
                this.nativeFullscreen = true;
            } catch (e) {
                // Nicht erlaubt (z. B. in einem Frame): Karte füllt dann nur das Browserfenster.
            }
        }
    }

    setFullscreen(on) {
        const center = this.map.getCenter();
        const zoom = this.map.getZoom();
        this.layoutTarget.classList.toggle('app-map-fullscreen', on);
        document.documentElement.classList.toggle('app-map-fullscreen-open', on);
        if (this.hasFullscreenButtonTarget) {
            this.fullscreenButtonTarget.classList.toggle('active', on);
        }
        if (on) {
            this.ensureExitButton();
        }
        requestAnimationFrame(() => {
            this.map.invalidateSize({ pan: false });
            this.map.setView(center, zoom, { animate: false });
        });
    }

    /** Knopf „Vollbild beenden“ auf der Karte (im Vollbild sind die Knöpfe über der Karte nicht sichtbar). */
    ensureExitButton() {
        if (this.exitButton) {
            return;
        }
        this.exitButton = document.createElement('button');
        this.exitButton.type = 'button';
        this.exitButton.className = 'btn btn-light btn-sm app-map-fullscreen-exit';
        this.exitButton.textContent = '× Vollbild beenden';
        this.exitButton.title = 'Vollbild beenden (Esc)';
        this.exitButton.addEventListener('click', () => this.toggleFullscreen());
        this.mapTarget.parentElement.appendChild(this.exitButton);
    }

    // --- Drucken (A4) --------------------------------------------------------

    /**
     * Druckt den aktuellen Ausschnitt auf A4: Seite auf Druckgröße umstellen (CSS app-map-print-mode), denselben
     * Ausschnitt einpassen, warten bis die Kartenkacheln geladen sind, Kopfzeile und Legende füllen, drucken,
     * danach alles zurückstellen.
     */
    async print(event) {
        if (!this.map || this.printing) {
            return;
        }
        this.printing = true;
        const orientation = event.currentTarget.dataset.orientation === 'portrait' ? 'portrait' : 'landscape';
        const root = document.documentElement;
        const bounds = this.map.getBounds();
        const theme = root.getAttribute('data-bs-theme');

        const pageStyle = document.createElement('style');
        pageStyle.textContent = `@page { size: A4 ${orientation}; margin: 8mm; }`;
        document.head.appendChild(pageStyle);
        root.setAttribute('data-bs-theme', 'light');
        root.classList.add('app-map-print-mode', `app-map-print-${orientation}`);

        const restore = () => {
            window.removeEventListener('afterprint', restore);
            root.classList.remove('app-map-print-mode', 'app-map-print-landscape', 'app-map-print-portrait');
            if (theme) {
                root.setAttribute('data-bs-theme', theme);
            }
            pageStyle.remove();
            this.map.invalidateSize({ pan: false });
            this.map.fitBounds(bounds, { animate: false });
            this.printing = false;
        };

        try {
            this.map.invalidateSize({ pan: false });
            this.map.fitBounds(bounds, { animate: false, padding: [4, 4] });
            this.renderPrintHeader(orientation);
            this.renderPrintLegend();
            await this.tilesLoaded(8000);
            await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            window.addEventListener('afterprint', restore);
            window.print();
            // Manche Browser feuern afterprint nicht zuverlässig; nach print() ist der Dialog geschlossen.
            setTimeout(() => this.printing && restore(), 500);
        } catch (error) {
            restore();
            this.setStatus(`Drucken nicht möglich: ${error.message}`, true);
        }
    }

    /** Wartet, bis die Kartenkacheln des Ausschnitts geladen sind (höchstens timeout ms). */
    tilesLoaded(timeout) {
        return new Promise((resolve) => {
            const done = () => {
                clearTimeout(timer);
                this.tiles.off('load', done);
                resolve();
            };
            const timer = setTimeout(done, timeout);
            this.tiles.on('load', done);
            // Sind schon alle Kacheln da, kommt kein load mehr.
            setTimeout(() => {
                if (!this.tiles.isLoading()) {
                    done();
                }
            }, 300);
        });
    }

    renderPrintHeader(orientation) {
        const parts = [this.zoneData.label];
        if (this.selectedPartners.size > 0) {
            parts.push(`Partner: ${[...this.selectedPartners].map((id) => this.partnersById.get(id)?.code || id).join(', ')}`);
        }
        if (this.ranges.length > 0) {
            parts.push(`PLZ: ${this.rangesTarget.value.trim()}`);
        }
        const now = new Date().toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
        this.printHeaderTarget.innerHTML = `<span><strong>Karte-DE</strong> · ${parts.map(escapeHtml).join(' · ')}</span>
            <span class="text-nowrap">Stand ${escapeHtml(now)} · A4 ${orientation === 'portrait' ? 'hoch' : 'quer'} · Karte © OpenStreetMap-Mitwirkende</span>`;
    }

    /** Legende: Partner mit PLZ im gedruckten Ausschnitt (bei Auswahl nur die hervorgehobenen), mit Anzahl PLZ. */
    renderPrintLegend() {
        const view = this.map.getBounds();
        const counts = new Map();
        let unassigned = 0;
        this.layersByPostalCode.forEach((layer, postalCode) => {
            if (!view.intersects(layer.getBounds()) || (this.hasSelection() && !this.isHighlighted(postalCode))) {
                return;
            }
            const partnerId = this.zoneData.assignment[postalCode] ?? null;
            if (partnerId === null) {
                unassigned += 1;
            } else {
                counts.set(partnerId, (counts.get(partnerId) ?? 0) + 1);
            }
        });
        const items = [...counts.entries()]
            .map(([id, count]) => ({ partner: this.partnersById.get(id), count }))
            .sort((a, b) => String(a.partner.code || a.partner.relId).localeCompare(String(b.partner.code || b.partner.relId), 'de'))
            .map(({ partner, count }) => `<li><span class="app-map-swatch" style="background:${partner.color}"></span><strong>${escapeHtml(partner.code || partner.relId)}</strong> ${escapeHtml(partner.name)} (${count})</li>`);
        if (unassigned > 0) {
            items.push(`<li><span class="app-map-swatch" style="background:${UNASSIGNED}"></span>ohne Partner (${unassigned})</li>`);
        }
        const total = [...counts.values()].reduce((sum, count) => sum + count, 0) + unassigned;
        const locations = this.map.hasLayer(this.locations)
            ? (this.zoneData.locations ?? []).filter((location) => view.contains([location.lat, location.lng])).length
            : 0;
        const locationNote = locations > 0
            ? `<p class="mt-1 mb-0"><span class="app-map-location"><span style="background:#fff"></span></span>Partner-Standort (${locations} im Ausschnitt)</p>`
            : '';
        const hubs = this.map.hasLayer(this.hubs)
            ? (this.zoneData.hubs ?? []).filter((hub) => view.contains([hub.lat, hub.lng]))
            : [];
        const hubNote = hubs.length > 0
            ? `<p class="mt-1 mb-0"><span class="app-map-hub"><span></span></span>Hub: ${hubs.map((hub) => escapeHtml(`${hub.code} ${hub.name}`)).join(', ')}</p>`
            : '';
        this.printLegendTarget.innerHTML = `<h2>${escapeHtml(this.zoneData.label)}: ${counts.size} Partner, ${total.toLocaleString('de-DE')} PLZ im Ausschnitt</h2><ul>${items.join('')}</ul>${locationNote}${hubNote}`;
    }

    // --- Detailansicht einer PLZ --------------------------------------------

    async openDetails(postalCode) {
        const previous = this.activePostalCode;
        this.activePostalCode = postalCode;
        [previous, postalCode].forEach((code) => code && this.layersByPostalCode.get(code)?.setStyle(this.style(code)));
        this.layersByPostalCode.get(postalCode)?.bringToFront();

        this.listViewTarget.hidden = true;
        this.detailsViewTarget.hidden = false;
        this.detailsViewTarget.innerHTML = `<div class="small text-body-secondary">PLZ ${escapeHtml(postalCode)} wird geladen …</div>`;

        this.detailsRequest?.abort();
        this.detailsRequest = new AbortController();
        try {
            const url = new URL(this.detailsUrlValue.replace('00000', postalCode), window.location.origin);
            if (this.version) {
                url.searchParams.set('version', this.version);
            }
            const response = await fetch(url, { signal: this.detailsRequest.signal });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            this.detailsViewTarget.innerHTML = await response.text();
            this.detailsViewTarget.scrollTop = 0;
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.detailsViewTarget.innerHTML = `<div class="small text-danger">Angaben zu ${escapeHtml(postalCode)} konnten nicht geladen werden: ${escapeHtml(error.message)}</div>
                    <button type="button" class="btn btn-outline-secondary btn-sm mt-2" data-action="postal-area-map#closeDetails">Zurück</button>`;
            }
        }
    }

    closeDetails() {
        const previous = this.activePostalCode;
        this.activePostalCode = null;
        if (previous) {
            this.layersByPostalCode.get(previous)?.setStyle(this.style(previous));
        }
        this.detailsViewTarget.hidden = true;
        this.detailsViewTarget.innerHTML = '';
        this.listViewTarget.hidden = false;
    }

    // ---------------------------------------------------------------------

    async fetchJson(url) {
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        return response.json();
    }

    async loadAssignment() {
        const url = new URL(this.assignmentUrlValue, window.location.origin);
        url.searchParams.set('type', this.type);
        if (this.version) {
            url.searchParams.set('version', this.version);
        }
        this.zoneData = await this.fetchJson(url);
        this.partnersById = new Map(this.zoneData.partners.map((partner) => [partner.id, partner]));
    }

    showAreas(areas) {
        this.areaLayer = L.geoJSON(areas, {
            style: (feature) => this.style(feature.id),
            onEachFeature: (feature, layer) => {
                this.layersByPostalCode.set(feature.id, layer);
                layer.bindTooltip(() => this.tooltip(feature.id), { sticky: true, direction: 'top', opacity: 0.95 });
                layer.on('click', () => this.openDetails(feature.id));
            },
        }).addTo(this.map);
    }

    applyAssignment() {
        this.restyle();
        this.renderPartners();
        this.renderLabels();
        this.renderLocations();
        this.renderHubs();
        const assigned = Object.values(this.zoneData.assignment).filter((id) => id !== null).length;
        const total = Object.keys(this.zoneData.assignment).length;
        this.summaryTarget.textContent = `${this.zoneData.label}: ${this.zoneData.partners.length} Partner, ${assigned.toLocaleString('de-DE')} von ${total.toLocaleString('de-DE')} PLZ zugeordnet`;
    }

    restyle() {
        this.layersByPostalCode.forEach((layer, postalCode) => layer.setStyle(this.style(postalCode)));
    }

    style(postalCode) {
        const partnerId = this.zoneData?.assignment?.[postalCode] ?? null;
        const partner = partnerId !== null ? this.partnersById.get(partnerId) : null;
        if (postalCode === this.activePostalCode) {
            return { color: '#000000', weight: 3, fillColor: partner ? partner.color : UNASSIGNED, fillOpacity: 0.85 };
        }
        const selection = this.hasSelection();
        const highlighted = selection && this.isHighlighted(postalCode);
        const dimmed = selection && !highlighted;
        const border = BORDER_WEIGHTS[this.view?.borders] ?? BORDER_WEIGHTS.normal;
        return {
            color: highlighted ? '#212529' : (partner && !dimmed ? '#ffffff' : '#c8ccd0'),
            weight: highlighted ? Math.max(1, border) : border,
            stroke: highlighted || border > 0,
            fillColor: partner ? partner.color : UNASSIGNED,
            fillOpacity: dimmed ? 0.08 : (highlighted ? 0.75 : (partner ? 0.6 : 0.25)),
        };
    }

    tooltip(postalCode) {
        const partnerId = this.zoneData.assignment[postalCode] ?? null;
        const partner = partnerId !== null ? this.partnersById.get(partnerId) : null;
        const name = this.zoneData.names[postalCode] ?? '';
        const partnerLine = partner
            ? `<span class="app-map-swatch" style="background:${partner.color}"></span>${escapeHtml(partner.code)} ${escapeHtml(partner.name)}`
            : 'kein Partner';
        return `<strong>${escapeHtml(postalCode)}</strong> ${escapeHtml(name)}<br>${partnerLine}`;
    }

    renderPartners() {
        const query = this.hasFilterTarget ? this.filterTarget.value.trim().toLowerCase() : '';
        // Ausgewählte Partner bleiben sichtbar, auch wenn sie nicht zum Suchtext passen.
        // Anzeige nach Kürzel sortiert (ohne Kürzel am Ende, nach Relid); die Server-Reihenfolge bestimmt nur die Farben.
        const items = this.zoneData.partners
            .filter((partner) => query === '' || this.selectedPartners.has(partner.id)
                || `${partner.code} ${partner.name} ${partner.relId}`.toLowerCase().includes(query))
            .slice()
            .sort((a, b) => (!a.code - !b.code)
                || String(a.code || '').localeCompare(String(b.code || ''), 'de', { sensitivity: 'base' })
                || a.relId - b.relId)
            .map((partner) => {
                const selected = this.selectedPartners.has(partner.id);
                return `
                <li>
                    <button type="button" class="app-map-partner${selected ? ' active' : ''}" data-partner-id="${partner.id}"
                            data-action="postal-area-map#togglePartner" aria-pressed="${selected}">
                        <span class="app-map-check" aria-hidden="true">${selected ? '✓' : ''}</span>
                        <span class="app-map-swatch" style="background:${partner.color}"></span>
                        <span class="app-map-partner-code">${escapeHtml(partner.code || partner.relId)}</span>
                        <span class="app-map-partner-name">${escapeHtml(partner.name)}</span>
                        <span class="app-map-partner-count">${partner.count}</span>
                    </button>
                </li>`;
            });
        this.partnersTarget.innerHTML = items.join('') || '<li class="text-body-secondary">Kein Partner gefunden.</li>';
        this.clearPartnersTarget.hidden = this.selectedPartners.size === 0;
        this.clearPartnersTarget.textContent = `Auswahl aufheben (${this.selectedPartners.size})`;
    }

    /** Kürzel je Partner in der Mitte seiner PLZ-Mittelpunkte (ab Zoomstufe 7). */
    renderLabels() {
        this.labels.clearLayers();
        const sums = new Map();
        this.layersByPostalCode.forEach((layer, postalCode) => {
            const partnerId = this.zoneData.assignment[postalCode];
            const center = layer.feature.properties.c;
            if (partnerId === null || partnerId === undefined || !center) {
                return;
            }
            const sum = sums.get(partnerId) ?? { lat: 0, lng: 0, n: 0 };
            sum.lat += center[0];
            sum.lng += center[1];
            sum.n += 1;
            sums.set(partnerId, sum);
        });
        sums.forEach((sum, partnerId) => {
            const partner = this.partnersById.get(partnerId);
            L.marker([sum.lat / sum.n, sum.lng / sum.n], {
                interactive: false,
                keyboard: false,
                icon: L.divIcon({ className: 'app-map-label', html: escapeHtml(partner.code || partner.relId), iconSize: null }),
            }).addTo(this.labels);
        });
        this.toggleLabels();
    }

    // --- Partner-Standorte (rel_lat/rel_lng) als Punkte -------------------

    /** Punkt je Partner mit Standort, Farbe wie seine Gebiete (ohne Gebiete grau); Klick wählt den Partner aus. */
    renderLocations() {
        this.locations.clearLayers();
        const selection = this.selectedPartners.size > 0;
        (this.zoneData.locations ?? []).forEach((location) => {
            const partner = this.partnersById.get(location.id);
            const dimmed = selection && !this.selectedPartners.has(location.id);
            const color = partner ? partner.color : UNASSIGNED;
            const marker = L.marker([location.lat, location.lng], {
                keyboard: false,
                riseOnHover: true,
                zIndexOffset: dimmed ? 0 : 1000,
                opacity: dimmed ? 0.35 : 1,
                icon: L.divIcon({
                    className: `app-map-location${location.active ? '' : ' inactive'}`,
                    html: `<span style="background:${color}"></span>`,
                    iconSize: [16, 16],
                    iconAnchor: [8, 8],
                }),
            });
            const area = partner ? `${partner.count} PLZ im ${escapeHtml(this.zoneData.label)}` : `keine PLZ im ${escapeHtml(this.zoneData.label)}`;
            marker.bindTooltip(`<strong>${escapeHtml(location.code || location.relId)}</strong> ${escapeHtml(location.name)}${location.active ? '' : ' (inaktiv)'}
                <br>${escapeHtml(location.place)}<br><span class="text-body-secondary">Standort · ${area}</span>`, { direction: 'top', offset: [0, -8] });
            if (partner) {
                marker.on('click', () => {
                    this.selectedPartners.has(location.id) ? this.selectedPartners.delete(location.id) : this.selectedPartners.add(location.id);
                    this.afterSelectionChange();
                });
            }
            marker.addTo(this.locations);
        });
    }

    /** Hubs mit Standort als dunkle Raute mit Kürzel (in einer Version deren Stand). */
    renderHubs() {
        this.hubs.clearLayers();
        (this.zoneData.hubs ?? []).forEach((hub) => {
            const marker = L.marker([hub.lat, hub.lng], {
                keyboard: false,
                riseOnHover: true,
                zIndexOffset: 2000,
                icon: L.divIcon({
                    className: 'app-map-hub',
                    html: `<span></span><b>${escapeHtml(hub.code)}</b>`,
                    iconSize: [18, 18],
                    iconAnchor: [9, 9],
                }),
            });
            marker.bindTooltip(`<strong>${escapeHtml(hub.code)}</strong> ${escapeHtml(hub.name)}<br><span class="text-body-secondary">Hub · ${hub.partners} Partner nehmen teil</span>`, { direction: 'top', offset: [0, -10] });
            marker.addTo(this.hubs);
        });
    }

    toggleHubs(event) {
        if (event.target.checked) {
            this.hubs.addTo(this.map);
        } else {
            this.hubs.remove();
        }
    }

    toggleLocations(event) {
        if (event.target.checked) {
            this.locations.addTo(this.map);
        } else {
            this.locations.remove();
        }
    }

    toggleLabels() {
        const visible = this.view.valueLabels && this.map.getZoom() >= LABEL_MIN_ZOOM;
        if (visible && !this.map.hasLayer(this.labels)) {
            this.labels.addTo(this.map);
        } else if (!visible && this.map.hasLayer(this.labels)) {
            this.labels.remove();
        }
    }

    /** PLZ-Nummern nur ab PLZ_LABEL_MIN_ZOOM und nur im sichtbaren Ausschnitt (sonst zu viele). */
    renderPlzLabels() {
        if (!this.plzLabels) {
            return;
        }
        this.plzLabels.clearLayers();
        if (!this.view.plzLabels || this.map.getZoom() < PLZ_LABEL_MIN_ZOOM) {
            this.plzLabels.remove();
            return;
        }
        const bounds = this.map.getBounds();
        this.layersByPostalCode.forEach((layer, postalCode) => {
            const center = layer.feature.properties.c;
            if (center && bounds.contains(center)) {
                L.marker(center, {
                    interactive: false,
                    keyboard: false,
                    icon: L.divIcon({ className: 'app-map-label app-pzm-plz-label', html: escapeHtml(postalCode), iconSize: null }),
                }).addTo(this.plzLabels);
            }
        });
        if (!this.map.hasLayer(this.plzLabels)) {
            this.plzLabels.addTo(this.map);
        }
    }

    // --- Darstellung (Hintergrundkarte, Grenzen, Beschriftung), wie in der PLZ-Zuordnung -----

    loadView() {
        const defaults = { basemapOpacity: 100, borders: 'normal', valueLabels: true, plzLabels: false };
        try {
            const view = { ...defaults, ...JSON.parse(window.localStorage.getItem(VIEW_STORAGE_KEY) ?? '{}') };
            view.basemapOpacity = Math.min(100, Math.max(0, Number(view.basemapOpacity) || 0));
            return view;
        } catch (e) {
            return defaults;
        }
    }

    /** OpenStreetMap-Kacheln mit der eingestellten Stärke; 0 = ohne Hintergrund (keine Kacheln laden). */
    applyBasemapOpacity() {
        const opacity = this.view.basemapOpacity / 100;
        if (opacity === 0) {
            this.tiles?.remove();
        } else {
            this.tiles.setOpacity(opacity);
            if (!this.map.hasLayer(this.tiles)) {
                this.tiles.addTo(this.map);
                this.tiles.bringToBack();
            }
        }
        this.mapTarget.classList.toggle('app-pzm-no-basemap', opacity === 0);
        this.updateViewOutputs();
    }

    updateViewOutputs() {
        if (!this.hasViewPanelTarget) {
            return;
        }
        this.viewPanelTarget.querySelectorAll('[data-view-output="basemapOpacity"]').forEach((output) => {
            output.textContent = `${this.view.basemapOpacity} %`;
        });
    }

    syncViewPanel() {
        if (!this.hasViewPanelTarget) {
            return;
        }
        this.viewPanelTarget.querySelectorAll('[data-view-option]').forEach((input) => {
            const value = this.view[input.dataset.viewOption];
            if (input.type === 'checkbox') {
                input.checked = Boolean(value);
            } else {
                input.value = value;
            }
        });
        this.updateViewOutputs();
    }

    toggleViewPanel(event, force = undefined) {
        if (!this.hasViewPanelTarget) {
            return;
        }
        const open = force ?? this.viewPanelTarget.hidden;
        this.viewPanelTarget.hidden = !open;
        this.viewTarget.querySelector('[aria-controls]')?.setAttribute('aria-expanded', String(open));
    }

    changeView(event) {
        const input = event.currentTarget;
        const option = input.dataset.viewOption;
        this.view[option] = input.type === 'checkbox' ? input.checked : (input.type === 'range' ? Number(input.value) : input.value);
        try {
            window.localStorage.setItem(VIEW_STORAGE_KEY, JSON.stringify(this.view));
        } catch (e) {
            // ohne Speicher: gilt nur bis zum Neuladen
        }
        if (option === 'basemapOpacity') {
            this.applyBasemapOpacity();
        } else if (option === 'borders') {
            this.restyle();
        } else if (option === 'valueLabels') {
            this.toggleLabels();
        } else if (option === 'plzLabels') {
            this.renderPlzLabels();
        }
    }

    setStatus(message, isError = false) {
        if (!this.hasStatusTarget) {
            return;
        }
        this.statusTarget.textContent = message;
        this.statusTarget.hidden = message === '';
        this.statusTarget.classList.toggle('text-danger', isError);
    }
}
