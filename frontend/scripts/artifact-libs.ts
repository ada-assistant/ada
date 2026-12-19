import { copyFileSync, mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

// the scripts an artifact's isolated frame may load (ArtifactFrame::LIBRARY_PATH). The names are the
// contract with the artifacts skill: an artifact keeps referring to them, so they never carry a hash
export const ARTIFACT_LIBS = {
  'chart.js': 'chart.js/dist/chart.umd.min.js',
  'mermaid.js': 'mermaid/dist/mermaid.min.js',
}

const modules = fileURLToPath(new URL('../node_modules/', import.meta.url))
const target = fileURLToPath(new URL('../public/artifact-lib/', import.meta.url))

// copied into public/ rather than bundled: they are whole libraries served as they ship, to a document
// that is not the app's
export function copyArtifactLibs() {
  mkdirSync(target, { recursive: true })
  for (const [name, source] of Object.entries(ARTIFACT_LIBS)) {
    copyFileSync(`${modules}${source}`, `${target}${name}`)
  }
}
