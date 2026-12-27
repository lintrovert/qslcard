<script setup lang="ts">
// A labelled form row: label above, control in the slot, optional hint below. With `save`, a 保存 button appears
// beside the control while it is `dirty` and saves only this item (NearSave).
import NearSave from './NearSave.vue'
defineProps<{ label?: string; hint?: string; for?: string; optional?: boolean; dirty?: boolean; save?: () => unknown; zh?: boolean }>()
</script>

<template>
  <div class="grid content-start gap-2">
    <label v-if="label" :for="$props.for" class="text-[13px] leading-none font-medium text-foreground/85">{{ label }}</label>
    <NearSave v-if="save" :dirty="dirty" :save="save" :label="label" :zh="zh"><slot /></NearSave>
    <slot v-else />
    <p v-if="hint || $slots.hint" class="text-xs leading-relaxed text-muted-foreground"><slot name="hint">{{ hint }}</slot></p>
  </div>
</template>
