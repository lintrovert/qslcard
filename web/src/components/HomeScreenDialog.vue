<script setup lang="ts">
// 添加到主屏幕: the steps for this phone (iPhone / iPad first when it is neither), the other system's folded away.
// The words in quotation marks are the ones the phone shows in each language.
import { ref, watch } from 'vue'
import { ChevronDown, Copy, Share, TriangleAlert } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { android, drawLaunchScreen, inOtherApp } from '@/lib/home-screen'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

const open = defineModel<boolean>('open', { default: false })
const address = location.origin
const steps = {
  ios: [
    ['使用 Safari 打开本站。'],
    ['轻点“共享”。', '未显示“共享”时，先轻点地址栏旁的“页面菜单”。'],
    ['轻点“添加到主屏幕”。', '列表中没有此项时，滑到底部轻点“编辑操作”后添加。'],
    ['保持“作为网页 App 打开”开启，轻点“添加”。', '未显示此开关时，直接轻点“添加”。'],
  ],
  android: [['使用 Chrome 打开本站。'], ['打开右上角菜单，选择“添加到主屏幕”。'], ['按提示确认。']],
}
const systems = (android ? ['android', 'ios'] : ['ios', 'android']) as ('ios' | 'android')[]
const names = { ios: 'iPhone 和 iPad', android: 'Android 手机' }

const copied = ref('')
async function copy() {
  try { await navigator.clipboard.writeText(address); copied.value = t('已复制') }
  catch { copied.value = t('复制失败，请手动选中复制') }
}
watch(open, now => { if (now) { copied.value = ''; void drawLaunchScreen() } })
</script>

<template>
  <NativeDialog id="homeScreenDialog" v-model:open="open" :title="t('添加到主屏幕')">
    <div class="grid gap-5 text-sm">
      <p class="leading-relaxed text-muted-foreground">{{ t('添加后从主屏幕图标打开，全屏显示，不出现地址栏。') }}</p>
      <div v-if="inOtherApp" id="homeScreenOtherApp" class="grid justify-items-start gap-2.5 rounded-lg bg-warning/12 px-3.5 py-3">
        <p class="flex gap-2 leading-relaxed"><TriangleAlert class="mt-0.5 size-4 shrink-0 text-warning" aria-hidden="true" />{{ t('当前页面在其他应用内打开，无法添加。请复制链接，在 Safari 或 Chrome 中打开。') }}</p>
        <div class="flex flex-wrap items-center gap-2"><Button variant="outline" size="sm" @click="copy"><Copy />{{ t('复制链接') }}</Button><span role="status" class="text-xs text-muted-foreground">{{ copied }}</span></div>
      </div>
      <component :is="index ? 'details' : 'section'" v-for="(system, index) in systems" :key="system" :data-steps="system" class="group">
        <summary v-if="index" class="flex cursor-pointer list-none items-center gap-1.5 font-medium text-muted-foreground select-none hover:text-foreground [&::-webkit-details-marker]:hidden">
          <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />{{ t(names[system]) }}
        </summary>
        <h3 v-else class="font-semibold">{{ t(names[system]) }}</h3>
        <ol class="mt-2 divide-y">
          <li v-for="([text, hint], step) in steps[system]" :key="text" class="flex gap-3 py-2.5">
            <span class="grid size-6 shrink-0 place-items-center rounded-full bg-primary/10 text-xs font-semibold text-primary tabular-nums">{{ step + 1 }}</span>
            <div class="grid min-w-0 flex-1 gap-1 leading-relaxed">
              <p>{{ t(text!) }}<Share v-if="system === 'ios' && step === 1" class="ml-1.5 inline size-4.5 align-text-bottom text-primary" aria-hidden="true" /></p>
              <p v-if="hint" class="text-xs text-muted-foreground">{{ t(hint) }}</p>
            </div>
          </li>
        </ol>
      </component>
      <ul class="grid list-disc gap-1.5 border-t pt-4 pl-4.5 text-xs leading-relaxed text-muted-foreground">
        <li>{{ t('登录状态与浏览器分开保存，首次从主屏幕打开时需要登录。选择“保存，30 天内保持登录”后，再次打开无需重复登录。') }}</li>
        <li>{{ t('图标固定打开 {0}，网址变更后需重新添加。', [address]) }}</li>
      </ul>
    </div>
  </NativeDialog>
</template>
