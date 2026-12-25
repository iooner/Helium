// Cascade : demande les nouveaux passages au serveur, puis les fait tomber un à un.
{
  const EVERY = 5000
  const KEPT = 200
  const VISIBLE = 40

  const main = document.getElementById('cascade')
  const body = main.querySelector('tbody')
  const stream = main.querySelector('.stream')
  const waiting = document.getElementById('waiting')
  const state = document.getElementById('state')
  const rate = document.getElementById('rate')
  const pause = document.getElementById('pause')
  const open = document.getElementById('open')
  const boxes = [...main.querySelectorAll('#sources input')]
  const still = matchMedia('(prefers-reduced-motion: reduce)')

  let saved = {}
  try { saved = JSON.parse(localStorage.getItem('cascade')) ?? {} } catch {}
  const off = new Set(Array.isArray(saved.off) ? saved.off.filter(site => boxes.some(box => box.value === site)) : [])
  let isOpen = saved.isOpen ?? matchMedia('(min-width: 48rem)').matches
  let isPaused = false
  let isLoaded = false
  let isLost = false
  let since = ''
  // Passages affichés, du plus récent au plus ancien, et passages qui attendent leur tour, dans l'ordre inverse.
  let shown = []
  let queue = []
  let seen = new Set()

  const save = () => {
    try { localStorage.setItem('cascade', JSON.stringify({ off: [...off], isOpen })) } catch {}
  }

  const element = (tag, className, text) => {
    const node = document.createElement(tag)
    if (className) node.className = className
    if (text !== undefined) node.textContent = text
    return node
  }

  const line = row => {
    const tr = element('tr')
    const page = element('div', 'page')
    const address = element('span', 'address')
    address.title = row.site + row.path
    address.append(element('span', 'soft', row.site), element('strong', '', row.path.startsWith('/') ? row.path : ` ${row.path}`))
    page.append(element('span', row.isCall ? 'dot call' : 'dot'))
    if (row.status >= 400) {
      const code = element('span', 'status failed', row.status)
      code.title = `Dernier code HTTP : ${row.status}`
      page.append(code)
    }
    page.append(address)
    if (row.times > 1) page.append(element('b', '', `× ${row.times}`))
    const cell = element('td')
    cell.append(page)
    const from = element('td', '', row.from)
    from.title = row.from
    tr.append(element('td', 'soft', row.time), cell, element('td', '', row.country), from, element('td', '', row.with))
    return tr
  }

  const status = () => {
    const minute = shown.reduce((sum, row) => sum + (row.at > Date.now() - 60_000 ? row.times : 0), 0)
    const text = isPaused ? 'En pause' : isLost ? 'Connexion perdue, nouvel essai…' : 'En direct'
    // Un texte réécrit à l'identique serait relu par un lecteur d'écran.
    if (state.textContent !== text) state.textContent = text
    state.parentElement.classList.toggle('off', isPaused || isLost)
    rate.textContent = isPaused || isLost ? '' : `· ${minute} par minute`
    const held = queue.filter(row => !off.has(row.site)).length
    pause.textContent = !isPaused ? 'Pause' : held ? `Reprendre (${held})` : 'Reprendre'
  }

  const render = () => {
    const rows = shown.filter(row => !off.has(row.site)).slice(0, VISIBLE)
    body.replaceChildren(...rows.map(line))
    stream.hidden = rows.length === 0
    stream.classList.toggle('long', rows.length > 12)
    waiting.hidden = rows.length > 0
    waiting.textContent = boxes.length && off.size === boxes.length ? 'Choisissez au moins un site ou un service.'
      : isLoaded ? 'En attente du prochain passage…' : 'Chargement…'

    const count = boxes.length - off.size
    open.firstElementChild.textContent = count === 1 ? boxes.find(box => !off.has(box.value)).value : `Sites et services : ${count} sur ${boxes.length}`
    open.setAttribute('aria-expanded', isOpen)
    main.classList.toggle('shut', !isOpen)
    for (const box of boxes) {
      const item = box.closest('li')
      const isAlone = count === 1 && !off.has(box.value)
      const only = item.querySelector('[data-only]')
      box.checked = !off.has(box.value)
      item.querySelector('b').textContent = shown.reduce((sum, row) => sum + (row.site === box.value ? row.times : 0), 0)
      only.textContent = isAlone ? 'Tous' : 'Seul'
      only.setAttribute('aria-label', isAlone ? 'Tout afficher' : `Afficher seulement ${box.value}`)
    }
    for (const group of main.querySelectorAll('.group')) {
      const button = group.querySelector('[data-all]')
      const isAll = !group.querySelector('input:not(:checked)')
      button.textContent = isAll ? 'Aucun' : 'Tous'
      button.setAttribute('aria-label', `${group.dataset.name} : ${isAll ? 'aucun' : 'tous'}`)
    }
    status()
  }

  // Les lignes du bas partent d'abord, celle du haut tombe en dernier.
  const fall = () => {
    if (still.matches) return
    const rows = [...body.rows]
    const height = rows[0]?.offsetHeight ?? 0
    rows.forEach((row, i) => row.animate(
      [{ transform: `translateY(${-height}px)`, opacity: i ? 1 : 0 }, { transform: 'none', opacity: 1 }],
      { duration: 420, delay: Math.min(rows.length - 1 - i, 15) * 14, easing: 'cubic-bezier(.45, 0, .3, 1)', fill: 'backwards' },
    ))
  }

  const add = row => {
    shown = [row, ...shown].slice(0, KEPT)
  }

  // Étale les passages reçus jusqu'à la demande suivante.
  const drop = () => {
    let delay = 500
    if (!isPaused && queue.length) {
      const row = queue.shift()
      add(row)
      render()
      if (!off.has(row.site)) fall()
      delay = Math.max(100, Math.min(900, EVERY * .8 / (queue.length + 1)))
    }
    setTimeout(drop, delay)
  }

  /** Réunit les appels identiques reçus ensemble. */
  const merge = rows => {
    const groups = new Map()
    for (const row of rows) {
      const name = row.isCall ? JSON.stringify([row.site, row.path, row.country, row.with, row.time]) : row.key
      const same = groups.get(name)
      if (same) same.times++
      else groups.set(name, { ...row, times: 1 })
    }
    return [...groups.values()]
  }

  const poll = async () => {
    if (!document.hidden) {
      try {
        const response = await fetch(`${main.dataset.rows}?since=${since}`)
        // Session fermée : le serveur renvoie vers l'accueil.
        if (response.redirected) return location.reload()
        if (!response.ok) throw new Error(response.status)
        const { now, rows } = await response.json()
        const fresh = merge(rows.filter(row => !seen.has(row.key)).reverse())
        seen = new Set([...rows.map(row => row.key), ...seen].slice(0, 2000))
        since = now
        isLost = false
        if (isLoaded) queue.push(...fresh.map(row => ({ ...row, at: Date.now() })))
        else for (const row of fresh) add({ ...row, at: 0 })
        // En pause, ou en retard : les plus anciens passages en attente sont oubliés.
        queue = queue.slice(-KEPT)
        if (!isLoaded) {
          isLoaded = true
          render()
        }
      } catch {
        isLost = true
      }
      status()
    }
    setTimeout(poll, EVERY)
  }

  const choose = change => {
    change()
    save()
    render()
  }
  main.addEventListener('change', event => choose(() => event.target.checked ? off.delete(event.target.value) : off.add(event.target.value)))
  main.addEventListener('click', event => {
    const button = event.target.closest('button')
    if (!button) return
    if (button === pause) {
      isPaused = !isPaused
      if (!isPaused) {
        queue.forEach(add)
        queue = []
      }
      render()
    } else if (button === open) {
      choose(() => { isOpen = !isOpen })
    } else if ('all' in button.dataset) {
      const group = [...button.closest('.group').querySelectorAll('input')]
      const isAll = group.every(box => box.checked)
      choose(() => group.forEach(box => isAll ? off.add(box.value) : off.delete(box.value)))
    } else {
      const site = button.closest('li').querySelector('input').value
      const isAlone = off.size === boxes.length - 1 && !off.has(site)
      choose(() => {
        off.clear()
        if (!isAlone) for (const box of boxes) if (box.value !== site) off.add(box.value)
      })
    }
  })

  render()
  poll()
  drop()
}
