/* Veckotipset – deltagarsidor */
(function () {
  'use strict';
  var VT = window.VT || {};
  var KO = 'vt_ko'; // svar som väntar på täckning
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
  window.VT_namnlos_karta = namnlos_karta; // används även av quizspelet längre ner i filen

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function lagrat(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function spara(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  function post(url, data) {
    var h = {'Content-Type': 'application/json', 'X-CSRF': VT.csrf};
    var n = lagrat('vt_nyckel');
    if (n) h['X-VT-Nyckel'] = n; // reservkopia om kakan försvunnit
    return fetch(VT.bas + url, {method: 'POST', headers: h, body: JSON.stringify(data), credentials: 'same-origin'})
      .then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
  }

  // ---------------------------------------------------------------- kö för svar utan täckning
  function ko() { try { return JSON.parse(lagrat(KO) || '[]'); } catch (e) { return []; } }
  function satt_ko(k) { spara(KO, JSON.stringify(k)); }
  function skicka_ko() {
    var k = ko();
    if (!k.length || !navigator.onLine) return;
    var forsta = k[0];
    post('/api/svar', forsta).then(function (j) {
      // Bort ur kön om servern tagit emot svaret, eller om det aldrig kan tas emot (t.ex. rundan stängd)
      if (j.ok || (j._status >= 400 && j._status < 500 && j._status !== 401)) {
        satt_ko(ko().slice(1));
        visa_ko();
        if (ko().length) skicka_ko();
      }
    }).catch(function () {});
  }
  // Liten ruta längst ner så länge svar väntar på täckning
  function visa_ko() {
    var n = ko().length, el = $('.kobanner');
    if (!n) { if (el) el.remove(); return; }
    if (!el) { el = document.createElement('div'); el.className = 'kobanner'; el.setAttribute('role', 'status'); document.body.appendChild(el); }
    el.textContent = (n === 1 ? '1 svar väntar' : n + ' svar väntar') + ' på täckning och skickas automatiskt'
      + (navigator.onLine ? ' …' : ' när du har nät igen.');
  }
  window.addEventListener('online', function () { visa_ko(); skicka_ko(); });
  window.addEventListener('offline', visa_ko);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) skicka_ko(); });
  visa_ko();
  skicka_ko();

  // ---------------------------------------------------------------- GPS
  var position = null, gpsStatus = 'saknas', bevakning = null;
  function starta_gps(visa) {
    if (!navigator.geolocation) { gpsStatus = 'saknas'; if (visa) visa('Telefonen kan inte ge någon position. Svaret räknas ändå.'); return; }
    bevakning = navigator.geolocation.watchPosition(function (p) {
      if (!position || p.coords.accuracy <= position.acc || Date.now() - position.tid > 20000) {
        position = {lat: p.coords.latitude, lon: p.coords.longitude, acc: p.coords.accuracy, tid: Date.now()};
      }
      gpsStatus = 'ok';
      if (visa) visa('Position hittad (±' + Math.round(position.acc) + ' m).');
    }, function (e) {
      gpsStatus = e.code === 1 ? 'nekad' : 'saknas';
      if (visa) visa(e.code === 1 ? 'Positionen är nekad. Svaret räknas, men markeras för kontroll. Tillåt plats för webbläsaren i telefonens inställningar.' : 'Hittar ingen position just nu. Svaret räknas ändå.');
    }, {enableHighAccuracy: true, maximumAge: 10000, timeout: 20000});
  }

  // ---------------------------------------------------------------- karta för geofrågor
  // Nålen sitter fast i mitten (ritas i CSS). Man flyttar och zoomar kartan under den; svaret är kartans mittpunkt.
  // Zoom sker alltid kring mitten, så att nålen inte flyttar sig när man nyper eller dubbeltrycker.
  // maxBounds håller kartan inom jordens nord–sydkant, så att ett snabbt svep inte lämnar en grå yta under nålen.
  function skapa_karta(el, nar_flyttad, nar_laddad) {
    var start = {Sverige: [[62.5, 16.5], 4], Europa: [[52, 12], 3], 'Världen': [[25, 10], 1]}[el.dataset.start] || [[62.5, 16.5], 4];
    var karta = L.map(el, {worldCopyJump: true, touchZoom: 'center', scrollWheelZoom: 'center', doubleClickZoom: 'center',
      minZoom: 1, maxBounds: [[-75, -540], [84, 540]], maxBoundsViscosity: 1.0})
      .setView(start[0], start[1]);
    namnlos_karta(karta, nar_laddad);
    // Svarsknappen aktiveras först när kartan har flyttats, så att ingen råkar svara med startläget
    karta.once('dragstart zoomstart', nar_flyttad);
    karta.punkt = function () { var w = karta.getCenter().wrap(); return w.lat.toFixed(5) + ',' + w.lng.toFixed(5); };
    return karta;
  }

  function nasta_html(j) {
    if (j.klar) return '<p><a class="knapp stor" href="' + VT.bas + '/avslut">Till avslutningen</a></p>';
    if (j.fraga_missade) { // varvets sista lapp är besvarad men några frågor saknas
      var k = j.kvar, lista = k.length > 1 ? k.slice(0, -1).join(', ') + ' och ' + k[k.length - 1] : k[0];
      return '<p><strong>Du missade lapp ' + lista + '.</strong> Vill du svara på ' + (k.length > 1 ? 'dem' : 'den') + ' nu?</p>'
        + '<p><a class="knapp stor" href="' + VT.bas + '/ikapp?svara=1">Ja, svara nu</a></p>'
        + '<p><a class="knapp sekundar" href="' + VT.bas + '/">Nej, jag går tillbaka</a></p>'
        + '<p class="hjalp">Rundan är öppen till fredag kl. 20.00, så du kan skanna ' + (k.length > 1 ? 'lapparna' : 'lappen') + ' senare.</p>'
        + nasta_karta(j, k);
    }
    return (j.kvar && j.kvar.length ? '<p>' + (j.nasta ? '<strong>Nästa: lapp ' + j.nasta + '.</strong>' : 'Gå vidare till nästa lapp.') + ' Kvar: lapp ' + j.kvar.join(', ') + '.</p>'
      : '<p>Gå vidare till nästa lapp.</p>')
      + nasta_karta(j, j.nasta ? [j.nasta] : [])
      + '<button class="knapp stor" data-skanna>Skanna nästa QR-kod</button>';
  }
  /** Kartan till nästa lapp i kvittot. Ritas av VT_rita_nastakartor när texten har lagts in på sidan. Bara siffror i attributet. */
  function nasta_karta(j, gula) {
    if (!document.getElementById('lappkartdata') || !j.kvar || !j.kvar.length) return '';
    return "<div class=\"karta nastakarta\" data-nastakarta='" + JSON.stringify({kvar: j.kvar, gula: gula}) + "'></div>"
      + '<p class="hjalp" data-kartstatus aria-live="polite"></p>';
  }
  /** Ritar kartan i kvittot och rullar så att kvittot syns från början. */
  function visa_nastakarta(kvitto) {
    if (!$('[data-nastakarta]', kvitto)) return;
    window.VT_rita_nastakartor();
    kvitto.scrollIntoView({behavior: 'smooth', block: 'start'});
  }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }

  // ---------------------------------------------------------------- frågesidan
  // 1. Bild, musik och karta laddas i bakgrunden. 2. "Visa frågan" blir klickbar när allt är inläst.
  // 3. Klicket hämtar frågan och alternativen från servern och startar klockan där (30 s, musik 60 s, barn ingen gräns).
  // Har den vuxne ett barn med sig finns en andra fråga på sidan (data-medfoljande). Den laddas i bakgrunden och
  // visas när den vuxnes svar är skickat. data-ikapp = missade frågor efter rundan (egna eller barnets), en i taget.
  $$('[data-lappfraga]').forEach(fragesida);

  /** Barnfrågan som väntar på sidan visas. Returnerar barnets namn i genitiv, eller null om det inte finns någon. */
  function barnets_tur() {
    var b = $('[data-lappfraga].vantar');
    if (!b) return null;
    b.classList.remove('vantar');
    b.classList.add('kort');
    // Den vuxnes fråga och alternativ ska inte synas medan barnet svarar: kvar blir bara kvittot
    var v = $('[data-lappfraga]:not([data-medfoljande])');
    if (v) $$('[data-fragedel], [data-startruta], .etikett, .gps', v).forEach(function (e) { e.hidden = true; });
    setTimeout(function () { b.scrollIntoView({behavior: 'smooth', block: 'start'}); }, 1200);
    return b.dataset.tur;
  }

  function fragesida(fraga) {
    var utslag = fraga.hasAttribute('data-utslag');
    var barnfraga = fraga.hasAttribute('data-barn');
    var medfoljande = fraga.hasAttribute('data-medfoljande'); // barn på den vuxnes telefon
    var ikapp = fraga.hasAttribute('data-ikapp');
    var ikappUrl = VT.bas + '/ikapp' + (medfoljande ? '' : '?svara=1'); // nästa missade fråga
    var gpsRad = $('[data-gps]', fraga);
    // Barn delar ingen position: GPS startas aldrig för barnens frågor
    if (utslag) gpsStatus = 'utslag';
    else if (!barnfraga && !ikapp) starta_gps(function (t) { if (gpsRad) gpsRad.textContent = t; });
    function grunddata() {
      var d = {kod: fraga.dataset.kod, fraga: +fraga.dataset.fraga, saknad: +fraga.dataset.saknad || 0};
      if (fraga.hasAttribute('data-missad')) d.missad = 1; // gick förbi lappen, den var inte borta
      if (medfoljande) d.barn = 1;
      if (ikapp) d.ikapp = 1;
      return d;
    }

    var del = $('[data-fragedel]', fraga), startruta = $('[data-startruta]', fraga);
    var visaKnapp = $('[data-visa]', fraga), laddstatus = $('[data-laddstatus]', fraga);
    var kvitto = $('.kvitto', fraga), skickaRuta = $('.skicka', fraga);
    var valt = null, visadVid = null, slutVid = null, klocka = null, last = false, karta = null;

    // --- förladdning
    var vantar = 0, laddat = false, trasig = false, kartElement = $('#karta', del);
    function en_klar() { vantar--; if (vantar <= 0) redo(trasig); }
    function redo(ofullstandig) {
      if (laddat) return;
      laddat = true;
      visaKnapp.disabled = false;
      visaKnapp.textContent = 'Visa frågan';
      laddstatus.textContent = ofullstandig ? 'En del bilder eller musik laddades inte helt, men du kan visa frågan ändå.' : '';
      // Missade barnfrågor har ingen tidsgräns och kommer efter varandra: visa direkt när allt är inläst
      if (ikapp && barnfraga) setTimeout(function () { visaKnapp.click(); }, 0);
    }
    $$('[data-ladda]', del).forEach(function (el) {
      if (el.id === 'karta') return;
      if (el.dataset.klar) { if (el.dataset.klar === 'fel') trasig = true; return; }
      vantar++;
      var lyssna = function (e) {
        el.removeEventListener('load', lyssna); el.removeEventListener('error', lyssna);
        if (e.type === 'error') trasig = true;
        en_klar();
      };
      el.addEventListener('load', lyssna);
      el.addEventListener('error', lyssna);
    });
    if (kartElement && window.L) {
      vantar++;
      karta = skapa_karta(kartElement, function () { $('[data-geo-svar]', del).disabled = last; }, en_klar);
    }
    if (vantar === 0) redo(trasig);
    else laddstatus.textContent = 'Laddar bild, musik och karta …';
    setTimeout(function () { redo(true); }, 20000); // vänta aldrig mer än 20 s

    // --- visa frågan
    visaKnapp.addEventListener('click', function () {
      // Barnets fråga visas: göm den vuxnes del helt
      if (medfoljande) { var v = $('[data-lappfraga]:not([data-medfoljande])'); if (v) v.hidden = true; }
      visaKnapp.disabled = true;
      visaKnapp.textContent = 'Hämtar frågan …';
      laddstatus.textContent = '';
      var data = utslag ? {utslag: true} : grunddata();
      post('/api/visa', data).then(function (j) {
        if (!j.ok) {
          startruta.hidden = true;
          kvitto.hidden = false;
          kvitto.classList.add('slut');
          kvitto.innerHTML = '<p class="felmeddelande">' + esc(j.fel || 'Något gick fel.') + '</p>'
            + (j.kod === 'besvarad' ? (utslag ? '<p><a class="knapp stor" href="' + VT.bas + '/avslut">Vidare</a></p>'
              : ikapp ? '<p><a class="knapp stor" href="' + ikappUrl + '">Fortsätt</a></p>' : nasta_html(j)) : '')
            + (j.kod === 'inloggning' ? '<p><a href="' + VT.bas + '/logga-in">Logga in med e-post</a></p>' : '');
          return;
        }
        visa(j);
      }).catch(function () {
        // Frågan kräver nät: utan svar från servern har klockan inte startat
        visaKnapp.disabled = false;
        visaKnapp.textContent = 'Visa frågan';
        laddstatus.innerHTML = '<span class="felmeddelande">Ingen kontakt med servern. Frågan kan bara visas när du har täckning – försök igen.</span>';
      });
    });

    function visa(j) {
      var f = j.fraga;
      if (f.intro) { var intro = $('[data-intro]', del); intro.innerHTML = esc(f.intro).replace(/\n/g, '<br>'); intro.hidden = false; }
      $('[data-fragetext]', del).innerHTML = esc(f.fraga).replace(/\n/g, '<br>');
      var altRuta = $('[data-alternativ]', del);
      if (altRuta) {
        altRuta.innerHTML = f.alt.map(function (a) {
          var inne = a.bild ? '<img src="' + esc(a.bild) + '" alt="">' : esc(a.text);
          return '<button class="alt" data-svar="' + esc(a.k) + '"><span class="tecken">' + esc(a.k) + '</span><span class="text">' + inne + '</span></button>';
        }).join('');
        $$('[data-svar]', altRuta).forEach(function (b) {
          b.addEventListener('click', function () {
            if (last) return;
            $$('[data-svar]', altRuta).forEach(function (x) { x.classList.remove('valt'); });
            b.classList.add('valt');
            valt = b.getAttribute('data-svar');
            skickaRuta.hidden = false;
            skickaRuta.scrollIntoView({behavior: 'smooth', block: 'nearest'});
          });
        });
      }
      startruta.hidden = true;
      del.classList.remove('forladdar');
      del.removeAttribute('aria-hidden');
      if (karta) karta.invalidateSize();
      var forflutet = j.grans === null ? 0 : j.grans - j.kvar;
      visadVid = Date.now() - forflutet * 1000;
      if (j.grans !== null) starta_klocka(j.grans, j.kvar);
      var forsta = $('.alt, [data-geo-svar], [data-talform] input', del);
      if (forsta && forsta.tagName === 'INPUT') forsta.focus();
      fraga.scrollIntoView({behavior: 'smooth', block: 'start'});
    }

    // --- nedräkning
    function starta_klocka(grans, kvar) {
      var ruta = $('[data-nedrakning]', del), stapel = $('.stapel span', ruta), sek = $('[data-sek]', ruta);
      slutVid = Date.now() + kvar * 1000;
      function tick() {
        var ms = Math.max(0, slutVid - Date.now());
        stapel.style.transform = 'scaleX(' + (ms / (grans * 1000)) + ')';
        sek.textContent = Math.ceil(ms / 1000);
        ruta.classList.toggle('snart', ms <= 10000 && ms > 5000);
        ruta.classList.toggle('kritisk', ms <= 5000);
        if (ms <= 0) { clearInterval(klocka); tiden_ute(); }
      }
      tick();
      klocka = setInterval(tick, 100);
    }

    function tiden_ute() {
      if (fraga.dataset.skickat) return;
      // Hann man välja ett alternativ (eller flytta kartan) skickas det valet; annars är frågan låst och räknas som fel
      if (karta && !$('[data-geo-svar]', del).disabled) valt = karta.punkt();
      if (utslag) { var t = $('[data-talform] input', del); if (t && t.value.trim()) valt = t.value.trim(); }
      if (valt) { skicka(); return; }
      las_fragan();
      kvitto.hidden = false;
      kvitto.classList.add('slut');
      var tur = barnets_tur();
      kvitto.innerHTML = '<h2>⏱ Tiden är ute</h2><p>Frågan räknas som besvarad med fel svar.</p>'
        + (tur ? '<p>Nu är det <strong>' + esc(tur) + '</strong> tur – barnfrågan finns här nedanför.</p>'
          : utslag ? '<p><a class="knapp stor" href="' + VT.bas + '/avslut">Vidare</a></p>'
          : '<div data-nasta>' + (ikapp ? '<p>Vänta några sekunder …</p>' : nasta_html({})) + '</div>');
      kvitto.scrollIntoView({behavior: 'smooth', block: 'center'});
      if (!utslag && !tur) {
        // Servern stänger frågan när tiden plus nätmarginalen (5 s) har gått; fråga sedan vilka lappar som är kvar
        setTimeout(function () {
          if (ikapp) { $('[data-nasta]', kvitto).innerHTML = '<p><a class="knapp stor" href="' + ikappUrl + '">Fortsätt</a></p>'; return; }
          post('/api/visa', grunddata()).then(function (j) {
            var n = $('[data-nasta]', kvitto);
            if (n && j.kod === 'besvarad') { n.innerHTML = nasta_html(j); visa_nastakarta(kvitto); }
          }).catch(function () {});
        }, 6500);
      }
    }

    function las_fragan() {
      last = true;
      if (klocka) clearInterval(klocka);
      $$('button, input', del).forEach(function (b) { b.disabled = true; });
      if (karta) { karta.dragging.disable(); karta.touchZoom.disable(); karta.doubleClickZoom.disable(); karta.scrollWheelZoom.disable(); }
      if (skickaRuta) skickaRuta.hidden = true;
    }

    // --- svar
    var geoKnapp = $('[data-geo-svar]', del);
    if (geoKnapp) geoKnapp.addEventListener('click', function () { valt = karta.punkt(); skicka(); });
    var skickaKnapp = $('[data-skicka]', del);
    if (skickaKnapp) skickaKnapp.addEventListener('click', skicka);
    var talform = $('[data-talform]', del);
    if (talform) talform.addEventListener('submit', function (e) {
      e.preventDefault();
      var v = talform.querySelector('input').value.trim();
      if (!/^-?[\d\s]+([.,]\d+)?$/.test(v)) { kvitto.hidden = false; kvitto.innerHTML = '<p class="felmeddelande">Skriv ett tal.</p>'; return; }
      valt = v;
      skicka();
    });

    function skicka() {
      if (!valt || fraga.dataset.skickat) return;
      fraga.dataset.skickat = '1';
      var data = utslag ? {utslag: true, svar: valt} : grunddata();
      if (!utslag) {
        data.svar = valt;
        if (barnfraga) data.gps = 'barn'; // barnets position skickas aldrig
        else if (ikapp) data.gps = 'ikapp'; // besvaras inte vid lappen
        else { data.lat = position && position.lat; data.lon = position && position.lon; data.acc = position && position.acc; data.gps = gpsStatus; }
      }
      data.forflutet = visadVid ? Math.round((Date.now() - visadVid) / 100) / 10 : null;
      las_fragan();
      kvitto.hidden = false;
      kvitto.classList.remove('slut');
      kvitto.innerHTML = '<p>Skickar …</p>';
      kvitto.scrollIntoView({behavior: 'smooth', block: 'center'});
      post('/api/svar', data).then(function (j) {
        if (j.ok && utslag) {
          kvitto.innerHTML = j.tid_slut ? '<h2>⏱ Tiden hann ta slut</h2><p>Svaret kom fram för sent och räknas inte.</p>' : '<h2>✓ Utslagssvaret är skickat!</h2>';
          setTimeout(function () { location.href = VT.bas + '/avslut'; }, 1500);
          return;
        }
        if (j.ok && ikapp) {
          var k = (medfoljande ? j.barn_kvar : j.kvar) || [];
          if (j.tid_slut) kvitto.classList.add('slut');
          kvitto.innerHTML = (j.tid_slut ? '<h2>⏱ Tiden hann ta slut</h2><p>Svaret kom fram för sent och räknas som fel.</p>' : '<h2>✓ Svar registrerat!</h2>') + (k.length
            ? '<p>' + k.length + (k.length === 1 ? ' fråga' : ' frågor') + ' kvar – nästa kommer strax …</p><p><a class="knapp stor" href="' + ikappUrl + '">Nästa fråga</a></p>'
            : '<p>Alla ' + (medfoljande ? esc(fraga.dataset.tur) : 'dina') + ' frågor är besvarade.</p><p><a class="knapp stor" href="' + VT.bas + '/avslut">Till avslutningen</a></p>');
          if (k.length) setTimeout(function () { location.href = ikappUrl; }, 1500);
          return;
        }
        if (j.ok) {
          var html = j.tid_slut ? '<h2>⏱ Tiden hann ta slut</h2><p>Svaret kom fram för sent och räknas som fel.</p>'
            : medfoljande ? '<h2>✓ ' + esc(fraga.dataset.tur) + ' svar är registrerat!</h2>' : '<h2>✓ Svar registrerat!</h2>';
          if (j.tid_slut) kvitto.classList.add('slut');
          html += '<p>' + (medfoljande ? 'Ni har' : 'Du har') + ' svarat på <strong>' + j.antal + ' av ' + j.totalt + '</strong> lappar.</p>';
          var skannad = +fraga.dataset.skannad;
          var tur = medfoljande ? null : barnets_tur();
          if (tur) {
            html += '<p>Nu är det <strong>' + esc(tur) + '</strong> tur – barnfrågan finns här nedanför.</p>';
          } else if (data.saknad && j.kvar.indexOf(skannad) !== -1) {
            // Svaret gällde en saknad lapp: visa direkt frågan för lappen man faktiskt står vid
            html += '<p>Nu kommer frågan för lapp ' + skannad + ' …</p>'
              + '<p><a class="knapp stor" href="' + VT.bas + '/p/' + encodeURIComponent(fraga.dataset.kod) + '">Till lapp ' + skannad + '</a></p>';
            setTimeout(function () { location.href = VT.bas + '/p/' + encodeURIComponent(fraga.dataset.kod); }, 1500);
          } else {
            html += nasta_html(j);
          }
          kvitto.innerHTML = html;
          visa_nastakarta(kvitto);
          if (bevakning !== null) navigator.geolocation.clearWatch(bevakning);
        } else {
          kvitto.innerHTML = '<p class="felmeddelande">' + esc(j.fel || 'Något gick fel.') + '</p>'
            + (j.kod === 'inloggning' ? '<p><a href="' + VT.bas + '/logga-in">Logga in med e-post</a></p>' : '');
          // Går det fortfarande att svara (tiden inte ute)? Lås upp igen.
          if (!slutVid || Date.now() < slutVid) {
            delete fraga.dataset.skickat;
            last = false;
            $$('button, input', del).forEach(function (b) { b.disabled = false; });
            if (karta) { karta.dragging.enable(); karta.touchZoom.enable(); karta.doubleClickZoom.enable(); karta.scrollWheelZoom.enable(); }
            if (skickaRuta && valt && !karta && !talform) skickaRuta.hidden = false;
          }
        }
      }).catch(function () {
        if (utslag) {
          delete fraga.dataset.skickat;
          kvitto.innerHTML = '<p class="felmeddelande">Ingen kontakt med servern. Försök igen.</p>';
          if (!slutVid || Date.now() < slutVid) { last = false; $$('button, input', del).forEach(function (b) { b.disabled = false; }); }
          return;
        }
        // Ingen täckning: spara svaret i telefonen och skicka när nätet kommer tillbaka.
        // 'forflutet' är telefonens egen tidtagning; servern godtar svaret om det gavs i tid och markerar det för kontroll.
        data.koad = true;
        var k = ko(); k.push(data); satt_ko(k); visa_ko();
        var tur = medfoljande ? null : barnets_tur();
        kvitto.innerHTML = '<h2>Svaret är sparat i telefonen</h2><p>Du verkar sakna täckning. Svaret skickas automatiskt när du har nät igen'
          + (tur ? '.</p><p>Nu är det <strong>' + esc(tur) + '</strong> tur – barnfrågan visas när ni har täckning.</p>'
            : ikapp ? '.</p><p><a class="knapp stor" href="' + ikappUrl + '">Nästa fråga</a></p>'
            : ' – gå vidare till nästa lapp.</p><button class="knapp stor" data-skanna>Skanna nästa QR-kod</button>');
      });
    }
  }

  // ---------------------------------------------------------------- facit: kartbild för geografifrågan
  // Grön punkt = rätt plats, grön ring = godkänt avstånd, röd punkt = svaret. Kartan är en bild: den går inte att dra.
  if (window.L) $$('.facitkarta').forEach(function (el) {
    function punkt(t) { if (!t) return null; var p = t.split(','); return [+p[0], +p[1]]; }
    var ratt = punkt(el.dataset.ratt), svar = punkt(el.dataset.svar), radie = +el.dataset.radie || 0;
    var karta = L.map(el, {zoomControl: false, dragging: false, touchZoom: false, scrollWheelZoom: false, doubleClickZoom: false,
      boxZoom: false, keyboard: false, attributionControl: true});
    namnlos_karta(karta);
    var granser = [];
    if (ratt && radie > 0) {
      var omrade = L.latLng(ratt).toBounds(radie * 2000); // ringens ytterkant, utan att kartan behöver ha ritats än
      granser.push(omrade.getNorthWest(), omrade.getSouthEast());
      karta.ringen = L.circle(ratt, {radius: radie * 1000, color: '#2e7d32', weight: 2, fillColor: '#2e7d32', fillOpacity: 0.12});
    }
    if (ratt) {
      L.circleMarker(ratt, {radius: 7, color: '#fff', weight: 2, fillColor: '#2e7d32', fillOpacity: 1}).addTo(karta)
        .bindTooltip(el.dataset.namn || 'Rätt plats', {direction: 'top', offset: [0, -6]});
      granser.push(ratt);
    }
    if (svar) {
      L.circleMarker(svar, {radius: 7, color: '#fff', weight: 2, fillColor: '#d32f2f', fillOpacity: 1}).addTo(karta);
      if (ratt) L.polyline([ratt, svar], {color: '#d32f2f', weight: 1.5, dashArray: '4 4'}).addTo(karta);
      granser.push(svar);
    }
    if (granser.length > 1) karta.fitBounds(granser, {padding: [30, 30], maxZoom: 15});
    else karta.setView(granser[0], 6);
    if (karta.ringen) karta.ringen.addTo(karta);
  });

  // ---------------------------------------------------------------- förhandsvisning i admin (gamla vyn, inget skickas)
  var forhand = $('[data-forhandsvisning]');
  if (forhand) {
    $$('[data-svar]', forhand).forEach(function (b) {
      b.addEventListener('click', function () {
        $$('[data-svar]', forhand).forEach(function (x) { x.classList.remove('valt'); });
        b.classList.add('valt');
      });
    });
    var fk = $('#karta', forhand);
    if (fk && window.L) {
      skapa_karta(fk, function () { $('[data-geo-svar]', forhand).disabled = false; });
      $('[data-geo-svar]', forhand).addEventListener('click', function () { alert('Förhandsvisning – svaret skickas inte.'); });
    }
  }

  // ---------------------------------------------------------------- registrering: etiketter för barn
  var reg = $('[data-registrera]');
  if (reg) {
    var uppdatera = function () {
      var barn = reg.querySelector('input[name=grupp]:checked').value === 'Barn';
      $$('[data-vuxen-etikett]', reg).forEach(function (e) {
        e.textContent = barn && e.dataset.barnEtikett ? e.dataset.barnEtikett : e.dataset.vuxenEtikett;
      });
      // Lördagsmejlet gäller bara vuxna
      $$('[data-bara-vuxen]', reg).forEach(function (e) {
        e.hidden = barn;
        var falt = e.querySelector('input');
        if (barn) falt.checked = false;
      });
      $$('[data-bara-barn]', reg).forEach(function (e) { e.hidden = !barn; });
      reg.querySelector('input[name=epost]').required = !barn;
      medbarn();
    };
    // "Jag har ett barn med mig": visa fältet för barnets namn
    var medbarnRuta = reg.querySelector('input[name=med_barn]'), barnfalt = $('[data-barnfalt]', reg);
    var medbarn = function () {
      if (!medbarnRuta) return;
      var pa = medbarnRuta.checked && !$('[data-medbarn]', reg).hidden;
      barnfalt.hidden = !pa;
      barnfalt.querySelector('input').required = pa;
    };
    if (medbarnRuta) medbarnRuta.addEventListener('change', function () {
      medbarn();
      if (medbarnRuta.checked) barnfalt.querySelector('input').focus();
    });
    $$('input[name=grupp]', reg).forEach(function (r) { r.addEventListener('change', uppdatera); });
    uppdatera();
  }

  // ---------------------------------------------------------------- be om GPS-tillstånd direkt efter registrering
  var tillstand = $('[data-gps-tillstand]');
  if (tillstand) {
    tillstand.addEventListener('click', function () {
      var status = $('[data-gps-status]');
      var vidare = function () { location.href = tillstand.dataset.vidare; };
      if (!navigator.geolocation) return vidare();
      status.textContent = 'Väntar på telefonen …';
      navigator.geolocation.getCurrentPosition(vidare, function (e) {
        status.textContent = e.code === 1 ? 'Positionen nekades. Du kan ändå svara, men svaren markeras för kontroll.' : 'Ingen position just nu – vi försöker igen vid frågan.';
        setTimeout(vidare, 2500);
      }, {enableHighAccuracy: true, timeout: 15000});
    });
  }

  // ---------------------------------------------------------------- selfie: förminska i telefonen och skicka
  var bildForm = $('[data-bild]');
  if (bildForm) {
    var forhand = bildForm.querySelector('.forhandsvisning');
    var knapp = bildForm.querySelector('button');
    var samtycke = bildForm.querySelector('input[name=samtycke]');
    var status = $('[data-bild-status]', bildForm);
    var blob = null;
    var kontroll = function () { knapp.disabled = !(blob && samtycke.checked); };
    samtycke.addEventListener('change', kontroll);
    // Två fält: "Ta en bild" (öppnar kameran) och "Välj från bilder"
    $$('input[type=file]', bildForm).forEach(function (filfalt) { filfalt.addEventListener('change', function () {
      var f = filfalt.files[0];
      if (!f) return;
      status.textContent = '';
      var img = new Image();
      img.onload = function () {
        var max = 1600, s = Math.min(1, max / Math.max(img.width, img.height));
        var c = document.createElement('canvas');
        c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        c.toBlob(function (b) { blob = b; forhand.src = URL.createObjectURL(b); forhand.hidden = false; kontroll(); }, 'image/jpeg', 0.82);
      };
      img.src = URL.createObjectURL(f);
    }); });
    bildForm.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!blob || !samtycke.checked) return;
      var fd = new FormData();
      fd.append('bild', blob, 'bild.jpg'); fd.append('samtycke', '1'); fd.append('csrf', VT.csrf);
      knapp.disabled = true; status.textContent = 'Skickar …';
      fetch(VT.bas + '/api/bild', {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (j) {
        if (j.ok) {
          bildForm.innerHTML = '<p class="ok">✓ Tack, bilden är skickad.</p>';
        } else {
          status.textContent = j.fel || 'Det gick inte att skicka bilden.';
          knapp.disabled = false;
        }
      }).catch(function () { status.textContent = 'Ingen kontakt med servern. Försök igen.'; knapp.disabled = false; });
    });
  }

  // ---------------------------------------------------------------- inbyggd QR-skanner ("Skanna nästa QR-kod")
  // Skannar i samma webbläsare, så att deltagaren alltid känns igen. Använder webbläsarens BarcodeDetector om den
  // finns (Chrome på Android), annars jsQR (behövs i Safari på iPhone).
  var JSQR = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js';
  function ladda_jsqr() {
    return new Promise(function (ok, fel) {
      if (window.jsQR) return ok();
      var s = document.createElement('script');
      s.src = JSQR; s.onload = ok; s.onerror = fel;
      document.head.appendChild(s);
    });
  }
  function lapp_adress(text) {
    try {
      var u = new URL(text);
      // Lapparnas adress är /<tips>/p/<kod> (sedan 2026-12-17); äldre lappar har /p/<kod>.
      // Quizens QR-kod är /<tips>/q/<kod> (2026-12-18).
      if (u.host === location.host && (/^(\/[a-z0-9-]+)*\/p\/[A-Za-z0-9]{4,16}$/.test(u.pathname)
          || /^(\/[a-z0-9-]+)*\/q\/[a-z0-9]{6,12}\/?$/.test(u.pathname))) return u.href;
    } catch (e) {}
    return null;
  }
  function oppna_skanner() {
    var ruta = document.createElement('div');
    ruta.className = 'skanner';
    ruta.innerHTML = '<video playsinline muted></video><div class="sikte"></div>'
      + '<p class="skannertext">Rikta kameran mot QR-koden</p>'
      + '<button class="knapp sekundar">Avbryt</button>';
    document.body.appendChild(ruta);
    var video = ruta.querySelector('video'), text = ruta.querySelector('.skannertext');
    var strom = null, klar = false;
    function stang() {
      klar = true;
      if (strom) strom.getTracks().forEach(function (t) { t.stop(); });
      ruta.remove();
    }
    ruta.querySelector('button').addEventListener('click', stang);
    function traff(varde) {
      var adress = lapp_adress(varde);
      if (adress) {
        if (navigator.vibrate) { try { navigator.vibrate(60); } catch (e) {} }
        text.textContent = /\/q\//.test(adress) ? 'Hittad! Öppnar quizet …' : 'Hittad! Öppnar frågan …'; stang(); location.href = adress; return true;
      }
      text.textContent = 'Det där är ingen QR-kod från tipspromenaden eller ett quiz. Försök igen.';
      return false;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      text.textContent = 'Kameran går inte att använda här. Skanna lappen med telefonens kamera-app i stället.';
      return;
    }
    navigator.mediaDevices.getUserMedia({video: {facingMode: 'environment'}, audio: false}).then(function (s) {
      strom = s; video.srcObject = s; return video.play();
    }).then(function () {
      // Ficklampa (Android/Chrome) – lapparna sitter ofta i mörker på vinterkvällar
      var spar = strom && strom.getVideoTracks()[0];
      var kan = spar && spar.getCapabilities ? spar.getCapabilities() : {};
      if (kan && kan.torch) {
        var lampa = document.createElement('button'), tand = false;
        lampa.className = 'knapp sekundar lampa'; lampa.type = 'button'; lampa.textContent = '🔦 Ficklampa';
        lampa.addEventListener('click', function () {
          tand = !tand;
          spar.applyConstraints({advanced: [{torch: tand}]}).catch(function () { tand = false; });
          lampa.textContent = tand ? '🔦 Släck' : '🔦 Ficklampa';
        });
        ruta.appendChild(lampa);
      }
      var detektor = null;
      if ('BarcodeDetector' in window) {
        try { detektor = new window.BarcodeDetector({formats: ['qr_code']}); } catch (e) { detektor = null; }
      }
      var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', {willReadFrequently: true});
      function loop() {
        if (klar) return;
        if (video.readyState < 2) { requestAnimationFrame(loop); return; }
        if (detektor) {
          detektor.detect(video).then(function (koder) {
            if (koder.length && traff(koder[0].rawValue)) return;
            setTimeout(loop, 150);
          }).catch(function () { detektor = null; setTimeout(loop, 150); });
          return;
        }
        var w = video.videoWidth, h = video.videoHeight, s = Math.min(1, 640 / Math.max(w, h));
        canvas.width = Math.round(w * s); canvas.height = Math.round(h * s);
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        var bild = ctx.getImageData(0, 0, canvas.width, canvas.height);
        var kod = window.jsQR && window.jsQR(bild.data, bild.width, bild.height, {inversionAttempts: 'dontInvert'});
        if (kod && traff(kod.data)) return;
        setTimeout(loop, 150);
      }
      (('BarcodeDetector' in window) ? Promise.resolve() : ladda_jsqr()).then(loop).catch(function () {
        text.textContent = 'Skannern kunde inte laddas. Skanna lappen med telefonens kamera-app i stället.';
      });
    }).catch(function () {
      text.textContent = 'Kameran är inte tillåten. Tillåt kameran för webbläsaren, eller skanna med telefonens kamera-app.';
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-skanna]');
    if (b) { e.preventDefault(); oppna_skanner(); }
  });
  // Utan inbyggd QR-läsare (iPhone): hämta jsQR i förväg när sidan har en skanna-knapp, så att skannern startar direkt
  if (!('BarcodeDetector' in window) && document.querySelector('[data-skanna]')) {
    window.addEventListener('load', function () { setTimeout(function () { ladda_jsqr().catch(function () {}); }, 1500); });
  }
  // Appens genväg "Skanna lapp" (håll inne appikonen): startsidan med ?skanna=1 öppnar skannern direkt
  if (/[?&]skanna=1(&|$)/.test(location.search) && document.querySelector('[data-skanna]')) {
    if (history.replaceState) history.replaceState(null, '', location.pathname);
    oppna_skanner();
  }
})();

// ---------------------------------------------------------------- appen (PWA): service worker och "Installera appen"
(function () {
  'use strict';
  var VT = window.VT || {};
  var rot = (VT.rot || '').replace(/\/$/, '');
  var app = (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
  if (app) document.documentElement.classList.add('app-lage');

  // Appen är Veckotipset och startar på huvudadressen (manifestets start_url). Safari på iPhone kan ändå starta på
  // sidan där man lade till appen – öppnas appen på ett tips startsida, gå till huvudadressen (bara vid appstart).
  // Bara iPhone (navigator.standalone finns bara där): på Android öppnas länkar och QR-koder i appen, t.ex. plakatets
  // kod till /ronneby, och de ska gå till tipset (2027-01-02).
  if (navigator.standalone === true && VT.rot) {
    var startad = false;
    try { startad = sessionStorage.getItem('vt_appstart') === '1'; sessionStorage.setItem('vt_appstart', '1'); } catch (e) { startad = true; }
    var rotvag = new URL(rot + '/', location.href).pathname;
    var tipsstart = location.pathname.indexOf(rotvag) === 0 && /^[a-z0-9-]+\/?$/.test(location.pathname.slice(rotvag.length));
    if (!startad && tipsstart && !/[?&]skanna=1(&|$)/.test(location.search)) {
      location.replace(rot + '/?app=1');
      return;
    }
  }

  if ('serviceWorker' in navigator && location.protocol !== 'file:') {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register(rot + '/sw.js', {scope: rot + '/'}).catch(function () {});
    });
  }

  var kort = document.querySelector('[data-installera]');
  if (!kort || app) return;
  var DOLD = 'vt_installera_dold';
  try {
    var dold = +localStorage.getItem(DOLD) || 0;
    if (Date.now() - dold < 30 * 864e5) return; // "Inte nu" gäller 30 dagar
  } catch (e) {}
  var knapp = kort.querySelector('[data-installera-knapp]');
  var text = kort.querySelector('[data-installera-text]');
  var fraga = null;

  var ua = navigator.userAgent || '';
  var ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  if (ios) {
    // Safari på iPhone har ingen installationsknapp – visa hur man gör
    text.innerHTML = 'Lägg Veckotipset på hemskärmen, så öppnas det som en app med en knapp för att skanna QR-koden på lappar och quiz. '
      + 'Tryck på <strong>Dela</strong> <svg class="delaikon" viewBox="0 0 20 24" aria-label="Dela-ikonen"><path d="M10 1v14M5.5 5.5 10 1l4.5 4.5M6 9H3v13h14V9h-3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> '
      + 'i Safari och välj <strong>Lägg till på hemskärmen</strong>.';
    kort.hidden = false;
  }
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    fraga = e;
    knapp.hidden = false;
    kort.hidden = false;
  });
  knapp.addEventListener('click', function () {
    if (!fraga) return;
    fraga.prompt();
    fraga.userChoice.then(function (val) {
      fraga = null;
      if (val && val.outcome === 'accepted') kort.hidden = true;
    });
  });
  kort.querySelector('[data-installera-dolj]').addEventListener('click', function () {
    try { localStorage.setItem(DOLD, String(Date.now())); } catch (e) {}
    kort.hidden = true;
  });
  window.addEventListener('appinstalled', function () { kort.hidden = true; });
})();

// ---------------------------------------------------------------- huvudadressen: karta med alla startplatser
// Varje tips är en plutt i tipsets färg. Tryck på plutten för namn och en knapp till tipset. Listan under kartan
// visar bara tips utan startplats när kartan har laddats; utan karta (t.ex. ingen täckning) står hela listan kvar.
(function () {
  'use strict';
  var el = document.querySelector('[data-tipskarta]');
  if (!el || !window.L) return;
  var tips = JSON.parse(el.dataset.tipskarta || '[]');
  var karta = L.map(el, {scrollWheelZoom: false, tap: true});
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 18, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'}).addTo(karta);
  var punkter = tips.map(function (t) {
    var ikon = L.divIcon({className: 'plutt' + (t.senast ? ' senast' : ''), iconSize: t.senast ? [30, 30] : [24, 24],
      html: '<span style="background:' + (/^#[0-9a-f]{6}$/i.test(t.farg || '') ? t.farg : '#12416b') + '"></span>'});
    var div = document.createElement('div');
    div.className = 'pluttruta';
    if (t.logga) { var img = document.createElement('img'); img.src = t.logga; img.alt = ''; img.className = 'tipslogga'; div.appendChild(img); }
    var namn = document.createElement('strong'); namn.textContent = t.namn; div.appendChild(namn);
    if (t.ort) { var o = document.createElement('span'); o.textContent = t.ort; div.appendChild(o); }
    var a = document.createElement('a'); a.href = t.url; a.className = 'knapp'; a.textContent = 'Gå till tipset'; div.appendChild(a);
    L.marker([t.lat, t.lng], {icon: ikon, title: t.namn, keyboard: true, zIndexOffset: t.senast ? 1000 : 0}).addTo(karta).bindPopup(div, {minWidth: 180});
    return [t.lat, t.lng];
  });
  if (punkter.length === 1) karta.setView(punkter[0], 11);
  else karta.fitBounds(punkter, {padding: [30, 30], maxZoom: 11});

  // Kartan fungerar: dölj tipsen som redan syns på kartan i listan
  document.querySelectorAll('[data-pa-kartan]').forEach(function (li) { li.hidden = true; });
  var listkort = document.querySelector('[data-tipslistkort][data-bara-reserv]');
  if (listkort) listkort.hidden = true;

  // "Visa var jag är": egen position som en blå prick, och kartan zoomar till de närmaste tipsen
  var knapp = document.querySelector('[data-narmast]');
  if (!knapp || !navigator.geolocation) return;
  knapp.hidden = false;
  var jag = null;
  knapp.addEventListener('click', function () {
    knapp.disabled = true; knapp.textContent = 'Söker …';
    navigator.geolocation.getCurrentPosition(function (pos) {
      var p = [pos.coords.latitude, pos.coords.longitude];
      if (jag) jag.setLatLng(p);
      else jag = L.circleMarker(p, {radius: 8, color: '#fff', weight: 3, fillColor: '#2a7de1', fillOpacity: 1}).addTo(karta).bindTooltip('Du är här');
      var narmast = punkter.slice().sort(function (x, y) { return karta.distance(p, x) - karta.distance(p, y); }).slice(0, 3);
      karta.fitBounds([p].concat(narmast), {padding: [40, 40], maxZoom: 13});
      knapp.disabled = false; knapp.textContent = 'Visa var jag är';
    }, function () {
      knapp.disabled = false; knapp.textContent = 'Positionen gick inte att hämta';
    }, {enableHighAccuracy: false, timeout: 15000, maximumAge: 300000});
  });
})();

// ---------------------------------------------------------------- push-notiser ("Notiser" på startsidan och Mina sidor)
(function () {
  'use strict';
  var VT = window.VT || {};
  var kort = document.querySelector('[data-notiser]');
  if (!kort) return;
  var status = kort.querySelector('[data-notiser-status]');
  var typer = kort.querySelector('[data-notiser-typer]');
  var pa = kort.querySelector('[data-notiser-pa]');
  var av = kort.querySelector('[data-notiser-av]');
  var test = kort.querySelector('[data-notiser-test]');
  var app = (window.matchMedia && matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
  var ua = navigator.userAgent || '';
  var ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var stod = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && !!VT.vapid;
  var SORTER = 'vt_notis_sorter', SYNK = 'vt_notis_synk';

  function lagrat(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function spara(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function valda() { return Array.prototype.filter.call(typer.querySelectorAll('input'), function (i) { return i.checked; }).map(function (i) { return i.value; }); }
  function nyckel(b64) {
    var s = (b64 + '===='.slice((b64.length + 3) % 4 + 1)).replace(/-/g, '+').replace(/_/g, '/');
    var r = atob(s), u = new Uint8Array(r.length);
    for (var i = 0; i < r.length; i++) u[i] = r.charCodeAt(i);
    return u;
  }
  function skicka(data) {
    return fetch(VT.bas + '/api/push', {method: 'POST', credentials: 'same-origin',
      headers: {'Content-Type': 'application/json', 'X-CSRF': VT.csrf}, body: JSON.stringify(data)})
      .then(function (r) { return r.json().catch(function () { return {fel: 'Något gick fel.'}; }); });
  }
  function visa(lage, text) {
    kort.hidden = false;
    status.textContent = text;
    typer.hidden = lage === 'ej';
    pa.hidden = lage !== 'av';
    av.hidden = test.hidden = lage !== 'pa';
  }
  function registrering() { return navigator.serviceWorker.ready; }

  // Sorterna som telefonen senast valde
  var sparade = (lagrat(SORTER) || '').split(',').filter(Boolean);
  if (sparade.length) Array.prototype.forEach.call(typer.querySelectorAll('input'), function (i) { i.checked = sparade.indexOf(i.value) >= 0; });

  if (!stod) {
    if (ios && !app && VT.vapid) visa('ej', 'Vill du få en notis när nya frågor är ute? På iPhone fungerar det när appen Veckotipset ligger på hemskärmen. Lägg till den först och öppna den därifrån.');
    return;
  }
  if (Notification.permission === 'denied') {
    visa('ej', 'Notiser är blockerade för tipset. Du kan tillåta dem i telefonens eller webbläsarens inställningar.');
    return;
  }

  function prenumerera() {
    return registrering().then(function (reg) {
      return reg.pushManager.getSubscription().then(function (sub) {
        return sub || reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: nyckel(VT.vapid)});
      });
    }).then(function (sub) {
      var j = sub.toJSON();
      return skicka({endpoint: j.endpoint, keys: j.keys, sorter: valda()}).then(function (svar) {
        if (!svar.ok) throw new Error(svar.fel || 'Det gick inte att slå på notiserna.');
        spara(SORTER, valda().join(','));
        spara(SYNK, String(Date.now()));
        return sub;
      });
    });
  }

  registrering().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
    if (sub && Notification.permission === 'granted') {
      visa('pa', 'Notiserna är på. Välj vilka du vill ha.');
      // Uppdatera servern en gång per dygn (t.ex. efter inloggning, så att påminnelsen vet vem du är)
      if (Date.now() - (+lagrat(SYNK) || 0) > 864e5) prenumerera().catch(function () {});
    } else {
      visa('av', 'Få en notis i telefonen när veckans nya frågor är ute.');
    }
  }).catch(function () { visa('av', 'Få en notis i telefonen när veckans nya frågor är ute.'); });

  pa.addEventListener('click', function () {
    if (!valda().length) { status.textContent = 'Välj minst en sorts notis.'; return; }
    pa.disabled = true;
    status.textContent = 'Slår på …';
    Promise.resolve(Notification.requestPermission()).then(function (val) {
      if (val !== 'granted') throw new Error(val === 'denied'
        ? 'Notiserna blev blockerade. Du kan tillåta dem i telefonens inställningar.' : 'Notiserna slogs inte på.');
      return prenumerera();
    }).then(function () {
      visa('pa', 'Klart! Du får en notis när nya frågor är ute.');
    }).catch(function (e) {
      status.textContent = (e && e.message) || 'Det gick inte att slå på notiserna.';
    }).then(function () { pa.disabled = false; });
  });

  typer.addEventListener('change', function () {
    if (pa.hidden === false) return; // inte påslaget än: sparas när man trycker "Slå på"
    if (!valda().length) { status.textContent = 'Välj minst en, eller tryck Stäng av.'; return; }
    prenumerera().then(function () { status.textContent = 'Sparat.'; }).catch(function (e) { status.textContent = e.message; });
  });

  av.addEventListener('click', function () {
    av.disabled = true;
    registrering().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
      if (!sub) return null;
      return skicka({avsluta: sub.endpoint}).then(function () { return sub.unsubscribe(); });
    }).then(function () {
      visa('av', 'Notiserna är avstängda.');
    }).catch(function () {
      status.textContent = 'Det gick inte att stänga av. Försök igen.';
    }).then(function () { av.disabled = false; });
  });

  test.addEventListener('click', function () {
    test.disabled = true;
    registrering().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
      if (!sub) throw new Error('Notiserna är inte påslagna.');
      return skicka({test: sub.endpoint});
    }).then(function (svar) {
      status.textContent = svar.ok ? 'Testnotisen är skickad – den kommer om några sekunder.' : (svar.fel || 'Det gick inte att skicka.');
    }).catch(function (e) { status.textContent = e.message; }).then(function () { test.disabled = false; });
  });
})();

// ---------------------------------------------------------------- dela tipset och appikonens siffra
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-dela]');
    if (!b) return;
    e.preventDefault();
    var status = b.parentNode.querySelector('[data-dela-status]');
    var data = {title: b.dataset.delaTitel || document.title, text: b.dataset.delaText || '', url: b.dataset.dela};
    if (navigator.share) {
      navigator.share(data).catch(function () {});
    } else if (navigator.clipboard) {
      navigator.clipboard.writeText(data.url).then(function () {
        if (status) status.textContent = 'Länken är kopierad – klistra in den i ett meddelande.';
      }, function () { if (status) status.textContent = data.url; });
    } else if (status) {
      status.textContent = data.url;
    }
  });

  // Siffran på appikonen = frågor kvar den här veckan (installerad app på Android, iPhone och datorn)
  if (!navigator.setAppBadge) return;
  var kvar = document.querySelector('[data-kvar]');
  var bas = (window.VT && window.VT.bas) ? new URL(window.VT.bas, location.href).pathname.replace(/\/$/, '') : '';
  var vag = location.pathname.replace(/\/$/, '');
  try {
    if (kvar && +kvar.dataset.kvar > 0) navigator.setAppBadge(+kvar.dataset.kvar).catch(function () {});
    else if (kvar || vag === bas || /\/avslut$/.test(vag)) navigator.clearAppBadge().catch(function () {});
  } catch (e) {}
})();

// ---------------------------------------------------------------- egna quiz: frågorna efter varandra
(function () {
  'use strict';
  var VT = window.VT || {};
  var rot = document.querySelector('[data-quiz]');
  function $(s) { return rot.querySelector(s); }
  function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function post(url, data) {
    var h = {'Content-Type': 'application/json', 'X-CSRF': VT.csrf};
    try { var n = localStorage.getItem('vt_nyckel'); if (n) h['X-VT-Nyckel'] = n; } catch (e) {}
    return fetch(VT.bas + url, {method: 'POST', headers: h, body: JSON.stringify(data), credentials: 'same-origin'})
      .then(function (r) { return r.json(); });
  }

  // Topplistan uppdateras var 10:e sekund i telefonen och på storbilden
  document.querySelectorAll('[data-quiz-lista][data-live]').forEach(function (el) {
    setInterval(function () {
      fetch(VT.bas + '/api/quiz/topplista?quiz=' + encodeURIComponent(el.dataset.quizLista), {credentials: 'same-origin', cache: 'no-store'})
        .then(function (r) { return r.json(); }).then(function (j) { if (j.html) el.innerHTML = j.html; }).catch(function () {});
    }, 10000);
  });

  // Bildspel med vinnarbilder (resultatsidan och storbilden). Servern skickar en tom lista tills minst 5 bilder finns.
  document.querySelectorAll('[data-quiz-bildspel]').forEach(function (el) {
    var img = el.querySelector('img'), bilder = [], i = 0;
    function hamta() {
      fetch(VT.bas + '/api/quiz/bilder?quiz=' + encodeURIComponent(el.dataset.quizBildspel), {credentials: 'same-origin', cache: 'no-store'})
        .then(function (r) { return r.json(); }).then(function (j) {
          var forut = bilder.length;
          bilder = j.bilder || [];
          el.hidden = bilder.length === 0;
          if (bilder.length && !forut) visa(); // första gången: visa direkt
        }).catch(function () {});
    }
    function visa() {
      if (!bilder.length) return;
      i = i % bilder.length;
      var b = bilder[i++], ny = new Image();
      ny.onload = function () { img.classList.add('byter'); setTimeout(function () { img.src = b.url; img.classList.remove('byter'); }, 300); };
      ny.src = b.url;
    }
    hamta();
    setInterval(hamta, 30000); // nya och borttagna bilder syns inom en halv minut
    setInterval(visa, 5000);
  });

  // Vinnarbild efter sista frågan
  var vb = document.querySelector('[data-vinnarbild]');
  if (vb) (function () {
    var form = vb.querySelector('[data-vinnarbild-form]'), klar = vb.querySelector('[data-vinnarbild-klar]');
    var forhand = form.querySelector('.forhandsvisning'), knapp = form.querySelector('button[type=submit]');
    var samtycke = form.querySelector('input[name=samtycke]'), status = form.querySelector('[data-bild-status]'), blob = null;
    function kontroll() { knapp.disabled = !(blob && samtycke.checked); }
    function skicka(fd) {
      fd.append('quiz', vb.dataset.vinnarbild); fd.append('csrf', VT.csrf);
      var h = {};
      try { var n = localStorage.getItem('vt_nyckel'); if (n) h['X-VT-Nyckel'] = n; } catch (e) {}
      return fetch(VT.bas + '/api/quiz/bild', {method: 'POST', body: fd, headers: h, credentials: 'same-origin'}).then(function (r) { return r.json(); });
    }
    samtycke.addEventListener('change', kontroll);
    form.querySelectorAll('input[type=file]').forEach(function (falt) { falt.addEventListener('change', function () {
      var f = falt.files[0];
      if (!f) return;
      status.textContent = '';
      var bild = new Image();
      bild.onload = function () {
        var s = Math.min(1, 1600 / Math.max(bild.width, bild.height)), c = document.createElement('canvas');
        c.width = Math.round(bild.width * s); c.height = Math.round(bild.height * s);
        c.getContext('2d').drawImage(bild, 0, 0, c.width, c.height);
        c.toBlob(function (b) { blob = b; forhand.src = URL.createObjectURL(b); forhand.hidden = false; kontroll(); }, 'image/jpeg', 0.85);
      };
      bild.src = URL.createObjectURL(f);
    }); });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!blob || !samtycke.checked) return;
      var fd = new FormData();
      fd.append('bild', blob, 'bild.jpg'); fd.append('samtycke', '1');
      knapp.disabled = true; status.textContent = 'Skickar …';
      skicka(fd).then(function (j) {
        if (!j.ok) { status.textContent = j.fel || 'Det gick inte att skicka bilden.'; knapp.disabled = false; return; }
        vb.querySelector('[data-vinnarbild-egen]').src = j.url;
        form.hidden = true; klar.hidden = false; status.textContent = ''; blob = null; forhand.hidden = true; samtycke.checked = false;
      }).catch(function () { status.textContent = 'Ingen kontakt med servern. Försök igen.'; knapp.disabled = false; });
    });
    vb.querySelector('[data-vinnarbild-byt]').onclick = function () { klar.hidden = true; form.hidden = false; kontroll(); };
    vb.querySelector('[data-vinnarbild-bort]').onclick = function () {
      if (!confirm('Ta bort din bild?')) return;
      var fd = new FormData(); fd.append('ta_bort', '1');
      skicka(fd).then(function (j) { if (j.ok) { klar.hidden = true; form.hidden = false; kontroll(); } });
    };
  })();

  if (!rot) return;
  var kod = rot.dataset.quiz, aktuell = null, klocka = null, karta = null, skickat = false;
  var harVisat = false; // mellansidan "Visa fråga" visas bara före första frågan och före kartfrågan
  var visaKnapp = $('[data-quiz-visa]');

  function fel(t) { $('[data-quiz-info]').innerHTML = '<span class="felmeddelande">' + esc(t) + '</span>'; visaKnapp.disabled = false; visaKnapp.textContent = 'Försök igen'; visaKnapp.onclick = nasta; }

  function nasta() {
    visaKnapp.disabled = true; visaKnapp.textContent = 'Laddar …';
    $('[data-quiz-fraga]').hidden = true; $('[data-quiz-start]').hidden = false; $('[data-quiz-kvitto]').hidden = true;
    post('/api/quiz/nasta', {quiz: kod}).then(function (j) {
      if (j.klar || j.url) { location.href = j.url; return; }
      if (!j.ok) { fel(j.fel || 'Något gick fel.'); return; }
      aktuell = j; skickat = false;
      $('[data-quiz-nr]').textContent = 'Fråga ' + j.nr + ' av ' + j.antal + (j.karta ? ' · kartfråga' : '');
      $('[data-quiz-info]').innerHTML = (j.redan_visad ? '<span class="varning">Du har redan öppnat den här frågan – tiden fortsätter från första gången.</span><br>' : '')
        + (j.karta ? (j.kartsort === 'land' ? '🗺️ <strong>Kartfråga:</strong> dra kartan så att nålen hamnar i rätt land. '
                                            : '🗺️ <strong>Kartfråga:</strong> dra kartan så att nålen pekar på rätt plats. Avståndet avgör vid lika poäng. ') : '')
        + 'Du har <strong>' + j.tid + ' sekunder</strong> när frågan visas.';
      // Bilden laddas innan klockan kan startas
      var img = $('[data-quiz-bild]');
      $('[data-quiz-bildram]').hidden = !j.bild;
      $('[data-quiz-licens]').textContent = j.licens || '';
      function redo(e) {
        visaKnapp.disabled = false; visaKnapp.textContent = 'Visa fråga ' + j.nr; visaKnapp.onclick = visa;
        // Vanlig fråga efter "Nästa fråga": visa direkt när bilden har laddats. Laddades inte bilden visas mellansidan.
        if (harVisat && !j.karta && !j.redan_visad && !(e && e.type === 'error')) visa();
      }
      if (j.bild) { img.onload = redo; img.onerror = redo; img.src = j.bild; } else { img.removeAttribute('src'); redo(); }
    }).catch(function () { fel('Ingen kontakt med servern. Kontrollera täckningen.'); });
  }

  function visa() {
    visaKnapp.disabled = true; harVisat = true;
    post('/api/quiz/visa', {quiz: kod, fraga: aktuell.fraga}).then(function (j) {
      if (!j.ok) { if (j.kod === 'besvarad') { nasta(); return; } fel(j.fel || 'Något gick fel.'); return; }
      $('[data-quiz-start]').hidden = true; $('[data-quiz-fraga]').hidden = false;
      $('[data-quiz-text]').textContent = j.fraga;
      var alt = $('[data-quiz-alt]'), kartdel = $('[data-quiz-karta]');
      alt.innerHTML = ''; kartdel.hidden = !j.karta;
      if (j.karta) {
        var geo = $('[data-quiz-geo]');
        geo.disabled = true;
        $('[data-quiz-kartinfo]').textContent = j.kartsort === 'land' ? 'Dra kartan så att nålen hamnar i rätt land. Zooma med två fingrar.'
                                                                      : 'Dra kartan så att nålen pekar dit du tror. Zooma med två fingrar.';
        if (!karta && window.L) {
          karta = L.map(rot.querySelector('.karta'), {worldCopyJump: true, touchZoom: 'center', scrollWheelZoom: 'center', doubleClickZoom: 'center', minZoom: 1});
          window.VT_namnlos_karta(karta);
        }
        if (karta) {
          // Varje kartfråga börjar från samma vy, och Svara-knappen öppnas först när kartan har flyttats
          if (karta.oppna) karta.off('dragstart zoomstart', karta.oppna);
          las_karta(false);
          karta.setView(j.kartsort === 'land' ? [50, 15] : [62.5, 16.5], j.kartsort === 'land' ? 3 : 4, {animate: false});
          karta.oppna = function () { geo.disabled = false; karta.off('dragstart zoomstart', karta.oppna); };
          karta.on('dragstart zoomstart', karta.oppna);
          setTimeout(function () { karta.invalidateSize(); }, 50);
        }
        geo.onclick = function () { svara(nalens_plats()); };
      } else {
        j.alt.forEach(function (a) {
          var b = document.createElement('button');
          b.className = 'alt'; b.innerHTML = '<span class="tecken">' + esc(a.k) + '</span><span class="text">' + esc(a.text) + '</span>';
          b.onclick = function () { svara(a.k, b); };
          alt.appendChild(b);
        });
      }
      starta_klocka(j.kvar, j.tid);
    }).catch(function () { fel('Ingen kontakt med servern. Försök igen.'); });
  }

  function starta_klocka(kvar, tid) {
    clearInterval(klocka);
    var slut = Date.now() + kvar * 1000, sek = $('[data-sek]'), stapel = rot.querySelector('.nedrakning .stapel span');
    function tick() {
      var s = Math.max(0, Math.ceil((slut - Date.now()) / 1000));
      sek.textContent = s;
      if (stapel) stapel.style.width = (100 * s / tid) + '%';
      var ram = rot.querySelector('.nedrakning');
      ram.classList.toggle('snart', s <= 10 && s > 5); ram.classList.toggle('kritisk', s <= 5);
      if (s <= 0) {
        clearInterval(klocka);
        // Kartfråga: platsen där nålen står när tiden går ut är svaret, om kartan har flyttats (Svara-knappen är då öppen)
        var geo = $('[data-quiz-geo]'), flyttad = aktuell.karta && karta && !geo.disabled;
        if (!skickat) svara(flyttad ? nalens_plats() : '', null, true);
      }
    }
    tick(); klocka = setInterval(tick, 250);
  }

  function nalens_plats() {
    var c = karta.getCenter().wrap();
    return c.lat.toFixed(5) + ',' + c.lng.toFixed(5);
  }

  // Kartan låses när svaret är givet, så att nålen står kvar på den plats som skickades
  function las_karta(last) {
    if (last) karta.stop();
    ['dragging', 'touchZoom', 'doubleClickZoom', 'scrollWheelZoom', 'boxZoom', 'keyboard'].forEach(function (h) {
      if (karta[h]) karta[h][last ? 'disable' : 'enable']();
    });
    if (karta.zoomControl) karta.zoomControl[last ? 'disable' : 'enable']();
  }

  function svara(svar, knapp, tiden_ute) {
    if (skickat) return;
    skickat = true; clearInterval(klocka);
    if (aktuell.karta && karta) las_karta(true);
    rot.querySelectorAll('.alt, [data-quiz-geo]').forEach(function (b) { b.disabled = true; });
    if (knapp) knapp.classList.add('valt');
    var kv = $('[data-quiz-kvitto]');
    kv.hidden = false; kv.innerHTML = '<p>Skickar …</p>';
    var skicka = function (forsok) {
      post('/api/quiz/svar', {quiz: kod, fraga: aktuell.fraga, svar: svar}).then(function (j) {
        if (!j.ok) { kv.innerHTML = '<p class="felmeddelande">' + esc(j.fel || 'Något gick fel.') + '</p>'; return; }
        kv.innerHTML = '<p>' + (j.tid_slut || svar === '' ? '⏱️ Tiden tog slut.' : tiden_ute ? '⏱️ Tiden tog slut. Platsen där nålen stod är ditt svar.' : '✓ Svaret är sparat.') + '</p>'
          + (j.klar ? '<a class="knapp stor" href="' + VT.bas + '/q/' + kod + '/resultat">Se ditt resultat</a>'
                    : '<button class="knapp stor" data-quiz-vidare>Nästa fråga</button>');
        var v = kv.querySelector('[data-quiz-vidare]');
        if (v) v.onclick = nasta;
      }).catch(function () {
        // Ingen täckning: försök igen en stund (svaret räknas om det kommer fram inom tidsgränsen + marginal)
        kv.innerHTML = '<p>Ingen täckning – försöker igen …</p>';
        if (forsok < 10) setTimeout(function () { skicka(forsok + 1); }, 2000);
        else kv.innerHTML = '<p class="felmeddelande">Svaret kom inte fram.</p><button class="knapp stor" data-quiz-vidare>Fortsätt</button>';
        var v = kv.querySelector('[data-quiz-vidare]'); if (v) v.onclick = nasta;
      });
    };
    skicka(0);
  }

  nasta();
})();

/* Kartan över lapparna för deltagare (2026-12-19): stigkarta eller flygfoto, numrerade lappar
   (gröna = besvarade den här veckan) och telefonens egen position via 📍. Samma karta visas efter varje svar
   (2026-12-31), med nästa lapp stor och gul: då anges gula = lappnummer och har = lappen man står vid. */
(function () {
  'use strict';
  var stora = document.getElementById('deltagarkarta');
  if (stora && window.L) rita(stora, JSON.parse(stora.dataset.lappar || '[]'), [], 0, document.getElementById('deltagarkarta-status'), JSON.parse(stora.dataset.spar || '[]'));
  window.VT_rita_nastakartor = function () {
    var data = document.getElementById('lappkartdata');
    if (!data) return;
    var nya = document.querySelectorAll('[data-nastakarta]:not([data-ritad])');
    if (!window.L) { // hämtas fortfarande, eller gick inte att hämta (ingen täckning): då döljs den tomma rutan
      nya.forEach(function (el) { el.hidden = hamtning === 'fel'; });
      return;
    }
    nya.forEach(function (el) {
      el.setAttribute('data-ritad', '');
      var v = JSON.parse(el.dataset.nastakarta);
      var lappar = JSON.parse(data.dataset.lappar).map(function (l) { l.svarad = v.kvar.indexOf(l.nr) === -1; return l; });
      rita(el, lappar, v.gula, +data.dataset.har, el.nextElementSibling, JSON.parse(data.dataset.spar || '[]'));
    });
  };
  var hamtning = '';
  if (document.getElementById('lappkartdata') && !window.L) {
    // Först när sidan är laddad, så att frågan, bilden och musiken går före
    var hamta = function () {
      var css = document.createElement('link'), js = document.createElement('script'), bas = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet';
      css.rel = 'stylesheet'; css.href = bas + '.css'; css.crossOrigin = '';
      js.src = bas + '.js'; js.crossOrigin = '';
      js.onload = function () { window.VT_rita_nastakartor(); };
      js.onerror = function () { hamtning = 'fel'; window.VT_rita_nastakartor(); };
      document.head.appendChild(css); document.head.appendChild(js);
    };
    if (document.readyState === 'complete') hamta(); else window.addEventListener('load', hamta);
  } else window.VT_rita_nastakartor();

  function rita(el, lappar, gula, har, status, spar) { // spar = vägen mellan lapparna, tom om den inte är inspelad
  var karta = L.map(el, {scrollWheelZoom: false, tap: true});
  var osm = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    {maxZoom: 19, attribution: '© OpenStreetMap', referrerPolicy: 'strict-origin-when-cross-origin'});
  var flygfoto = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
    {maxZoom: 19, maxNativeZoom: 18, attribution: 'Flygfoto: Esri, Maxar, Earthstar Geographics'});
  osm.addTo(karta);
  L.control.layers({'Karta': osm, 'Flygfoto': flygfoto}, null, {position: 'topright'}).addTo(karta);
  var granser = spar.slice(), nara = [];
  if (spar.length > 1) L.polyline(spar, {color: '#d81b60', weight: 4, opacity: .7, interactive: false}).addTo(karta);
  lappar.forEach(function (l) {
    var ll = [l.lat, l.lon], gul = gula.indexOf(l.nr) !== -1, st = gul ? 42 : 30;
    granser.push(ll);
    if (gul || (gula.length && l.nr === har)) nara.push(ll);
    L.marker(ll, {keyboard: false, title: 'Lapp ' + l.nr + (l.svarad ? ' (besvarad)' : ''), zIndexOffset: gul ? 1000 : 0,
      icon: L.divIcon({className: 'lappnummer' + (l.svarad ? ' svarad' : '') + (gul ? ' nasta' : ''), html: '<span>' + l.nr + '</span>', iconSize: [st, st], iconAnchor: [st / 2, st / 2]})}).addTo(karta);
  });
  // Lappen man står vid och nästa lapp i bild; annars hela slingan
  // (marginalerna håller lapparna fria från knapparna i kartans hörn)
  if (nara.length) karta.fitBounds(nara, {paddingTopLeft: [65, 45], paddingBottomRight: [70, 45], maxZoom: 17});
  else karta.fitBounds(granser, {padding: [30, 30], maxZoom: 17});

  var jag = null, jagCirkel = null, bevakning = null, folj = false;
  function startaPosition(centrera) {
    if (!navigator.geolocation) { status.textContent = 'Telefonen kan inte ge någon position.'; return; }
    folj = centrera;
    if (bevakning !== null) { if (jag && centrera) karta.setView(jag.getLatLng(), Math.max(karta.getZoom(), 17)); return; }
    bevakning = navigator.geolocation.watchPosition(function (p) {
      var ll = [p.coords.latitude, p.coords.longitude], acc = p.coords.accuracy;
      status.textContent = '';
      if (!jag) {
        jagCirkel = L.circle(ll, {radius: acc, color: '#1a73e8', weight: 1, fillOpacity: 0.12, interactive: false}).addTo(karta);
        jag = L.circleMarker(ll, {radius: 8, color: '#fff', weight: 3, fillColor: '#1a73e8', fillOpacity: 1, interactive: false}).addTo(karta);
      } else { jag.setLatLng(ll); jagCirkel.setLatLng(ll).setRadius(acc); }
      if (folj) { karta.setView(ll, Math.max(karta.getZoom(), 17)); folj = false; }
    }, function () {
      bevakning = null; status.textContent = 'Kunde inte hämta din position. Tillåt plats för webbläsaren.';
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
  if (navigator.permissions && navigator.permissions.query) {
    navigator.permissions.query({name: 'geolocation'}).then(function (r) { if (r.state === 'granted') startaPosition(false); }).catch(function () {});
  }
  }
})();
