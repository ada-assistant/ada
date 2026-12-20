import { createAppleSplashScreens, defineConfig } from '@vite-pwa/assets-generator/config'

// run once (`npm run icons`) and commit the output: the maskable icon stays the hand-made safe-zone asset.
// iOS shows a launch image only when index.html links one per screen size (apple-touch-startup-image); the
// generator logs those links, paste them in index.html
export default defineConfig({
  headLinkOptions: { preset: '2023' },
  preset: {
    transparent: { sizes: [192], favicons: [] },
    maskable: { sizes: [] },
    apple: { sizes: [180], padding: 0, resizeOptions: { background: '#2dd4bf' } },
    appleSplashScreens: createAppleSplashScreens({
      padding: 0.5,
      resizeOptions: { background: '#2dd4bf', fit: 'contain' },
      linkMediaOptions: { log: true, basePath: '/', addMediaScreen: true },
      png: { compressionLevel: 9, quality: 60 },
    }),
  },
  images: ['public/icons/pwa-icon-512.png'],
})
