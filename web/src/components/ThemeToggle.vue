<script setup lang="ts">
// Light / dark switch shared by the admin and visitor shells.
import { Moon, Sun } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { theme, toggleTheme } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
</script>

<template>
  <Button id="themeToggle" variant="ghost" size="icon" :data-current-theme="theme" :aria-label="t(theme === 'dark' ? '切换到浅色' : '切换到深色')" :title="t(theme === 'dark' ? '切换到浅色' : '切换到深色')" @click="toggleTheme">
    <Moon v-if="theme === 'dark'" /><Sun v-else />
  </Button>
</template>
