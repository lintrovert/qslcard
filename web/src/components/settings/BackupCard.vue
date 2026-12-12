<script setup lang="ts">
// 系统设置 → 数据备份: encrypted server-side backups of the whole site (system administrator only; never downloadable
// or restorable from the web). The server answers 403 to anyone else and the card stays hidden.
import { computed, onMounted, reactive } from 'vue'
import { Archive, KeyRound, RefreshCw, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import SettingsCard from './SettingsCard.vue'

interface Backup { name: string; size?: number; created_at: string; databases?: number; tables?: number; rows?: number; files?: number; sha256?: string; verify_ok?: boolean | null }
interface BackupState { directory_ready: boolean; key_ready: boolean; free_bytes?: number | null; items: Backup[]; result?: { rows?: number } }
const backup = reactive({ shown: false, busy: false, state: null as BackupState | null, status: '', error: false })
const size = (bytes?: number | null) => (bytes == null ? '' : bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB')
const keyState = computed(() => {
  const s = backup.state
  if (!s) return ''
  if (!s.directory_ready) return t('备份目录尚未就绪，请联系服务器管理员创建网站目录外的备份目录。')
  if (!s.key_ready) return t('尚未生成备份密钥。生成后请通过服务器 SSH 将密钥文件复制到离线安全位置；网页不会显示密钥。')
  return t('备份密钥已就绪（保存在服务器，网页不显示）。') + (s.free_bytes != null ? ' ' + t('剩余空间：') + size(s.free_bytes) : '')
})
const request = (body?: unknown) => api<BackupState>('/backups.php', body ? { method: 'POST', body: JSON.stringify(body) } : { cache: 'no-store' }, true)
async function run(label: string, action: () => Promise<string>) {
  if (backup.busy) return
  backup.busy = true; backup.status = t(label); backup.error = false
  try { backup.status = await action() } catch (error) { backup.status = (error as Error).message; backup.error = true }
  finally { backup.busy = false; try { backup.state = await request() } catch { /* keep the last list */ } }
}
const initKey = () => run('正在生成', async () => { backup.state = await request({ action: 'init_key' }); return t('备份密钥已生成。请尽快通过 SSH 复制到离线安全位置。') })
function create() {
  if (!confirm(t('备份期间站点会短暂处于维护状态。现在开始备份？'))) return
  void run('正在备份并校验，请勿关闭页面', async () => { const d = await request({ action: 'create' }); backup.state = d; return t('备份完成并已校验：{0} 行。', [d.result?.rows]) })
}
const verify = (item: Backup) => run('正在校验', async () => { const d = await request({ action: 'verify', name: item.name }); backup.state = d; return t('校验通过：{0} 行。', [d.result?.rows]) })
function remove(item: Backup) {
  const typed = prompt(t('删除后无法恢复。请输入完整文件名确认删除：') + '\n' + item.name)
  if (typed === null) return
  void run('正在删除', async () => { backup.state = await request({ action: 'delete', name: item.name, confirm: typed.trim() }); return t('已删除。') })
}
const refresh = () => run('正在读取', async () => { backup.state = await request(); return '' })
const facts = (item: Backup) => {
  const parts = [new Date(item.created_at).toLocaleString(), size(item.size)]
  if (item.rows != null) parts.push(t('{0} 个库 / {1} 表 / {2} 行 / {3} 文件', [item.databases, item.tables, item.rows, item.files]))
  parts.push(item.verify_ok === true ? t('校验通过') : item.verify_ok === false ? t('校验失败，勿依赖') : t('未校验'))
  return parts.join(' · ')
}
function onBackupToggle(open: boolean) { if (open && !backup.state) void refresh() }

onMounted(async () => {
  try { backup.state = await request(); backup.shown = true }
  catch (error) { if (![401, 403].includes((error as ApiError).status)) { backup.shown = true; backup.status = (error as Error).message; backup.error = true } }
})
</script>

<template>
<div id="backupSection" :hidden="!backup.shown">
  <SettingsCard id="backupDetails" collapsible open :title="t('数据备份')" :icon="Archive" @toggle="onBackupToggle">
    <p class="text-xs leading-relaxed text-muted-foreground">{{ t('在服务器上生成全站加密备份（含所有账号的数据库、图片和加密配置），生成后立即独立校验。备份保存在网站目录之外，网页不能下载，也不能从网页恢复；恢复请按《备份与恢复》文档在服务器命令行操作。备份进行期间站点会短暂显示“正在备份维护”。') }}</p>
    <p id="backupKeyState" class="flex items-start gap-2 rounded-lg bg-muted/50 px-3.5 py-2.5 text-sm empty:hidden"><KeyRound v-if="keyState" class="mt-0.5 size-4 shrink-0 text-muted-foreground" />{{ keyState }}</p>
    <div class="flex flex-wrap gap-2">
      <Button id="backupInitKey" :hidden="!backup.state || backup.state.key_ready || !backup.state.directory_ready" variant="outline" :disabled="backup.busy" @click="initKey"><KeyRound />{{ t('生成备份密钥') }}</Button>
      <Button id="backupCreate" :disabled="backup.busy || !backup.state?.key_ready || !backup.state?.directory_ready" @click="create"><Archive />{{ t('立即备份') }}</Button>
      <Button id="backupRefresh" variant="ghost" :disabled="backup.busy" @click="refresh"><RefreshCw />{{ t('刷新') }}</Button>
    </div>
    <p id="backupStatus" role="status" aria-live="polite" :class="['text-sm empty:hidden', backup.error ? 'text-destructive' : 'text-muted-foreground']">{{ backup.status }}</p>
    <div id="backupList" class="grid gap-2">
      <p v-if="backup.state && !backup.state.items?.length" class="text-xs text-muted-foreground">{{ t('还没有网页创建的备份。') }}</p>
      <div v-for="item in backup.state?.items || []" :key="item.name" class="grid gap-2 rounded-lg border px-3.5 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
        <div class="grid min-w-0 gap-1">
          <strong class="font-mono text-sm [overflow-wrap:anywhere]">{{ item.name }}</strong>
          <div :class="['text-xs', item.verify_ok === false ? 'text-destructive' : 'text-muted-foreground']">{{ facts(item) }}</div>
          <code v-if="item.sha256" class="text-[11px] break-all text-muted-foreground">SHA-256 {{ item.sha256 }}</code>
        </div>
        <div class="flex gap-1.5">
          <Button variant="outline" size="sm" :disabled="backup.busy" @click="verify(item)"><ShieldCheck />{{ t('重新校验') }}</Button>
          <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="backup.busy" @click="remove(item)"><Trash2 />{{ t('删除') }}</Button>
        </div>
      </div>
    </div>
  </SettingsCard>
</div>
</template>
