<script setup lang="ts">
// A row link under the sign-in cards ("forgot password", "create an account", "back to sign-in").
import { ArrowRight } from 'lucide-vue-next'
defineProps<{ to: string }>()
</script>

<template>
  <RouterLink :to="to" class="group flex items-center justify-between rounded-lg px-3 py-2 font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-foreground">
    <span class="min-w-0 [overflow-wrap:anywhere]"><slot /></span>
    <ArrowRight class="size-4 shrink-0 transition-transform group-hover:translate-x-0.5" aria-hidden="true" />
  </RouterLink>
</template>
