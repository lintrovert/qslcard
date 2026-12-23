<script setup lang="ts">
// 用户设置 → 账号与安全, last card: when this account agreed to the 最终用户协议, and the text to read again.
import { ScrollText } from 'lucide-vue-next'
import { agreedOn, agreement, agreementOpen } from '@/lib/agreement'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import SettingsCard from './SettingsCard.vue'
</script>

<template>
  <SettingsCard v-if="agreement" id="agreementCard" :title="t('最终用户协议')" :icon="ScrollText">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
      <p class="min-w-0 flex-1 basis-64 text-sm leading-relaxed text-muted-foreground">{{ t('已于 {0} 同意（版本 {1}）。', [agreedOn(agreement.terms_at), agreement.version]) }}</p>
      <Button id="agreementView" variant="outline" size="sm" @click="agreementOpen = 'view'">{{ t('查看协议') }}</Button>
    </div>
  </SettingsCard>
</template>
