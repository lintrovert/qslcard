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
    { path: '/logbook', name: 'logbook', component: () => import('./pages/LogbookPage.vue'), meta: { title: 'LogBook' } },
    { path: '/logbook.html', redirect: to => ({ path: '/logbook', query: to.query }) },
    // the log was called "QSO 日志" at /wavelog: old links and bookmarks land on LogBook
    { path: '/wavelog', redirect: to => ({ path: '/logbook', query: to.query }) },
    { path: '/wavelog.html', redirect: to => ({ path: '/logbook', query: to.query }) },
    { path: '/dxcc', name: 'dxcc', component: () => import('./pages/DxccPage.vue'), meta: { title: 'DXCC 地图' } },
    { path: '/dxcc.html', redirect: to => ({ path: '/dxcc', query: to.query }) },
    { path: '/qso-map', name: 'qso-map', component: () => import('./pages/QsoMapPage.vue'), meta: { title: 'QSO 地图' } },
    { path: '/qso-map.html', redirect: to => ({ path: '/qso-map', query: to.query }) },
    { path: '/card-map', name: 'card-map', component: () => import('./pages/CardMapPage.vue'), meta: { title: '卡片地图' } },
    { path: '/card-map.html', redirect: to => ({ path: '/card-map', query: to.query }) },
    { path: '/eqsl', name: 'eqsl', component: () => import('./pages/EqslPage.vue'), meta: { title: 'eQSL卡申请凭证' } },
    { path: '/eqsl.html', redirect: to => ({ path: '/eqsl', query: to.query }) },
    { path: '/account', name: 'account', component: () => import('./pages/SettingsPage.vue'), meta: { title: '设置' } },
    { path: '/account.html', redirect: to => ({ path: '/account', query: to.query, hash: to.hash }) },
    { path: '/notifications', name: 'notifications', component: () => import('./pages/NotificationsPage.vue'), meta: { title: '邮件模板' } },
    { path: '/notifications.html', redirect: to => ({ path: '/notifications', query: to.query }) },
    // the account platform is a tab of Settings now; old links and bookmarks open that tab
    { path: '/platform', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-platform' }) },
    { path: '/platform.html', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-platform' }) },
    { path: '/qso-receipt', name: 'qso-receipt', component: () => import('./pages/QsoReceiptPage.vue'), meta: { title: 'QSO 收卡状态' } },
    { path: '/qso-receipt.html', redirect: to => ({ path: '/qso-receipt', query: to.query }) },
    { path: '/integration', name: 'integration', component: () => import('./pages/IntegrationPage.vue'), meta: { title: 'Wavelog 配置' } },
    { path: '/integration.html', redirect: to => ({ path: '/integration', query: to.query }) },
    // reply plans were merged into card shipping: old links and bookmarks land there
    { path: '/reply-plans', redirect: to => ({ path: '/shipments', query: to.query }) },
    { path: '/reply-plans.html', redirect: to => ({ path: '/shipments', query: to.query }) },
  ],
})
