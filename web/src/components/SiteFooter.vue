<script setup lang="ts">
// Footer shared by the admin and visitor shells: owner text, then ICP / police record numbers (linked only to the
// official record sites), and the fixed credit.
import { computed } from 'vue'
import { site, siteName } from '@/lib/site'

const footerLinks = computed(() => {
  const footer = site.footer || {}
  return ([['icp_number', 'https://beian.miit.gov.cn/'], ['police_number', footer.police_url || '']] as const)
    .filter(([key]) => typeof footer[key] === 'string' && footer[key])
    .map(([key, url]) => {
      let safe = false
      try {
        const parsed = new URL(url)
        safe = parsed.protocol === 'https:' && !parsed.username && !parsed.password && !parsed.port && ['beian.miit.gov.cn', 'beian.mps.gov.cn', 'www.beian.gov.cn'].includes(parsed.hostname)
      } catch { /* not a link */ }
      return { text: footer[key] as string, url: safe ? url : '' }
    })
})
const copyright = computed(() => site.footer?.copyright_text || `© ${new Date().getFullYear()} ${siteName.value}`)
</script>

<template>
  <footer id="siteFooter" class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t px-4 pt-4 pb-[calc(1rem+var(--safe-bottom))] text-xs text-muted-foreground sm:px-6 lg:px-8">
    <span>{{ copyright }}</span>
    <template v-for="item in footerLinks" :key="item.text">
      <a v-if="item.url" :href="item.url" target="_blank" rel="noopener noreferrer" class="hover:text-foreground">{{ item.text }}</a>
      <span v-else>{{ item.text }}</span>
    </template>
    <span class="ml-auto">Powered By <a href="https://www.npcteam.com" target="_blank" rel="noopener noreferrer" class="font-medium hover:text-foreground">NPCTeam</a></span>
  </footer>
</template>
