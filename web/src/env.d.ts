/// <reference types="vite/client" />
declare module '*.vue' {
  import type { DefineComponent } from 'vue'
  const component: DefineComponent<object, object, unknown>
  export default component
}
declare module 'virtual:qsl-catalog/*' {
  const catalog: Record<string, string>
  export default catalog
}
interface Window {
  QSL_CONFIG?: { apiBase?: string; publicPage?: string; adminToken?: string }
}
