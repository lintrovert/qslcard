<script setup lang="ts">
// 最终用户协议: asked once on the first signed-in page (and again when the text changes), with the separate, optional
// authorization of third-party services. Also shows that authorization alone before such a service is used
// (ensureThirdParty) and the text to read again (用户设置 → 账号与安全).
import { computed, nextTick, ref, watch } from 'vue'
import { acceptTerms, agreement, agreementIntro, agreementOpen, agreementSections, answerThirdParty, settleThirdParty, thirdPartyIntro, thirdPartyItems, thirdPartyNote } from '@/lib/agreement'
import { language, languages, setLanguage, t, type Language } from '@/lib/i18n'
import { logout, site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'

const first = computed(() => !!agreement.value && !agreement.value.terms)
const mode = computed<'' | 'first' | 'third' | 'view'>(() => (first.value ? 'first' : agreementOpen.value))
const open = ref(false), terms = ref(false), third = ref(false), busy = ref(false), problem = ref('')
watch(mode, value => { if (value) { terms.value = false; third.value = false; problem.value = '' } open.value = !!value }, { immediate: true })
// the services of optional features this account may use, before the last, general line
const title = computed(() => t(mode.value === 'third' ? '第三方服务授权' : '最终用户协议'))
const box = 'mt-0.5 size-4.5 shrink-0 accent-primary'

// a browser may close a dialog on a repeated Escape whatever the page says: the first question comes back
function onClosed() {
  if (mode.value === 'first') void nextTick(() => { open.value = true })
  else if (mode.value === 'third') settleThirdParty(false)
  else agreementOpen.value = ''
}
async function run(work: () => Promise<void>) {
  if (busy.value) return
  busy.value = true; problem.value = ''
  try { await work() } catch (error) { problem.value = (error as Error).message } finally { busy.value = false }
}
function accept() {
  if (!terms.value) { problem.value = t('请先勾选同意《最终用户协议》。'); document.getElementById('agreementTerms')?.focus(); return }
  void run(() => acceptTerms(third.value))
}
const allow = () => run(async () => { await answerThirdParty(true); settleThirdParty(true) })
const leave = () => run(async () => { if (site.account_login) await logout(); else location.assign('/') })
</script>

<template>
  <NativeDialog id="agreementDialog" v-model:open="open" :title="title" size="lg" :locked="mode === 'first' || busy" persistent close-id="agreementClose" :no-close="mode === 'first'" @closed="onClosed">
    <template #title><span class="whitespace-normal">{{ title }}</span></template>
    <div class="grid gap-5 text-sm leading-relaxed">
      <div class="flex flex-wrap items-center justify-end gap-3">
        <p v-if="mode !== 'third'" class="flex-1 basis-60 text-muted-foreground">{{ t(agreementIntro) }}</p>
        <NativeSelect id="agreementLanguage" :model-value="language" class="w-32 shrink-0" aria-label="Language" @update:model-value="setLanguage($event as Language)">
          <option v-for="item in languages" :key="item.code" :value="item.code" :lang="item.code">{{ item.label }}</option>
        </NativeSelect>
      </div>
      <template v-if="mode !== 'third'">
        <ol class="grid gap-4">
          <li v-for="(section, index) in agreementSections" :key="section.title">
            <h3 class="font-semibold">{{ index + 1 }}. {{ t(section.title) }}</h3>
            <p class="mt-1 text-foreground/85">{{ t(section.text) }}</p>
          </li>
        </ol>
      </template>
      <label v-if="mode === 'first'" class="flex cursor-pointer items-start gap-3 rounded-lg border bg-card px-4 py-3 font-medium">
        <input id="agreementTerms" v-model="terms" type="checkbox" :class="box"><span>{{ t('我已阅读并同意《最终用户协议》，并确认我不在美国或欧盟。') }}</span>
      </label>
      <section class="grid gap-3 rounded-lg border bg-card px-4 py-3.5">
        <h3 v-if="mode !== 'third'" class="font-semibold">{{ t('第三方服务授权') }}</h3>
        <p>{{ t(thirdPartyIntro) }}</p>
        <ul class="grid list-disc gap-1.5 pl-5 text-foreground/85"><li v-for="item in thirdPartyItems" :key="item">{{ t(item) }}</li></ul>
        <p class="text-foreground/85">{{ t(thirdPartyNote) }}</p>
        <template v-if="mode === 'first'">
          <label class="flex cursor-pointer items-start gap-3 border-t pt-3 font-medium">
            <input id="agreementThirdParty" v-model="third" type="checkbox" :class="box"><span>{{ t('我授权本站向我启用的第三方服务发送上述资料。') }}</span>
          </label>
          <p class="pl-7.5 text-xs text-muted-foreground">{{ t('可选。未勾选时，本站不向上述服务发送任何资料；之后可在用户设置 → 第三方接口中授权或撤回。') }}</p>
        </template>
        <p v-else-if="mode === 'third'" class="text-xs text-muted-foreground">{{ t('授权后可随时在用户设置 → 第三方接口中撤回。') }}</p>
      </section>
    </div>
    <template v-if="mode !== 'view'" #footer>
      <p id="agreementStatus" role="alert" class="min-w-0 flex-1 basis-full text-sm text-destructive empty:hidden sm:basis-0">{{ problem }}</p>
      <div class="ml-auto flex flex-wrap justify-end gap-2">
        <template v-if="mode === 'first'">
          <Button id="agreementLeave" variant="ghost" :disabled="busy" @click="leave">{{ t(site.account_login ? '不同意，退出登录' : '不同意，返回主页') }}</Button>
          <Button id="agreementAccept" :disabled="busy" @click="accept">{{ t('同意并继续') }}</Button>
        </template>
        <template v-else>
          <Button id="thirdPartyLater" variant="ghost" :disabled="busy" @click="settleThirdParty(false)">{{ t('暂不授权') }}</Button>
          <Button id="thirdPartyAllow" :disabled="busy" @click="allow">{{ t('授权并继续') }}</Button>
        </template>
      </div>
    </template>
  </NativeDialog>
</template>
