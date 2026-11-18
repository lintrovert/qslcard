<script setup lang="ts">
// Centred card used by the sign-in, sign-up and password-reset pages: icon, title, optional subtitle, content.
import type { Component } from 'vue'
withDefaults(defineProps<{ title: string; subtitle?: string; icon: Component; wide?: boolean }>(), { subtitle: '', wide: false })
</script>

<template>
  <section :class="['login-content mx-auto w-full rounded-2xl border bg-card p-6 shadow-sm sm:p-8', wide ? 'max-w-2xl' : 'max-w-md']">
    <div class="mb-6 grid justify-items-start gap-3">
      <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary"><component :is="icon" class="size-5.5" aria-hidden="true" /></span>
      <div class="grid gap-1">
        <h1 class="text-xl font-semibold tracking-tight [overflow-wrap:anywhere]">{{ title }}</h1>
        <p v-if="subtitle" class="text-sm text-muted-foreground">{{ subtitle }}</p>
      </div>
    </div>
    <slot />
    <div v-if="$slots.links" class="mt-6 grid gap-1 border-t pt-4 text-sm"><slot name="links" /></div>
  </section>
</template>
