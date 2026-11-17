<script setup lang="ts">
// Result line under a settings form; red when it reports a problem. Empty lines take no space.
defineProps<{ id: string; text?: string; error?: boolean }>()
</script>

<template>
  <p :id="id" role="status" aria-live="polite" :data-error="String(!!error)" :class="['text-sm leading-relaxed whitespace-pre-line empty:hidden', error ? 'text-destructive' : 'text-muted-foreground']">{{ text || '' }}</p>
</template>
