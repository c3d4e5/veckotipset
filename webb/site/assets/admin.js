/* Veckotipset – admin */
(function () {
  'use strict';
  var VT = window.VT || {};
  // Kartlager helt utan namn på länder, orter och gator, så att kartan inte avslöjar svaret:
  // Esris fysiska världskarta på avstånd (finns till zoomnivå 8) och Esris satellitbild närmare (nivå 9–18).
  var NAMNLOS_MAX = 18;
  function namnlos_karta(karta, nar_laddad) {
    var kalla = 'Karta och satellitbild: Esri, Maxar, Earthstar Geographics';
    var fysisk = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Physical_Map/MapServer/tile/{z}/{y}/{x}',
      {maxZoom: 8, attribution: kalla});
    var satellit = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      {minZoom: 9, maxZoom: NAMNLOS_MAX, attribution: kalla});
    if (nar_laddad) fysisk.once('load', nar_laddad);
    fysisk.addTo(karta);
    satellit.addTo(karta);
    karta.setMaxZoom(NAMNLOS_MAX);
    return karta;
  }
  // Deltagarnamn kommer från formulär – visa dem alltid som text, aldrig som HTML
  function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; });
  }

  // Placera lapp: spara telefonens nuvarande position som lappens position
  document.querySelectorAll('[data-placera]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!navigator.geolocation) { alert('Telefonen kan inte ge någon position.'); return; }
      b.disabled = true; b.textContent = 'Hämtar position …';
      navigator.geolocation.getCurrentPosition(function (p) {
        if (p.coords.accuracy > 30 && !confirm('Positionen är osäker (±' + Math.round(p.coords.accuracy) + ' m). Spara ändå?')) {
          b.disabled = false; b.textContent = 'Placera här'; return;
        }
        var fd = new FormData();
        fd.append('csrf', VT.csrf); fd.append('atgard', 'position'); fd.append('id', b.dataset.placera);
        fd.append('lat', p.coords.latitude.toFixed(6)); fd.append('lon', p.coords.longitude.toFixed(6));
        fetch(VT.bas + '/admin/lappar', {method: 'POST', body: fd, headers: {'X-CSRF': VT.csrf}, credentials: 'same-origin'})
          .then(function () { location.reload(); });
      }, function () { alert('Kunde inte hämta position. Tillåt plats för webbläsaren.'); b.disabled = false; b.textContent = 'Placera här'; },
      {enableHighAccuracy: true, timeout: 20000, maximumAge: 0});
    });
  });

  // Svar: "Bocka i alla" / "Bocka ur alla" för granskningsrutorna (sparas först med "Markera valda som granskade")
  var bocka = document.querySelector('[data-bocka-alla]');
  if (bocka) {
    var rutor = Array.prototype.slice.call(bocka.closest('form').querySelectorAll('input[type=checkbox][name^="granskad["]'));
    var allaIbockade = function () { return rutor.every(function (r) { return r.checked; }); };
    var uppdatera = function () { bocka.textContent = allaIbockade() ? 'Bocka ur alla' : 'Bocka i alla'; };
    if (rutor.length) {
      bocka.hidden = false;
      uppdatera();
      bocka.addEventListener('click', function () {
        var satt = !allaIbockade();
        rutor.forEach(function (r) { r.checked = satt; });
        uppdatera();
      });
      rutor.forEach(function (r) { r.addEventListener('change', uppdatera); });
    }
  }

  // En påbörjad uppsättning ligger kvar i telefonen
  var upp = document.querySelector('[data-uppsattning-lank]');
  try { if (upp && localStorage.getItem('vt_uppsattning_' + upp.dataset.uppsattningLank)) upp.textContent = 'Fortsätt uppsättningen av lappar'; } catch (e) { /* ingen lagring */ }

  // Lappkartan: dra lapparna till rätt plats (sparas när man släpper) och se telefonens egen position
  var lk = document.getElementById('lappkarta');
  if (lk && window.L) (function () {
    var status = document.getElementById('lappkarta-status');
    var visa = function (t, fel) { status.textContent = t; status.classList.toggle('fel', !!fel); };
    var karta = L.map(lk, {scrollWheelZoom: false, tap: true});
    var flygfoto = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      {maxZoom: 19, maxNativeZoom: 18, attribution: 'Flygfoto: Esri, Maxar, Earthstar Geographics'});
    var osm = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',
      {maxZoom: 19, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'});
    flygfoto.addTo(karta);
    L.control.layers({'Flygfoto': flygfoto, 'Karta med stigar': osm}, null, {position: 'topright'}).addTo(karta);
    var lappar = JSON.parse(lk.dataset.lappar || '[]');
    var linje = L.polyline([], {color: '#fff', weight: 2, opacity: .9, dashArray: '6 6', interactive: false}).addTo(karta);
    // Är rundans väg inspelad ritas den i stället för den raka linjen mellan lapparna
    var spar = JSON.parse(lk.dataset.spar || '[]');
    if (spar.length > 1) {
      linje.setStyle({opacity: 0});
      L.polyline(spar, {color: '#ff4f93', weight: 4, opacity: .9, interactive: false}).addTo(karta);
    }
    var ritaLinje = function () { linje.setLatLngs(lappar.map(function (l) { return [l.lat, l.lon]; })); };
    lappar.forEach(function (l) {
      var ll = [l.lat, l.lon];
      var cirkel = L.circle(ll, {radius: l.radie, color: '#f2c200', weight: 1, fillOpacity: 0.1, interactive: false}).addTo(karta);
      var m = L.marker(ll, {draggable: true, autoPan: true, title: 'Lapp ' + l.nr,
        icon: L.divIcon({className: 'lappnummer', html: '<span>' + l.nr + '</span>', iconSize: [30, 30], iconAnchor: [15, 15]})}).addTo(karta);
      m.on('drag', function () { cirkel.setLatLng(m.getLatLng()); l.lat = m.getLatLng().lat; l.lon = m.getLatLng().lng; ritaLinje(); });
      m.on('dragend', function () {
        var p = m.getLatLng(), fore = [ll[0], ll[1]];
        visa('Sparar lapp ' + l.nr + ' …');
        var fd = new FormData();
        fd.append('csrf', VT.csrf); fd.append('atgard', 'position'); fd.append('id', l.id);
        fd.append('lat', p.lat.toFixed(6)); fd.append('lon', p.lng.toFixed(6));
        fetch(VT.bas + '/admin/lappar', {method: 'POST', body: fd, headers: {'X-CSRF': VT.csrf}, credentials: 'same-origin'})
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (!j || !j.ok) throw new Error();
            ll = [p.lat, p.lng];
            var cell = document.querySelector('[data-lappos="' + l.id + '"]');
            if (cell) cell.textContent = p.lat.toFixed(5) + ', ' + p.lng.toFixed(5);
            visa('Lapp ' + l.nr + ' sparad.');
          })
          .catch(function () {
            m.setLatLng(fore); cirkel.setLatLng(fore); l.lat = fore[0]; l.lon = fore[1]; ritaLinje();
            visa('Kunde inte spara lapp ' + l.nr + ' – den ligger kvar där den var. Försök igen.', true);
          });
      });
    });
    ritaLinje();
    karta.fitBounds(linje.getBounds(), {padding: [30, 30], maxZoom: 18});

    // Egen position: blå prick med osäkerhetscirkel, följer telefonen
    var jag = null, jagCirkel = null, bevakning = null, folj = false;
    function startaPosition(centrera) {
      if (!navigator.geolocation) { visa('Telefonen kan inte ge någon position.', true); return; }
      folj = centrera;
      if (bevakning !== null) { if (jag && centrera) karta.setView(jag.getLatLng(), Math.max(karta.getZoom(), 17)); return; }
      bevakning = navigator.geolocation.watchPosition(function (p) {
        var ll = [p.coords.latitude, p.coords.longitude], acc = p.coords.accuracy;
        if (!jag) {
          jagCirkel = L.circle(ll, {radius: acc, color: '#1a73e8', weight: 1, fillOpacity: 0.12, interactive: false}).addTo(karta);
          jag = L.circleMarker(ll, {radius: 8, color: '#fff', weight: 3, fillColor: '#1a73e8', fillOpacity: 1, interactive: false}).addTo(karta);
        } else { jag.setLatLng(ll); jagCirkel.setLatLng(ll).setRadius(acc); }
        if (folj) { karta.setView(ll, Math.max(karta.getZoom(), 17)); folj = false; }
      }, function () {
        bevakning = null; visa('Kunde inte hämta din position. Tillåt plats för webbläsaren.', true);
      }, {enableHighAccuracy: true, maximumAge: 5000});
    }
    var Knapp = L.Control.extend({options: {position: 'topleft'}, onAdd: function () {
      var b = L.DomUtil.create('button', 'lappkarta-jag');
      b.type = 'button'; b.title = 'Visa var jag är'; b.setAttribute('aria-label', 'Visa var jag är'); b.textContent = '📍';
      L.DomEvent.disableClickPropagation(b);
      b.addEventListener('click', function () { startaPosition(true); });
      return b;
    }});
    new Knapp().addTo(karta);
    // Har man redan tillåtit plats visas positionen direkt, utan att fråga
    if (navigator.permissions && navigator.permissions.query) {
      navigator.permissions.query({name: 'geolocation'}).then(function (r) { if (r.state === 'granted') startaPosition(false); }).catch(function () {});
    }
  })();

  // Adminkartan: lappar och svarspunkter
  var k = document.getElementById('adminkarta');
  if (k && window.L) {
    var karta = L.map(k);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'}).addTo(karta);
    var granser = [];
    JSON.parse(k.dataset.lappar || '[]').forEach(function (l) {
      var ll = [+l.lat, +l.lon]; granser.push(ll);
      L.circle(ll, {radius: +l.radie_m, color: '#2a5db0', weight: 1, fillOpacity: 0.08}).addTo(karta);
      L.marker(ll).bindTooltip('Lapp ' + l.nr, {permanent: true, direction: 'top'}).addTo(karta);
    });
    var punkter = JSON.parse(k.dataset.punkter || '[]');
    // En deltagare: streckad linje i svarsordning och numrerade prickar
    if (k.dataset.linje && punkter.length > 1) {
      L.polyline(punkter.map(function (p) { return [+p.lat, +p.lon]; }), {color: '#555', weight: 2, dashArray: '6 6'}).addTo(karta);
    }
    punkter.forEach(function (p) {
      var ll = [+p.lat, +p.lon]; granser.push(ll);
      var farg = p.flaggor ? '#c62828' : '#2e7d32';
      var text = esc(p.namn || '') + ' – lapp ' + esc(p.lapp_nr) + (p.flaggor ? '<br>' + esc(p.flaggor.replace(/,/g, ', ')) : '');
      if (p.ordning) {
        L.marker(ll, {icon: L.divIcon({className: 'svarsnummer', html: '<span style="background:' + farg + '">' + p.ordning + '</span>', iconSize: [24, 24]})})
          .bindPopup('Svar ' + p.ordning + ': ' + text).addTo(karta);
      } else {
        L.circleMarker(ll, {radius: 5, color: farg, fillOpacity: 0.8}).bindPopup(text).addTo(karta);
      }
    });
    if (granser.length) karta.fitBounds(granser, {padding: [30, 30], maxZoom: 17}); else karta.setView([56.21, 15.28], 13);
  }
  // ---------------------------------------------------------------- granskning av frågor (/admin/granska)
  // Textrutorna växer med texten, så att frågan ser ut som deltagaren ser den
  document.querySelectorAll('textarea.redigera').forEach(function (t) {
    function vax() { t.style.height = 'auto'; t.style.height = t.scrollHeight + 2 + 'px'; }
    t.addEventListener('input', vax); vax();
  });
  var bortBild = document.querySelector('[data-bort-bild]');
  if (bortBild) bortBild.addEventListener('change', function () {
    document.querySelector('[data-bildram]').classList.toggle('bortvald', bortBild.checked);
  });
  // Kartbild för geofrågan: rätt plats och ringen för godkänt avstånd
  if (window.L) document.querySelectorAll('.facitkarta').forEach(function (el) {
    if (!el.dataset.ratt) return;
    var p = el.dataset.ratt.split(','), ratt = [+p[0], +p[1]], radie = +el.dataset.radie || 0;
    var karta = L.map(el, {scrollWheelZoom: false});
    namnlos_karta(karta);
    if (radie > 0) {
      var b = L.latLng(ratt).toBounds(radie * 2000);
      karta.fitBounds([b.getNorthWest(), b.getSouthEast()], {padding: [30, 30], maxZoom: 15});
      L.circle(ratt, {radius: radie * 1000, color: '#2e7d32', weight: 2, fillColor: '#2e7d32', fillOpacity: 0.12}).addTo(karta);
    } else karta.setView(ratt, 6);
    L.circleMarker(ratt, {radius: 7, color: '#fff', weight: 2, fillColor: '#2e7d32', fillOpacity: 1}).addTo(karta)
      .bindTooltip(el.dataset.namn || 'Rätt plats', {permanent: true, direction: 'top', offset: [0, -6]});
  });
  // Byt bild: sök på Wikimedia Commons, klicka på en bild för att välja den
  var bytKnapp = document.querySelector('[data-byt-bild]'), sok = document.querySelector('[data-bildsok]');
  if (bytKnapp && sok) {
    var sokForm = sok.querySelector('[data-bildsok-form]'), status = sok.querySelector('[data-bildsok-status]'),
      res = sok.querySelector('[data-bildsok-resultat]'), valForm = sok.querySelector('[data-bildval]');
    function sokBilder() {
      var q = sokForm.q.value.trim();
      if (!q) return;
      status.textContent = 'Söker …'; res.innerHTML = '';
      fetch(VT.bas + '/admin/granska/bildsok?q=' + encodeURIComponent(q), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.fel) { status.textContent = j.fel; return; }
          status.textContent = j.bilder.length ? 'Klicka på bilden du vill använda.' : 'Inga bilder med fri licens hittades. Prova andra sökord (gärna engelska).';
          res.innerHTML = j.bilder.map(function (b, i) {
            return '<button type="button" class="bildkandidat" data-i="' + i + '"><img src="' + esc(b.bild) + '" alt="" loading="lazy">'
              + '<small>' + esc(b.fotograf) + ' · ' + esc(b.licens) + '</small></button>';
          }).join('');
          res.querySelectorAll('.bildkandidat').forEach(function (k) {
            k.addEventListener('click', function () {
              status.textContent = 'Hämtar bilden …';
              res.querySelectorAll('.bildkandidat').forEach(function (x) { x.disabled = true; });
              valForm.titel.value = j.bilder[+k.dataset.i].titel;
              valForm.submit();
            });
          });
        })
        .catch(function () { status.textContent = 'Sökningen misslyckades. Försök igen.'; });
    }
    bytKnapp.addEventListener('click', function () {
      sok.hidden = false; sok.scrollIntoView({behavior: 'smooth'}); sokBilder();
    });
    sokForm.addEventListener('submit', function (e) { e.preventDefault(); sokBilder(); });
  }
})();

// ---------------------------------------------------------------- välj en plats på kartan (tipsets startpunkt, quizets kartfrågor)
// Flera kartor per sida (quizets kartfrågor). En karta i en stängd <details> ritas om när den öppnas.
// data-land="<adress>": landfråga – klicket slår upp landet och fyller i landskoden i stället för en punkt.
(function () {
  if (!window.L) return;
  document.querySelectorAll('[data-platsval]').forEach(function (el) {
    var form = el.closest('form'), lat = form.querySelector('[data-lat]'), lng = form.querySelector('[data-lng]');
    var land = el.dataset.land, kod = form.querySelector('[data-landkod]'), namn = form.querySelector('[data-landnamn]');
    var karta = L.map(el, {scrollWheelZoom: false});
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'}).addTo(karta);
    var nal = null, start = null;
    function satt(p, flytta) {
      if (nal) nal.setLatLng(p); else nal = L.marker(p).addTo(karta);
      if (flytta) karta.setView(p, 13);
    }
    if (land) {
      start = function () { karta.setView([50, 15], 3); };
    } else {
      var a = parseFloat(String(lat.value).replace(',', '.')), b = parseFloat(String(lng.value).replace(',', '.'));
      start = !isNaN(a) && !isNaN(b) ? function () { satt([a, b], true); } : function () { karta.setView([56.25, 15.3], 8); }; // Blekinge
    }
    start();
    var ram = el.closest('details');
    if (ram) ram.addEventListener('toggle', function () { if (ram.open) { karta.invalidateSize(); if (!nal) start(); } });
    function valj(latlng, flytta) {
      satt(latlng, flytta);
      if (!land) {
        lat.value = latlng.lat.toFixed(6);
        lng.value = latlng.lng.toFixed(6);
        return;
      }
      var p = latlng.wrap();
      namn.textContent = 'slår upp …';
      fetch(land + '?lat=' + p.lat.toFixed(5) + '&lon=' + p.lng.toFixed(5), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j.ok) { kod.value = j.kod; namn.textContent = j.namn; }
          else { namn.textContent = j.fel || 'Landet gick inte att slå upp.'; }
        })
        .catch(function () { namn.textContent = 'Ingen kontakt med servern. Försök igen.'; });
    }
    karta.on('click', function (e) { valj(e.latlng, false); });

    // Sökrutan ovanför kartan: träffarna visas i en lista, och en vald träff sätter nålen (eller landet)
    var sok = form.querySelector('[data-platssok]');
    if (!sok) return;
    var text = sok.querySelector('[data-platssok-text]'), lista = form.querySelector('[data-platssok-traffar]');
    function sok_nu() {
      var s = text.value.trim();
      if (s.length < 2) return;
      lista.hidden = false; lista.innerHTML = '<li>Söker …</li>';
      fetch(sok.dataset.platssok + '?q=' + encodeURIComponent(s), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (j) {
          lista.innerHTML = '';
          if (!j.ok) { lista.innerHTML = '<li>' + (j.fel || 'Sökningen gick inte.') + '</li>'; return; }
          if (!j.traffar.length) { lista.innerHTML = '<li>Inga träffar. Prova ett annat namn, eller klicka på kartan.</li>'; return; }
          j.traffar.forEach(function (t) {
            var li = document.createElement('li'), b = document.createElement('button');
            b.type = 'button'; b.className = 'lanklik'; b.textContent = t.namn;
            b.onclick = function () {
              lista.hidden = true;
              valj(L.latLng(t.lat, t.lon), true);
              if (land) karta.setView([t.lat, t.lon], 5);
            };
            li.appendChild(b); lista.appendChild(li);
          });
        })
        .catch(function () { lista.innerHTML = '<li>Ingen kontakt med servern. Försök igen.</li>'; });
    }
    sok.querySelector('[data-platssok-knapp]').addEventListener('click', sok_nu);
    text.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); sok_nu(); } }); // Enter ska söka, inte spara frågan
  });
})();

// Förhandsvisning av tipsets temafärg och logga i Inställningar
(function () {
  var f = document.querySelector('[data-farg]'), box = document.querySelector('[data-forhand]');
  if (!f || !box) return;
  f.addEventListener('input', function () {
    box.querySelectorAll('.topp, .knapp').forEach(function (e) { e.style.background = f.value; });
  });
  var fil = f.form.querySelector('input[name=logga]');
  fil.addEventListener('change', function () {
    if (!fil.files[0]) return;
    var img = box.querySelector('.loggabild');
    if (!img) { img = document.createElement('img'); img.className = 'loggabild'; img.alt = ''; box.querySelector('.logga').prepend(img); }
    img.src = URL.createObjectURL(fil.files[0]);
  });
})();
