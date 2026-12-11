import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'

// Visitor pages. "/name.html" addresses (old links, e-mails) open the same page with the query kept.
const pages: [string, () => Promise<unknown>, string][] = [
  ['login', () => import('./LoginPage.vue'), '管理员登录'],
  ['register', () => import('./RegisterPage.vue'), '注册账号'],
  ['password-reset', () => import('./PasswordResetPage.vue'), '忘记密码'],
  ['request', () => import('./RequestPage.vue'), '来卡申请'],
  ['confirm', () => import('./ConfirmPage.vue'), 'QSL 送达确认'],
  ['gallery', () => import('./GalleryPage.vue'), '收到的 QSL 卡片'],
  ['log', () => import('./LogPage.vue'), '公开日志'],
]
const routes: RouteRecordRaw[] = pages.flatMap(([name, component, title]) => [
  { path: '/' + name, name, component: component as RouteRecordRaw['component'], meta: { title } } as RouteRecordRaw,
  { path: `/${name}.html`, redirect: to => ({ path: '/' + name, query: to.query }) },
])


export const router = createRouter({ history: createWebHistory('/'), routes })
