/* Veckotipset – service worker för appen (PWA).
 *
 * Gör tre saker:
 *  1. Sidorna hämtas alltid från servern först (frågor, svar och inloggning är aldrig gamla).
 *  2. Utan täckning visas den senast sparade startsidan/resultatsidan, eller en offlinesida.
 *     Svar som inte kom fram ligger redan i en kö i app.js och skickas när täckningen är tillbaka.
 *  3. CSS, JS och ikoner sparas, så att appen startar snabbt.
 *  4. Push-notiser: notisen kommer utan innehåll, och texten hämtas från /api/push/meddelande (se app/push.php).
 *
 * Admin, API:t, jobb och Swish går aldrig via cachen. Höj VERSION vid ändring av den här filen.
 */
'use strict';
var VERSION = 'vt-5';
var STATISK = VERSION + '-statisk';
var SIDOR = VERSION + '-sidor';
var BAS = new URL(self.registration.scope).pathname.replace(/\/$/, ''); // '' eller t.ex. '/veckotipset'
var OFFLINE = BAS + '/assets/offline.html';
var JSQR = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js'; // samma adress som i app.js

self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(STATISK).then(function (c) {
    // cache: 'reload' – hämta från servern, inte webbläsarens gamla kopia (nya ikoner)
    return c.addAll([OFFLINE, BAS + '/assets/ikon-192.png', BAS + '/assets/apple-touch-icon.png'].map(function (u) { return new Request(u, {cache: 'reload'}); }));
  }).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (namn) {
    return Promise.all(namn.filter(function (n) { return n.indexOf(VERSION + '-') !== 0; }).map(function (n) { return caches.delete(n); }));
  }).then(function () { return self.clients.claim(); }));
});

/** Adresser som aldrig ska röras av service workern. */
function aldrig(vag) {
  var v = vag.slice(BAS.length);
  return /^\/(admin|api|jobb|swish|install\.php|sw\.js)(\/|$)/.test(v)
    || /^\/[a-z0-9-]+\/(api\/|logga-ut$|in$|betald$)/.test(v);
}

/** Sidor som får sparas för att visas utan täckning: start, resultat och villkor (inga personuppgifter utöver antal svar). */
function sparbar(vag) {
  var v = vag.slice(BAS.length);
  return /^\/[a-z0-9-]+\/?$/.test(v) || /^\/[a-z0-9-]+\/(resultat(\/[\d-]+)?|villkor)$/.test(v) || v === '/' || v === '';
}

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') return;
  var url = new URL(req.url);
  // QR-läsaren för iPhone (jsQR från CDN): sparas efter första gången, så att skannern startar direkt
  if (url.href === JSQR) {
    e.respondWith(caches.open(STATISK).then(function (c) {
      return c.match(req).then(function (sparad) {
        return sparad || fetch(req).then(function (svar) { if (svar.ok || svar.type === 'opaque') c.put(req, svar.clone()); return svar; });
      });
    }));
    return;
  }
  if (url.origin !== self.location.origin || !url.pathname.startsWith(BAS) || aldrig(url.pathname)) return;

  // Sidor: servern först, sparad kopia eller offlinesida som reserv
  if (req.mode === 'navigate') {
    var nyckel = url.pathname.replace(/(.)\/$/, '$1'); // /ronneby/ och /ronneby är samma sida
    e.respondWith(fetch(req).then(function (svar) {
      if (svar.ok && !svar.redirected && sparbar(url.pathname)) {
        var kopia = svar.clone();
        caches.open(SIDOR).then(function (c) { c.put(nyckel, kopia); });
      }
      return svar;
    }).catch(function () {
      return caches.open(SIDOR).then(function (c) { return c.match(nyckel); }).then(function (sparad) {
        return sparad || caches.match(OFFLINE);
      });
    }));
    return;
  }

  // CSS, JS och ikoner: sparad kopia direkt, uppdateras i bakgrunden (filerna har ?v= i adressen)
  if (url.pathname.startsWith(BAS + '/assets/')) {
    e.respondWith(caches.open(STATISK).then(function (c) {
      return c.match(req).then(function (sparad) {
        var hamta = fetch(req).then(function (svar) {
          if (svar.ok) c.put(req, svar.clone());
          return svar;
        });
        if (sparad) { hamta.catch(function () {}); return sparad; }
        return hamta;
      });
    }));
  }
});

// ---------------------------------------------------------------- push-notiser
function hex(buf) {
  return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
}

self.addEventListener('push', function (e) {
  var reserv = {titel: 'Veckotipset', text: 'Det har hänt något nytt på tipspromenaden. Öppna appen!', url: BAS + '/', tag: 'veckotipset'};
  var innehall = null;
  try { innehall = e.data ? e.data.json() : null; } catch (x) { innehall = null; }
  var hamta = innehall && innehall.titel ? Promise.resolve(innehall) : self.registration.pushManager.getSubscription().then(function (sub) {
    if (!sub) return null;
    return crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint)).then(function (h) {
      return fetch(BAS + '/api/push/meddelande?e=' + hex(h), {cache: 'no-store', credentials: 'same-origin'});
    }).then(function (r) { return r.ok ? r.json() : null; });
  });
  e.waitUntil(hamta.catch(function () { return null; }).then(function (m) {
    m = m && m.titel ? m : reserv;
    return self.registration.showNotification(m.titel, {
      body: m.text || '',
      icon: BAS + '/assets/ikon-192.png',
      badge: BAS + '/assets/notis-badge.png',
      tag: m.tag || 'veckotipset',
      lang: 'sv',
      data: {url: m.url || BAS + '/'}
    });
  }));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var mal = (e.notification.data && e.notification.data.url) || BAS + '/';
  e.waitUntil(self.clients.matchAll({type: 'window', includeUncontrolled: true}).then(function (fonster) {
    for (var i = 0; i < fonster.length; i++) {
      if ('focus' in fonster[i]) {
        // Appen är redan öppen: visa rätt sida i den
        return fonster[i].focus().then(function (f) { return f && 'navigate' in f ? f.navigate(mal) : null; }).catch(function () {});
      }
    }
    return self.clients.openWindow(mal);
  }));
});
