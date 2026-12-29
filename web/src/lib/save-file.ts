// Saves a file the page has made or fetched. Browsers download it. Opened from an iPhone's Home Screen there is no
// download list and the file would fill the screen with no way back, so the share sheet (存储到“文件”) is used there.
import { toast } from 'vue-sonner'
import { t } from './i18n'
import { ios, standalone } from './home-screen'

export async function saveFile(name: string, blob: Blob) {
  const file = ios && standalone ? new File([blob], name, { type: blob.type || 'application/octet-stream' }) : null
  if (file && navigator.canShare?.({ files: [file] })) {
    try { await navigator.share({ files: [file] }) }
    catch (error) {
      // closed by the person: nothing more to do. Otherwise the tap was too long ago (the file took a while): ask for a new one.
      if ((error as Error).name !== 'AbortError') toast(name, { duration: Infinity, action: { label: t('保存文件'), onClick: () => { navigator.share({ files: [file] }).catch(() => {}) } } })
    }
    return
  }
  const url = URL.createObjectURL(blob), link = document.createElement('a')
  link.href = url; link.download = name; document.body.append(link); link.click(); link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 30000)
}
/** The file name the server gave a download, or this one. */
export const serverFileName = (response: Response, otherwise: string) => (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || otherwise
