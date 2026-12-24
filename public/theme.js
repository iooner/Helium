// Chargé avant l'affichage, pour que la page n'apparaisse pas d'abord dans l'autre thème.
try {
  document.documentElement.dataset.theme = localStorage.getItem('theme') || 'system'
} catch {
  // Stockage refusé : le thème suit le système.
}
