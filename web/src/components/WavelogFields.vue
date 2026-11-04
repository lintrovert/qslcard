<script setup lang="ts">
// Wavelog connection fields (shared by settings and sign-up): none / own Wavelog (site, API key, database, stations)
// / ask the main administrator. Field names keep the old "wl_" names. Credentials are never pre-filled.
import { computed, reactive, ref } from 'vue'
import { t } from '@/lib/i18n'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

const emit = defineEmits<{ edit: [] }>()
const mode = ref<'none' | 'own' | 'requested'>('none')
const fields = [
  ['site_url', 'Wavelog 地址', 'url', true], ['base_url', 'API 地址（选填）', 'url', false], ['token', 'API v2 密钥', 'password', true],
  ['host', '数据库主机', 'text', true], ['port', '数据库端口', 'number', true], ['database', '数据库名称', 'text', true],
  ['username', '数据库账号', 'text', true], ['password', '数据库密码', 'password', false], ['station_ids', '台站编号（逗号分隔）', 'text', true], ['callsign', '台站呼号', 'text', false],
] as const
const blank = () => Object.fromEntries(fields.map(([name]) => [name, name === 'port' ? '3306' : ''])) as Record<string, string>
const values = reactive(blank())
const own = computed(() => mode.value === 'own')
const box = ref<HTMLElement>()

defineExpose({
  read: () => ({ mode: mode.value, ...values }),
  reset() { mode.value = 'none'; Object.assign(values, blank()) },
  valid: () => [...(box.value?.querySelectorAll<HTMLInputElement>('input:enabled') || [])].every(input => input.reportValidity()),
})
</script>

<template>
  <div ref="box" class="grid gap-4" @input="emit('edit')">
    <Field :label="t('Wavelog 来源')" for="wlMode">
      <NativeSelect id="wlMode" v-model="mode" name="wl_mode" @change="emit('edit')">
        <option value="none">{{ t('暂不配置') }}</option><option value="own">{{ t('使用自己的 Wavelog') }}</option><option value="requested">{{ t('申请使用主管理员 Wavelog') }}</option>
      </NativeSelect>
    </Field>
    <p v-show="mode === 'requested'" class="rounded-lg bg-primary/8 px-3.5 py-2.5 text-sm text-primary">{{ t('请联系主管理员授权可用台站；授权前不开放相关功能。') }}</p>
    <div v-show="own" class="grid gap-4 rounded-xl border bg-muted/30 p-4 sm:grid-cols-2">
      <Field v-for="[name, label, type, needed] in fields" :key="name" :label="t(label)" :for="`wl_${name}`" :class="['site_url', 'base_url', 'token'].includes(name) && 'sm:col-span-2'">
        <Input
          :id="`wl_${name}`" v-model="values[name]" :name="`wl_${name}`" :type="type" autocomplete="off" maxlength="1024"
          :min="type === 'number' ? 1 : undefined" :max="type === 'number' ? 65535 : undefined"
          :disabled="!own" :required="own && needed" :class="['token', 'password'].includes(name) ? 'font-mono' : ''"
        />
      </Field>
    </div>
  </div>
</template>
