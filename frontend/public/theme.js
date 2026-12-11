// loaded as a classic blocking script before the bundle (no flash); external so the CSP needs no inline hash
;(function () {
  var mode = 'system'
  try { mode = localStorage.getItem('theme') || 'system' } catch {}
  var dark = mode === 'dark' || (mode === 'system' && matchMedia('(prefers-color-scheme: dark)').matches)
  document.documentElement.classList.toggle('dark', dark)
  var meta = document.createElement('meta')
  meta.name = 'theme-color'
  meta.content = dark ? '#121212' : '#fcfcfc'
  document.head.appendChild(meta)
})()
