<script setup lang="ts">
// 用户设置 → 第三方接口, first card: whether this account authorized sending data to third-party services, to give or withdraw it.
import { computed, ref } from 'vue'
import { ShieldCheck } from 'lucide-vue-next'
import { agreedOn, agreement, answerThirdParty, ensureThirdParty } from '@/lib/agreement'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const agreed = computed(() => agreement.value?.third_party === 'agreed')
const busy = ref(false), problem = ref('')
const text = computed(() => (agreed.value ? t('已于 {0} 授权本站向你启用的第三方服务发送资料。', [agreedOn(agreement.value?.third_party_at)])
  : agreement.value?.third_party === 'declined' ? t('未授权，本站不向以下服务发送任何资料。启用或使用前需先授权。') : t('尚未授权。启用或使用以下服务时需先确认。')))
async function withdraw() {
  if (!confirm(t('撤回授权？撤回后停止向以下服务发送资料，已保存的设置和密钥保留。'))) return
  busy.value = true; problem.value = ''
  try { await answerThirdParty(false) } catch (error) { problem.value = (error as Error).message } finally { busy.value = false }
}
</script>

<template>
  <SettingsCard v-if="agreement" id="thirdPartyConsent" :title="t('第三方服务授权')" :icon="ShieldCheck">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
      <p id="thirdPartyState" :data-state="agreement.third_party" class="min-w-0 flex-1 basis-64 text-sm leading-relaxed text-muted-foreground">{{ text }}</p>
      <Button v-if="agreed" id="thirdPartyWithdraw" variant="outline" size="sm" :disabled="busy" @click="withdraw">{{ t('撤回授权') }}</Button>
      <Button v-else id="thirdPartyAuthorize" size="sm" @click="ensureThirdParty()">{{ t('查看并授权') }}</Button>
    </div>
    <StatusLine id="thirdPartyStatus" :text="problem" error />
  </SettingsCard>
</template>
