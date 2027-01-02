/* Uppsättningen av lappar (Admin → Lappar → Börja uppsättningen av lappar, 2027-01-02).
   Går rundan med telefonen: en knapp per lapp sparar platsen, och vägen däremellan spåras. Allt ligger i telefonen
   (localStorage) tills man trycker på Spara, så en omladdning eller dålig täckning gör inget. */
(function () {
  'use strict';
  var rot = document.getElementById('uppsattning');
  if (!rot) return;
  var VT = window.VT || {};
  var D = JSON.parse(rot.dataset.uppsattning); // {slinga, nr: [1…13], gamla: [{nr, lat, lon}], langd}
  var NYCKEL = 'vt_uppsattning_' + D.slinga;
  var MAX_FEL = 25;   // meter: sämre positioner tas inte med i spåret, och ger en varning när en lapp sätts ut
  var MIN_STEG = 8;   // meter mellan punkterna i spåret, så att GPS-brus när man står still inte ritas
  var MAX_FART = 12;  // m/s: snabbare hopp är GPS-fel
  var $ = function (s) { return rot.querySelector(s); };
  var knapp = $('[data-satt]'), avsluta = $('[data-avsluta]'), angra = $('[data-angra]'), kasta = $('[data-kasta]'),
    status = $('[data-status]'), gps = $('[data-gps]'), skarm = $('[data-skarm]'), klart = $('[data-klart]'),
    spara = $('[data-spara]'), fortsatt = $('[data-fortsatt]'), langdtext = $('[data-langd]');

  function tom() { return {lappar: [], spar: [], klar: false}; }
  var lage = tom();
  try {
    var sparat = JSON.parse(localStorage.getItem(NYCKEL) || 'null');
    if (sparat && Array.isArray(sparat.lappar) && Array.isArray(sparat.spar)) lage = sparat;
  } catch (e) { /* trasig eller blockerad lagring: börja om */ }
  var lagringOk = true;
  function minns() {
    try {
      if (lage.lappar.length) localStorage.setItem(NYCKEL, JSON.stringify(lage)); else localStorage.removeItem(NYCKEL);
    } catch (e) {
      if (lagringOk) visa('Telefonen kan inte spara rundan medan du går. Ladda inte om sidan innan du är klar.', true);
      lagringOk = false;
    }
  }
  function visa(t, fel) { status.textContent = t; status.classList.toggle('felmeddelande', !!fel); }
  function avstand(a, b) {
    var r = Math.PI / 180, x = (b[1] - a[1]) * r * Math.cos((a[0] + b[0]) / 2 * r), y = (b[0] - a[0]) * r;
    return Math.sqrt(x * x + y * y) * 6371000;
  }
  function langd() {
    var m = 0;
    for (var i = 1; i < lage.spar.length; i++) m += avstand(lage.spar[i - 1], lage.spar[i]);
    return m;
  }
  function langd_text(m) { return m < 1000 ? Math.round(m / 10) * 10 + ' m' : (m / 1000).toFixed(1).replace('.', ',') + ' km'; }
  function nasta_nr() {
    var satta = lage.lappar.map(function (l) { return l.nr; });
    return D.nr.filter(function (n) { return satta.indexOf(n) === -1; })[0];
  }

  // ---------------------------------------------------------------- karta
  var karta = null, linje, nya, jag = null, jagCirkel = null, folj = true;
  if (window.L) {
    karta = L.map($('[data-karta]'), {tap: true});
    var osm = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',
      {maxZoom: 19, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'});
    var flygfoto = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      {maxZoom: 19, maxNativeZoom: 18, attribution: 'Flygfoto: Esri, Maxar, Earthstar Geographics'});
    osm.addTo(karta);
    L.control.layers({'Karta': osm, 'Flygfoto': flygfoto}, null, {position: 'topright'}).addTo(karta);
    D.gamla.forEach(function (l) { lappikon(l, ' gammal').addTo(karta); });
    linje = L.polyline(lage.spar, {color: '#d81b60', weight: 5, opacity: .8, interactive: false}).addTo(karta);
    nya = L.layerGroup().addTo(karta);
    karta.on('dragstart', function () { folj = false; });
    var Knapp = L.Control.extend({options: {position: 'topleft'}, onAdd: function () {
      var b = L.DomUtil.create('button', 'lappkarta-jag');
      b.type = 'button'; b.title = 'Följ mig'; b.setAttribute('aria-label', 'Följ mig på kartan'); b.textContent = '📍';
      L.DomEvent.disableClickPropagation(b);
      b.addEventListener('click', function () { folj = true; if (jag) karta.setView(jag.getLatLng(), Math.max(karta.getZoom(), 17)); });
      return b;
    }});
    new Knapp().addTo(karta);
    var allt = lage.spar.concat(D.gamla.map(function (l) { return [l.lat, l.lon]; }));
    if (allt.length) karta.fitBounds(allt, {padding: [30, 30], maxZoom: 17}); else karta.setView([56.21, 15.28], 13);
  }
  function lappikon(l, klass) {
    return L.marker([l.lat, l.lon], {keyboard: false, interactive: false, zIndexOffset: klass ? 0 : 500,
      icon: L.divIcon({className: 'lappnummer' + klass, html: '<span>' + (+l.nr) + '</span>', iconSize: [30, 30], iconAnchor: [15, 15]})});
  }

  function rita() {
    var nr = nasta_nr(), borjat = lage.lappar.length > 0;
    $('[data-intro]').hidden = borjat; // kartan ska få plats på skärmen medan man går
    knapp.hidden = lage.klar || nr === undefined;
    knapp.textContent = 'Sätt ut lapp ' + nr;
    avsluta.hidden = lage.klar || !borjat;
    avsluta.textContent = nr === undefined ? 'Avsluta rundan' : 'Avsluta i förtid';
    avsluta.className = 'knapp ' + (nr === undefined ? 'stor' : 'liten sekundar');
    angra.hidden = lage.klar || !borjat;
    if (borjat) angra.textContent = 'Ångra lapp ' + lage.lappar[lage.lappar.length - 1].nr;
    kasta.hidden = !borjat;
    klart.hidden = !lage.klar;
    langdtext.textContent = langd_text(langd());
    $('[data-antal]').textContent = borjat ? lage.lappar.length + ' av ' + D.nr.length + ' lappar · ' + langd_text(langd()) : '';
    if (karta) {
      linje.setLatLngs(lage.spar);
      nya.clearLayers();
      lage.lappar.forEach(function (l) { lappikon(l, '').addTo(nya); });
      if (lage.klar && lage.spar.length > 1) { folj = false; karta.fitBounds(linje.getBounds(), {padding: [30, 30], maxZoom: 18}); }
    }
  }

  // ---------------------------------------------------------------- position och spår
  var bevakning = null, senast = null, senastSpar = 0;
  function position(p) {
    senast = {lat: +p.coords.latitude.toFixed(6), lon: +p.coords.longitude.toFixed(6), fel: p.coords.accuracy, tid: Date.now()};
    var ll = [senast.lat, senast.lon];
    gps.textContent = 'GPS: ±' + Math.round(senast.fel) + ' m' + (senast.fel > MAX_FEL ? ' – osäker, vänta gärna lite' : '');
    if (karta) {
      if (!jag) {
        jagCirkel = L.circle(ll, {radius: senast.fel, color: '#1a73e8', weight: 1, fillOpacity: 0.12, interactive: false}).addTo(karta);
        jag = L.circleMarker(ll, {radius: 8, color: '#fff', weight: 3, fillColor: '#1a73e8', fillOpacity: 1, interactive: false}).addTo(karta);
      } else { jag.setLatLng(ll); jagCirkel.setLatLng(ll).setRadius(senast.fel); }
      if (folj) karta.setView(ll, Math.max(karta.getZoom(), 17));
    }
    if (!lage.lappar.length || lage.klar || senast.fel > MAX_FEL) return;
    var sista = lage.spar[lage.spar.length - 1], steg = avstand(sista, ll);
    if (steg < Math.max(MIN_STEG, senast.fel * 0.6)) return;
    if (senastSpar && steg / Math.max(1, (senast.tid - senastSpar) / 1000) > MAX_FART) return;
    lage.spar.push(ll);
    senastSpar = senast.tid;
    minns(); rita();
  }
  function positionsfel(e) {
    gps.textContent = e.code === 1 ? 'Ingen GPS: tillåt plats för webbläsaren och ladda om sidan.' : 'Söker GPS …';
  }
  function bevaka() {
    if (!navigator.geolocation) { gps.textContent = 'Telefonen kan inte ge någon position.'; return; }
    if (bevakning !== null) navigator.geolocation.clearWatch(bevakning);
    bevakning = navigator.geolocation.watchPosition(position, positionsfel, {enableHighAccuracy: true, maximumAge: 0, timeout: 30000});
  }

  // Skärmen hålls tänd: släcks den, eller byter man app, stoppar telefonen positionen
  var las = null;
  function hall_tand() {
    if (!navigator.wakeLock) { skarm.textContent = 'Telefonen kan inte hålla skärmen tänd själv. Se till att den inte släcks medan du går.'; return; }
    navigator.wakeLock.request('screen').then(function (l) {
      las = l; skarm.textContent = 'Skärmen hålls tänd. Byt inte app medan du går.';
      l.addEventListener('release', function () { las = null; });
    }).catch(function () { skarm.textContent = 'Skärmen kan släckas (strömsparläge?). Se till att den är tänd medan du går.'; });
  }
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState !== 'visible') return;
    bevaka();
    if (!las) hall_tand();
    if (lage.lappar.length && !lage.klar) visa('Spårningen stod still medan sidan var i bakgrunden. Luckan blir ett rakt streck.');
  });

  // ---------------------------------------------------------------- knappar
  knapp.addEventListener('click', function () {
    var nr = nasta_nr();
    if (!navigator.geolocation) { visa('Telefonen kan inte ge någon position.', true); return; }
    var satt = function () {
      knapp.disabled = false;
      if (senast.fel > MAX_FEL && !confirm('Positionen är osäker (±' + Math.round(senast.fel) + ' m). Sätt ut lapp ' + nr + ' här ändå?')) { rita(); return; }
      var ll = [senast.lat, senast.lon], sista = lage.spar[lage.spar.length - 1];
      var andra = lage.lappar.filter(function (l) { return avstand([l.lat, l.lon], ll) < 10; })[0];
      if (andra && !confirm('Du står på samma plats som lapp ' + andra.nr + '. Sätt ut lapp ' + nr + ' här ändå?')) { rita(); return; }
      lage.lappar.push({nr: nr, lat: ll[0], lon: ll[1]});
      if (!sista || sista[0] !== ll[0] || sista[1] !== ll[1]) lage.spar.push(ll);
      senastSpar = Date.now();
      minns(); rita();
      var n = nasta_nr();
      visa('Lapp ' + nr + ' är utsatt. ' + (n === undefined
        ? 'Gå tillbaka till starten och tryck på Avsluta rundan, så kommer hela varvet med.' : 'Gå till nästa plats och sätt ut lapp ' + n + '.'));
    };
    // En färsk position räcker, annars hämtas en ny
    if (senast && Date.now() - senast.tid < 6000) { satt(); return; }
    knapp.disabled = true; knapp.textContent = 'Hämtar position …';
    navigator.geolocation.getCurrentPosition(function (p) { position(p); satt(); }, function (e) {
      knapp.disabled = false; rita();
      visa(e.code === 1 ? 'Tillåt plats för webbläsaren, annars går det inte att sätta ut lappen.' : 'Ingen position just nu. Försök igen.', true);
    }, {enableHighAccuracy: true, timeout: 20000, maximumAge: 0});
  });
  angra.addEventListener('click', function () {
    var l = lage.lappar[lage.lappar.length - 1];
    if (!confirm('Ta bort platsen för lapp ' + l.nr + '? Spåret du har gått är kvar.')) return;
    lage.lappar.pop();
    if (!lage.lappar.length) lage.spar = []; // spåret börjar vid första lappen
    minns(); rita(); visa('Lapp ' + l.nr + ' är borttagen.');
  });
  avsluta.addEventListener('click', function () {
    var kvar = D.nr.length - lage.lappar.length;
    if (kvar && !confirm(kvar + (kvar === 1 ? ' lapp är' : ' lappar är') + ' inte utsatta och behåller platsen de har i dag. Avsluta ändå?')) return;
    if (senast && senast.fel <= MAX_FEL && Date.now() - senast.tid < 15000) {
      var ll = [senast.lat, senast.lon];
      if (avstand(lage.spar[lage.spar.length - 1], ll) >= MIN_STEG) lage.spar.push(ll);
    }
    lage.klar = true; minns(); rita(); visa('');
  });
  fortsatt.addEventListener('click', function () { lage.klar = false; folj = true; minns(); rita(); visa('Fortsätt gå. Spåret ritas vidare.'); });
  kasta.addEventListener('click', function () {
    if (!confirm('Kasta hela uppsättningen? Lapparna behåller platserna de har i dag.')) return;
    lage = tom(); minns(); rita(); visa('Uppsättningen är kastad. Inget har ändrats.');
  });
  spara.addEventListener('click', function () {
    spara.disabled = true; visa('Sparar …');
    var adress = VT.bas + '/admin/lappar/uppsattning';
    // Hämta en färsk nyckel först: rundan tar tid, och sidan kan vara återöppnad efter en ny inloggning
    fetch(adress + '?puls=1', {credentials: 'same-origin', cache: 'no-store'}).then(function (r) {
      if (!/json/.test(r.headers.get('Content-Type') || '')) throw new Error('utloggad');
      return r.json();
    }).then(function (j) {
      var fd = new FormData();
      fd.append('csrf', j.csrf);
      fd.append('data', JSON.stringify({slinga: D.slinga, lappar: lage.lappar, spar: lage.spar, langd: $('[data-anvand-langd]').checked}));
      return fetch(adress, {method: 'POST', body: fd, credentials: 'same-origin'});
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { spara.disabled = false; visa(j.fel || 'Kunde inte spara. Försök igen.', true); return; }
      lage = tom(); minns();
      location.href = VT.bas + '/admin/lappar';
    }).catch(function (e) {
      spara.disabled = false;
      visa(e.message === 'utloggad' ? 'Du har loggats ut. Logga in igen och öppna den här sidan – rundan finns kvar i telefonen.'
        : 'Kunde inte spara, kanske saknas täckning. Rundan finns kvar i telefonen. Försök igen.', true);
    });
  });

  if (lage.lappar.length && !lage.klar) visa('Uppsättningen fortsätter där du var.');
  rita(); bevaka(); hall_tand();
  rot.scrollIntoView(); // förbi adminmenyn
})();
