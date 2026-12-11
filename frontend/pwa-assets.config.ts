import { defineConfig } from '@vite-pwa/assets-generator/config'

// run once (`npm run icons`) and commit the output: the maskable icon stays the hand-made safe-zone asset
export default defineConfig({
  headLinkOptions: { preset: '2023' },
  preset: {
    transparent: { sizes: [192], favicons: [] },
    maskable: { sizes: [] },
    apple: { sizes: [180], padding: 0, resizeOptions: { background: '#2dd4bf' } },
  },
  images: ['public/icons/pwa-icon-512.png'],
})
