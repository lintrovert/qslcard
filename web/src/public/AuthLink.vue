<script setup lang="ts">
// A row link under the sign-in cards ("forgot password", "create an account", "back to sign-in"); without an address it is
// a button.
import { RouterLink } from 'vue-router'
import { ArrowRight } from 'lucide-vue-next'
defineProps<{ to?: string }>()
</script>

<template>
  <component :is="to ? RouterLink : 'button'" v-bind="to ? { to } : { type: 'button' }" class="group flex w-full items-center justify-between rounded-lg px-3 py-2 text-left font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground">
    <span class="min-w-0 [overflow-wrap:anywhere]"><slot /></span>
    <ArrowRight class="size-4 shrink-0 transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
  </component>
</template>
