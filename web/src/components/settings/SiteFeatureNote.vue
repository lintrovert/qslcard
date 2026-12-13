<script setup lang="ts">
// A note where an account's own settings meet a feature the whole site has switched off (系统设置 → 站点功能): the
// system administrator gets a link there, a member is told the administrator closed it. Shows nothing otherwise.
import { RouterLink } from 'vue-router'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import { siteFeatureLabels, siteFeatureOff, type SiteFeature } from '@/lib/site-features'
const props = defineProps<{ feature: SiteFeature; id?: string }>()
</script>

<template>
  <p v-if="siteFeatureOff(props.feature)" :id="id || 'siteFeatureOff_' + props.feature" role="note" class="rounded-lg border border-dashed border-warning/50 bg-warning/8 px-3 py-2 text-sm leading-relaxed text-foreground/85">
    <template v-if="!site.tenant_id">{{ t('“{0}”已在站点功能中关闭，这里的设置暂不生效。', [t(siteFeatureLabels[props.feature])]) }} <RouterLink to="/system#tab-site-features" class="font-medium text-primary hover:underline">{{ t('前往站点功能') }}</RouterLink></template>
    <template v-else>{{ t('系统管理员已关闭“{0}”，这里的设置暂不生效。', [t(siteFeatureLabels[props.feature])]) }}</template>
  </p>
</template>
