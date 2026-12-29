<script setup lang="ts">
// 个性化 → 添加到主屏幕: open the site from a phone's Home Screen like an app. Nothing is stored on the server.
import { ref } from 'vue'
import { Smartphone } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { canAdd, standalone } from '@/lib/home-screen'
import Button from '@/components/ui/Button.vue'
import HomeScreenDialog from '@/components/HomeScreenDialog.vue'
import SettingsCard from './SettingsCard.vue'

const open = ref(false)
</script>

<template>
  <SettingsCard id="homeScreenCard" :title="t('添加到主屏幕')" :icon="Smartphone" :description="t('将本站添加到 iPhone、iPad 或 Android 手机的主屏幕，从图标打开时全屏显示。')">
    <p v-if="standalone" id="homeScreenActive" class="text-sm text-success">{{ t('当前已从主屏幕打开。') }}</p>
    <div v-else class="flex flex-wrap items-center gap-3">
      <Button id="homeScreenOpen" variant="outline" @click="open = true">{{ t('查看添加步骤') }}</Button>
      <span v-if="!canAdd" class="text-xs text-muted-foreground">{{ t('请在手机或平板上操作。') }}</span>
    </div>
    <HomeScreenDialog v-model:open="open" />
  </SettingsCard>
</template>
