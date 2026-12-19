/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import * as leaflet from 'leaflet';
import 'leaflet/dist/leaflet.min.css';
import { parseRanges } from './postal_area_map_controller.js';

const L = leaflet.default ?? leaflet;
const NONE = '#c4c8cc';
const MIXED = '#5c636a';
const LABEL_MIN_ZOOM = 7;
const HOUR_COLORS = { 24: '#2f9e44', 48: '#f59f00', 72: '#e8590c' };
const PLZ_LABEL_MIN_ZOOM = 10;
const VIEW_STORAGE_KEY = 'osl.postalZoneMap.view';
const BORDER_WEIGHTS = { off: 0, thin: 0.3, normal: 0.6, thick: 1.2 };
const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>-Mitwirkende';
/** Hintergrundkarte: OpenStreetMap in Originalfarben (ohne API-Key). Der Regler blendet sie bis „ohne Hintergrund“ aus. */
const BASEMAPS = {
    osm: { url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', options: { attribution: OSM_ATTRIBUTION } },
};
const SET_COLORS = ['#d6336c', '#7048e8', '#1c7ed6', '#0ca678', '#f08c00', '#ae3ec9', '#e03131', '#3bc9db', '#94d82d', '#845ef7'];

/** Felder der Karte: Schlüssel in den Daten (data.json) und Bezeichnung. */
const FIELDS = {
    deliveryPartner: { key: 'd', label: 'Verteilergebiet Zustellung', short: 'Zustellung' },
    pickupPartner: { key: 'p', label: 'Verteilergebiet Abholung', short: 'Abholung' },
    deliveryHours: { key: 'dh', label: 'Laufzeit Zustellung', short: 'LZ Zustellung' },
    pickupHours: { key: 'ph', label: 'Laufzeit Abholung', short: 'LZ Abholung' },
    products: { key: 'pr', label: 'Produktausschluss', short: 'Ausschluss' },
};
const MIXED_VALUE = Symbol('mixed');

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
const number = (value) => Number(value).toLocaleString('de-DE');
const splitProducts = (value) => (value ? String(value).split('|') : []);

/*
 * Kartenbearbeitung der PLZ-Zuordnung (Deutschland).
 *
 * Daten: Flächen aus /map/areas.json (wie Karte-DE), Werte je PLZ aus /postal-zones/map/data.json.
 * Auswahl: Klick, Strg/Shift+Klick, Rechteck (Werkzeug oder Shift+Ziehen), Pinsel, PLZ-Eingabe, Legende.
 * Formular: zeigt den gemeinsamen Wert der Auswahl oder „unterschiedlich“; nur geänderte Felder werden übernommen
 * (POST /apply). Jede Änderung kommt in den Verlauf; Rückgängig/Wiederholen stellen die Zeilen exakt wieder her (/restore).
 */
export default class extends Controller {
    static targets = ['map', 'status', 'tools', 'message', 'colorBy', 'legend', 'legendFilter', 'ranges', 'selectionSummary', 'chips',
        'zoomButton', 'clearButton', 'form', 'fieldset', 'products', 'applyButton', 'discardButton', 'changeSummary',
        'undoButton', 'redoButton', 'history', 'layout', 'fullscreenButton', 'listLink', 'footer', 'view', 'viewPanel'];

    static values = { areasUrl: String, dataUrl: String, applyUrl: String, restoreUrl: String, listUrl: String, canEdit: Boolean, csrf: String };

    async connect() {
        if (!this.hasMapTarget) {
            return;
        }
        this.selection = new Set();
        this.edits = new Map(); // Feld => Wert (null = leeren); products => Map(code => true|false)
        this.undoStack = [];
        this.redoStack = [];
        this.tool = 'pan';
        this.layers = new Map();
        this.busy = false;

        this.map = L.map(this.mapTarget, { preferCanvas: true, zoomSnap: 0.5, boxZoom: false }).setView([51.2, 10.4], 6);
        this.view = this.loadView();
        this.applyBasemap();
        this.labels = L.layerGroup();
        this.plzLabels = L.layerGroup();
        this.map.on('zoomend', () => this.toggleLabels());
        this.map.on('moveend', () => this.renderPlzLabels());
        this.syncViewPanel();
        this.onDocumentClick = (event) => {
            if (this.hasViewTarget && !this.viewTarget.contains(event.target)) {
                this.toggleViewPanel(null, false);
            }
        };
        document.addEventListener('click', this.onDocumentClick);
        this.installPointerHandlers();

        this.onKeydown = (event) => this.keydown(event);
        document.addEventListener('keydown', this.onKeydown);
        // Ungespeicherte Änderungen im Formular: beim Verlassen nachfragen.
        this.onBeforeUnload = (event) => {
            if (this.edits.size > 0) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        this.onBeforeVisit = (event) => {
            if (this.edits.size > 0 && !window.confirm('Im Formular sind noch nicht übernommene Änderungen. Seite trotzdem verlassen?')) {
                event.preventDefault();
            }
        };
        window.addEventListener('beforeunload', this.onBeforeUnload);
        document.addEventListener('turbo:before-visit', this.onBeforeVisit);

        try {
            const [areas, data] = await Promise.all([this.fetchJson(this.areasUrlValue), this.fetchJson(this.dataUrlValue)]);
            this.setData(data);
            this.showAreas(areas);
            this.refresh();
            this.renderPlzLabels();
            this.setStatus('');
            const withoutArea = Object.keys(this.mapData.postalCodes).filter((plz) => !this.layers.has(plz));
            if (withoutArea.length > 0 && this.hasFooterTarget) {
                this.footerTarget.insertAdjacentHTML('beforeend', ` ${number(withoutArea.length)} PLZ der Zuordnung haben keine Fläche (${escapeHtml(withoutArea.slice(0, 8).join(', '))}${withoutArea.length > 8 ? ' …' : ''}) – sie lassen sich in der Liste bearbeiten.`);
            }
        } catch (error) {
            this.setStatus(`Karte konnte nicht geladen werden: ${error.message}`, true);
        }
    }

    disconnect() {
        if (!this.map) {
            return;
        }
        document.removeEventListener('keydown', this.onKeydown);
        document.removeEventListener('click', this.onDocumentClick);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        document.removeEventListener('turbo:before-visit', this.onBeforeVisit);
        this.mapTarget.removeEventListener('pointerdown', this.onPointerDown, true);
        this.mapTarget.removeEventListener('mousedown', this.onMouseDown, true);
        document.removeEventListener('pointermove', this.onPointerMove);
        document.removeEventListener('pointerup', this.onPointerUp);
        this.map?.remove();
        this.map = null;
    }

    // --- Daten ----------------------------------------------------------------

    setData(data) {
        this.mapData = data;
        this.partnersById = new Map(data.partners.map((partner) => [partner.id, partner]));
        this.partnersByCode = new Map(data.partners.filter((partner) => partner.code).map((partner) => [partner.code.toUpperCase(), partner]));
        this.products = data.products;
    }

    async fetchJson(url, options = {}) {
        const response = await fetch(url, { headers: { Accept: 'application/json', ...(options.headers ?? {}) }, ...options });
        let body = null;
        try {
            body = await response.json();
        } catch (e) {
            // keine JSON-Antwort
        }
        if (!response.ok) {
            throw new Error(body?.error ?? `HTTP ${response.status}`);
        }
        return body;
    }

    async post(url, payload) {
        return this.fetchJson(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfValue },
            body: JSON.stringify(payload),
        });
    }

    entry(plz) {
        return this.mapData.postalCodes[plz] ?? null;
    }

    partnerLabel(id) {
        const partner = this.partnersById.get(id);
        return partner ? (partner.code || String(partner.relId)) : `#${id}`;
    }

    // --- Karte ------------------------------------------------------------------

    showAreas(areas) {
        this.areaLayer = L.geoJSON(areas, {
            style: (feature) => this.style(feature.id),
            onEachFeature: (feature, layer) => {
                this.layers.set(feature.id, layer);
                layer.bindTooltip(() => this.tooltip(feature.id), { sticky: true, direction: 'top', opacity: 0.95 });
                layer.on('click', (event) => this.areaClick(feature.id, event.originalEvent));
                layer.on('mouseover', () => this.brushOver(feature.id));
            },
        }).addTo(this.map);
    }

    style(plz) {
        const entry = this.entry(plz);
        if (!entry) {
            return { color: '#e9ecef', weight: 0.3, fillColor: '#adb5bd', fillOpacity: 0.12 };
        }
        const selected = this.selection.has(plz);
        const { color, override } = this.colorFor(plz);
        const border = BORDER_WEIGHTS[this.view?.borders] ?? BORDER_WEIGHTS.normal;
        return {
            // Übersteuerte Abholgebiete: dunkler, gestrichelter Rand.
            color: selected ? '#000000' : (override ? '#212529' : '#ffffff'),
            weight: selected ? 2.2 : (override ? Math.max(1.6, border) : border),
            stroke: selected || override || border > 0,
            fillColor: color,
            fillOpacity: selected ? 0.85 : (this.selection.size > 0 ? 0.45 : 0.6),
            dashArray: override && !selected ? '4 3' : null,
        };
    }

    restyle(codes = null) {
        (codes ?? [...this.layers.keys()]).forEach((plz) => {
            const layer = this.layers.get(plz);
            if (layer) {
                layer.setStyle(this.style(plz));
                if (this.selection.has(plz)) {
                    layer.bringToFront();
                }
            }
        });
    }

    tooltip(plz) {
        const entry = this.entry(plz);
        if (!entry) {
            return `<strong>${escapeHtml(plz)}</strong><br><span class="text-body-secondary">nicht in der PLZ-Zuordnung</span>`;
        }
        const mixed = (key) => entry.m.includes(key);
        const partner = (key) => {
            if (mixed(key)) {
                return '<em>je Ort unterschiedlich</em>';
            }
            const id = entry[key];
            if (id === null && key === 'p' && entry.d !== null && !mixed('d')) {
                // Kein eigener Abholpartner: es gilt das Verteilergebiet Zustellung.
                return `<span class="text-body-secondary">gleich wie Zustellung (${escapeHtml(this.partnerLabel(entry.d))})</span>`;
            }
            if (id === null) {
                return `<span class="text-body-secondary">${key === 'p' ? 'gleich wie Zustellung' : '–'}</span>`;
            }
            const p = this.partnersById.get(id);
            return `<span class="app-map-swatch" style="background:${p?.color ?? NONE}"></span>${escapeHtml(this.partnerLabel(id))} ${escapeHtml(p?.name ?? '')}`;
        };
        const hours = (key) => (mixed(key) ? '<em>unterschiedlich</em>' : (entry[key] === null ? '–' : `${entry[key]} Std.`));
        const ownProducts = this.activeProducts(entry.pr);
        const products = mixed('pr') ? '<em>unterschiedlich</em>' : (ownProducts ? escapeHtml(ownProducts) : '–');
        const partnerExcluded = entry.d !== null && !mixed('d') ? (this.partnersById.get(entry.d)?.excluded ?? []) : [];
        const orte = entry.o.length > 3 ? `${entry.o.slice(0, 3).join(', ')} … (${entry.o.length} Orte)` : entry.o.join(', ');
        return `<div class="app-pzm-tooltip"><strong>${escapeHtml(plz)}</strong> ${escapeHtml(orte)}${entry.e ? ' <span class="badge text-bg-warning">geändert</span>' : ''}${this.selection.has(plz) ? ' <span class="badge text-bg-dark">ausgewählt</span>' : ''}
            <table><tr><th>Zustellung</th><td>${partner('d')}</td></tr>
            <tr><th>Abholung</th><td>${partner('p')}</td></tr>
            <tr><th>Laufzeit</th><td>${hours('dh')} / Abh. ${entry.ph === null && !mixed('ph') ? '<span class="text-body-secondary">wie Zustellung</span>' : hours('ph')}</td></tr>
            <tr><th>Ausschluss</th><td>${products}${partnerExcluded.length ? ` <span class="text-body-secondary">(Partner: ${escapeHtml(partnerExcluded.join('|'))})</span>` : ''}</td></tr>
            ${entry.km !== null ? `<tr><th>Entfernung</th><td>${entry.km} km</td></tr>` : ''}</table></div>`;
    }

    renderLabels() {
        this.labels.clearLayers();
        const field = this.colorBy();
        if (field !== 'deliveryPartner' && field !== 'pickupPartner') {
            this.labels.remove();
            return;
        }
        const key = FIELDS[field].key;
        const sums = new Map();
        this.layers.forEach((layer, plz) => {
            const entry = this.entry(plz);
            const center = layer.feature.properties.c;
            if (!entry || entry.m.includes(key) || !center) {
                return;
            }
            // Abholung ohne Übersteuerung: Kürzel des Zustellgebiets.
            const inherit = key === 'p' && entry.p === null;
            const id = inherit ? (entry.m.includes('d') ? null : entry.d) : entry[key];
            if (id === null) {
                return;
            }
            const sum = sums.get(id) ?? { lat: 0, lng: 0, n: 0 };
            sum.lat += center[0];
            sum.lng += center[1];
            sum.n += 1;
            sums.set(id, sum);
        });
        sums.forEach((sum, id) => {
            L.marker([sum.lat / sum.n, sum.lng / sum.n], {
                interactive: false,
                keyboard: false,
                icon: L.divIcon({ className: 'app-map-label', html: escapeHtml(this.partnerLabel(id)), iconSize: null }),
            }).addTo(this.labels);
        });
        this.toggleLabels();
    }

    toggleLabels() {
        const field = this.colorBy();
        const visible = this.view.valueLabels && this.map.getZoom() >= LABEL_MIN_ZOOM && (field === 'deliveryPartner' || field === 'pickupPartner');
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
        this.layers.forEach((layer, plz) => {
            const center = layer.feature.properties.c;
            if (center && bounds.contains(center)) {
                L.marker(center, {
                    interactive: false,
                    keyboard: false,
                    icon: L.divIcon({ className: 'app-map-label app-pzm-plz-label', html: escapeHtml(plz), iconSize: null }),
                }).addTo(this.plzLabels);
            }
        });
        if (!this.map.hasLayer(this.plzLabels)) {
            this.plzLabels.addTo(this.map);
        }
    }

    // --- Darstellung (Hintergrundkarte, Grenzen, Beschriftung) ------------------------

    loadView() {
        const defaults = { basemap: 'osm', basemapOpacity: 100, borders: 'normal', valueLabels: true, plzLabels: false };
        try {
            const stored = JSON.parse(window.localStorage.getItem(VIEW_STORAGE_KEY) ?? '{}');
            const view = { ...defaults, ...stored };
            if (view.basemap === 'none') {
                // frühere Auswahl „Ohne Hintergrund“ = Regler auf 0
                view.basemap = 'osm';
                view.basemapOpacity = 0;
            }
            if (!BASEMAPS[view.basemap]) {
                view.basemap = defaults.basemap;
            }
            view.basemapOpacity = Math.min(100, Math.max(0, Number(view.basemapOpacity) || 0));
            return view;
        } catch (e) {
            return defaults;
        }
    }

    applyBasemap() {
        if (this.tiles) {
            this.tiles.remove();
            this.tiles = null;
        }
        // Regler auf 0 = ohne Hintergrund: dann gar keine Kacheln laden.
        const basemap = this.view.basemapOpacity > 0 ? BASEMAPS[this.view.basemap] : null;
        this.mapTarget.classList.toggle('app-pzm-no-basemap', !basemap);
        if (basemap) {
            this.tiles = L.tileLayer(basemap.url, {
                maxZoom: 18, referrerPolicy: 'strict-origin-when-cross-origin', opacity: this.view.basemapOpacity / 100, ...basemap.options,
            }).addTo(this.map);
        }
    }

    applyBasemapOpacity() {
        if (this.tiles && this.view.basemapOpacity > 0) {
            this.tiles.setOpacity(this.view.basemapOpacity / 100);
        } else {
            this.applyBasemap();
        }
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
        if (option === 'basemap') {
            this.applyBasemap();
        } else if (option === 'basemapOpacity') {
            this.applyBasemapOpacity();
        } else if (option === 'borders') {
            this.restyle();
        } else if (option === 'valueLabels') {
            this.toggleLabels();
        } else if (option === 'plzLabels') {
            this.renderPlzLabels();
        }
    }

    // --- Färben nach / Legende ------------------------------------------------------

    colorBy() {
        return this.hasColorByTarget ? this.colorByTarget.value : 'deliveryPartner';
    }

    changeColoring() {
        this.setColors = new Map();
        this.restyle();
        this.renderLegend();
        this.renderLabels();
    }

    /** Legenden-Schlüssel, Bezeichnung und Farbe einer PLZ in der gewählten Färbung. */
    colorFor(plz) {
        const entry = this.entry(plz);
        const field = this.colorBy();
        if (field === 'edited') {
            return entry.e ? { key: 'yes', label: 'von Hand geändert', color: '#f59f00' } : { key: 'no', label: 'unverändert seit „Daten holen“', color: NONE };
        }
        if (field === 'effectiveProducts') {
            if (entry.m.includes('pr') || entry.m.includes('d')) {
                return { key: '*', label: 'je Ort unterschiedlich', color: MIXED };
            }
            const codes = new Set([...splitProducts(entry.pr), ...(entry.d !== null ? (this.partnersById.get(entry.d)?.excluded ?? []) : [])]);
            const active = this.products.filter((product) => product.active && codes.has(product.code)).map((product) => product.code);
            return this.setColor(active.join('|'));
        }
        const { key } = FIELDS[field];
        if (entry.m.includes(key)) {
            return { key: '*', label: 'je Ort unterschiedlich', color: MIXED };
        }
        const value = entry[key];
        if (field === 'pickupPartner') {
            // Wirksames Abholgebiet: ohne Übersteuerung gilt das Verteilergebiet Zustellung.
            if (value !== null) {
                const partner = this.partnersById.get(value);
                return { key: `p:${value}`, label: `${this.partnerLabel(value)} ${partner?.name ?? ''} – Abholung übersteuert`, color: partner?.color ?? NONE, partnerId: value, override: true };
            }
            if (entry.m.includes('d')) {
                return { key: '*', label: 'je Ort unterschiedlich', color: MIXED };
            }
            if (entry.d === null) {
                return { key: 'null', label: 'ohne Verteilergebiet', color: '#fa5252' };
            }
            const partner = this.partnersById.get(entry.d);
            return { key: String(entry.d), label: `${this.partnerLabel(entry.d)} ${partner?.name ?? ''}`, color: partner?.color ?? NONE, partnerId: entry.d };
        }
        if (field === 'deliveryPartner' || field === 'pickupPartner') {
            if (value === null) {
                return { key: 'null', label: field === 'pickupPartner' ? 'gleich wie Verteilergebiet Zustellung' : 'ohne Verteilergebiet', color: field === 'pickupPartner' ? NONE : '#fa5252' };
            }
            const partner = this.partnersById.get(value);
            return { key: String(value), label: `${this.partnerLabel(value)} ${partner?.name ?? ''}`, color: partner?.color ?? NONE, partnerId: value };
        }
        if (field === 'pickupHours') {
            // Wirksame Laufzeit Abholung: ohne Übersteuerung gilt die Laufzeit Zustellung.
            if (value !== null) {
                return { key: `p:${value}`, label: `${value} Std. – Abholung übersteuert`, color: HOUR_COLORS[value] ?? '#7048e8', sort: value + 0.5, override: true };
            }
            if (entry.m.includes('dh')) {
                return { key: '*', label: 'je Ort unterschiedlich', color: MIXED };
            }
            if (entry.dh === null) {
                return { key: 'null', label: 'ohne Laufzeit', color: '#fa5252' };
            }
            return { key: String(entry.dh), label: `${entry.dh} Std.`, color: HOUR_COLORS[entry.dh] ?? '#7048e8', sort: entry.dh };
        }
        if (field === 'deliveryHours' || field === 'pickupHours') {
            if (value === null) {
                return { key: 'null', label: field === 'pickupHours' ? 'ohne (wie Zustellung)' : 'ohne Laufzeit', color: field === 'pickupHours' ? NONE : '#fa5252' };
            }
            return { key: String(value), label: `${value} Std.`, color: HOUR_COLORS[value] ?? '#7048e8', sort: value };
        }
        // Produktausschluss: nur aktive Produkte (deaktivierte bleiben gespeichert, werden aber nicht gezeigt).
        return this.setColor(field === 'products' ? this.activeProducts(value) : value);
    }

    /** Produktcodes "A|B" auf aktive Produkte beschränkt (this.products enthält nur aktive). */
    activeProducts(value) {
        const own = new Set(splitProducts(value));
        return this.products.filter((product) => own.has(product.code)).map((product) => product.code).join('|');
    }

    /** Farbe je Kombination ausgeschlossener Produkte (leer = keine). */
    setColor(value) {
        if (!value) {
            return { key: '', label: 'kein Ausschluss', color: NONE };
        }
        this.setColors ??= new Map();
        if (!this.setColors.has(value)) {
            this.setColors.set(value, SET_COLORS[this.setColors.size % SET_COLORS.length]);
        }
        return { key: value, label: `ohne ${value.split('|').join(', ')}`, color: this.setColors.get(value) };
    }

    renderLegend() {
        const groups = new Map();
        Object.keys(this.mapData.postalCodes).forEach((plz) => {
            if (!this.layers.has(plz)) {
                return;
            }
            const info = this.colorFor(plz);
            const group = groups.get(info.key) ?? { ...info, count: 0, selected: 0 };
            group.count += 1;
            if (this.selection.has(plz)) {
                group.selected += 1;
            }
            groups.set(info.key, group);
        });
        const query = this.hasLegendFilterTarget ? this.legendFilterTarget.value.trim().toLowerCase() : '';
        const special = (key) => (key === 'null' || key === '*' ? 0 : 1);
        const items = [...groups.values()]
            .filter((group) => query === '' || group.label.toLowerCase().includes(query))
            .sort((a, b) => special(a.key) - special(b.key) || (a.sort ?? 0) - (b.sort ?? 0) || a.label.localeCompare(b.label, 'de', { sensitivity: 'base' }))
            .map((group) => `<li><button type="button" class="app-pzm-legend-item${group.selected ? ' has-selection' : ''}" data-key="${escapeHtml(group.key)}"
                    data-action="postal-zone-map#legendClick" title="PLZ auswählen (Strg/Shift: hinzufügen)">
                    <span class="app-map-swatch" style="background:${group.color}"></span>
                    <span class="app-pzm-legend-label">${escapeHtml(group.label)}</span>
                    <span class="app-pzm-legend-count">${group.selected ? `<strong>${number(group.selected)}</strong>/` : ''}${number(group.count)}</span>
                </button></li>`);
        this.legendTarget.innerHTML = items.join('') || '<li class="text-body-secondary">Kein Eintrag.</li>';
    }

    legendClick(event) {
        const key = event.currentTarget.dataset.key;
        const codes = Object.keys(this.mapData.postalCodes).filter((plz) => this.layers.has(plz) && this.colorFor(plz).key === key);
        const additive = event.ctrlKey || event.metaKey || event.shiftKey;
        this.changeSelection(codes, additive ? 'add' : 'replace');
        this.zoomToSelection();
    }

    // --- Auswahl ------------------------------------------------------------------

    /** mode: replace | add | remove | toggle */
    changeSelection(codes, mode) {
        const previousSize = this.selection.size;
        const valid = codes.filter((plz) => this.entry(plz));
        const changed = new Set(mode === 'replace' ? [...this.selection, ...valid] : valid);
        if (mode === 'replace') {
            this.selection = new Set(valid);
        } else {
            valid.forEach((plz) => {
                if (mode === 'add' || (mode === 'toggle' && !this.selection.has(plz))) {
                    this.selection.add(plz);
                } else {
                    this.selection.delete(plz);
                }
            });
        }
        this.selectionChanged(previousSize, changed);
    }

    /**
     * Nach jeder Änderung der Auswahl: Flächen neu zeichnen – alle, wenn das Abblenden der übrigen Flächen an- oder
     * ausgeht oder sehr viele betroffen sind, sonst nur die geänderten.
     */
    selectionChanged(previousSize, changed = null) {
        const dimmingChanged = (previousSize === 0) !== (this.selection.size === 0);
        this.restyle(dimmingChanged || changed === null || changed.size > 400 ? null : [...changed]);
        this.renderSelection();
        this.renderLegend();
        this.renderForm();
    }

    clearSelection() {
        if (this.selection.size === 0) {
            return;
        }
        this.changeSelection([], 'replace');
    }

    zoomToSelection() {
        const bounds = L.latLngBounds([]);
        this.selection.forEach((plz) => {
            const layer = this.layers.get(plz);
            if (layer) {
                bounds.extend(layer.getBounds());
            }
        });
        if (bounds.isValid()) {
            this.map.fitBounds(bounds, { padding: [30, 30], maxZoom: 11 });
        }
    }

    selectRanges(event) {
        event.preventDefault();
        const ranges = parseRanges(this.rangesTarget.value);
        if (ranges === null || ranges.length === 0) {
            this.rangesTarget.classList.add('is-invalid');
            this.showMessage('Bitte PLZ, Anfänge oder Bereiche eingeben, z. B. 34537; 345; 34500-34599.', 'danger');
            return;
        }
        this.rangesTarget.classList.remove('is-invalid');
        const codes = Object.keys(this.mapData.postalCodes).filter((plz) => ranges.some(([from, to]) => plz >= from && plz <= to));
        if (codes.length === 0) {
            this.showMessage('In diesen Bereichen gibt es keine PLZ der Zuordnung.', 'warning');
            return;
        }
        this.changeSelection(codes, this.rangesAdd ? 'add' : 'replace');
        this.rangesAdd = false;
        this.zoomToSelection();
    }

    /** Shift+Enter im PLZ-Feld: zur Auswahl hinzufügen statt ersetzen. */
    rangesKeydown(event) {
        this.rangesAdd = event.key === 'Enter' && event.shiftKey;
    }

    renderSelection() {
        const count = this.selection.size;
        this.clearButtonTarget.disabled = count === 0;
        this.zoomButtonTarget.disabled = count === 0;
        if (count === 0) {
            this.selectionSummaryTarget.innerHTML = '<span class="text-body-secondary">Keine PLZ ausgewählt. Klicken, Shift+Ziehen oder oben PLZ eingeben.</span>';
            this.chipsTarget.innerHTML = '';
            return;
        }
        let orte = 0;
        const partners = new Map();
        this.selection.forEach((plz) => {
            const entry = this.entry(plz);
            orte += entry.o.length;
            const label = entry.m.includes('d') ? 'unterschiedlich' : (entry.d === null ? 'ohne' : this.partnerLabel(entry.d));
            partners.set(label, (partners.get(label) ?? 0) + 1);
        });
        const partnerText = [...partners.entries()].sort((a, b) => b[1] - a[1]).slice(0, 6)
            .map(([label, n]) => `${escapeHtml(label)} ${number(n)}`).join(' · ');
        this.selectionSummaryTarget.innerHTML = `<strong>${number(count)} PLZ</strong>${orte !== count ? ` (${number(orte)} Orte)` : ''}<br><span class="text-body-secondary">Zustellung: ${partnerText}${partners.size > 6 ? ' …' : ''}</span>`;
        const sorted = [...this.selection].sort();
        const shown = sorted.slice(0, 40).map((plz) => `<button type="button" class="app-pzm-chip" data-plz="${plz}" data-action="postal-zone-map#chipClick"
            title="${escapeHtml(this.entry(plz).o.join(', '))} – Klick: hinzoomen, Alt+Klick oder ×: abwählen">${plz}<span aria-hidden="true" data-remove>×</span></button>`);
        this.chipsTarget.innerHTML = shown.join('') + (sorted.length > 40 ? `<span class="small text-body-secondary">+${number(sorted.length - 40)} weitere</span>` : '');
    }

    chipClick(event) {
        const plz = event.currentTarget.dataset.plz;
        if (event.altKey || event.target.hasAttribute('data-remove')) {
            this.changeSelection([plz], 'remove');
            return;
        }
        const layer = this.layers.get(plz);
        if (layer) {
            this.map.fitBounds(layer.getBounds(), { padding: [60, 60], maxZoom: 12 });
            layer.openTooltip(layer.getBounds().getCenter());
        }
    }

    // --- Maus: Klick, Rechteck, Pinsel, Pipette -------------------------------------------

    selectTool(event) {
        this.setTool(event.currentTarget.dataset.tool);
    }

    setTool(tool) {
        this.tool = tool;
        this.toolsTarget.querySelectorAll('[data-tool]').forEach((button) => button.classList.toggle('active', button.dataset.tool === tool));
        this.mapTarget.dataset.tool = tool;
        if (tool === 'pan') {
            this.map.dragging.enable();
        } else {
            this.map.dragging.disable();
        }
    }

    areaClick(plz, event) {
        if (this.suppressClick) {
            this.suppressClick = false;
            return;
        }
        if (this.tool === 'brush' || !this.entry(plz)) {
            return; // Pinsel: per Maus-Handler erledigt
        }
        if (this.tool === 'box') {
            this.changeSelection([plz], 'toggle'); // Klick ohne Ziehen
            return;
        }
        if (this.tool === 'pipette' || (event.altKey && this.canEditValue)) {
            this.pipette(plz);
            return;
        }
        if (event.ctrlKey || event.metaKey || event.shiftKey) {
            this.changeSelection([plz], 'toggle');
        } else if (this.selection.size === 1 && this.selection.has(plz)) {
            this.changeSelection([], 'replace');
        } else {
            this.changeSelection([plz], 'replace');
        }
    }

    /** Rechteck (Werkzeug oder Shift+Ziehen) und Pinsel; Kartenverschieben dabei aus. */
    installPointerHandlers() {
        this.onPointerDown = (event) => {
            if (event.button !== 0) {
                return;
            }
            const box = this.tool === 'box' || (this.tool === 'pan' && event.shiftKey);
            if (box) {
                event.stopPropagation();
                this.map.dragging.disable();
                this.drag = { type: 'box', start: this.map.mouseEventToLatLng(event), remove: event.altKey, moved: false };
            } else if (this.tool === 'brush') {
                event.stopPropagation();
                this.drag = { type: 'brush', remove: event.altKey, codes: new Set(), previousSize: this.selection.size, last: this.map.mouseEventToContainerPoint(event) };
                const target = this.layerAtLatLng(this.map.mouseEventToLatLng(event));
                if (target) {
                    this.brushOver(target);
                }
            } else {
                return;
            }
            document.addEventListener('pointermove', this.onPointerMove);
            document.addEventListener('pointerup', this.onPointerUp);
        };
        // Leaflet startet das Verschieben über pointerdown (bzw. mousedown in älteren Browsern): beide abfangen.
        this.onMouseDown = (event) => {
            if (this.drag) {
                event.stopPropagation();
            }
        };
        this.onPointerMove = (event) => {
            if (this.drag?.type === 'brush') {
                // Auch bei schneller Bewegung keine Fläche überspringen: Strecke seit dem letzten Punkt in kleinen Schritten prüfen.
                const point = this.map.mouseEventToContainerPoint(event);
                const last = this.drag.last ?? point;
                const steps = Math.max(1, Math.ceil(last.distanceTo(point) / 6));
                for (let i = 1; i <= steps; i++) {
                    const plz = this.layerAtLatLng(this.map.containerPointToLatLng(last.add(point.subtract(last).multiplyBy(i / steps))));
                    if (plz) {
                        this.brushOver(plz);
                    }
                }
                this.drag.last = point;
                return;
            }
            if (this.drag?.type === 'box') {
                const corner = this.map.mouseEventToLatLng(event);
                const bounds = L.latLngBounds(this.drag.start, corner);
                this.drag.moved = true;
                if (!this.drag.rect) {
                    this.drag.rect = L.rectangle(bounds, { color: this.drag.remove ? '#c92a2a' : '#1c7ed6', weight: 1.5, dashArray: '4 3', fillOpacity: 0.08, interactive: false }).addTo(this.map);
                } else {
                    this.drag.rect.setBounds(bounds);
                }
            }
        };
        this.onPointerUp = (event) => {
            if (this.drag?.type === 'brush') {
                this.onPointerMove(event); // letztes Stück bis zum Loslassen
            }
            document.removeEventListener('pointermove', this.onPointerMove);
            document.removeEventListener('pointerup', this.onPointerUp);
            const drag = this.drag;
            this.drag = null;
            if (!drag) {
                return;
            }
            if (drag.type === 'box') {
                drag.rect?.remove();
                if (this.tool === 'pan') {
                    this.map.dragging.enable();
                }
                if (drag.moved) {
                    const bounds = L.latLngBounds(drag.start, this.map.mouseEventToLatLng(event));
                    const codes = [];
                    this.layers.forEach((layer, plz) => {
                        const center = layer.feature.properties.c;
                        if (center && bounds.contains(center) && this.entry(plz)) {
                            codes.push(plz);
                        }
                    });
                    // Der Browser schickt nach dem Loslassen noch einen Klick auf die Fläche darunter.
                    this.suppressClick = true;
                    setTimeout(() => { this.suppressClick = false; }, 300);
                    this.changeSelection(codes, drag.remove ? 'remove' : 'add');
                    this.showMessage(`${number(codes.length)} PLZ ${drag.remove ? 'abgewählt' : 'ausgewählt'} (Rechteck).`, 'secondary', 2500);
                }
            } else if (drag.type === 'brush') {
                this.selectionChanged(drag.previousSize, drag.codes);
            }
        };
        this.mapTarget.addEventListener('pointerdown', this.onPointerDown, true);
        this.mapTarget.addEventListener('mousedown', this.onMouseDown, true);
    }

    /** PLZ-Fläche unter dem Mauszeiger (für den Pinsel beim ersten Druck). */
    layerAtLatLng(point) {
        for (const [plz, layer] of this.layers) {
            if (layer.getBounds().contains(point) && this.entry(plz) && this.pointInLayer(point, layer)) {
                return plz;
            }
        }
        return null;
    }

    pointInLayer(latlng, layer) {
        const rings = layer.feature.geometry.type === 'Polygon' ? [layer.feature.geometry.coordinates] : layer.feature.geometry.coordinates;
        return rings.some((polygon) => {
            const ring = polygon[0];
            let inside = false;
            for (let i = 0, j = ring.length - 1; i < ring.length; j = i++) {
                const [xi, yi] = ring[i];
                const [xj, yj] = ring[j];
                if ((yi > latlng.lat) !== (yj > latlng.lat) && latlng.lng < ((xj - xi) * (latlng.lat - yi)) / (yj - yi) + xi) {
                    inside = !inside;
                }
            }
            return inside;
        });
    }

    brushOver(plz) {
        if (this.drag?.type !== 'brush' || !this.entry(plz) || this.drag.codes.has(plz)) {
            return;
        }
        this.drag.codes.add(plz);
        if (this.drag.remove) {
            this.selection.delete(plz);
        } else {
            this.selection.add(plz);
        }
        this.layers.get(plz)?.setStyle(this.style(plz));
        this.selectionSummaryTarget.innerHTML = `<strong>${number(this.selection.size)} PLZ</strong> <span class="text-body-secondary">(Pinsel …)</span>`;
    }

    // --- Tastatur ---------------------------------------------------------------------

    keydown(event) {
        const inField = event.target.closest?.('input, textarea, select, [contenteditable]') ?? null;
        if ((event.ctrlKey || event.metaKey) && !event.altKey && this.canEditValue && !inField) {
            const key = event.key.toLowerCase();
            if (key === 'z' && !event.shiftKey) {
                event.preventDefault();
                this.undo();
            } else if (key === 'y' || (key === 'z' && event.shiftKey)) {
                event.preventDefault();
                this.redo();
            }
            return;
        }
        if (event.key === 'Escape') {
            if (this.drag) {
                return;
            }
            if (this.hasLayoutTarget && this.layoutTarget.classList.contains('app-map-fullscreen')) {
                this.setFullscreen(false);
                return;
            }
            if (!inField) {
                this.tool !== 'pan' ? this.setTool('pan') : this.clearSelection();
            }
            return;
        }
        if (inField || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        const tools = { v: 'pan', r: 'box', b: 'brush', p: 'pipette' };
        const tool = tools[event.key.toLowerCase()];
        if (tool && (tool !== 'pipette' || this.canEditValue)) {
            this.setTool(tool);
        }
    }

    // --- Formular -------------------------------------------------------------------

    /** Gemeinsamer Wert der Auswahl je Feld (MIXED_VALUE bei verschiedenen Werten); Produkte: code => true|false|MIXED. */
    commonValues() {
        const result = {};
        const codes = [...this.selection];
        Object.entries(FIELDS).forEach(([field, { key }]) => {
            if (field === 'products') {
                return;
            }
            let value;
            let first = true;
            for (const plz of codes) {
                const entry = this.entry(plz);
                const current = entry.m.includes(key) ? MIXED_VALUE : entry[key];
                if (first) {
                    [value, first] = [current, false];
                } else if (value !== current) {
                    value = MIXED_VALUE;
                    break;
                }
            }
            result[field] = first ? null : value;
        });
        result.products = new Map();
        this.products.forEach((product) => {
            let state = null;
            for (const plz of codes) {
                const entry = this.entry(plz);
                const has = entry.m.includes('pr') ? MIXED_VALUE : splitProducts(entry.pr).includes(product.code);
                if (state === null) {
                    state = has;
                } else if (state !== has) {
                    state = MIXED_VALUE;
                    break;
                }
            }
            result.products.set(product.code, state ?? false);
        });
        return result;
    }

    /** Werteverteilung eines Feldes in der Auswahl als kurzer Text, z. B. „DDW 12 · LWL 3“. */
    distribution(field) {
        const { key } = FIELDS[field];
        const counts = new Map();
        this.selection.forEach((plz) => {
            const entry = this.entry(plz);
            let label;
            if (entry.m.includes(key)) {
                label = 'je Ort versch.';
            } else if (entry[key] === null) {
                label = field.startsWith('pickup') ? 'wie Zustellung' : 'leer';
            } else if (field.endsWith('Partner')) {
                label = this.partnerLabel(entry[key]);
            } else {
                label = `${entry[key]} Std.`;
            }
            counts.set(label, (counts.get(label) ?? 0) + 1);
        });
        const parts = [...counts.entries()].sort((a, b) => b[1] - a[1]);
        return parts.slice(0, 5).map(([label, n]) => `${label} ${number(n)}`).join(' · ') + (parts.length > 5 ? ' …' : '');
    }

    renderForm() {
        if (!this.canEditValue || !this.hasFormTarget) {
            return;
        }
        const hasSelection = this.selection.size > 0;
        this.fieldsetTarget.disabled = !hasSelection || this.busy;
        const common = hasSelection ? this.commonValues() : null;

        ['deliveryPartner', 'pickupPartner', 'deliveryHours', 'pickupHours'].forEach((field) => {
            const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
            const hint = this.formTarget.querySelector(`[data-field-hint="${field}"]`);
            const touched = this.edits.has(field);
            const wrapper = input.closest('.app-pzm-field');
            wrapper.classList.toggle('is-touched', touched);
            wrapper.querySelector('.app-pzm-reset').hidden = !touched;
            if (!hasSelection) {
                input.value = '';
                input.placeholder = field.endsWith('Partner') ? 'Partner wählen …' : 'Stunden';
                hint.textContent = '';
                if (field.endsWith('Partner')) {
                    this.updatePartnerSwatch(field, null);
                }
                return;
            }
            const value = common[field];
            if (field.endsWith('Partner')) {
                const shown = touched ? this.edits.get(field) : value;
                if (document.activeElement !== input) {
                    input.value = shown === MIXED_VALUE || shown === null ? '' : this.partnerLabel(shown);
                }
                input.placeholder = shown === MIXED_VALUE
                    ? 'unterschiedlich – Partner wählen …'
                    : (field === 'pickupPartner'
                        ? 'gleich wie Verteilergebiet Zustellung'
                        : (touched ? 'Gebiet wird gelöst' : 'kein Partner – wählen …'));
                this.updatePartnerSwatch(field, shown);
            } else if (!touched && document.activeElement !== input) {
                input.value = value === MIXED_VALUE || value === null ? '' : String(value);
            }
            if (!field.endsWith('Partner')) {
                input.placeholder = value === MIXED_VALUE ? 'unterschiedlich' : (field === 'pickupHours' ? 'gleich wie Laufzeit Zustellung' : 'leer');
            }
            if (touched) {
                const edit = this.edits.get(field);
                hint.innerHTML = edit === null
                    ? `<span class="text-danger-emphasis">${field.startsWith('pickup') ? 'wird „gleich wie Zustellung“' : 'wird geleert'}</span> · vorher: ${escapeHtml(this.distribution(field))}`
                    : `<span class="text-warning-emphasis">wird gesetzt</span> · vorher: ${escapeHtml(this.distribution(field))}`;
            } else {
                hint.textContent = value === MIXED_VALUE ? this.distribution(field) : '';
            }
            if (field === 'pickupPartner' && (touched ? this.edits.get(field) : value) === null) {
                // Ohne eigenen Abholpartner gilt das Verteilergebiet Zustellung: zeigen, welches das ist.
                const delivery = this.edits.has('deliveryPartner') ? this.edits.get('deliveryPartner') : common.deliveryPartner;
                const text = delivery === MIXED_VALUE ? this.distribution('deliveryPartner') : (delivery === null ? 'kein Partner' : this.partnerLabel(delivery));
                hint.insertAdjacentHTML('beforeend', `${hint.innerHTML ? '<br>' : ''}<span class="text-body-secondary">Es gilt das Verteilergebiet Zustellung: ${escapeHtml(text)}</span>`);
            }
            if (field === 'pickupHours' && (touched ? this.edits.get(field) : value) === null) {
                // Ohne eigene Laufzeit Abholung gilt die Laufzeit Zustellung.
                const delivery = this.edits.has('deliveryHours') ? this.edits.get('deliveryHours') : common.deliveryHours;
                const text = delivery === MIXED_VALUE ? this.distribution('deliveryHours') : (delivery === null ? 'keine' : `${delivery} Std.`);
                hint.insertAdjacentHTML('beforeend', `${hint.innerHTML ? '<br>' : ''}<span class="text-body-secondary">Es gilt die Laufzeit Zustellung: ${escapeHtml(text)}</span>`);
            }
            if (field === 'deliveryPartner') {
                const id = touched ? this.edits.get(field) : (value === MIXED_VALUE ? null : value);
                const excluded = id ? (this.partnersById.get(id)?.excluded ?? []).filter((code) => this.products.find((p) => p.code === code)?.active) : [];
                if (excluded.length > 0) {
                    hint.insertAdjacentHTML('beforeend', `${hint.innerHTML ? '<br>' : ''}<span class="text-body-secondary">Partner schließt ${escapeHtml(excluded.join(', '))} immer aus.</span>`);
                }
                const partner = id ? this.partnersById.get(id) : null;
                if (partner && !partner.active) {
                    hint.insertAdjacentHTML('beforeend', ' <span class="badge text-bg-secondary">Partner inaktiv</span>');
                }
            }
        });

        // Produkte als Umschalter: ausgeschlossen (✓) / nicht ausgeschlossen / unterschiedlich (~).
        const productEdits = this.edits.get('products') ?? new Map();
        this.productsTarget.innerHTML = this.products.map((product) => {
            const current = hasSelection ? common.products.get(product.code) : false;
            const touched = productEdits.has(product.code);
            const state = touched ? productEdits.get(product.code) : current;
            const mark = state === MIXED_VALUE ? '~' : (state ? '✓' : '');
            const text = state === MIXED_VALUE ? 'bei einem Teil ausgeschlossen' : (state ? 'ausgeschlossen' : 'nicht ausgeschlossen');
            return `<button type="button" class="app-pzm-product${state === true ? ' is-on' : ''}${state === MIXED_VALUE ? ' is-mixed' : ''}${touched ? ' is-touched' : ''}${product.active ? '' : ' is-inactive'}"
                data-code="${escapeHtml(product.code)}" data-action="postal-zone-map#toggleProduct" aria-pressed="${state === true}"
                title="${escapeHtml(product.code)} ${escapeHtml(product.name)}: ${text}${product.active ? '' : ' (Produkt inaktiv)'} – Klick wechselt">
                <span class="app-pzm-product-mark">${mark}</span>${escapeHtml(product.code)}</button>`;
        }).join('');
        const productsTouched = productEdits.size > 0;
        const productsField = this.productsTarget.closest('.app-pzm-field');
        productsField.classList.toggle('is-touched', productsTouched);
        productsField.querySelector('.app-pzm-reset').hidden = !productsTouched;
        const productHint = this.formTarget.querySelector('[data-field-hint="products"]');
        productHint.textContent = productsTouched
            ? [...productEdits.entries()].map(([code, on]) => `${on ? '+' : '−'} ${code}`).join(', ')
            : 'Klick: ausschließen ✓ / zulassen. ~ = nur bei einem Teil der Auswahl.';

        const changes = this.edits.size;
        this.applyButtonTarget.disabled = !hasSelection || changes === 0 || this.busy;
        this.discardButtonTarget.disabled = changes === 0 || this.busy;
        this.applyButtonTarget.textContent = hasSelection && changes > 0 ? `Übernehmen für ${number(this.selection.size)} PLZ` : 'Übernehmen';
        this.changeSummaryTarget.textContent = changes > 0 ? this.describeChanges() : (hasSelection ? 'Feld ändern, dann übernehmen. Unveränderte Felder bleiben je PLZ, wie sie sind.' : '');
    }

    describeChanges() {
        const parts = [];
        this.edits.forEach((value, field) => {
            if (field === 'products') {
                const items = [...value.entries()].map(([code, on]) => `${on ? '+' : '−'}${code}`);
                if (items.length) {
                    parts.push(`Ausschluss ${items.join(' ')}`);
                }
            } else if (value === null) {
                parts.push(field === 'pickupPartner' ? 'Abholung = wie Zustellung' : field === 'pickupHours' ? 'LZ Abholung = wie Zustellung' : `${FIELDS[field].short} leeren`);
            } else {
                parts.push(`${FIELDS[field].short} = ${field.endsWith('Partner') ? this.partnerLabel(value) : `${value} Std.`}`);
            }
        });
        return parts.join(', ');
    }

    fieldInput(event) {
        const field = event.currentTarget.dataset.fieldInput;
        const raw = event.currentTarget.value.trim();
        event.currentTarget.classList.remove('is-invalid');
        if (raw === '') {
            // Leeres Feld = nichts ändern (zum Leeren gibt es den Knopf).
            this.edits.delete(field);
            this.renderForm();
            return;
        }
        if (field.endsWith('Partner')) {
            const code = raw.split(/\s+[–-]\s+|\s+/)[0].toUpperCase();
            const partner = this.partnersByCode.get(code);
            if (!partner) {
                if (event.type === 'change') {
                    event.currentTarget.classList.add('is-invalid');
                }
                this.edits.delete(field);
                this.renderForm();
                return;
            }
            this.edits.set(field, partner.id);
            if (event.type === 'change' || raw.toUpperCase() !== code) {
                event.currentTarget.value = partner.code;
            }
        } else {
            if (!/^\d{1,4}$/.test(raw)) {
                event.currentTarget.classList.add('is-invalid');
                this.edits.delete(field);
                this.renderForm();
                return;
            }
            this.edits.set(field, Number(raw));
        }
        // Unverändert gegenüber dem gemeinsamen Wert: keine Änderung.
        const common = this.commonValues()[field];
        if (common !== MIXED_VALUE && common === this.edits.get(field)) {
            this.edits.delete(field);
        }
        this.renderForm();
    }

    quickHours(event) {
        const { field, hours } = event.currentTarget.dataset;
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        input.value = hours;
        input.classList.remove('is-invalid');
        this.edits.set(field, Number(hours));
        const common = this.commonValues()[field];
        if (common === Number(hours)) {
            this.edits.delete(field);
        }
        this.renderForm();
    }

    clearField(event) {
        const { field } = event.currentTarget.dataset;
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        input.value = '';
        input.classList.remove('is-invalid');
        if (this.commonValues()[field] === null) {
            this.edits.delete(field); // ist schon leer
        } else {
            this.edits.set(field, null);
        }
        this.renderForm();
    }

    resetField(event) {
        const { field } = event.currentTarget.dataset;
        this.edits.delete(field);
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        if (input) {
            input.value = '';
            input.classList.remove('is-invalid');
        }
        this.renderForm();
    }

    toggleProduct(event) {
        const { code } = event.currentTarget.dataset;
        const productEdits = this.edits.get('products') ?? new Map();
        const current = this.commonValues().products.get(code);
        const state = productEdits.has(code) ? productEdits.get(code) : current;
        // Reihenfolge: aus/~ → ausgeschlossen → nicht ausgeschlossen → (zurück zum Ausgangswert)
        let next = state === true ? false : true;
        if (productEdits.has(code) && state === false && current === MIXED_VALUE) {
            productEdits.delete(code); // wieder „unterschiedlich“ lassen
        } else if (next === current) {
            productEdits.delete(code);
        } else {
            productEdits.set(code, next);
        }
        if (productEdits.size > 0) {
            this.edits.set('products', productEdits);
        } else {
            this.edits.delete('products');
        }
        this.renderForm();
    }

    discard() {
        this.edits.clear();
        this.formTarget.querySelectorAll('[data-field-input]').forEach((input) => {
            input.value = '';
            input.classList.remove('is-invalid');
        });
        this.renderForm();
    }

    // --- Partner-Dropdown ------------------------------------------------------------------

    partnerField(event) {
        return event.currentTarget.dataset.fieldInput ?? event.currentTarget.dataset.field;
    }

    partnerMenu(field) {
        return this.formTarget.querySelector(`[data-partner-menu="${field}"]`);
    }

    openPartnerMenu(event) {
        const field = this.partnerField(event);
        if (this.partnerMenu(field).hidden) {
            // Beim Öffnen die ganze Liste zeigen; markiert ist der aktuelle Wert.
            this.partnerMenuState = { field, filter: '', active: -1 };
            this.renderPartnerMenu(field);
            event.currentTarget.select?.();
        }
    }

    keepFocus(event) {
        event.preventDefault();
    }

    togglePartnerMenu(event) {
        const field = this.partnerField(event);
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        if (this.partnerMenu(field).hidden) {
            input.focus(); // öffnet über das focus-Ereignis
            if (this.partnerMenu(field).hidden) {
                this.partnerMenuState = { field, filter: '', active: -1 };
                this.renderPartnerMenu(field);
            }
        } else {
            this.closePartnerMenu(field);
        }
    }

    closePartnerMenu(field) {
        const menu = this.partnerMenu(field);
        menu.hidden = true;
        this.formTarget.querySelector(`[data-field-input="${field}"]`).setAttribute('aria-expanded', 'false');
        if (this.partnerMenuState?.field === field) {
            this.partnerMenuState = null;
        }
    }

    /** Einträge der Liste: „Gebiet lösen“, dann passende Partner (Treffer im Kürzel zuerst, aktive vor inaktiven). */
    partnerMenuItems(field) {
        const filter = (this.partnerMenuState?.filter ?? '').trim().toLowerCase();
        const { key } = FIELDS[field];
        const counts = new Map();
        this.selection.forEach((plz) => {
            const entry = this.entry(plz);
            if (!entry.m.includes(key)) {
                counts.set(entry[key], (counts.get(entry[key]) ?? 0) + 1);
            }
        });
        const rank = (partner) => {
            const code = (partner.code || '').toLowerCase();
            if (filter === '') {
                return 0;
            }
            if (code === filter) {
                return 0;
            }
            if (code.startsWith(filter)) {
                return 1;
            }
            if (code.includes(filter) || partner.name.toLowerCase().includes(filter) || String(partner.relId ?? '').includes(filter)) {
                return 2;
            }
            return -1;
        };
        const partners = this.mapData.partners
            .map((partner) => ({ partner, rank: rank(partner), count: counts.get(partner.id) ?? 0 }))
            .filter((item) => item.rank >= 0)
            // Ohne Filter stehen die Partner der Auswahl oben (häufigste zuerst).
            .sort((a, b) => (a.rank - b.rank) || (filter === '' ? b.count - a.count : 0) || (b.partner.active - a.partner.active)
                || this.partnerLabel(a.partner.id).localeCompare(this.partnerLabel(b.partner.id), 'de'))
            .map(({ partner }) => ({ id: partner.id, partner, count: counts.get(partner.id) ?? 0 }));
        const items = filter === '' || (field === 'pickupPartner' ? 'gleich wie zustellung leer' : 'leer gebiet lösen ohne').includes(filter) ? [{ id: null, partner: null, count: counts.get(null) ?? 0 }] : [];
        return items.concat(partners);
    }

    renderPartnerMenu(field) {
        const menu = this.partnerMenu(field);
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        const state = this.partnerMenuState;
        const items = this.partnerMenuItems(field);
        state.items = items;
        const current = this.edits.has(field) ? this.edits.get(field) : this.commonValues()[field];
        if (state.active < 0 || state.active >= items.length) {
            const index = items.findIndex((item) => item.id === current);
            state.active = state.filter ? (items.length > 0 ? 0 : -1) : index;
        }
        menu.innerHTML = items.length === 0
            ? '<div class="app-pzm-partner-empty">Kein Partner passt.</div>'
            : items.map((item, index) => {
                const selected = item.id === current;
                const classes = `app-pzm-partner-item${index === state.active ? ' is-active' : ''}${selected ? ' is-selected' : ''}${item.partner && !item.partner.active ? ' is-inactive' : ''}`;
                const count = item.count > 0 ? `<span class="app-pzm-partner-count" title="${number(item.count)} der ausgewählten PLZ haben diesen Wert">${number(item.count)}</span>` : '';
                if (!item.partner) {
                    return `<div class="${classes} app-pzm-partner-none" role="option" id="pzm-${field}-opt-${index}" aria-selected="${selected}" data-index="${index}">
                        ${field === 'pickupPartner' ? '<span class="app-pzm-partner-x text-body-secondary">=</span>' : '<span class="app-pzm-partner-x">✕</span>'}<span class="app-pzm-partner-name">${field === 'pickupPartner' ? 'Gleich wie Verteilergebiet Zustellung' : 'Gebiet lösen (kein Partner)'}</span>${count}</div>`;
                }
                return `<div class="${classes}" role="option" id="pzm-${field}-opt-${index}" aria-selected="${selected}" data-index="${index}">
                    <span class="app-map-swatch" style="background:${item.partner.color}"></span>
                    <span class="app-pzm-partner-code">${escapeHtml(this.partnerLabel(item.id))}</span>
                    <span class="app-pzm-partner-name">${escapeHtml(item.partner.name)}${item.partner.active ? '' : ' <span class="badge text-bg-secondary">inaktiv</span>'}</span>${count}</div>`;
            }).join('');
        menu.querySelectorAll('.app-pzm-partner-item').forEach((element) => {
            // mousedown statt click: das Eingabefeld verliert so nicht vorher den Fokus.
            element.addEventListener('mousedown', (event) => {
                event.preventDefault();
                this.choosePartner(field, items[Number(element.dataset.index)].id);
            });
        });
        menu.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        input.setAttribute('aria-activedescendant', state.active >= 0 ? `pzm-${field}-opt-${state.active}` : '');
        menu.querySelector('.is-active')?.scrollIntoView({ block: 'nearest' });
    }

    partnerInput(event) {
        const field = this.partnerField(event);
        this.partnerMenuState = { field, filter: event.currentTarget.value, active: -1 };
        event.currentTarget.classList.remove('is-invalid');
        // Genau ein Kürzel getippt: gleich als Änderung vormerken.
        const partner = this.partnersByCode.get(event.currentTarget.value.trim().toUpperCase());
        if (partner) {
            this.setPartnerEdit(field, partner.id, true);
        }
        this.renderPartnerMenu(field);
    }

    partnerKeydown(event) {
        const field = this.partnerField(event);
        const menu = this.partnerMenu(field);
        const open = !menu.hidden && this.partnerMenuState?.field === field;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!open) {
                this.partnerMenuState = { field, filter: '', active: -1 };
                this.renderPartnerMenu(field);
                return;
            }
            const count = this.partnerMenuState.items.length;
            if (count > 0) {
                const step = event.key === 'ArrowDown' ? 1 : -1;
                this.partnerMenuState.active = (this.partnerMenuState.active + step + count) % count;
                this.renderPartnerMenu(field);
            }
        } else if (event.key === 'Enter' && open) {
            event.preventDefault();
            event.stopPropagation(); // nicht gleich übernehmen
            const item = this.partnerMenuState.items[this.partnerMenuState.active];
            if (item) {
                this.choosePartner(field, item.id);
            }
        } else if (event.key === 'Escape' && open) {
            event.preventDefault();
            event.stopPropagation();
            this.closePartnerMenu(field);
            this.renderForm();
        } else if (event.key === 'Tab' && open) {
            this.closePartnerMenu(field);
        }
    }

    partnerBlur(event) {
        const field = this.partnerField(event);
        this.closePartnerMenu(field);
        event.currentTarget.classList.remove('is-invalid');
        // Unvollständige Eingabe verwerfen: renderForm zeigt wieder den gültigen Wert.
        this.renderForm();
    }

    choosePartner(field, id) {
        this.setPartnerEdit(field, id, true);
        this.closePartnerMenu(field);
        const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
        input.value = id === null ? '' : this.partnerLabel(id);
        input.blur();
        this.renderForm();
    }

    /** Farbfeld vor dem Partnerfeld: Farbe des Partners, gestreift bei „unterschiedlich“, leer ohne Partner. */
    updatePartnerSwatch(field, value) {
        const swatch = this.formTarget.querySelector(`[data-partner-swatch="${field}"] .app-map-swatch`);
        if (!swatch) {
            return;
        }
        swatch.classList.toggle('is-mixed', value === MIXED_VALUE);
        swatch.classList.toggle('is-none', value === null);
        swatch.style.background = value === MIXED_VALUE || value === null ? '' : (this.partnersById.get(value)?.color ?? '');
    }

    setPartnerEdit(field, id, render) {
        const common = this.commonValues()[field];
        if (common !== MIXED_VALUE && common === id) {
            this.edits.delete(field); // entspricht schon dem Wert aller ausgewählten PLZ
        } else {
            this.edits.set(field, id);
        }
        if (render) {
            this.renderForm();
        }
    }

    formKeydown(event) {
        if (event.key === 'Enter' && event.target.matches('input')) {
            event.preventDefault();
            event.target.dispatchEvent(new Event('change', { bubbles: true }));
            this.apply(event);
        }
        if (event.key === 'Escape' && event.target.matches('input')) {
            event.target.blur();
        }
    }

    /** Pipette: alle eindeutigen Werte einer PLZ als Änderungen ins Formular. */
    pipette(plz) {
        if (!this.canEditValue) {
            return;
        }
        const entry = this.entry(plz);
        if (this.selection.size === 0) {
            this.showMessage('Erst PLZ auswählen, dann mit der Pipette (Alt+Klick) die Werte einer anderen PLZ übernehmen.', 'warning');
            return;
        }
        const common = this.commonValues();
        ['deliveryPartner', 'pickupPartner', 'deliveryHours', 'pickupHours'].forEach((field) => {
            const { key } = FIELDS[field];
            if (entry.m.includes(key)) {
                return;
            }
            if (common[field] === entry[key]) {
                this.edits.delete(field);
            } else {
                this.edits.set(field, entry[key]);
            }
            const input = this.formTarget.querySelector(`[data-field-input="${field}"]`);
            input.value = entry[key] === null ? '' : (field.endsWith('Partner') ? this.partnerLabel(entry[key]) : String(entry[key]));
        });
        if (!entry.m.includes('pr')) {
            const own = new Set(splitProducts(entry.pr));
            const productEdits = new Map();
            this.products.forEach((product) => {
                const want = own.has(product.code);
                if (common.products.get(product.code) !== want) {
                    productEdits.set(product.code, want);
                }
            });
            if (productEdits.size > 0) {
                this.edits.set('products', productEdits);
            } else {
                this.edits.delete('products');
            }
        }
        this.renderForm();
        if (this.tool === 'pipette') {
            this.setTool('pan');
        }
        this.showMessage(this.edits.size > 0
            ? `Werte von ${plz} übernommen – prüfen und „Übernehmen“ klicken.`
            : `Die Auswahl hat schon dieselben Werte wie ${plz}.`, 'info', 4000);
    }

    // --- Speichern, Rückgängig ------------------------------------------------------------

    async apply(event) {
        event?.preventDefault();
        if (!this.canEditValue || this.busy || this.selection.size === 0 || this.edits.size === 0) {
            return;
        }
        const invalid = this.formTarget.querySelector('.is-invalid');
        if (invalid) {
            invalid.focus();
            this.showMessage('Bitte zuerst die rot markierten Felder korrigieren (Partner-Kürzel oder Stunden).', 'danger');
            return;
        }
        const changes = {};
        this.edits.forEach((value, field) => {
            if (field === 'products') {
                changes.products = {
                    add: [...value.entries()].filter(([, on]) => on).map(([code]) => code),
                    remove: [...value.entries()].filter(([, on]) => !on).map(([code]) => code),
                };
            } else {
                changes[field] = value;
            }
        });
        const description = this.describeChanges();
        const codes = [...this.selection];
        await this.run(async () => {
            const result = await this.post(this.applyUrlValue, { postalCodes: codes, changes });
            this.mergePostalCodes(result.postalCodes);
            this.undoStack.push({ label: `${number(codes.length)} PLZ: ${description}`, rows: result.undo, codes });
            this.redoStack = [];
            this.discard();
            this.showMessage(`Gespeichert: ${number(codes.length)} PLZ${result.rows !== codes.length ? ` (${number(result.rows)} Zeilen)` : ''} – ${description}.`, 'success', 5000);
        });
    }

    async undo() {
        const step = this.undoStack.at(-1);
        if (!step || this.busy) {
            return;
        }
        await this.run(async () => {
            const result = await this.post(this.restoreUrlValue, { rows: step.rows });
            this.undoStack.pop();
            this.redoStack.push({ ...step, rows: result.undo });
            this.mergePostalCodes(result.postalCodes);
            this.showMessage(`Rückgängig: ${step.label}`, 'secondary', 4000);
        });
    }

    async redo() {
        const step = this.redoStack.at(-1);
        if (!step || this.busy) {
            return;
        }
        await this.run(async () => {
            const result = await this.post(this.restoreUrlValue, { rows: step.rows });
            this.redoStack.pop();
            this.undoStack.push({ ...step, rows: result.undo });
            this.mergePostalCodes(result.postalCodes);
            this.showMessage(`Wiederholt: ${step.label}`, 'secondary', 4000);
        });
    }

    async run(action) {
        this.busy = true;
        this.renderForm();
        this.renderHistory();
        this.setStatus('Wird gespeichert …');
        try {
            await action();
        } catch (error) {
            this.showMessage(`Nicht gespeichert: ${error.message}`, 'danger');
        } finally {
            this.busy = false;
            this.setStatus('');
            this.renderForm();
            this.renderHistory();
        }
    }

    mergePostalCodes(postalCodes) {
        Object.assign(this.mapData.postalCodes, postalCodes);
        this.setColors = new Map();
        this.restyle();
        this.renderLegend();
        this.renderLabels();
        this.renderSelection();
    }

    renderHistory() {
        if (!this.hasHistoryTarget) {
            return;
        }
        this.undoButtonTarget.disabled = this.busy || this.undoStack.length === 0;
        this.redoButtonTarget.disabled = this.busy || this.redoStack.length === 0;
        this.undoButtonTarget.title = this.undoStack.length ? `Rückgängig: ${this.undoStack.at(-1).label} (Strg+Z)` : 'Rückgängig (Strg+Z)';
        this.redoButtonTarget.title = this.redoStack.length ? `Wiederholen: ${this.redoStack.at(-1).label} (Strg+Y)` : 'Wiederholen (Strg+Y)';
        const steps = this.undoStack.slice(-6).reverse();
        this.historyTarget.innerHTML = steps.length
            ? steps.map((step) => `<li><button type="button" class="btn btn-link btn-sm p-0 text-start" data-codes="${step.codes.join(',')}" data-action="postal-zone-map#historyClick" title="Diese PLZ wieder auswählen">${escapeHtml(step.label)}</button></li>`).join('')
            : '<li class="text-body-secondary">Noch keine Änderung auf dieser Seite.</li>';
    }

    historyClick(event) {
        this.changeSelection(event.currentTarget.dataset.codes.split(','), 'replace');
        this.zoomToSelection();
    }

    // --- Anzeige ----------------------------------------------------------------------

    refresh() {
        this.restyle();
        this.renderLegend();
        this.renderLabels();
        this.renderSelection();
        this.renderForm();
        this.renderHistory();
    }

    showMessage(text, variant = 'info', timeout = 0) {
        if (!this.hasMessageTarget) {
            return;
        }
        clearTimeout(this.messageTimer);
        this.messageTarget.className = `app-pzm-message small alert alert-${variant} py-1 px-2 mb-0`;
        this.messageTarget.textContent = text;
        this.messageTarget.hidden = false;
        if (timeout > 0) {
            this.messageTimer = setTimeout(() => { this.messageTarget.hidden = true; }, timeout);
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

    // --- Vollbild (wie Karte-DE, ohne Fullscreen-API: Karte füllt das Fenster) -------------------

    toggleFullscreen() {
        this.setFullscreen(!this.layoutTarget.classList.contains('app-map-fullscreen'));
    }

    setFullscreen(on) {
        const center = this.map.getCenter();
        const zoom = this.map.getZoom();
        this.layoutTarget.classList.toggle('app-map-fullscreen', on);
        document.documentElement.classList.toggle('app-map-fullscreen-open', on);
        if (this.hasFullscreenButtonTarget) {
            this.fullscreenButtonTarget.classList.toggle('active', on);
        }
        if (on && !this.exitButton) {
            this.exitButton = document.createElement('button');
            this.exitButton.type = 'button';
            this.exitButton.className = 'btn btn-light btn-sm app-map-fullscreen-exit';
            this.exitButton.textContent = '× Vollbild beenden';
            this.exitButton.title = 'Vollbild beenden (Esc)';
            this.exitButton.addEventListener('click', () => this.setFullscreen(false));
            this.mapTarget.parentElement.appendChild(this.exitButton);
        }
        requestAnimationFrame(() => {
            this.map.invalidateSize({ pan: false });
            this.map.setView(center, zoom, { animate: false });
        });
    }
}
