<script setup lang="ts">
// Tile source fields of one map setting: source type, attribution, tile address, Tianditu place-name labels.
import { t } from '@/lib/i18n'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

export interface MapSource { map_type: string; tile_url: string; attribution: string; labels: boolean }
const source = defineModel<MapSource>({ required: true })
defineProps<{ idPrefix: string }>()
</script>

<template>
  <div class="grid gap-4 sm:grid-cols-2">
    <Field :label="t('地图源类型')" :for="`${idPrefix}Type`">
      <NativeSelect :id="`${idPrefix}Type`" v-model="source.map_type">
        <option value="tianditu_c">{{ t('天地图（经纬度 / c）') }}</option><option value="tianditu_w">{{ t('天地图（墨卡托 / w）') }}</option><option value="xyz">{{ t('自定义 XYZ（墨卡托）') }}</option>
      </NativeSelect>
    </Field>
    <Field :label="t('版权标注')" :for="`${idPrefix}Attribution`"><Input :id="`${idPrefix}Attribution`" v-model="source.attribution" maxlength="100" /></Field>
    <Field :label="t('地图服务地址')" :for="`${idPrefix}TileUrl`" class="sm:col-span-2"><Input :id="`${idPrefix}TileUrl`" v-model="source.tile_url" type="text" maxlength="2048" required spellcheck="false" class="font-mono text-xs" /></Field>
    <label class="flex items-center gap-2.5 text-sm sm:col-span-2"><input :id="`${idPrefix}Labels`" v-model="source.labels" type="checkbox" class="size-4 accent-primary">{{ t('显示天地图地名注记') }}</label>
  </div>
</template>
