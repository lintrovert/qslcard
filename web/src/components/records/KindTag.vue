<script setup lang="ts">
// EB (Eyeball card) or ITEM beside a call sign; QSO cards carry no tag.
import { t } from '@/lib/i18n'
import { kindNames, kindTags, type Kind } from '@/lib/kinds'
defineProps<{ kind: Kind }>()
</script>

<template>
  <span
    v-if="kindTags[kind]" :title="t(kindNames[kind])"
    :class="[kind === 'item' ? 'item-tag bg-amber-500/15 text-amber-700 dark:text-amber-300' : 'eyeball-tag bg-primary/12 text-primary', 'inline-block rounded px-1.5 align-middle font-sans text-[11px] font-semibold tracking-normal']"
  >{{ kindTags[kind] }}</span>
</template>
