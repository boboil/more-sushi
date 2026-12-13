<template>
    <main class="zm">
        <form class="zm-search" @submit.prevent="pickFirst" autocomplete="off">
            <input
                v-model="query"
                class="form-control"
                type="search"
                placeholder="Адреса клієнта: вулиця, будинок"
                @input="onInput"
                @keydown.down.prevent="move(1)"
                @keydown.up.prevent="move(-1)"
                @keydown.esc="suggestions = []"
            >
            <ul v-if="suggestions.length" class="zm-suggest">
                <li
                    v-for="(s, i) in suggestions"
                    :key="i"
                    :class="{ on: i === active }"
                    @mousedown.prevent="pick(s)"
                >{{ s.label }}</li>
            </ul>
        </form>

        <div class="zm-result" :class="resultClass">
            <template v-if="!point">Знайдіть адресу або торкніться карти — покажу зону і ціну доставки.</template>
            <template v-else-if="!zone"><b>Поза зоною доставки.</b> <span v-if="pointLabel">{{ pointLabel }}</span></template>
            <template v-else>
                <span class="zm-dot" :style="{ background: zone.color }"></span>
                <b>{{ zone.name }}</b>: доставка {{ zone.cost }} грн<span v-if="zone.freeFrom !== null">, безкоштовно від {{ zone.freeFrom }} грн</span><span v-if="zone.minOrder">, мін. замовлення {{ zone.minOrder }} грн</span>.
                <span v-if="pointLabel" class="zm-addr">{{ pointLabel }}</span>
            </template>
        </div>

        <div ref="map" class="zm-map"></div>

        <ul v-if="zones.length" class="zm-legend">
            <li v-for="z in zones" :key="z.id">
                <span class="zm-dot" :style="{ background: z.color }"></span>
                <b>{{ z.name }}</b> — {{ z.cost }} грн<span v-if="z.freeFrom !== null">, від {{ z.freeFrom }} безкоштовно</span><span v-if="z.minOrder">, мін. {{ z.minOrder }} грн</span>
            </li>
        </ul>
        <p v-else-if="loaded" class="alert alert-warning mt-2">Зони доставки ще не намальовані в адмінці.</p>
        <p v-if="error" class="alert alert-danger mt-2">{{ error }}</p>
    </main>
</template>

<script>
const CENTER = [50.915289, 34.814198]
const BBOX = '34.62,50.82,34.98,51.00'
const LEAFLET = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet'

let leafletPromise = null
function loadLeaflet() {
    if (window.L) return Promise.resolve(window.L)
    if (!leafletPromise) {
        leafletPromise = new Promise((resolve, reject) => {
            const css = document.createElement('link')
            css.rel = 'stylesheet'
            css.href = LEAFLET + '.css'
            document.head.appendChild(css)
            const js = document.createElement('script')
            js.src = LEAFLET + '.js'
            js.onload = () => resolve(window.L)
            js.onerror = () => reject(new Error('leaflet'))
            document.head.appendChild(js)
        })
    }
    return leafletPromise
}

/** ray casting; polygon — [[lat, lng], ...] */
function contains(polygon, lat, lng) {
    let inside = false
    for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
        const [yi, xi] = polygon[i]
        const [yj, xj] = polygon[j]
        if ((yi > lat) !== (yj > lat) && lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi) inside = !inside
    }
    return inside
}

function label(p) {
    const street = [p.street || p.name, p.housenumber].filter(Boolean).join(', ')
    const parts = [street || p.name, p.city && p.city !== street ? p.city : null].filter(Boolean)
    return parts.join(' · ')
}

export default {
    name: 'ZonesMap',
    data() {
        return {
            zones: [],
            loaded: false,
            error: '',
            query: '',
            suggestions: [],
            active: -1,
            point: null,
            pointLabel: '',
        }
    },
    computed: {
        zone() {
            if (!this.point) return null
            return this.zones.find(z => contains(z.polygon, this.point[0], this.point[1])) || null
        },
        resultClass() {
            if (!this.point) return ''
            return this.zone ? 'zm-result--ok' : 'zm-result--bad'
        },
    },
    async mounted() {
        try {
            const [L, res] = await Promise.all([loadLeaflet(), this.$axios.get('/api/shop/delivery-zones')])
            this.zones = res.data.data || []
            this.loaded = true
            this.L = L
            this.map = L.map(this.$refs.map).setView(CENTER, 12)
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap',
            }).addTo(this.map)
            const bounds = []
            // перші за sort_order мають пріоритет — малюємо їх останніми, щоб були зверху
            ;[...this.zones].reverse().forEach(z => {
                L.polygon(z.polygon, { color: z.color, weight: 2, fillOpacity: 0.18 })
                    .bindTooltip(`${z.name} — ${z.cost} грн`, { sticky: true })
                    .on('click', e => this.setPoint(e.latlng.lat, e.latlng.lng, ''))
                    .addTo(this.map)
                bounds.push(...z.polygon)
            })
            if (bounds.length) this.map.fitBounds(bounds, { padding: [20, 20] })
            this.map.on('click', e => this.setPoint(e.latlng.lat, e.latlng.lng, ''))
        } catch (e) {
            this.error = 'Не вдалося завантажити карту. Оновіть сторінку.'
        }
    },
    beforeDestroy() {
        if (this.map) this.map.remove()
        clearTimeout(this.timer)
    },
    methods: {
        setPoint(lat, lng, text, zoom) {
            this.point = [lat, lng]
            this.pointLabel = text
            const L = this.L
            if (!this.marker) {
                this.marker = L.marker([lat, lng], { draggable: true }).addTo(this.map)
                this.marker.on('dragend', () => {
                    const p = this.marker.getLatLng()
                    this.setPoint(p.lat, p.lng, '')
                })
            } else {
                this.marker.setLatLng([lat, lng])
            }
            if (zoom) this.map.setView([lat, lng], zoom)
            if (!text) this.reverse(lat, lng)
        },
        async reverse(lat, lng) {
            try {
                const r = await fetch(`https://photon.komoot.io/reverse?lat=${lat}&lon=${lng}&lang=default`)
                const f = (await r.json()).features?.[0]
                if (f && this.point && this.point[0] === lat && this.point[1] === lng) this.pointLabel = label(f.properties)
            } catch (e) { /* підпис адреси не обовʼязковий */ }
        },
        onInput() {
            clearTimeout(this.timer)
            const q = this.query.trim()
            if (q.length < 3) { this.suggestions = []; return }
            this.timer = setTimeout(() => this.search(q), 350)
        },
        async search(q) {
            try {
                const url = `https://photon.komoot.io/api/?q=${encodeURIComponent(q + ' Суми')}&bbox=${BBOX}&limit=6&lang=default`
                const r = await fetch(url)
                const data = await r.json()
                if (q !== this.query.trim()) return
                this.suggestions = (data.features || []).map(f => ({
                    label: label(f.properties),
                    lat: f.geometry.coordinates[1],
                    lng: f.geometry.coordinates[0],
                }))
                this.active = this.suggestions.length ? 0 : -1
            } catch (e) {
                this.suggestions = []
            }
        },
        move(d) {
            if (!this.suggestions.length) return
            this.active = (this.active + d + this.suggestions.length) % this.suggestions.length
        },
        pickFirst() {
            const s = this.suggestions[this.active] || this.suggestions[0]
            if (s) this.pick(s)
        },
        pick(s) {
            this.query = s.label
            this.suggestions = []
            this.setPoint(s.lat, s.lng, s.label, 16)
        },
    },
}
</script>

<style scoped>
.zm { position: relative; }
.zm-search { position: relative; margin-bottom: 8px; max-width: 640px; }
.zm-search input { font-size: 18px; padding: 10px 12px; }
.zm-suggest {
    position: absolute; z-index: 1001; left: 0; right: 0; top: 100%;
    list-style: none; margin: 2px 0 0; padding: 4px 0;
    background: #fff; border: 1px solid #ccc; border-radius: 6px; box-shadow: 0 4px 12px rgba(0,0,0,.15);
}
.zm-suggest li { padding: 8px 12px; cursor: pointer; }
.zm-suggest li.on, .zm-suggest li:hover { background: #f1f3f5; }
.zm-result { padding: 10px 12px; border-radius: 6px; background: #f1f3f5; margin-bottom: 8px; font-size: 16px; }
.zm-result--ok { background: #e6f4ea; }
.zm-result--bad { background: #fdecea; color: #a12a1a; }
.zm-addr { display: block; font-size: 13px; color: #555; margin-top: 2px; }
.zm-map { height: calc(100vh - 260px); min-height: 420px; border-radius: 6px; z-index: 0; }
.zm-dot { display: inline-block; width: 12px; height: 12px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
.zm-legend { list-style: none; padding: 0; margin: 10px 0 0; display: flex; flex-wrap: wrap; gap: 6px 18px; }
</style>
