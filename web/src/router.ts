import { createRouter, createWebHistory } from 'vue-router'

// Only pages already rebuilt in Vue are routes here; every other address is a normal page load.
export const router = createRouter({
  history: createWebHistory('/'),
  routes: [
    // home; "shipping records" merged into card shipping: /?card=ID (old links) opens that record there
    { path: '/', name: 'home', component: () => import('./pages/HomePage.vue'), meta: { title: '首页' }, beforeEnter: to => (to.query.card ? { path: '/shipments', query: { record: to.query.card } } : true) },
    { path: '/index.html', redirect: to => (to.query.card ? { path: '/shipments', query: { record: to.query.card } } : { path: '/' }) },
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
    { path: '/account', name: 'account', component: () => import('./pages/SettingsPage.vue'), meta: { title: '用户设置' } },
    { path: '/account.html', redirect: to => ({ path: '/account', query: to.query, hash: to.hash }) },
    { path: '/system', name: 'system', component: () => import('./pages/SystemSettingsPage.vue'), meta: { title: '系统设置' } },
    { path: '/system.html', redirect: to => ({ path: '/system', query: to.query, hash: to.hash }) },
    // the mail templates are a tab of 用户设置 now (?kind= kept); old links and bookmarks open that tab
    { path: '/notifications', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-templates' }) },
    { path: '/notifications.html', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-templates' }) },
    // the account platform is part of 系统设置 now (the user list first); a member's invite codes are in 用户设置
    { path: '/platform', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-platform' }) },
    { path: '/platform.html', redirect: to => ({ path: '/account', query: to.query, hash: '#tab-platform' }) },
    { path: '/qso-receipt', name: 'qso-receipt', component: () => import('./pages/QsoReceiptPage.vue'), meta: { title: 'QSO 收卡状态' } },
    { path: '/qso-receipt.html', redirect: to => ({ path: '/qso-receipt', query: to.query }) },
    // Wavelog 配置 is a 用户设置 tab; this page stays only for the system administrator setting a member's (?owner=)
    { path: '/integration', name: 'integration', component: () => import('./pages/IntegrationPage.vue'), meta: { title: 'Wavelog 配置' }, beforeEnter: to => (to.query.owner ? true : { path: '/account', hash: '#tab-wavelog' }) },
    { path: '/integration.html', redirect: to => ({ path: '/integration', query: to.query }) },
    // reply plans were merged into card shipping: old links and bookmarks land there
    { path: '/reply-plans', redirect: to => ({ path: '/shipments', query: to.query }) },
    { path: '/reply-plans.html', redirect: to => ({ path: '/shipments', query: to.query }) },
  ],
})
