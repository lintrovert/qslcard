<script setup lang="ts">
import { cn } from '@/lib/utils'
import { control } from './control'
defineOptions({ inheritAttrs: false })
const model = defineModel<string>()
const props = defineProps<{ class?: string }>()
</script>

<template>
  <textarea v-model="model" v-bind="$attrs" :class="cn(control, 'min-h-20 resize-y px-3.5 py-2.5 leading-relaxed', props.class)" />
</template>
