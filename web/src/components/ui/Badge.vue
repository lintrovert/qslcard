<script setup lang="ts">
import { cn } from '@/lib/utils'
const props = withDefaults(defineProps<{ tone?: 'neutral' | 'success' | 'warning' | 'info' | 'danger'; class?: string }>(), { tone: 'neutral' })
const tones = {
  neutral: 'bg-secondary text-secondary-foreground',
  success: 'bg-success/15 text-success ring-1 ring-success/25 ring-inset',
  warning: 'bg-warning/18 text-warning ring-1 ring-warning/30 ring-inset',
  info: 'bg-primary/12 text-primary ring-1 ring-primary/25 ring-inset',
  danger: 'bg-destructive/10 text-destructive',
}
</script>

<template>
  <span :class="cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap', tones[props.tone], props.class)"><slot /></span>
</template>
