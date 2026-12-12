import { copyFileSync, mkdirSync, readdirSync, renameSync, rmSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const appDir = fileURLToPath(new URL('../../api/public/app/', import.meta.url))
const publicDir = fileURLToPath(new URL('../../api/public/', import.meta.url))
const outDir = fileURLToPath(new URL('../dist-maps/', import.meta.url))

// the source maps are for the tracker, not for the browser: out of public/ (Caddy would serve them),
// next to a copy of the bundles they belong to, whose debug ids they carry
export function extractSourceMaps() {
  rmSync(outDir, { recursive: true, force: true })
  mkdirSync(outDir, { recursive: true })
  for (const file of readdirSync(appDir)) {
    if (file.endsWith('.map')) renameSync(`${appDir}${file}`, `${outDir}${file}`)
    else if (file.endsWith('.js')) copyFileSync(`${appDir}${file}`, `${outDir}${file}`)
  }
  // the service worker is not reported on (its errors are warnings), its map is of no use
  rmSync(`${publicDir}sw.js.map`, { force: true })
}
