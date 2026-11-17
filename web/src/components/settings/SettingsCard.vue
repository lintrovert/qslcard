<script setup lang="ts">
// One settings block: a card with a title (and optional description). `collapsible` turns it into a <details> card
// whose body loads on demand (the caller listens to `toggle`).
import { ChevronDown } from 'lucide-vue-next'
defineProps<{ id?: string; title: string; description?: string; collapsible?: boolean; open?: boolean; icon?: object }>()
const emit = defineEmits<{ toggle: [boolean] }>()
</script>

<template>
  <details v-if="collapsible" :id="id" :open="open" class="group overflow-hidden rounded-xl border bg-card shadow-xs" @toggle="emit('toggle', ($event.target as HTMLDetailsElement).open)">
    <summary class="flex cursor-pointer list-none items-center gap-3 px-5 py-4 select-none hover:bg-muted/40 [&::-webkit-details-marker]:hidden">
      <component :is="icon" v-if="icon" class="size-4.5 shrink-0 text-muted-foreground" aria-hidden="true" />
      <div class="min-w-0 flex-1">
        <h2 class="text-sm font-semibold">{{ title }}</h2>
        <p v-if="description" class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ description }}</p>
      </div>
      <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform group-open:rotate-180" aria-hidden="true" />
    </summary>
    <div class="grid gap-4 border-t px-5 py-5"><slot /></div>
  </details>
  <section v-else :id="id" class="overflow-hidden rounded-xl border bg-card shadow-xs">
    <header class="flex items-center gap-3 px-5 pt-4 pb-1">
      <component :is="icon" v-if="icon" class="size-4.5 shrink-0 text-muted-foreground" aria-hidden="true" />
      <div class="min-w-0 flex-1">
        <h2 class="text-sm font-semibold">{{ title }}</h2>
        <p v-if="description" class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ description }}</p>
      </div>
    </header>
    <div class="grid gap-4 px-5 pt-3 pb-5"><slot /></div>
  </section>
</template>
