import { readdirSync, rmSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const publicDir = fileURLToPath(new URL('../../api/public/', import.meta.url))
const emitted = ['app', 'artifact-lib', 'icons', 'theme.js', 'index.html', 'sw.js', 'manifest.webmanifest']

// the build writes into the Symfony public/ directory, which also holds index.php and the bundles'
// assets: remove only what a previous build emitted so a rebuild never leaves a stale hashed file
export function cleanBuild() {
  for (const entry of readdirSync(publicDir)) {
    if (emitted.includes(entry) || /^workbox-.*\.js$/.test(entry)) {
      rmSync(`${publicDir}${entry}`, { recursive: true, force: true })
    }
  }
}
