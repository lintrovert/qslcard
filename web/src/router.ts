import { createRouter, createWebHistory } from 'vue-router'

// Only pages already rebuilt in Vue are routes here; every other address is a normal page load.
export const router = createRouter({
  history: createWebHistory('/'),
  routes: [
    // "shipping records" merged into card shipping: /?card=ID opens that record there
    { path: '/', redirect: to => ({ path: '/shipments', query: to.query.card ? { record: to.query.card } : {} }) },
    { path: '/index.html', redirect: to => ({ path: '/shipments', query: to.query.card ? { record: to.query.card } : {} }) },
    { path: '/shipments', name: 'shipments', component: () => import('./pages/ShipmentsPage.vue'), meta: { title: '卡片寄送' } },
    { path: '/shipments.html', redirect: to => ({ path: '/shipments', query: to.query }) },
    { path: '/received', name: 'received', component: () => import('./pages/ReceivedPage.vue'), meta: { title: '收到的 QSL' } },
    { path: '/received.html', redirect: to => ({ path: '/received', query: to.query }) },
    { path: '/wavelog', name: 'wavelog', component: () => import('./pages/WavelogPage.vue'), meta: { title: 'QSO 日志' } },
    { path: '/wavelog.html', redirect: to => ({ path: '/wavelog', query: to.query }) },
    { path: '/dxcc', name: 'dxcc', component: () => import('./pages/DxccPage.vue'), meta: { title: 'DXCC 地图' } },
    { path: '/dxcc.html', redirect: to => ({ path: '/dxcc', query: to.query }) },
    { path: '/eqsl', name: 'eqsl', component: () => import('./pages/EqslPage.vue'), meta: { title: 'eQSL卡申请凭证' } },
    { path: '/eqsl.html', redirect: to => ({ path: '/eqsl', query: to.query }) },
    { path: '/account', name: 'account', component: () => import('./pages/SettingsPage.vue'), meta: { title: '设置' } },
    { path: '/account.html', redirect: to => ({ path: '/account', query: to.query, hash: to.hash }) },
    { path: '/notifications', name: 'notifications', component: () => import('./pages/NotificationsPage.vue'), meta: { title: '邮件模板' } },
    { path: '/notifications.html', redirect: to => ({ path: '/notifications', query: to.query }) },
    { path: '/platform', name: 'platform', component: () => import('./pages/PlatformPage.vue'), meta: { title: '账号平台' } },
    { path: '/platform.html', redirect: to => ({ path: '/platform', query: to.query }) },
    { path: '/qso-receipt', name: 'qso-receipt', component: () => import('./pages/QsoReceiptPage.vue'), meta: { title: 'QSO 收卡状态' } },
    { path: '/qso-receipt.html', redirect: to => ({ path: '/qso-receipt', query: to.query }) },
    { path: '/integration', name: 'integration', component: () => import('./pages/IntegrationPage.vue'), meta: { title: 'Wavelog 配置' } },
    { path: '/integration.html', redirect: to => ({ path: '/integration', query: to.query }) },
    // reply plans were merged into card shipping: old links and bookmarks land there
    { path: '/reply-plans', redirect: to => ({ path: '/shipments', query: to.query }) },
    { path: '/reply-plans.html', redirect: to => ({ path: '/shipments', query: to.query }) },
  ],
})
