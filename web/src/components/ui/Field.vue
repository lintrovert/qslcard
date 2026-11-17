<script setup lang="ts">
// A labelled form row: label above, control in the slot, optional hint below.
defineProps<{ label?: string; hint?: string; for?: string; optional?: boolean }>()
</script>

<template>
  <div class="grid content-start gap-2">
    <label v-if="label" :for="$props.for" class="text-[13px] leading-none font-medium text-foreground/85">{{ label }}</label>
    <slot />
    <p v-if="hint || $slots.hint" class="text-xs leading-relaxed text-muted-foreground"><slot name="hint">{{ hint }}</slot></p>
  </div>
</template>
