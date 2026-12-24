// Notes : README, « Le script »
(() => {
  const n = navigator, d = document, l = location
  const url = d.currentScript.src.replace(/s\.js.*/, 'c')
  let ref = d.referrer.split(/[?#]/)[0], last = [], timer
  let status = performance.getEntriesByType('navigation')[0]?.responseStatus || ''

  const clean = part => part.slice(1).split('&').filter(pair => pair && !/^(utm_\w+|\w*clid|_gl|code|state|sig|sid)=|(^|[_-])(key|auth)=|(token|secret|pass|pwd|mdp|jwt|otp|mail|sess|csrf|signature|apikey)[^=]*=|@|%40/i.test(pair)).join('&')
  const here = () => [l.pathname, clean(l.search), /[=/]/.test(l.hash) ? clean(l.hash) : '']

  const helium = window.helium = (name, change = '', kind = 1) => {
    if (n.webdriver || !/^http/.test(l.protocol) || /^(127\.|\[::1])|(^|\.)(localhost|local|test)$/.test(l.hostname)) return
    const q = new URLSearchParams(l.search), page = here()
    if (!name) last = page
    const data = new URLSearchParams({
      p: name || page[0], q: page[1], h: page[2], a: change, s: status, t: d.title, r: ref, w: screen.width, l: n.language || '',
      u: q.get('utm_source') || '', c: q.get('utm_campaign') || '', e: name ? kind : 0
    })
    ref = status = ''
    fetch(url + '?' + data, { mode: 'no-cors', credentials: 'omit', keepalive: true, referrerPolicy: 'origin' }).catch(() => {})
  }

  const moved = () => {
    clearTimeout(timer)
    timer = setTimeout(() => {
      const page = here(), q = page[0] + page[1] !== last[0] + last[1]
      if (q || page[2] && page[2] !== last[2]) helium('', q ? 'q' : 'h')
      else last = page
    }, 500)
  }

  const click = ({ target, button }) => {
    const a = target.closest?.('a[href]')
    if (a && button < 2 && /^http/.test(a.protocol) && (a.host !== l.host || a.hasAttribute('download') || /\/[^:/]*\.(?!html?$|php)[a-z7]\w{1,4}$/i.test(a.pathname))) helium(a.origin + a.pathname, '', 2)
  }

  const start = () => {
    helium()
    d.addEventListener('click', click, true)
    d.addEventListener('auxclick', click, true)
    window.navigation ? navigation.addEventListener('currententrychange', moved) : addEventListener('hashchange', moved)
  }
  d.prerendering ? d.addEventListener('prerenderingchange', start, { once: true }) : start()
})()
