// The site opened from a phone's Home Screen as an app: full screen, without the browser's address bar.
// theme-boot.js marks <html data-app> before the first paint when it is; the head tags and the icon are in admin.html
// and public.html (sign-in page), the manifest in public/api/manifest.php.
import { watchEffect } from 'vue'
import { DEFAULT_SITE_NAME, site } from './site'

const ua = navigator.userAgent
export const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1)   // iPads name themselves a Mac
export const android = /Android/.test(ua)
/** Opened inside another app (WeChat, QQ …), whose built-in browser cannot add to the Home Screen. */
export const inOtherApp = /MicroMessenger|\bQQ\/|Weibo|DingTalk|AlipayClient|aweme/i.test(ua)
export const standalone = document.documentElement.hasAttribute('data-app')
/** Whether to offer it on this device (the sign-in page; 用户设置 always explains it). */
export const canAdd = (ios || android) && !standalone

// The name under the icon: the site's own name, or "QSL" while it still has the installer's default one. Same as the
// manifest's short_name; pages without the tag (visitor pages) are left alone.
const title = document.querySelector<HTMLMetaElement>('meta[name="apple-mobile-web-app-title"]')
if (title) watchEffect(() => { const name = (site.site_name || '').trim(); title.content = !name || name === DEFAULT_SITE_NAME ? 'QSL' : name })

// iOS shows a white screen while a Home Screen app starts unless the page names a picture of exactly the screen's size,
// so it is drawn here, on the device, before the steps are shown.
let drawn = false
export async function drawLaunchScreen() {
  if (!ios || standalone || drawn) return
  drawn = true
  try {
    const logo = new Image(); logo.src = '/assets/qsl-logo.svg'; await logo.decode()
    const short = Math.min(screen.width, screen.height), long = Math.max(screen.width, screen.height), ratio = devicePixelRatio
    for (const [side, width, height] of [['portrait', short, long], ['landscape', long, short]] as const) {
      const canvas = document.createElement('canvas'), pen = canvas.getContext('2d')
      if (!pen) return
      canvas.width = width * ratio; canvas.height = height * ratio
      pen.fillStyle = getComputedStyle(document.body).backgroundColor; pen.fillRect(0, 0, canvas.width, canvas.height)
      const size = short * 0.24 * ratio
      pen.drawImage(logo, (canvas.width - size) / 2, (canvas.height - size) / 2, size, size)
      const link = Object.assign(document.createElement('link'), { rel: 'apple-touch-startup-image', media: `(orientation: ${side})`, href: canvas.toDataURL('image/png') })
      document.head.append(link)
    }
  } catch { /* only the first moment after opening looks plainer */ }
}
