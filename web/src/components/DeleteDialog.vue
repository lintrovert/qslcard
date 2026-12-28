<script setup lang="ts">
// Asks a second time before something that cannot be brought back is deleted: what goes and what stays. Several records at
// once also need a tick before the button works. Opened with ask(); stays open with the reason when it fails.
import { ref } from 'vue'
import { Trash2 } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import NativeDialog from '@/components/ui/NativeDialog.vue'

export interface DeleteRequest {
  title: string; subject: string
  goes: string[]                         // what is deleted
  stays?: string                         // what is not
  several?: boolean                      // more than one record at once
  run: () => Promise<unknown>
}
// id: two of these may be on one page (the list's and the record panel's)
const props = withDefaults(defineProps<{ id?: string }>(), { id: 'deleteDialog' })
const open = ref(false), busy = ref(false), sure = ref(false), error = ref('')
const request = ref<DeleteRequest | null>(null)
function ask(value: DeleteRequest) { request.value = value; sure.value = !value.several; error.value = ''; open.value = true }
defineExpose({ ask })

async function run() {
  if (!request.value || !sure.value || busy.value) return
  busy.value = true; error.value = ''
  try { await request.value.run(); open.value = false }
  catch (failure) { error.value = (failure as Error).message }
  finally { busy.value = false }
}
</script>

<template>
  <NativeDialog :id="props.id" v-model:open="open" :title="request?.title || ''" :description="request?.subject" :locked="busy" persistent :close-id="props.id + 'Close'">
    <form :id="props.id + 'Form'" class="grid gap-4 text-sm" @submit.prevent="run">
      <div class="rounded-lg border border-destructive/30 bg-destructive/6 px-4 py-3">
        <p class="font-medium">{{ t('以下内容将被删除：') }}</p>
        <ul :id="props.id + 'Goes'" class="mt-1.5 grid list-disc gap-1 pl-5 leading-relaxed"><li v-for="line in request?.goes || []" :key="line">{{ line }}</li></ul>
      </div>
      <p v-if="request?.stays" :id="props.id + 'Stays'" class="leading-relaxed text-muted-foreground">{{ request.stays }}</p>
      <label v-if="request?.several" class="flex cursor-pointer items-start gap-2.5"><input :id="props.id + 'Sure'" v-model="sure" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-destructive" :disabled="busy">{{ t('确认删除，删除后无法恢复') }}</label>
      <p v-else class="text-muted-foreground">{{ t('删除后无法恢复。') }}</p>
      <p :id="props.id + 'Error'" role="alert" class="text-destructive empty:hidden">{{ error }}</p>
      <div class="flex justify-end gap-2">
        <Button variant="outline" :disabled="busy" @click="open = false">{{ t('取消') }}</Button>
        <Button :id="props.id + 'Run'" type="submit" class="bg-destructive text-white hover:bg-destructive/90" :disabled="!sure || busy"><Trash2 />{{ t('删除') }}</Button>
      </div>
    </form>
  </NativeDialog>
</template>
