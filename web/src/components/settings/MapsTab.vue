<script setup lang="ts">
// "Maps": the default tile source shared by the QSO map, the DXCC map and the card map (also the public gallery),
// and for each of them "use the default" or its own source. One save writes all of it. Loaded when first shown.
import { reactive, watch } from 'vue'
import { Globe2, Layers, Map as MapIcon, MapPin, MapPinned, RefreshCw } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import MapSourceFields, { type MapSource } from './MapSourceFields.vue'

type Key = 'qso' | 'dxcc' | 'cards'
interface Stored { map_type: string; tile_url: string; attribution: string; show_labels: number | string }
const props = defineProps<{ active: boolean }>()
const maps: { key: Key; label: string; note: string; icon: typeof MapIcon }[] = [
  { key: 'qso', label: 'QSO 地图', note: 'LogBook 中带网格的 QSO。', icon: MapPinned },
  { key: 'dxcc', label: 'DXCC 地图', note: '通联过的 DXCC 实体。', icon: Globe2 },
  { key: 'cards', label: '卡片地图', note: '收到的 QSL 卡片，也用于公开图库。', icon: MapPin },
]
const blank = (): MapSource => ({ map_type: 'xyz', tile_url: '', attribution: '', labels: false })
const fromStored = (s: Stored): MapSource => ({ map_type: s.map_type, tile_url: s.tile_url, attribution: s.attribution || '', labels: Number(s.show_labels) === 1 })
const toStored = (s: MapSource) => ({ map_type: s.map_type, tile_url: s.tile_url.trim(), attribution: s.attribution.trim(), show_labels: s.labels })
const state = reactive({ ready: false, busy: false, status: '', error: false, default: blank(),
  own: { qso: false, dxcc: false, cards: false } as Record<Key, boolean>, sources: { qso: blank(), dxcc: blank(), cards: blank() } as Record<Key, MapSource> })

function apply(data: Stored & { overrides?: Partial<Record<Key, Stored | null>> }) {
  state.default = fromStored(data)
  for (const { key } of maps) {
    const own = data.overrides?.[key]
    state.own[key] = !!own
    state.sources[key] = own ? fromStored(own) : { ...state.default }   // a new custom source starts from the default
  }
}
async function load() {
  state.ready = false; state.status = t('正在读取'); state.error = false
  try { apply(await api('/map-settings.php', { cache: 'no-store' })); state.ready = true; state.status = '' }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
async function save() {
  if (!state.ready || state.busy) return
  state.busy = true
  try {
    const overrides = Object.fromEntries(maps.map(({ key }) => [key, state.own[key] ? toStored(state.sources[key]) : null]))
    apply(await api('/map-settings.php', { method: 'PUT', body: JSON.stringify({ ...toStored(state.default), overrides }) }))
    state.status = t('地图设置已保存'); state.error = false
  } catch (error) { state.status = (error as Error).message; state.error = true }
  finally { state.busy = false }
}
let loaded = false
watch(() => props.active, active => { if (active && !loaded) { loaded = true; void load() } }, { immediate: true })
</script>

<template>
  <form id="mapSettingsForm" class="grid gap-6" @submit.prevent="save">
    <SettingsCard id="mapSettings" collapsible open :title="t('默认地图')" :description="t('QSO 地图、DXCC 地图和卡片地图默认使用的底图。')" :icon="MapIcon">
      <fieldset id="mapSettingsFields" :disabled="!state.ready || state.busy">
        <MapSourceFields v-model="state.default" id-prefix="map" />
      </fieldset>
    </SettingsCard>
    <SettingsCard id="mapOverrides" collapsible open :title="t('各地图底图')" :description="t('需要时可为单个地图选择其他底图。')" :icon="Layers">
      <fieldset :disabled="!state.ready || state.busy" class="grid gap-5">
        <div v-for="item in maps" :key="item.key" :data-map="item.key" class="grid gap-3 border-b pb-5 last:border-0 last:pb-0">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <p class="flex min-w-0 flex-1 items-center gap-2 text-sm font-medium"><component :is="item.icon" class="size-4 text-primary" />{{ t(item.label) }}<span class="font-normal text-muted-foreground">{{ t(item.note) }}</span></p>
            <div class="inline-flex rounded-lg border p-0.5" role="radiogroup" :aria-label="t(item.label)">
              <label v-for="own in [false, true]" :key="String(own)" class="cursor-pointer rounded-md px-3 py-1 text-sm has-checked:bg-primary has-checked:text-primary-foreground">
                <input :id="`map${item.key}${own ? 'Own' : 'Default'}`" v-model="state.own[item.key]" type="radio" :name="`map-${item.key}`" :value="own" class="sr-only">{{ t(own ? '自定义' : '使用默认') }}
              </label>
            </div>
          </div>
          <MapSourceFields v-if="state.own[item.key]" v-model="state.sources[item.key]" :id-prefix="`map${item.key}`" />
        </div>
      </fieldset>
    </SettingsCard>
    <div class="flex flex-wrap items-center gap-2">
      <Button type="submit" :disabled="!state.ready || state.busy">{{ t('保存地图设置') }}</Button>
      <Button id="mapSettingsReload" variant="ghost" :disabled="state.busy" @click="load"><RefreshCw />{{ t('重新读取') }}</Button>
      <StatusLine id="mapSettingsStatus" :text="state.status" :error="state.error" />
    </div>
  </form>
</template>
