/// <reference types="vite/client" />

declare module '*.vue' {
  import type { DefineComponent } from 'vue'
  const component: DefineComponent<object, object, unknown>
  export default component
}

interface ImportMetaEnv {
  /** set at build time to tell one deploy from another in the API log and in Sentry */
  readonly VITE_APP_RELEASE?: string
}
