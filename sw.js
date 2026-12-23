/*
 * Service worker du Portail WIPSEE (PWA, v2.14.0).
 *
 * Règle de confidentialité : AUCUNE page, réponse d'API ni média de l'équipe n'est mis en cache
 * (le portail affiche des données personnelles et peut être utilisé sur un poste partagé).
 * Seuls les fichiers statiques publics sont gardés : /assets/ du portail, design system WIPSEE
 * (jsDelivr) et la page « hors connexion ».
 */
const VERSION = '2.14.0';
const CACHE_STATIQUE = 'wipsee-statique-' + VERSION;
const PAGE_HORS_LIGNE = '/hors-ligne.html';
const PRECHARGE = [
  PAGE_HORS_LIGNE,
  '/assets/pwa/icone-192.png',
  '/assets/wipsee-logo-horizontal-transparent.png',
];
const DESIGN_SYSTEM = 'https://cdn.jsdelivr.net/gh/MDE40-Wipsee/Wipsee-Design-System@';

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(CACHE_STATIQUE).then((c) => c.addAll(PRECHARGE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(
    caches.keys()
      .then((cles) => Promise.all(cles.filter((k) => k.startsWith('wipsee-') && k !== CACHE_STATIQUE).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

// Réponse du cache tout de suite, mise à jour en arrière-plan (fichiers versionnés ou rarement modifiés).
function cacheEtMaj(requete, evenement) {
  return caches.open(CACHE_STATIQUE).then((cache) =>
    cache.match(requete).then((enCache) => {
      const reseau = fetch(requete).then((rep) => {
        if (rep && (rep.ok || rep.type === 'opaque')) cache.put(requete, rep.clone());
        return rep;
      }).catch(() => enCache);
      if (enCache) {
        evenement.waitUntil(reseau);
        return enCache;
      }
      return reseau;
    })
  );
}

self.addEventListener('fetch', (e) => {
  const req = e.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);

  // Navigation : toujours le réseau (pages privées jamais stockées) ; page d'excuse si hors connexion.
  if (req.mode === 'navigate') {
    e.respondWith(fetch(req).catch(() => caches.match(PAGE_HORS_LIGNE)));
    return;
  }

  if (url.origin === self.location.origin && url.pathname.startsWith('/assets/')) {
    e.respondWith(cacheEtMaj(req, e));
    return;
  }
  if (req.url.startsWith(DESIGN_SYSTEM)) {
    e.respondWith(cacheEtMaj(req, e));
  }
  // Tout le reste (API, médias, SSO, Google…) : comportement normal du navigateur, sans cache.
});
