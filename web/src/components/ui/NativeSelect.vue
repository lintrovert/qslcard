<script setup lang="ts">
// A styled native <select>: keeps the platform picker on phones and works with keyboard and screen readers as is.
import { ChevronsUpDown } from 'lucide-vue-next'
import { cn } from '@/lib/utils'
import { control } from './control'
defineOptions({ inheritAttrs: false })
const model = defineModel<string | number>()
const props = defineProps<{ class?: string }>()
</script>

<template>
  <div :class="cn('relative', props.class)">
    <select v-model="model" v-bind="$attrs" :class="cn(control, 'h-10 cursor-pointer appearance-none pr-9 pl-3.5')"><slot /></select>
    <ChevronsUpDown class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
  </div>
</template>
