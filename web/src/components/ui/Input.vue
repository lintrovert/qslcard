<script setup lang="ts">
import { cn } from '@/lib/utils'
import { control } from './control'
defineOptions({ inheritAttrs: false })
const model = defineModel<string | number>()
const props = defineProps<{ class?: string }>()
</script>

<template>
  <input
    v-model="model"
    v-bind="$attrs"
    :class="cn(control, 'h-10 px-3.5 file:mr-3 file:h-full file:border-0 file:bg-transparent file:text-sm file:font-medium file:text-primary', props.class)"
  >
</template>
