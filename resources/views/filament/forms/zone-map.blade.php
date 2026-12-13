<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        wire:ignore
        x-data="{
            state: $wire.$entangle(@js($getStatePath())),
            others: @js($getOtherZones()),
            center: @js(\App\Filament\Forms\Components\ZoneMap::CENTER),
            map: null,
            layer: null,
            // Leaflet і Geoman вантажимо один раз на сторінку (у Livewire-полі <script> не виконується)
            loadLeaflet() {
                const css = (href) => document.querySelector(`link[href='${href}']`) || document.head.appendChild(Object.assign(document.createElement('link'), { rel: 'stylesheet', href }))
                const js = (src) => window.__zoneMapScripts?.[src] || ((window.__zoneMapScripts ??= {})[src] = new Promise((resolve, reject) => {
                    document.head.appendChild(Object.assign(document.createElement('script'), { src, onload: resolve, onerror: reject }))
                }))
                css('https://unpkg.com/leaflet@1.9.4/dist/leaflet.css')
                css('https://unpkg.com/@geoman-io/leaflet-geoman-free@2.18.3/dist/leaflet-geoman.css')
                return js('https://unpkg.com/leaflet@1.9.4/dist/leaflet.js')
                    .then(() => js('https://unpkg.com/@geoman-io/leaflet-geoman-free@2.18.3/dist/leaflet-geoman.js'))
            },
            async init() {
                await this.loadLeaflet()
                const color = () => $wire.get('data.color') || '#e4572e'
                this.map = L.map(this.$refs.map).setView(this.center, 12)
                L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap',
                }).addTo(this.map)
                try { this.map.pm.setLang('ua') } catch (e) {}

                const bounds = L.latLngBounds([])
                for (const z of this.others) {
                    if (!z.polygon?.length) continue
                    const p = L.polygon(z.polygon, { color: z.color, weight: 1, dashArray: '4 4', fillOpacity: 0.08, pmIgnore: true, interactive: false })
                        .bindTooltip(z.name, { permanent: false }).addTo(this.map)
                    bounds.extend(p.getBounds())
                }

                const save = () => {
                    this.state = this.layer ? this.layer.getLatLngs()[0].map(p => [p.lat, p.lng]) : []
                }
                const attach = (layer) => {
                    this.layer = layer
                    layer.setStyle({ color: color(), weight: 3, fillOpacity: 0.25 })
                    layer.on('pm:edit pm:dragend', save)
                    save()
                }

                if (Array.isArray(this.state) && this.state.length >= 3) {
                    attach(L.polygon(this.state).addTo(this.map))
                    this.map.fitBounds(this.layer.getBounds(), { padding: [30, 30] })
                } else if (bounds.isValid()) {
                    this.map.fitBounds(bounds, { padding: [30, 30] })
                }

                this.map.pm.addControls({
                    position: 'topright',
                    drawMarker: false, drawCircleMarker: false, drawPolyline: false, drawCircle: false,
                    drawText: false, drawRectangle: true, drawPolygon: true,
                    cutPolygon: false, rotateMode: false,
                    editMode: true, dragMode: true, removalMode: true,
                })
                // одна зона — один багатокутник: новий замінює старий
                this.map.on('pm:create', (e) => {
                    if (this.layer) this.map.removeLayer(this.layer)
                    attach(e.layer)
                })
                this.map.on('pm:remove', (e) => {
                    if (e.layer === this.layer) { this.layer = null; save() }
                })
                // карта всередині секції Filament може з'явитися з нульовою шириною
                setTimeout(() => this.map.invalidateSize(), 200)
            },
        }"
    >
        <div x-ref="map" style="height: 520px; border-radius: 0.75rem; z-index: 0;"></div>
    </div>
</x-dynamic-component>
