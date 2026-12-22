<script setup lang="ts">
// Result of a preview / import: one summary line, optional notes, a list of matches and a list of problems.
defineProps<{ summary: string; notes?: string[]; items?: string[]; problems?: string[] }>()
</script>

<template>
  <div class="grid gap-2 rounded-lg border bg-card p-3 text-sm">
    <p class="font-medium">{{ summary }}</p>
    <p v-for="note in notes || []" :key="note" class="text-xs text-muted-foreground">{{ note }}</p>
    <ul v-if="items?.length" class="grid gap-1 text-xs text-muted-foreground">
      <li v-for="item in items" :key="item" class="flex gap-2"><span class="mt-1.5 size-1.5 shrink-0 rounded-full bg-primary/60" />{{ item }}</li>
    </ul>
    <ul v-if="problems?.length" class="grid gap-1 text-xs text-destructive">
      <li v-for="item in problems" :key="item" class="flex gap-2"><span class="mt-1.5 size-1.5 shrink-0 rounded-full bg-destructive/70" />{{ item }}</li>
    </ul>
  </div>
</template>
