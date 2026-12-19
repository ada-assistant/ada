import { fileURLToPath } from 'node:url'
import { sentryVitePlugin } from '@sentry/vite-plugin'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { visualizer } from 'rollup-plugin-visualizer'
import { defineConfig } from 'vite'
import { VitePWA } from 'vite-plugin-pwa'
import { copyArtifactLibs } from './scripts/artifact-libs'
import { cleanBuild } from './scripts/clean-build'
import { extractSourceMaps } from './scripts/extract-sourcemaps'

// the only place the mount point lives: manifest id/scope/start_url and the service worker follow it
const base = '/'

export default defineConfig({
  base,
  plugins: [
    { name: 'clean-build', apply: 'build', buildStart: cleanBuild },
    { name: 'artifact-libs', buildStart: copyArtifactLibs },
    vue(),
    tailwindcss(),
    // debug ids only: no token, no network, nothing uploaded (the release job sends the maps, see docs). The release
    // the page reports comes from VITE_APP_RELEASE, so nothing more is injected
    sentryVitePlugin({ telemetry: false, release: { create: false, finalize: false, inject: false }, sourcemaps: { upload: false, delete: false } }),
    { name: 'extract-sourcemaps', apply: 'build', enforce: 'post', closeBundle: { order: 'post', handler: extractSourceMaps } },
    VitePWA({
      strategies: 'injectManifest',
      srcDir: 'src',
      filename: 'sw.ts',
      registerType: 'prompt',
      injectRegister: false,
      // a device downloads one launch image, so precaching the 40 of them would cost every install their weight
      injectManifest: { globPatterns: ['index.html', 'theme.js','app/**/*.{js,css,woff2}', 'icons/*.{png,svg}'], globIgnores: ['icons/apple-splash-*'] },
      manifest: {
        id: base,
        scope: base,
        start_url: base,
        name: 'Ada',
        short_name: 'Ada',
        description: 'Your configurable AI assistant',
        display: 'standalone',
        orientation: 'portrait',
        background_color: '#2dd4bf',
        theme_color: '#fcfcfc',
        categories: ['productivity', 'utilities'],
        icons: [
          { src: 'icons/pwa-192x192.png', sizes: '192x192', type: 'image/png' },
          { src: 'icons/pwa-icon-512.png', sizes: '512x512', type: 'image/png' },
          { src: 'icons/pwa-icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
        ],
        shortcuts: [
          { name: 'New chat', short_name: 'New chat', url: base, icons: [{ src: 'icons/pwa-192x192.png', sizes: '192x192' }] },
          { name: 'Scheduled tasks', short_name: 'Tasks', url: `${base}scheduled-tasks`, icons: [{ src: 'icons/pwa-192x192.png', sizes: '192x192' }] },
        ],
      },
    }),
    ...(process.env.ANALYZE ? [visualizer({ filename: 'coverage/bundle.html', gzipSize: true })] : []),
  ],
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  build: {
    // public/ also holds index.php and the bundles' assets, so only clean-build purges (what the build emits)
    outDir: '../api/public',
    emptyOutDir: false,
    assetsDir: 'app',
    // a debug id ties a bundle to its map; no `sourceMappingURL` comment, the maps never reach public/
    sourcemap: 'hidden',
  },
  server: {
    host: true,
    allowedHosts: true,
    // the page is served by Caddy on https://localhost:443, so the HMR socket must dial that
    hmr: { clientPort: 443, protocol: 'wss' },
  },
})
