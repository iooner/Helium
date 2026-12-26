const store = {
  get(key) {
    try { return localStorage.getItem(key) } catch { return null }
  },
  set(key, value) {
    // Stockage refusé : le choix ne vaut que pour cette page.
    try { localStorage.setItem(key, value) } catch {}
  },
}

const theme = document.getElementById('theme')
if (theme) {
  const current = document.documentElement.dataset.theme || 'system'
  for (const input of theme.querySelectorAll('input')) input.checked = input.value === current
  theme.addEventListener('change', event => {
    document.documentElement.dataset.theme = event.target.value
    store.set('theme', event.target.value)
  })
}

for (const button of document.querySelectorAll('[data-copy]')) {
  const source = document.getElementById(button.dataset.copy)
  button.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(source.textContent)
      button.textContent = 'Copié'
      setTimeout(() => { button.textContent = 'Copier' }, 2000)
    } catch {
      // Presse-papiers refusé (page en HTTP) : la balise est sélectionnée, prête à copier.
      getSelection().selectAllChildren(source)
    }
  })
}

// Une liste ou un fichier choisi part aussitôt.
for (const field of document.querySelectorAll('[data-submit]')) {
  field.addEventListener('change', () => {
    if (field.type === 'file') {
      field.form.setAttribute('aria-busy', 'true')
      field.previousElementSibling.textContent = 'Envoi en cours…'
    }
    field.form.requestSubmit()
  })
}

// Page retrouvée avec le bouton Retour : l'envoi est fini.
addEventListener('pageshow', event => { if (event.persisted && document.querySelector('[aria-busy]')) location.reload() })

// Menus : placés sous leur bouton dans les navigateurs qui ne savent pas le faire en CSS.
if (!CSS.supports('position-area: block-end')) {
  for (const menu of document.querySelectorAll('.pop')) {
    menu.addEventListener('toggle', event => {
      if (event.newState !== 'open') return
      const box = document.querySelector(`[popovertarget="${menu.id}"]`).getBoundingClientRect()
      const left = menu.classList.contains('end') ? box.right - menu.offsetWidth : box.left
      menu.style.margin = '0'
      menu.style.inset = 'auto'
      menu.style.top = `${Math.max(8, Math.min(box.bottom + 6, innerHeight - menu.offsetHeight - 8))}px`
      menu.style.left = `${Math.max(8, Math.min(left, innerWidth - menu.offsetWidth - 8))}px`
    })
  }
}

// Le message disparaît seul, sauf une erreur, ou tant qu'on s'en sert.
const toast = document.querySelector('.toast:not(.error)')
if (toast) {
  const hide = () => toast.matches(':hover, :focus-within') ? setTimeout(hide, 2000) : toast.remove()
  setTimeout(hide, 10_000)
}

// Curseur de la courbe : les valeurs viennent du tableau affiché dessous.
for (const plot of document.querySelectorAll('[data-chart]')) {
  const table = document.getElementById(plot.dataset.chart)
  const names = [...table.tHead.rows[0].cells].map(cell => cell.textContent)
  const rows = [...table.tBodies[0].rows].map(row => [...row.cells].map(cell => cell.textContent))
  const cursor = plot.querySelector('.cursor')
  const tooltip = plot.querySelector('.tooltip')
  const last = Math.max(1, rows.length - 1)
  let index = rows.length - 1

  const show = next => {
    index = Math.min(rows.length - 1, Math.max(0, next))
    const [label, ...values] = rows[index]
    tooltip.textContent = [label, ...values.map((value, i) => `${value} ${names[i + 1].toLowerCase()}`)].join('\n')
    cursor.hidden = tooltip.hidden = false
    const x = index / last * plot.clientWidth
    cursor.style.left = `${x}px`
    tooltip.style.left = `${Math.min(plot.clientWidth - tooltip.offsetWidth, Math.max(0, x + 12))}px`
  }
  const hide = () => { cursor.hidden = tooltip.hidden = true }

  plot.addEventListener('pointermove', event => {
    const box = plot.getBoundingClientRect()
    show(Math.round((event.clientX - box.left) / box.width * last))
  })
  plot.addEventListener('pointerleave', hide)
  plot.addEventListener('focus', () => show(index))
  plot.addEventListener('blur', hide)
  plot.addEventListener('keydown', event => {
    const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key]
    if (step) {
      event.preventDefault()
      show(index + step)
    }
  })
}

// Applique un changement. Redéfini ci-dessous pour animer le tableau des sites.
let animate = change => change()

// Tableau des sites : tri au choix, ou classement en direct dont les lignes glissent à leur nouvelle place.
const ranking = document.getElementById('ranking')
if (ranking) {
  const COLUMNS = ['site', 'active', 'visitors', 'views', 'calls']
  const body = ranking.tBodies[0]
  const live = document.getElementById('live')
  const still = matchMedia('(prefers-reduced-motion: reduce)')
  let [column, direction] = (store.get('sort') || 'live').split(' ')

  const value = (row, name) => {
    const text = row.cells[COLUMNS.indexOf(name)].textContent
    // « – » : non mesuré, donc après zéro.
    return name === 'site' ? text : text === '–' ? -1 : Number(text.replace(/\D/g, ''))
  }
  const compare = (a, b, name) => name === 'site'
    ? value(a, name).localeCompare(value(b, name))
    : value(a, name) - value(b, name)

  const sort = () => {
    const isLive = column === 'live'
    const order = isLive
      ? (a, b) => compare(b, a, 'active') || compare(b, a, 'visitors') || compare(b, a, 'views') || compare(b, a, 'calls') || compare(a, b, 'site')
      : (a, b) => compare(a, b, column) * (direction === 'asc' ? 1 : -1) || compare(a, b, 'site')
    body.append(...[...body.rows].sort(order))
    live.checked = isLive
    for (const button of ranking.querySelectorAll('[data-sort]')) {
      const isSorted = button.dataset.sort === column
      button.parentElement.toggleAttribute('aria-sort', isSorted)
      if (isSorted) button.parentElement.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending')
    }
  }

  // Applique un changement, puis anime les lignes déplacées et les nombres modifiés.
  animate = change => {
    const before = new Map([...body.rows].map(row => [row.dataset.id, {
      top: row.offsetTop,
      cells: [...row.cells].map(cell => cell.textContent),
    }]))
    change()
    sort()
    if (still.matches) return
    for (const row of body.rows) {
      const old = before.get(row.dataset.id)
      if (!old) continue
      const shift = old.top - row.offsetTop
      if (shift) row.animate([{ transform: `translateY(${shift}px)` }, { transform: 'none' }], { duration: 600, easing: 'ease' })
      for (const [i, cell] of [...row.cells].entries()) {
        if (cell.textContent !== old.cells[i]) cell.animate([{ color: 'var(--accent)' }, {}], { duration: 2000 })
      }
    }
  }

  const choose = (name, way = '') => {
    column = name
    direction = way
    store.set('sort', `${name} ${way}`.trim())
    animate(() => {})
  }
  live.addEventListener('change', () => live.checked ? choose('live') : choose('site', 'asc'))
  ranking.tHead.addEventListener('click', event => {
    const name = event.target.closest('[data-sort]')?.dataset.sort
    if (!name) return
    const first = name === 'site' ? 'asc' : 'desc'
    choose(name, name !== column ? first : direction === 'asc' ? 'desc' : 'asc')
  })
  if (column !== 'live' && !COLUMNS.includes(column)) column = 'live'
  sort()
}

if (document.querySelector('[data-live]')) {
  // Relit la page tant que l'onglet est visible, et remplace les blocs qui changent.
  setInterval(async () => {
    if (document.hidden) return
    try {
      const response = await fetch(location.href)
      const page = new DOMParser().parseFromString(await response.text(), 'text/html')
      animate(() => {
        for (const block of document.querySelectorAll('[data-live]')) {
          const fresh = page.getElementById(block.id)
          if (fresh && fresh.innerHTML !== block.innerHTML) block.replaceChildren(...fresh.childNodes)
        }
      })
    } catch {
      // Hors ligne : prochain essai au tour suivant.
    }
  }, 10_000)
}
