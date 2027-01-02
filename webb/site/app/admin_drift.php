<?php
declare(strict_types=1);

// ================================================================== lappar
function ny_lappkod(): string
{
    $tecken = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // utan förväxlingsbara tecken
    do {
        $k = '';
        for ($i = 0; $i < 7; $i++) {
            $k .= $tecken[random_int(0, strlen($tecken) - 1)];
        }
    } while (varde('SELECT COUNT(*) FROM lappar WHERE kod = ?', [$k]));
    return $k;
}

function admin_lappar(): void
{
    krav_admin();
    $s = slinga();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $id = (int)post('id');
        $lapp = $id ? rad('SELECT * FROM lappar WHERE id = ? AND slinga_id = ? AND aktiv = 1', [$id, $s['id']]) : null;
        switch (post('atgard')) {
            case 'skapa':
                for ($nr = 1; $nr <= 13; $nr++) {
                    if (!varde('SELECT COUNT(*) FROM lappar WHERE slinga_id = ? AND nr = ? AND aktiv = 1', [$s['id'], $nr])) {
                        q('INSERT INTO lappar (slinga_id, nr, kod, skapad) VALUES (?, ?, ?, ?)', [$s['id'], $nr, ny_lappkod(), nu_sql()]);
                    }
                }
                flash('Lapparna är skapade.');
                break;
            case 'position':
                if ($lapp && is_numeric(post('lat')) && is_numeric(post('lon'))) {
                    q('UPDATE lappar SET lat = ?, lon = ? WHERE id = ?', [(float)post('lat'), (float)post('lon'), $lapp['id']]);
                    if (!empty($_SERVER['HTTP_X_CSRF'])) {
                        json_svar(['ok' => true]);
                    }
                    flash("Positionen för lapp {$lapp['nr']} är sparad.");
                }
                break;
            case 'ta_bort_spar':
                q('DELETE FROM slinga_spar WHERE slinga_id = ?', [$s['id']]);
                flash('Rundans linje är borttagen från kartorna. Lapparna sitter kvar.');
                break;
            case 'radie':
                if ($lapp) {
                    q('UPDATE lappar SET radie_m = ? WHERE id = ?', [max(10, min(1000, (int)post('radie'))), $lapp['id']]);
                    flash("Radien för lapp {$lapp['nr']} är sparad.");
                }
                break;
            case 'byt_kod':
                if ($lapp) {
                    q('UPDATE lappar SET aktiv = 0 WHERE id = ?', [$lapp['id']]);
                    q('INSERT INTO lappar (slinga_id, nr, kod, lat, lon, radie_m, skapad) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$s['id'], $lapp['nr'], ny_lappkod(), $lapp['lat'], $lapp['lon'], $lapp['radie_m'], nu_sql()]);
                    flash("Lapp {$lapp['nr']} har fått en ny kod. Den gamla slutar fungera – skriv ut och sätt upp den nya.");
                }
                break;
        }
        till('/admin/lappar');
    }
    $lappar = rader('SELECT * FROM lappar WHERE slinga_id = ? AND aktiv = 1 ORDER BY nr', [$s['id']]);
    admin_start('Lappar', ['karta' => true]);
    echo '<section class="kort"><h1>Lappar</h1>';
    if (count($lappar) < 13) {
        echo '<form method="post">' . csrf_falt() . '<input type="hidden" name="atgard" value="skapa"><button class="knapp">Skapa ' . (13 - count($lappar)) . ' lappar som saknas</button></form>';
    }
    if ($lappar) {
        echo '<p><a class="knapp stor" href="' . url('/admin/lappar/uppsattning') . '" data-uppsattning-lank="' . (int)$s['id'] . '">Börja uppsättningen av lappar</a></p>'
            . '<p class="hjalp">Gör det med telefonen när du går ut och sätter upp lapparna. Platserna sparas och vägen du går ritas på kartan.</p>';
    }
    echo '<p><a class="knapp sekundar" href="' . url('/admin/lappar/skriv-ut') . '" target="_blank">Skriv ut QR-lappar</a></p>'
        . '<div class="varning">Lapparnas adress är <strong>' . h(url('/p/')) . '…</strong>. '
        . 'Tryck inte lapparna på riktigt förrän den slutliga domänen är bestämd – adressen på lappen kan inte ändras i efterhand.</div>'
        . '<p class="hjalp">Stå vid lappen med telefonen och tryck "Placera här" för att spara lappens position. '
        . 'Du kan också dra en prick på kartan – positionen sparas när du släpper den. Tryck på 📍 för att se var du själv är.</p>';
    $pa_kartan = array_values(array_map(fn($l) => ['id' => (int)$l['id'], 'nr' => (int)$l['nr'], 'lat' => (float)$l['lat'], 'lon' => (float)$l['lon'], 'radie' => (int)$l['radie_m']],
        array_filter($lappar, fn($l) => $l['lat'] !== null)));
    if ($pa_kartan) {
        echo '<div id="lappkarta" class="karta stor" data-lappar="' . h(json_encode($pa_kartan)) . '" data-spar="' . h(json_encode(slingans_spar((int)$s['id']))) . '"></div>'
            . '<p class="hjalp" id="lappkarta-status" aria-live="polite"></p>';
        if ($spar = rad('SELECT langd_m, sparad FROM slinga_spar WHERE slinga_id = ?', [$s['id']])) {
            echo '<form method="post" onsubmit="return confirm(\'Ta bort rundans linje från kartorna? Lapparna sitter kvar.\')">' . csrf_falt()
                . '<input type="hidden" name="atgard" value="ta_bort_spar"><p class="hjalp">Rundans väg är ' . h(langd_text((int)$spar['langd_m'])) . ', sparad ' . h($spar['sparad'])
                . '. Linjen syns också på deltagarnas kartor. <button class="knapp liten sekundar">Ta bort linjen</button></p></form>';
        }
    }
    echo '<table class="tabell"><tr><th>Lapp</th><th>Adress</th><th>Position</th><th>Radie</th><th></th></tr>';
    foreach ($lappar as $l) {
        echo '<tr><td><strong>' . (int)$l['nr'] . '</strong></td><td><code>/p/' . h($l['kod']) . '</code></td><td>'
            . '<span data-lappos="' . (int)$l['id'] . '">' . ($l['lat'] !== null ? h(sprintf('%.5f, %.5f', $l['lat'], $l['lon'])) : '<em>saknas</em>') . '</span>'
            . ' <button class="knapp liten" data-placera="' . (int)$l['id'] . '">Placera här</button></td>'
            . '<td><form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="radie"><input type="hidden" name="id" value="' . (int)$l['id'] . '">'
            . '<input name="radie" value="' . (int)$l['radie_m'] . '" size="4" inputmode="numeric"> m <button class="knapp liten">Spara</button></form></td>'
            . '<td><form method="post" class="inline" onsubmit="return confirm(\'Den gamla QR-koden slutar fungera. Fortsätta?\')">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="byt_kod"><input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="knapp liten sekundar">Byt kod</button></form></td></tr>';
    }
    echo '</table></section>';
    sida_slut();
}

/** "850 m" eller "2,5 km". */
function langd_text(int $meter): string
{
    return $meter < 1000 ? round($meter / 10) * 10 . ' m' : number_format($meter / 1000, 1, ',', '') . ' km';
}

/** Tar bort punkter som ligger närmare än $tolerans meter från den raka linjen mellan grannarna (Douglas–Peucker). */
function forenkla_spar(array $p, float $tolerans = 3.0): array
{
    $n = count($p);
    if ($n < 3) {
        return $p;
    }
    $kx = 111320 * cos(deg2rad($p[0][0]));
    $xy = array_map(fn($q) => [$q[1] * $kx, $q[0] * 111320], $p); // meter, räcker för en promenad
    $behall = [0 => true, $n - 1 => true];
    $stack = [[0, $n - 1]];
    while ($stack) {
        [$a, $b] = array_pop($stack);
        [$dx, $dy] = [$xy[$b][0] - $xy[$a][0], $xy[$b][1] - $xy[$a][1]];
        $l2 = $dx * $dx + $dy * $dy;
        [$max, $langst] = [$tolerans, null];
        for ($i = $a + 1; $i < $b; $i++) {
            [$px, $py] = [$xy[$i][0] - $xy[$a][0], $xy[$i][1] - $xy[$a][1]];
            $t = $l2 > 0 ? max(0, min(1, ($px * $dx + $py * $dy) / $l2)) : 0;
            $d = hypot($px - $t * $dx, $py - $t * $dy);
            if ($d > $max) {
                [$max, $langst] = [$d, $i];
            }
        }
        if ($langst !== null) {
            $behall[$langst] = true;
            array_push($stack, [$a, $langst], [$langst, $b]);
        }
    }
    ksort($behall);
    return array_map(fn($i) => $p[$i], array_keys($behall));
}

/** Gå rundan med telefonen och sätt ut lapparna en i taget (assets/uppsattning.js). Inget sparas här förrän admin trycker på Spara. */
function admin_uppsattning(): void
{
    krav_admin();
    $s = slinga();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        spara_uppsattning($s, json_decode((string)($_POST['data'] ?? ''), true) ?: []);
    }
    if (isset($_GET['puls'])) {
        json_svar(['ok' => true, 'csrf' => csrf()]);
    }
    $lappar = rader('SELECT nr, lat, lon FROM lappar WHERE slinga_id = ? AND aktiv = 1 ORDER BY nr', [$s['id']]);
    if (!$lappar) {
        flash('Skapa lapparna först.');
        till('/admin/lappar');
    }
    $data = ['slinga' => (int)$s['id'], 'nr' => array_map(fn($l) => (int)$l['nr'], $lappar),
        'gamla' => array_values(array_map(fn($l) => ['nr' => (int)$l['nr'], 'lat' => (float)$l['lat'], 'lon' => (float)$l['lon']],
            array_filter($lappar, fn($l) => $l['lat'] !== null)))];
    $langd = trim((string)($s['langd'] ?? ''));
    admin_start('Sätt upp lappar', ['karta' => true]);
    echo '<section class="kort" id="uppsattning" data-uppsattning="' . h(json_encode($data)) . '"><h1>Sätt upp lappar</h1>'
        . '<p class="hjalp" data-intro>Sätt upp lappen, stå kvar vid den och tryck på knappen. Vägen du går till nästa lapp spåras. '
        . 'Inget ändras för deltagarna förrän du sparar.' . ($data['gamla'] ? ' Grå siffror är platserna som gäller i dag.' : '') . '</p>'
        . '<p class="status" data-status aria-live="polite"></p>'
        . '<button type="button" class="knapp stor" data-satt></button>'
        . '<p><strong data-antal></strong></p><p class="hjalp" data-gps>Söker GPS …</p><p class="hjalp" data-skarm></p>'
        . '<div class="karta" data-karta></div>'
        . '<div data-klart hidden><h2>Rundan är <span data-langd></span></h2>'
        . '<label class="kryss"><input type="checkbox" data-anvand-langd' . ($langd === '' ? ' checked' : '') . '><span>Visa längden för deltagarna'
        . ($langd !== '' ? ' (ersätter "' . h($langd) . '")' : '') . '</span></label>'
        . '<button type="button" class="knapp stor" data-spara>Spara rundan</button>'
        . '<p><button type="button" class="knapp liten sekundar" data-fortsatt>Fortsätt gå</button></p></div>'
        . '<div class="rad"><button type="button" class="knapp liten sekundar" data-avsluta></button>'
        . '<button type="button" class="knapp liten sekundar" data-angra></button>'
        . '<button type="button" class="knapp liten fara" data-kasta>Kasta uppsättningen</button></div>'
        . '<p><a href="' . url('/admin/lappar') . '">← Lappar</a></p></section>'
        . '<script src="' . h(url('/assets/uppsattning.js?v=' . TILLGANGSVERSION)) . '" defer></script>';
    sida_slut();
}

/** Tar emot {slinga, lappar: [{nr, lat, lon}], spar: [[lat, lon]], langd} och ersätter lapparnas platser och rundans väg. */
function spara_uppsattning(array $s, array $d): never
{
    if ((int)($d['slinga'] ?? 0) !== (int)$s['id']) {
        json_svar(['fel' => 'Du har bytt tips i admin sedan du började. Byt tillbaka och försök igen.'], 409);
    }
    $giltig = fn($lat, $lon) => is_numeric($lat) && is_numeric($lon) && abs((float)$lat) <= 90 && abs((float)$lon) <= 180;
    $platser = [];
    foreach (is_array($d['lappar'] ?? null) ? $d['lappar'] : [] as $l) {
        if (!is_array($l) || !$giltig($l['lat'] ?? null, $l['lon'] ?? null)
            || !($id = (int)varde('SELECT id FROM lappar WHERE slinga_id = ? AND nr = ? AND aktiv = 1', [$s['id'], (int)($l['nr'] ?? 0)]))) {
            json_svar(['fel' => 'Någon av lapparna har ingen giltig plats. Inget är sparat.'], 400);
        }
        $platser[$id] = [(float)$l['lat'], (float)$l['lon']];
    }
    if (!$platser) {
        json_svar(['fel' => 'Ingen lapp är utsatt.'], 400);
    }
    $spar = [];
    foreach (array_slice(is_array($d['spar'] ?? null) ? $d['spar'] : [], 0, 20000) as $p) {
        if (is_array($p) && $giltig($p[0] ?? null, $p[1] ?? null)) {
            $spar[] = [round((float)$p[0], 6), round((float)$p[1], 6)];
        }
    }
    $sist = count($spar) - 1;
    if ($sist > 2 && $spar[0] !== $spar[$sist] && avstand_m(...$spar[0], ...$spar[$sist]) <= 40) {
        $spar[] = $spar[0]; // tillbaka vid starten: slut varvet
    }
    $spar = forenkla_spar($spar);
    $langd = 0.0;
    for ($i = 1; $i < count($spar); $i++) {
        $langd += avstand_m(...$spar[$i - 1], ...$spar[$i]);
    }
    foreach ($platser as $id => [$lat, $lon]) {
        q('UPDATE lappar SET lat = ?, lon = ? WHERE id = ?', [$lat, $lon, $id]);
    }
    q('DELETE FROM slinga_spar WHERE slinga_id = ?', [$s['id']]); // den gamla vägen passar inte de nya platserna
    if (count($spar) > 1) {
        q('INSERT INTO slinga_spar (slinga_id, punkter, langd_m, sparad) VALUES (?, ?, ?, ?)',
            [$s['id'], json_encode($spar), (int)round($langd), nu()->format('Y-m-d')]);
        if (!empty($d['langd'])) {
            q('UPDATE slingor SET langd = ? WHERE id = ?', [langd_text((int)round($langd)), $s['id']]);
        }
    }
    flash('Rundan är sparad: ' . count($platser) . ' lappar' . (count($spar) > 1 ? ' och vägen mellan dem, ' . langd_text((int)round($langd)) : '') . '.');
    json_svar(['ok' => true]);
}

function admin_skriv_ut_lappar(): void
{
    krav_admin();
    $s = slinga();
    $lappar = rader('SELECT * FROM lappar WHERE slinga_id = ? AND aktiv = 1 ORDER BY nr', [$s['id']]);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="sv"><head><meta charset="utf-8"><title>QR-lappar – ' . h($s['namn']) . '</title>'
        . '<link rel="stylesheet" href="' . h(url('/assets/app.css?v=' . TILLGANGSVERSION)) . '">' . tema_css($s)
        . '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script></head><body class="utskrift">';
    $lu = logga_url($s);
    $logga = $lu !== '' ? '<img class="lapplogga" src="' . h($lu) . '" alt="">' : '';
    foreach ($lappar as $l) {
        $adress = url('/p/' . $l['kod']);
        echo '<div class="lapp"><div class="lappnamn">' . $logga . h($s['namn']) . '</div><div class="lappsiffra">' . (int)$l['nr'] . '</div>'
            . '<div class="qr" data-qr="' . h($adress) . '"></div><div class="lapptext">Skanna med mobilkameran eller appen</div></div>';
    }
    echo '<script>document.querySelectorAll("[data-qr]").forEach(function(e){new QRCode(e,{text:e.dataset.qr,width:420,height:420,correctLevel:QRCode.CorrectLevel.M})});</script></body></html>';
}

// ================================================================== svar
function admin_svar(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $ids = array_map('intval', array_keys($_POST['granskad'] ?? []));
        if ($ids) {
            q('UPDATE svar SET granskad = 1 WHERE id IN (' . implode(',', $ids) . ')');
        }
        flash(count($ids) . ' svar markerade som granskade.');
        till('/admin/svar?vecka=' . $vecka . (post('flaggade') ? '&flaggade=1' : ''));
    }
    $runda = hamta_runda((int)$s['id'], $vecka);
    $bara_flaggade = !empty($_GET['flaggade']);
    admin_start('Svar');
    echo '<section class="kort"><h1>Svar</h1>' . veckoval($vecka, '/admin/svar')
        . '<p><a href="' . url('/admin/svar?vecka=' . $vecka) . '">Alla</a> · <a href="' . url('/admin/svar?vecka=' . $vecka . '&flaggade=1') . '">Bara flaggade, ej granskade</a></p>';
    if ($runda) {
        $svar = rader('SELECT s.*, d.namn, rg.grupp FROM svar s JOIN registreringar rg ON rg.id = s.registrering_id JOIN deltagare d ON d.id = rg.deltagare_id
                       WHERE rg.runda_id = ? ' . ($bara_flaggade ? "AND s.flaggor <> '' AND s.granskad = 0" : '') . ' ORDER BY s.tid DESC LIMIT 1000', [$runda['id']]);
        echo '<form method="post">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="flaggade" value="' . ($bara_flaggade ? 1 : '') . '">'
            . '<p><button class="knapp">Markera valda som granskade</button></p>'
            . '<table class="tabell"><tr><th>Tid</th><th>Deltagare</th><th>Lapp</th><th>Svar</th><th>Rätt</th><th>Avst. lapp</th><th>Noggr.</th><th>Flaggor</th>'
            . '<th>Granskad<br><button type="button" class="knapp liten sekundar" data-bocka-alla hidden>Bocka i alla</button></th></tr>';
        foreach ($svar as $r) {
            echo '<tr' . ($r['flaggor'] ? ' class="flaggad"' : '') . '><td>' . h(substr($r['tid'], 5, 11)) . '</td><td>' . h($r['namn']) . ' <small>' . h($r['grupp']) . '</small></td>'
                . '<td>' . (int)$r['lapp_nr'] . '</td><td>' . h($r['svar']) . '</td><td>' . ($r['ratt'] === null ? '?' : ($r['ratt'] ? '✓' : '–')) . '</td>'
                . '<td>' . ($r['avstand_lapp_m'] !== null ? (int)$r['avstand_lapp_m'] . ' m' : '') . '</td><td>' . ($r['noggrannhet_m'] !== null ? (int)$r['noggrannhet_m'] . ' m' : '') . '</td>'
                . '<td>' . h(str_replace(['fel_plats', 'osaker', 'ingen_gps', 'for_snabbt', 'saknad_lapp', 'missad_lapp', 'tid_slut', 'sen_tackning', ','], ['fel plats', 'osäker position', 'ingen GPS', 'för snabbt', 'saknad lapp', 'missad lapp', 'tiden ute', 'skickat i efterhand', ', '], $r['flaggor'])) . '</td>'
                . '<td>' . ($r['granskad'] ? '✓' : ($r['flaggor'] ? '<input type="checkbox" name="granskad[' . (int)$r['id'] . ']" value="1">' : '')) . '</td></tr>';
        }
        echo '</table><button class="knapp">Markera valda som granskade</button></form>'
            . '<p class="hjalp">Flaggade svar räknas ändå. Flaggorna är till för att du ska kunna se om någon svarat hemifrån.</p>';
    }
    echo '</section>';
    sida_slut();
}

function admin_karta(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    $runda = hamta_runda((int)$s['id'], $vecka);
    $lappar = rader('SELECT nr, lat, lon, radie_m FROM lappar WHERE slinga_id = ? AND aktiv = 1 AND lat IS NOT NULL', [$s['id']]);
    $deltagare_id = (int)($_GET['deltagare'] ?? 0);
    $person = $deltagare_id ? rad('SELECT * FROM deltagare WHERE id = ?', [$deltagare_id]) : null;

    if ($person) {
        // En deltagares svar i tidsordning, även de utan position (de listas i tabellen)
        $alla = $runda ? rader('SELECT s.lat, s.lon, s.lapp_nr, s.flaggor, s.tid, s.noggrannhet_m, s.avstand_lapp_m, s.ratt FROM svar s
                                JOIN registreringar rg ON rg.id = s.registrering_id
                                WHERE rg.runda_id = ? AND rg.deltagare_id = ? ORDER BY s.tid, s.id', [$runda['id'], $deltagare_id]) : [];
        $punkter = [];
        foreach ($alla as $i => $r) {
            if ($r['lat'] !== null) {
                $punkter[] = ['lat' => $r['lat'], 'lon' => $r['lon'], 'lapp_nr' => $r['lapp_nr'], 'flaggor' => $r['flaggor'],
                    'ordning' => $i + 1, 'namn' => substr($r['tid'], 11, 5) . ', ±' . (int)$r['noggrannhet_m'] . ' m'];
            }
        }
        admin_start('Position – ' . $person['namn'], ['karta' => true]);
        echo '<section class="kort"><h1>Veckans positioner: ' . h($person['namn']) . '</h1>' . veckoval($vecka, '/admin/karta', '&deltagare=' . $deltagare_id)
            . '<p><a href="' . url('/admin/deltagare?vecka=' . $vecka) . '">← Tillbaka till deltagarna</a> · '
            . '<a href="' . url('/admin/karta?vecka=' . $vecka) . '">Alla deltagare på kartan</a></p>';
        if (!$alla) {
            echo '<p>' . ($person['ar_barn'] ? 'Barn delar ingen position.' : 'Inga svar den här veckan.') . '</p></section>';
            sida_slut();
            return;
        }
        echo '<div id="adminkarta" class="karta stor" data-linje="1" data-lappar="' . h(json_encode($lappar)) . '" data-punkter="'
            . h(json_encode($punkter, JSON_UNESCAPED_UNICODE)) . '"></div>'
            . '<p class="hjalp">Siffran i pricken är svarets ordning. Den streckade linjen visar vägen mellan svaren. Grön = utan flagga, röd = flaggad. Blå cirklar = lappar med radie.</p>'
            . '<table class="tabell"><tr><th>#</th><th>Tid</th><th>Lapp</th><th>Rätt</th><th>Avst. lapp</th><th>Noggr.</th><th>Flaggor</th></tr>';
        foreach ($alla as $i => $r) {
            echo '<tr' . ($r['flaggor'] ? ' class="flaggad"' : '') . '><td>' . ($i + 1) . '</td><td>' . h(substr($r['tid'], 5, 11)) . '</td><td>' . (int)$r['lapp_nr'] . '</td>'
                . '<td>' . ($r['ratt'] === null ? '?' : ($r['ratt'] ? '✓' : '–')) . '</td>'
                . '<td>' . ($r['avstand_lapp_m'] !== null ? (int)$r['avstand_lapp_m'] . ' m' : '') . '</td>'
                . '<td>' . ($r['noggrannhet_m'] !== null ? (int)$r['noggrannhet_m'] . ' m' : ($r['lat'] === null ? 'ingen position' : '')) . '</td>'
                . '<td>' . h(str_replace(['fel_plats', 'osaker', 'ingen_gps', 'for_snabbt', 'saknad_lapp', 'missad_lapp', 'tid_slut', 'sen_tackning', ','], ['fel plats', 'osäker position', 'ingen GPS', 'för snabbt', 'saknad lapp', 'missad lapp', 'tiden ute', 'skickat i efterhand', ', '], $r['flaggor'])) . '</td></tr>';
        }
        echo '</table></section>';
        sida_slut();
        return;
    }

    $punkter = $runda ? rader('SELECT s.lat, s.lon, s.lapp_nr, s.flaggor, d.namn FROM svar s JOIN registreringar rg ON rg.id = s.registrering_id
                               JOIN deltagare d ON d.id = rg.deltagare_id WHERE rg.runda_id = ? AND s.lat IS NOT NULL', [$runda['id']]) : [];
    admin_start('Karta', ['karta' => true]);
    echo '<section class="kort"><h1>Karta</h1>' . veckoval($vecka, '/admin/karta')
        . '<div id="adminkarta" class="karta stor" data-lappar="' . h(json_encode($lappar)) . '" data-punkter="' . h(json_encode($punkter, JSON_UNESCAPED_UNICODE)) . '"></div>'
        . '<p class="hjalp">Blå cirklar = lappar med radie. Gröna punkter = svar utan flagga, röda = flaggade. Se en enskild deltagare via Deltagare → Visa veckans pos.</p></section>';
    sida_slut();
}

// ================================================================== resultat
function admin_resultat(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    if ((int)nu()->format('N') === 5 && empty($_GET['vecka'])) {
        $vecka = rundans_lordag(); // på fredagen gäller rundan som stänger kl. 20
    }
    $runda = hamta_runda((int)$s['id'], $vecka);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $runda) {
        kontrollera_csrf();
        if (post('atgard') === 'priser') {
            q('UPDATE rundor SET priser = ? WHERE id = ?', [post('priser'), $runda['id']]);
            flash('Priserna är sparade.');
        } elseif (post('atgard') === 'publicera') {
            if (runda_oppen($runda['vecka'])) {
                flash('Rundan är fortfarande öppen – resultatet kan publiceras från ' . RUNDA_STANGER_TEXT . '.');
            } else {
                publicera_resultat((int)$runda['id']);
                avmarkera('vanta-publicering:' . $runda['id']);
                flash('Resultatet är publicerat.');
            }
        } elseif (post('atgard') === 'avpublicera') {
            q("UPDATE rundor SET status = 'klar', publicerad_tid = NULL WHERE id = ?", [$runda['id']]);
            markera('vanta-publicering:' . $runda['id']); // annars publicerar sajten det igen
            flash('Resultatet är inte längre publicerat. Det publiceras inte igen förrän du gör det själv.');
        } elseif (post('atgard') === 'vanta_publicering' && $runda['status'] === 'klar') {
            markera('vanta-publicering:' . $runda['id']);
            flash('Publiceringen väntar. Resultatet publiceras först när du gör det själv.');
        } elseif (post('atgard') === 'slapp_publicering' && $runda['status'] === 'klar') {
            avmarkera('vanta-publicering:' . $runda['id']);
            flash('Den automatiska publiceringen är på igen.');
        } elseif (post('atgard') === 'ta_bort_resultat' && ($reg = (int)post('reg_id'))) {
            // Döljer resultatet i listorna; svaren och betalningen finns kvar och det går att återställa
            $anl = mb_substr(trim((string)post('anledning')), 0, 200);
            $n = q('UPDATE registreringar SET borttagen_tid = ?, borttagen_anledning = ? WHERE id = ? AND runda_id = ? AND borttagen_tid IS NULL',
                [nu_sql(), $anl !== '' ? $anl : null, $reg, $runda['id']])->rowCount();
            flash($n ? 'Resultatet är borttaget ur resultatlistorna.' : 'Resultatet hittades inte.');
        } elseif (post('atgard') === 'aterstall_resultat' && ($reg = (int)post('reg_id'))) {
            $n = q('UPDATE registreringar SET borttagen_tid = NULL, borttagen_anledning = NULL WHERE id = ? AND runda_id = ?',
                [$reg, $runda['id']])->rowCount();
            flash($n ? 'Resultatet är återställt.' : 'Resultatet hittades inte.');
        } elseif (post('atgard') === 'radera_resultat' && ($reg = (int)post('reg_id'))) {
            flash(radera_resultat_helt($reg, (int)$runda['id'])
                ? 'Resultatet är raderat. Deltagaren kan gå rundan igen ' . (runda_oppen($runda['vecka']) ? 'från lapp 1.' : 'nästa gång den är öppen – den här rundan har stängt.')
                : 'Resultatet hittades inte bland de borttagna.');
        }
        till('/admin/resultat?vecka=' . $vecka);
    }
    admin_start('Resultat');
    echo '<section class="kort"><h1>Resultat</h1>' . veckoval($vecka, '/admin/resultat');
    if (!$runda || $runda['status'] === 'utkast') {
        echo '<p>Ingen godkänd runda den här veckan.</p></section>';
        sida_slut();
        return;
    }
    $ej_rattade = (int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ? AND s.ratt IS NULL', [$runda['id']]);
    $flaggade = (int)varde("SELECT COUNT(*) FROM svar s JOIN registreringar r ON r.id = s.registrering_id WHERE r.runda_id = ? AND s.flaggor <> '' AND s.granskad = 0", [$runda['id']]);
    echo '<p>Status: <strong>' . h($runda['status']) . '</strong>' . ($runda['publicerad_tid'] ? ' (' . h($runda['publicerad_tid']) . ')' : '') . '</p>';
    if ($flaggade) {
        echo '<p class="varning">' . $flaggade . ' flaggade svar är inte granskade. <a href="' . url('/admin/svar?vecka=' . $vecka . '&flaggade=1') . '">Granska</a></p>';
    }
    if ($ej_rattade) {
        echo '<p class="varning">' . $ej_rattade . ' geografisvar kunde inte rättas automatiskt än (landsuppslaget svarade inte). De rättas om när du publicerar.</p>';
    }
    echo '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="priser">'
        . '<label class="falt"><span>Veckans priser (visas med resultatet)</span><textarea name="priser" rows="3">' . h($runda['priser'] ?? '') . '</textarea></label>'
        . '<button class="knapp">Spara priser</button></form>';
    $svarslank = fn(array $r) => '<a href="' . url('/admin/resultat/deltagare?vecka=' . $vecka . '&deltagare=' . (int)$r['deltagare_id']) . '" title="Visa svaren">' . h($r['namn']) . '</a>';
    foreach (['Vuxen', 'Barn'] as $g) {
        $lista = veckoresultat($runda, $g);
        echo '<h2>' . $g . ' – ' . count($lista) . ' deltagare</h2><table class="tabell"><tr><th>#</th><th>Namn</th><th>Poäng</th>'
            . ($g === 'Vuxen' ? '<th title="Avgör vid lika poäng – närmast rätt punkt i veckans geografifråga vinner">Geografi</th>' : '')
            . '<th title="Avgör vid lika poäng' . ($g === 'Vuxen' ? ' och lika avstånd' : '') . ' – lägst lott vinner">Lott</th><th>Klar</th><th></th></tr>';
        foreach (array_slice($lista, 0, 30) as $r) {
            echo '<tr><td>' . $r['placering'] . '</td><td>' . $svarslank($r) . '</td><td>' . $r['poang'] . '</td><td>'
                . ($g === 'Vuxen' ? ($r['geo_km'] === null ? '–' : number_format($r['geo_km'], 1, ',', ' ') . ' km') . '</td><td>' : '')
                . (int)$r['lott']
                . '</td><td>' . h(substr((string)$r['klar_tid'], 5, 11)) . '</td><td>'
                . '<details class="ta-bort"><summary class="knapp liten sekundar">Ta bort</summary>'
                . '<form method="post" class="formular" onsubmit="return confirm(\'Ta bort ' . h(addslashes($r['namn'])) . ' ur resultatlistorna? Det går att återställa.\')">'
                . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="ta_bort_resultat">'
                . '<input type="hidden" name="reg_id" value="' . (int)$r['reg_id'] . '">'
                . '<input name="anledning" maxlength="200" placeholder="Anledning (valfri, syns bara i admin)">'
                . '<button class="knapp liten fara">Ta bort resultatet</button></form></details></td></tr>';
        }
        echo '</table>';
        if (count($lista) > 30) {
            echo '<p class="hjalp">Visar de 30 första av ' . count($lista) . '.</p>';
        }
        $borta = borttagna_resultat($runda, $g);
        $oppen = runda_oppen($runda['vecka']);
        $radera_text = fn(string $namn) => h(addslashes('Radera ' . genitiv($namn) . ' svar, tider och bilder den här veckan? Det går inte att ångra. '
            . ($oppen ? 'Anmälan finns kvar, så deltagaren kan gå rundan igen från lapp 1.' : 'Rundan har stängt, så deltagaren kan inte göra om den.')));
        if ($borta) {
            echo '<h3>Borttagna resultat – ' . $g . '</h3><table class="tabell"><tr><th>Namn</th><th>Poäng</th><th>Anledning</th><th>Borttaget</th><th></th></tr>';
            foreach ($borta as $r) {
                echo '<tr><td>' . $svarslank($r) . '</td><td>' . $r['poang'] . '</td><td>' . h($r['borttagen_anledning'] ?? '–') . '</td>'
                    . '<td>' . h(substr((string)$r['borttagen_tid'], 0, 16)) . '</td><td><form method="post" class="inline">' . csrf_falt()
                    . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="aterstall_resultat">'
                    . '<input type="hidden" name="reg_id" value="' . (int)$r['reg_id'] . '"><button class="knapp liten sekundar">Återställ</button></form> '
                    . '<form method="post" class="inline" onsubmit="return confirm(\'' . $radera_text($r['namn']) . '\')">' . csrf_falt()
                    . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="radera_resultat">'
                    . '<input type="hidden" name="reg_id" value="' . (int)$r['reg_id'] . '"><button class="knapp liten fara">Radera helt</button></form></td></tr>';
            }
            echo '</table>';
        }
    }
    if ($runda['status'] === 'klar') {
        echo '<form method="post" class="knapprad" onsubmit="return confirm(\'Publicera resultat, rätt svar och topplistor?\')">' . csrf_falt()
            . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="publicera"><button class="knapp stor">Godkänn och publicera</button></form>';
        // Bara rundan som pågår eller stängde senast publiceras automatiskt, äldre rundor rör jobbet aldrig
        if ($vecka >= (new DateTimeImmutable(rundans_lordag()))->modify('-7 days')->format('Y-m-d')) {
            $vantar = publicering_vantar((int)$runda['id']);
            echo '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '">'
                . '<input type="hidden" name="atgard" value="' . ($vantar ? 'slapp_publicering' : 'vanta_publicering') . '">'
                . ($vantar
                    ? '<p class="varning">Publiceringen väntar på dig. Facebook-inlägget och resultatmejlet kommer inte förrän resultatet är publicerat.</p>'
                        . '<button class="knapp sekundar liten">Slå på automatisk publicering igen</button>'
                    : '<p class="hjalp">Gör du inget publiceras resultatet automatiskt ' . AUTOPUBLICERING_TEXT . ' efter att rundan har stängt.</p>'
                        . '<button class="knapp sekundar liten">Vänta med publiceringen</button>') . '</form>';
        }
    } else {
        echo '<p><a href="' . url('/resultat/' . $vecka) . '" target="_blank">Visa publicerat resultat</a></p><form method="post">' . csrf_falt()
            . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="avpublicera"><button class="knapp sekundar liten">Avpublicera</button></form>';
    }
    echo '</section>';
    sida_slut();
}

/** En deltagares svar en vecka: facit med rätt/fel och admindetaljer (klockslag, svarstid, avstånd till lappen, flaggor). */
function admin_resultat_deltagare(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    $runda = hamta_runda((int)$s['id'], $vecka);
    $id = (int)($_GET['deltagare'] ?? 0);
    $reg = $runda ? rad('SELECT rg.*, d.namn, d.ar_barn FROM registreringar rg JOIN deltagare d ON d.id = rg.deltagare_id WHERE rg.runda_id = ? AND rg.deltagare_id = ?',
        [$runda['id'], $id]) : null;
    admin_start('Svar – ' . ($reg['namn'] ?? 'deltagare'), ['karta' => true]);
    echo '<section class="kort"><p><a href="' . url('/admin/resultat?vecka=' . $vecka) . '">← Resultat ' . h(veckodag_text($vecka)) . '</a></p>';
    if (!$reg) {
        echo '<h1>Inga svar</h1><p>Deltagaren har inte gått rundan ' . h(veckodag_text($vecka)) . ' i ' . h($s['namn']) . '.</p></section>';
        sida_slut();
        return;
    }
    $res = eget_veckoresultat($runda, $reg['grupp'], $id);
    $antal = (int)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ?', [$reg['id']]);
    echo '<h1>' . h($reg['namn']) . '</h1><p>' . h($reg['grupp']) . ' · rundan ' . h(veckodag_text($vecka)) . ' · ' . $antal . ' av '
        . count(valda_fragor((int)$runda['id'], $reg['grupp'])) . ' frågor besvarade' . ($reg['klar_tid'] ? ' · klar ' . h(substr($reg['klar_tid'], 0, 16)) : '') . '</p>';
    if ($res) {
        echo '<p><strong>' . $res['poang'] . ' poäng</strong>'
            . ($res['placering'] !== null ? ', plats ' . $res['placering'] : '') . ($res['geo_km'] !== null ? ' · geografi ' . number_format($res['geo_km'], 1, ',', ' ') . ' km' : '') . '</p>';
    }
    if ($reg['borttagen_tid']) {
        echo '<p class="varning">Resultatet är borttaget ur resultatlistorna (' . h(substr($reg['borttagen_tid'], 0, 16)) . ')'
            . ($reg['borttagen_anledning'] ? ': ' . h($reg['borttagen_anledning']) : '') . '.</p>';
    }
    if (!$reg['ar_barn']) { // barn: ingen position
        echo '<p><a class="knapp liten sekundar" href="' . url('/admin/karta?vecka=' . $vecka . '&deltagare=' . $id) . '">Visa veckans pos</a></p>';
    }
    echo '</section><section class="kort"><h2>Svar</h2>';
    facit((int)$runda['id'], $reg['grupp'], $reg, true);
    echo '</section>';
    sida_slut();
}

// ================================================================== deltagare, betalningar, bilder, förslag
function admin_deltagare(): void
{
    $a = krav_admin();
    $lokal = $a['slinga_id'] !== null; // lokal admin: bara deltagare som gått det här tipset, och ingen radering
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (!$lokal && post('atgard') === 'radera' && ($id = (int)post('id'))) {
            radera_deltagare($id);
            flash('Deltagaren är raderad.');
        }
        till('/admin/deltagare');
    }
    $sok = trim((string)($_GET['sok'] ?? ''));
    $vecka = admin_vecka();
    $runda = hamta_runda((int)slinga()['id'], $vecka);
    $sid = (int)slinga()['id'];
    $lista = rader('SELECT d.*, (SELECT COUNT(*) FROM registreringar r JOIN rundor ru ON ru.id = r.runda_id WHERE r.deltagare_id = d.id AND ru.slinga_id = ?) AS rundor
                    FROM deltagare d
                    WHERE (? = \'\' OR d.namn LIKE ? OR d.epost LIKE ? OR (? <> \'\' AND d.telefon LIKE ?))
                      AND (? = 0 OR EXISTS (SELECT 1 FROM registreringar r JOIN rundor ru ON ru.id = r.runda_id WHERE r.deltagare_id = d.id AND ru.slinga_id = ?))
                    ORDER BY d.senast_aktiv DESC LIMIT 200',
        // Telefonnumret jämförs bara när söktexten har siffror – annars blir mönstret '%%' och matchar alla
        [$sid, $sok, "%$sok%", "%$sok%", $tel = normalisera_telefon($sok), '%' . $tel . '%', $lokal ? 1 : 0, $sid]);

    // Veckans svar och flaggor per deltagare
    $vecko = [];
    if ($runda) {
        foreach (rader('SELECT rg.deltagare_id, s.flaggor FROM svar s JOIN registreringar rg ON rg.id = s.registrering_id WHERE rg.runda_id = ?', [$runda['id']]) as $r) {
            $v = &$vecko[$r['deltagare_id']];
            $v['svar'] = ($v['svar'] ?? 0) + 1;
            foreach (array_filter(explode(',', $r['flaggor'])) as $flagga) {
                $v['flaggor'][$flagga] = ($v['flaggor'][$flagga] ?? 0) + 1;
            }
            unset($v);
        }
    }
    $namn = ['fel_plats' => 'fel plats', 'osaker' => 'osäker position', 'ingen_gps' => 'ingen GPS', 'for_snabbt' => 'för snabbt', 'saknad_lapp' => 'saknad lapp', 'missad_lapp' => 'missad lapp', 'tid_slut' => 'tiden ute', 'sen_tackning' => 'skickat i efterhand'];

    admin_start('Deltagare');
    echo '<section class="kort"><h1>Deltagare</h1>' . veckoval($vecka, '/admin/deltagare')
        . '<form class="formular rad"><input type="hidden" name="vecka" value="' . h($vecka) . '"><input name="sok" value="' . h($sok) . '" placeholder="Namn, e-post eller telefon"><button class="knapp">Sök</button></form>'
        . '<table class="tabell"><tr><th>Namn</th><th>Telefon</th><th>E-post</th><th>Grupp</th><th>Veckans svar</th><th>Flaggor</th><th>Rundor</th><th>Senast</th><th></th><th></th></tr>';
    foreach ($lista as $d) {
        $v = $vecko[$d['id']] ?? null;
        $antal_flaggor = $v ? array_sum($v['flaggor'] ?? []) : 0;
        $detalj = $v && !empty($v['flaggor'])
            ? implode(', ', array_map(fn($k, $n) => $n . ' × ' . ($namn[$k] ?? $k), array_keys($v['flaggor']), $v['flaggor'])) : '';
        $pos = ($v ? '<a class="knapp liten sekundar" href="' . url('/admin/resultat/deltagare?vecka=' . $vecka . '&deltagare=' . (int)$d['id']) . '">Visa veckans svar</a> ' : '')
            . ($v && !$d['ar_barn']
            ? '<a class="knapp liten sekundar" href="' . url('/admin/karta?vecka=' . $vecka . '&deltagare=' . (int)$d['id']) . '">Visa veckans pos</a>'
            : ($d['ar_barn'] ? '<small class="hjalp">Barn – ingen position</small>' : ''));
        echo '<tr><td>' . h($d['namn']) . '</td><td>' . h(visa_telefon($d['telefon'])) . '</td><td>' . h($d['epost']) . ($d['epost_utskick'] ? ' ✉' : '') . '</td>'
            . '<td>' . ($d['ar_barn'] ? 'Barn' : 'Vuxen') . '</td><td>' . ($v ? (int)$v['svar'] : '–') . '</td>'
            . '<td' . ($antal_flaggor ? ' class="flaggantal" title="' . h($detalj) . '"' : '') . '>' . ($v ? $antal_flaggor : '–')
            . ($detalj ? '<br><small>' . h($detalj) . '</small>' : '') . '</td>'
            . '<td>' . (int)$d['rundor'] . '</td><td>' . h(substr($d['senast_aktiv'], 0, 10)) . '</td><td>' . $pos . '</td>'
            . '<td>' . ($lokal ? '' : '<form method="post" class="inline" onsubmit="return confirm(\'Radera ' . h(addslashes($d['namn'])) . ' med alla svar och resultat i alla tips? Det går inte att ångra.\')">'
            . csrf_falt() . '<input type="hidden" name="atgard" value="radera"><input type="hidden" name="id" value="' . (int)$d['id'] . '"><button class="knapp liten fara">Radera</button></form>') . '</td></tr>';
    }
    echo '</table><p class="hjalp">Veckans svar och flaggor gäller den valda veckan. Rundor = antal rundor i det här tipset. ✉ = vill ha lördagsmejl. Betalningar sparas i 7 år även om deltagaren raderas.'
        . ($lokal ? ' Vill någon bli raderad helt? Kontakta huvudadmin – kontot gäller i alla tips.' : '') . '</p></section>';
    sida_slut();
}

function admin_betalningar(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    $runda = hamta_runda((int)$s['id'], $vecka);
    admin_start('Betalningar');
    echo '<section class="kort"><h1>Betalningar</h1>' . veckoval($vecka, '/admin/betalningar');
    if (!betalning_aktiv($s)) {
        echo '<div class="varning">Testläge: Swish är inte påslaget för ' . h($s['namn']) . '. Vuxna släpps in utan betalning och får status "test". '
            . 'Swish ställs in under <a href="' . h(url('/admin/installningar')) . '#swish">Inställningar</a>.</div>';
    }
    if ($runda) {
        $st = rader('SELECT betalstatus, COUNT(*) n FROM registreringar WHERE runda_id = ? GROUP BY betalstatus', [$runda['id']]);
        echo '<table class="tabell"><tr><th>Status</th><th>Antal</th></tr>';
        foreach ($st as $r) {
            echo '<tr><td>' . h($r['betalstatus']) . '</td><td>' . (int)$r['n'] . '</td></tr>';
        }
        echo '</table>';
        $b = rader('SELECT b.*, d.namn FROM betalningar b LEFT JOIN registreringar rg ON rg.id = b.registrering_id LEFT JOIN deltagare d ON d.id = rg.deltagare_id
                    WHERE b.runda_id = ? ORDER BY b.skapad DESC', [$runda['id']]);
        if ($b) {
            echo '<h2>Swish</h2><table class="tabell"><tr><th>Tid</th><th>Namn</th><th>Referens</th><th>Belopp</th><th>Status</th></tr>';
            foreach ($b as $r) {
                echo '<tr><td>' . h($r['skapad']) . '</td><td>' . h($r['namn'] ?? '(raderad)') . '</td><td>' . h($r['referens']) . '</td><td>' . (int)$r['belopp'] . ' kr</td><td>' . h($r['status']) . '</td></tr>';
            }
            echo '</table>';
        }
    }
    echo '<p class="hjalp">Återbetalning via Swish Handel byggs när Swish kopplas in.</p></section>';
    sida_slut();
}

function admin_bilder(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    $runda = hamta_runda((int)$s['id'], $vecka);
    if ($runda && isset($_GET['fil'])) {
        $b = rad('SELECT b.* FROM bilder b JOIN registreringar rg ON rg.id = b.registrering_id WHERE rg.runda_id = ? AND b.fil = ?', [$runda['id'], (string)$_GET['fil']]);
        $sokvag = $b ? __DIR__ . '/../data/bilder/' . $runda['id'] . '/' . $b['fil'] : '';
        if (!$b || !is_file($sokvag)) {
            felsida(404, 'Hittades inte', '');
        }
        header('Content-Type: ' . (mime_content_type($sokvag) ?: 'image/jpeg'));
        header('Cache-Control: private, max-age=3600');
        readfile($sokvag);
        exit;
    }
    if ($runda && isset($_GET['zip'])) {
        $tmp = tempnam(sys_get_temp_dir(), 'vtb');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach (rader('SELECT b.fil FROM bilder b JOIN registreringar rg ON rg.id = b.registrering_id WHERE rg.runda_id = ?', [$runda['id']]) as $b) {
            $zip->addFile(__DIR__ . '/../data/bilder/' . $runda['id'] . '/' . $b['fil'], $b['fil']);
        }
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="bilder-' . $vecka . '.zip"');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }
    admin_start('Bilder');
    echo '<section class="kort"><h1>Bilder</h1>' . veckoval($vecka, '/admin/bilder');
    $bilder = $runda ? rader('SELECT b.*, d.namn FROM bilder b JOIN registreringar rg ON rg.id = b.registrering_id JOIN deltagare d ON d.id = rg.deltagare_id WHERE rg.runda_id = ?', [$runda['id']]) : [];
    if ($bilder) {
        echo '<p><a class="knapp" href="' . url('/admin/bilder?vecka=' . $vecka . '&zip=1') . '">Ladda ner alla som zip</a></p><div class="bildrutnat">';
        foreach ($bilder as $b) {
            $src = url('/admin/bilder?vecka=' . $vecka . '&fil=' . rawurlencode($b['fil']));
            echo '<figure><a href="' . h($src) . '" target="_blank"><img src="' . h($src) . '" loading="lazy" alt=""></a><figcaption>' . h($b['namn']) . '</figcaption></figure>';
        }
        echo '</div><p class="hjalp">Alla bilder här har publiceringssamtycke.</p>';
    } else {
        echo '<p>Inga bilder den här veckan.</p>';
    }
    echo '</section>';
    sida_slut();
}

function admin_forslag(): void
{
    krav_admin();
    $s = slinga();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $id = (int)post('id');
        switch (post('atgard')) {
            case 'ny':
                $lank = post('lank');
                if ($lank !== '' && !preg_match('~^https?://~', $lank)) {
                    $lank = 'https://' . $lank;
                }
                if (post('namn') !== '') {
                    q('INSERT INTO handlare (slinga_id, namn, ort, lank, synlig, skapad) VALUES (?, ?, ?, ?, 1, ?)',
                        [$s['id'], mb_substr(post('namn'), 0, 150), mb_substr(post('ort'), 0, 100), mb_substr($lank, 0, 255), nu_sql()]);
                }
                break;
            case 'synlig':
                q('UPDATE handlare SET synlig = 1 - synlig WHERE id = ? AND slinga_id = ?', [$id, $s['id']]);
                break;
            case 'ta_bort':
                q('DELETE FROM handlare WHERE id = ? AND slinga_id = ?', [$id, $s['id']]);
                break;
        }
        till('/admin/forslag');
    }
    admin_start('Handlare');
    echo '<section class="kort"><h1>Handlare i ' . h($s['namn']) . '</h1>'
        . '<p class="hjalp">Där priserna köps. Synliga handlare visas på resultatsidan under "Priserna köps hos".</p>';
    $lista = rader('SELECT * FROM handlare WHERE slinga_id = ? ORDER BY namn', [$s['id']]);
    if ($lista) {
        echo '<table class="tabell"><tr><th>Handlare</th><th>Ort</th><th>Länk</th><th>Visas</th><th></th></tr>';
        foreach ($lista as $x) {
            $form = fn($atgard, $text, $klass) => '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="' . $atgard . '">'
                . '<input type="hidden" name="id" value="' . (int)$x['id'] . '"><button class="knapp liten ' . $klass . '">' . $text . '</button></form>';
            echo '<tr><td>' . h($x['namn']) . '</td><td>' . h($x['ort']) . '</td><td>' . ($x['lank'] ? '<a href="' . h($x['lank']) . '" target="_blank" rel="noopener">' . h(preg_replace('~^https?://(www\.)?~', '', $x['lank'])) . '</a>' : '') . '</td>'
                . '<td>' . $form('synlig', $x['synlig'] ? 'Ja – dölj' : 'Nej – visa', 'sekundar') . '</td><td>' . $form('ta_bort', 'Ta bort', 'fara') . '</td></tr>';
        }
        echo '</table>';
    } else {
        echo '<p>Inga handlare inlagda än.</p>';
    }
    echo '<form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="atgard" value="ny">'
        . '<input name="namn" placeholder="Butik eller handlare" required><input name="ort" placeholder="Ort"><input name="lank" placeholder="Webbsida (frivilligt)">'
        . '<button class="knapp">Lägg till</button></form></section>';
    echo '<section class="kort"><h2>Deltagarnas tips om lokala handlare</h2><p class="hjalp">Var deltagarna i ' . h($s['namn']) . ' vill att priserna köps.</p>'
        . '<table class="tabell"><tr><th>Datum</th><th>Handlare</th><th>Ort</th><th>Varför</th></tr>';
    foreach (rader("SELECT * FROM forslag WHERE typ = 'handlare' AND slinga_id = ? ORDER BY skapad DESC LIMIT 300", [$s['id']]) as $f) {
        $t = json_decode($f['text'], true) ?: [];
        echo '<tr><td>' . h(substr($f['skapad'], 0, 10)) . '</td><td>' . h($t['handlare'] ?? '') . '</td><td>' . h($t['ort'] ?? '') . '</td><td>' . h($t['motivering'] ?? '') . '</td></tr>';
    }
    echo '</table></section><section class="kort"><h2>Förslag på mottagare av överskottet</h2><table class="tabell"><tr><th>Datum</th><th>Mottagare</th><th>Ort</th><th>Motivering</th></tr>';
    foreach (rader("SELECT * FROM forslag WHERE typ = 'mottagare' AND slinga_id = ? ORDER BY skapad DESC LIMIT 300", [$s['id']]) as $f) {
        $t = json_decode($f['text'], true) ?: [];
        echo '<tr><td>' . h(substr($f['skapad'], 0, 10)) . '</td><td>' . h($t['mottagare'] ?? '') . '</td><td>' . h($t['ort'] ?? '') . '</td><td>' . h($t['motivering'] ?? '') . '</td></tr>';
    }
    echo '</table><h2>Förbättringsförslag</h2><table class="tabell"><tr><th>Datum</th><th>Förslag</th></tr>';
    foreach (rader("SELECT * FROM forslag WHERE typ = 'forbattring' AND (slinga_id = ? OR slinga_id IS NULL) ORDER BY skapad DESC LIMIT 300", [$s['id']]) as $f) {
        echo '<tr><td>' . h(substr($f['skapad'], 0, 10)) . '</td><td>' . nl2br(h($f['text'])) . '</td></tr>';
    }
    echo '</table></section>';
    sida_slut();
}

function admin_andamal(): void
{
    krav_admin();
    $s = slinga();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $id = (int)post('id'); // ändringar gäller bara det egna tipsets överlämnanden
        if (in_array(post('atgard'), ['ny', 'andra'], true)) {
            $mottagare = mb_substr(trim((string)post('mottagare')), 0, 190);
            $belopp = (int)preg_replace('/\s+/u', '', (string)post('belopp')); // "4 500" ska bli 4500
            $datum = (string)post('datum') ?: nu()->format('Y-m-d');
            if ($mottagare === '' || $belopp <= 0 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $datum, $m)
                || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                flash('Inget sparades. Fyll i mottagare, belopp i hela kronor och datum.');
            } elseif (post('atgard') === 'ny') {
                q('INSERT INTO overlamningar (slinga_id, mottagare, belopp, datum, publicerad) VALUES (?, ?, ?, ?, 0)', [$s['id'], $mottagare, $belopp, $datum]);
                flash('Överlämnandet är registrerat. Det syns för besökarna först när du publicerar det.');
            } else {
                q('UPDATE overlamningar SET mottagare = ?, belopp = ?, datum = ? WHERE id = ? AND slinga_id = ?', [$mottagare, $belopp, $datum, $id, $s['id']]);
                flash('Ändringen är sparad.');
            }
        } elseif (post('atgard') === 'publicera') {
            q('UPDATE overlamningar SET publicerad = 1 - publicerad WHERE id = ? AND slinga_id = ?', [$id, $s['id']]);
        } elseif (post('atgard') === 'ta_bort') {
            $n = q('DELETE FROM overlamningar WHERE id = ? AND slinga_id = ?', [$id, $s['id']])->rowCount();
            flash($n ? 'Överlämnandet är borttaget.' : 'Överlämnandet hittades inte.');
        }
        till('/admin/andamal');
    }
    $senast = varde('SELECT MAX(datum) FROM overlamningar WHERE slinga_id = ?', [$s['id']]) ?? '1970-01-01';
    $per_vecka = rader("SELECT r.vecka, COUNT(*) n, SUM(b.belopp) kr FROM betalningar b JOIN rundor r ON r.id = b.runda_id
                        WHERE r.slinga_id = ? AND b.status = 'PAID' GROUP BY r.vecka ORDER BY r.vecka DESC LIMIT 20", [$s['id']]);
    $sedan = (int)varde("SELECT COALESCE(SUM(b.belopp), 0) FROM betalningar b JOIN rundor r ON r.id = b.runda_id WHERE r.slinga_id = ? AND b.status = 'PAID' AND b.skapad > ?", [$s['id'], $senast])
        + (int)varde("SELECT COALESCE(SUM(belopp), 0) FROM betalningar WHERE quiz_id IS NOT NULL AND slinga_id = ? AND status = 'PAID' AND skapad > ?", [$s['id'], $senast]);
    // Quizens intäkter räknas också som insamlade (sparas även om quizet har tagits bort)
    $per_quiz = rader("SELECT COALESCE(q.namn, 'Borttaget quiz') namn, MIN(b.skapad) forst, COUNT(*) n, SUM(b.belopp) kr FROM betalningar b LEFT JOIN quiz q ON q.id = b.quiz_id
                       WHERE b.quiz_id IS NOT NULL AND b.slinga_id = ? AND b.status = 'PAID' GROUP BY b.quiz_id, q.namn ORDER BY forst DESC LIMIT 20", [$s['id']]);
    admin_start('Ändamål');
    echo '<section class="kort"><h1>Ändamål</h1><p>Insamlat sedan senaste överlämnandet: <strong>' . $sedan . ' kr</strong> (bruttointäkter via Swish).</p>'
        . '<div class="varning">Insamlat belopp publiceras aldrig automatiskt. Bara överlämnanden du markerar som publicerade visas på resultatsidan och på '
        . '<a href="' . h(tips_url($s, '/donationer')) . '" target="_blank">donationssidan</a>.</div>'
        . '<h2>Per vecka</h2><table class="tabell"><tr><th>Vecka</th><th>Betalningar</th><th>Belopp</th></tr>';
    foreach ($per_vecka as $r) {
        echo '<tr><td>' . h($r['vecka']) . '</td><td>' . (int)$r['n'] . '</td><td>' . (int)$r['kr'] . ' kr</td></tr>';
    }
    echo '</table>';
    if ($per_quiz) {
        echo '<h2>Quiz</h2><table class="tabell"><tr><th>Quiz</th><th>Betalningar</th><th>Belopp</th></tr>';
        foreach ($per_quiz as $r) {
            echo '<tr><td>' . h($r['namn']) . ' <small>(' . h(substr($r['forst'], 0, 10)) . ')</small></td><td>' . (int)$r['n'] . '</td><td>' . (int)$r['kr'] . ' kr</td></tr>';
        }
        echo '</table>';
    }
    echo '<h2>Överlämnanden</h2><table class="tabell"><tr><th>Datum</th><th>Mottagare</th><th>Belopp</th><th>Publicerad</th><th></th></tr>';
    foreach (rader('SELECT * FROM overlamningar WHERE slinga_id = ? ORDER BY datum DESC', [$s['id']]) as $o) {
        echo '<tr><td>' . h($o['datum']) . '</td><td>' . h($o['mottagare']) . '</td><td>' . kronor((int)$o['belopp']) . '</td><td><form method="post" class="inline">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="publicera"><input type="hidden" name="id" value="' . (int)$o['id'] . '"><button class="knapp liten ' . ($o['publicerad'] ? '' : 'sekundar') . '">'
            . ($o['publicerad'] ? 'Ja – dölj' : 'Nej – publicera') . '</button></form></td>'
            . '<td><details><summary class="knapp liten sekundar">Ändra</summary><form method="post" class="formular">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="andra"><input type="hidden" name="id" value="' . (int)$o['id'] . '">'
            . '<label class="falt"><span>Mottagare</span><input name="mottagare" maxlength="190" value="' . h($o['mottagare']) . '" required></label>'
            . '<label class="falt"><span>Belopp (kr)</span><input name="belopp" inputmode="numeric" value="' . (int)$o['belopp'] . '" required></label>'
            . '<label class="falt"><span>Datum</span><input type="date" name="datum" value="' . h($o['datum']) . '" required></label>'
            . '<button class="knapp liten">Spara</button></form>'
            . '<form method="post" onsubmit="return confirm(\'Ta bort överlämnandet? Det går inte att ångra.\')">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="ta_bort"><input type="hidden" name="id" value="' . (int)$o['id'] . '">'
            . '<button class="knapp liten fara">Ta bort</button></form></details></td></tr>';
    }
    echo '</table><form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="atgard" value="ny">'
        . '<label class="falt"><span>Mottagare</span><input name="mottagare" required></label><label class="falt"><span>Belopp (kr)</span><input name="belopp" inputmode="numeric" required></label>'
        . '<label class="falt"><span>Datum</span><input type="date" name="datum"></label><button class="knapp">Registrera överlämnande</button></form>'
        . '<p><a href="' . url('/admin/forslag') . '">Se deltagarnas förslag på mottagare</a></p></section>';
    sida_slut();
}

// ================================================================== inställningar
function admin_installningar(): void
{
    $a = krav_admin();
    $s = slinga();
    $huvud = $a['slinga_id'] === null; // lokal admin sköter bara sitt tips: inte villkor, värdnamn eller frågeagenten
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        switch (post('atgard')) {
            case 'slinga':
                $lat = post('lat') === '' ? null : (float)str_replace(',', '.', post('lat'));
                $lng = post('lng') === '' ? null : (float)str_replace(',', '.', post('lng'));
                $pres = trim(str_replace("\r\n", "\n", post('presentation')));
                q('UPDATE slingor SET namn = ?, ort = ?, pris_vuxen = ?, lat = ?, lng = ?, presentation = ?, arrangor = ?, langd = ? WHERE id = ?',
                    [post('namn') ?: $s['namn'], post('ort'), max(0, (int)post('pris')), $lat, $lng,
                        ($pres === '' || $pres === standard_presentation()) ? null : mb_substr($pres, 0, 1500), mb_substr(post('arrangor'), 0, 150),
                        mb_substr(trim(post('langd')), 0, 30), $s['id']]);
                foreach (['facebook', 'instagram'] as $k) {
                    // Bara https-adresser, tomt fält döljer länken
                    $adress = trim(post($k));
                    if ($adress !== '' && !preg_match('~^https://[^\s"<>]+$~', $adress)) {
                        flash('Adressen till ' . ucfirst($k) . ' måste börja med https://');
                        till('/admin/installningar');
                    }
                    satt_installning($k . '_' . $s['id'], $adress);
                }
                break;
            case 'swish':
                $nummer = preg_replace('/\D/', '', post('swish_nummer'));
                if ($nummer !== '' && !preg_match('/^123\d{7}$/', $nummer)) {
                    flash('Ett Swish Handel-nummer har 10 siffror och börjar med 123.');
                    till('/admin/installningar#swish');
                }
                q('UPDATE slingor SET swish_nummer = ? WHERE id = ?', [$nummer, $s['id']]);
                $fel = null;
                if (!empty($_FILES['p12']['name']) || !empty($_FILES['cert']['name']) || !empty($_FILES['nyckel']['name'])) {
                    $fel = swish_spara_cert($s, $_FILES, (string)($_POST['cert_losen'] ?? ''));
                }
                flash($fel ?? 'Swish-uppgifterna är sparade.');
                till('/admin/installningar#swish');
            case 'swish_prova':
                flash(swish_cert_info($s) ? swish_prova($s) : 'Inget certifikat uppladdat.');
                till('/admin/installningar#swish');
            case 'swish_ta_bort':
                swish_ta_bort_cert($s);
                q("UPDATE slingor SET betalning = 'test' WHERE id = ?", [$s['id']]);
                flash('Certifikatet är borttaget och tipset är i testläge.');
                till('/admin/installningar#swish');
            case 'betalning':
                // Bara huvudadmin slår på betalningen, efter en provbetalning
                if ($huvud) {
                    $pa = post('lage') === 'swish';
                    if ($pa && ($s['swish_nummer'] === '' || !swish_cert_info($s))) {
                        flash('Swish-nummer och certifikat behövs innan betalningen kan slås på.');
                    } else {
                        q('UPDATE slingor SET betalning = ? WHERE id = ?', [$pa ? 'swish' : 'test', $s['id']]);
                        flash($pa ? 'Swish-betalningen är påslagen för ' . $s['namn'] . '.' : $s['namn'] . ' är i testläge (gratis).');
                    }
                }
                till('/admin/installningar#swish');
            case 'kalla':
                $adress = post('adress');
                if ($adress !== '' && !preg_match('~^https?://~', $adress)) {
                    $adress = 'https://' . $adress;
                }
                if (!isset(KALLSORTER[post('sort')]) || post('namn') === '' || ($adress === '' && post('sort') !== 'undvik')
                    || ($adress !== '' && !filter_var($adress, FILTER_VALIDATE_URL))) {
                    flash('Fyll i sort, namn och en giltig webbadress (adressen får bara saknas under Undvik).');
                } else {
                    q('INSERT INTO tips_kallor (slinga_id, sort, namn, adress, kommentar, skapad) VALUES (?, ?, ?, ?, ?, ?)',
                        [$s['id'], post('sort'), mb_substr(post('namn'), 0, 150), mb_substr($adress, 0, 255), mb_substr(post('kommentar'), 0, 500), nu_sql()]);
                    flash('Källan är sparad. Frågeagenten använder den från nästa onsdag.');
                }
                till('/admin/installningar#kallor');
            case 'ta_bort_kalla':
                q('DELETE FROM tips_kallor WHERE id = ? AND slinga_id = ?', [(int)post('id'), $s['id']]);
                flash('Källan är borttagen.');
                till('/admin/installningar#kallor');
            case 'texter':
                if ($huvud) {
                    satt_installning('text_villkor', post('text_villkor'));
                }
                break;
            case 'vard':
                $v = strtolower(trim(post('vard')));
                if ($huvud && preg_match('/^[a-z0-9.-]+$/', $v)) {
                    q('REPLACE INTO slinga_vardar (vard, slinga_id) VALUES (?, ?)', [$v, $s['id']]);
                }
                break;
            case 'utseende':
                $fel = null;
                if (!empty($_FILES['logga']['name'])) {
                    $fel = spara_logga($s, $_FILES['logga']);
                }
                $farg = strtolower(post('farg'));
                if (post('standardfarg') || $farg === STANDARD_FARG) {
                    q("UPDATE slingor SET farg = '' WHERE id = ?", [$s['id']]);
                } elseif (preg_match('/^#[0-9a-f]{6}$/', $farg)) {
                    $las = lasbar_farg($farg);
                    q('UPDATE slingor SET farg = ? WHERE id = ?', [$las, $s['id']]);
                    if ($las !== $farg) {
                        $fel = trim(($fel ?? '') . " Färgen $farg var för ljus för vit text och är sparad lite mörkare ($las).");
                    }
                }
                flash($fel ?? 'Logga och färg är sparade.');
                till('/admin/installningar#utseende');
            case 'ta_bort_logga':
                ta_bort_logga($s);
                flash('Loggan är borttagen.');
                till('/admin/installningar#utseende');
            case 'admin':
                // Inbjudan via e-post. Lokal admin kan bara bjuda in till sitt eget tips.
                flash(bjud_in_admin(post('epost'), post('namn'), $huvud && post('huvudadmin') ? null : (int)$s['id']));
                till(post('huvudadmin') ? '/admin/tips' : '/admin/installningar');
            case 'ta_bort_admin':
                ta_bort_admin($a, (int)post('id'));
                till('/admin/installningar');
            case 'testmejl':
                // Bara huvudadmin: provar e-posttjänsten (Brevo eller mail()) mot den egna adressen
                if ($huvud) {
                    $ok = skicka_mejl($a['epost'], 'Testmejl från Veckotipset',
                        "Det här är ett testmejl från Admin → Inställningar.\n\nKom det fram fungerar sajtens e-post.\n", [], 'Veckotipset');
                    flash($ok ? 'Testmejlet är skickat till ' . $a['epost'] . '. Kolla inkorgen (och skräpposten).'
                        : 'Testmejlet kunde inte skickas: ' . ($GLOBALS['vt_senaste_mejlfel'] ?? 'okänt fel'));
                }
                till('/admin/installningar#epost');
            case 'losen':
                if (password_verify(post('nuvarande'), $a['losen_hash']) && strlen(post('nytt')) >= 12) {
                    q('UPDATE admins SET losen_hash = ? WHERE id = ?', [password_hash(post('nytt'), PASSWORD_DEFAULT), $a['id']]);
                } else {
                    flash('Fel nuvarande lösenord, eller för kort nytt lösenord (minst 12 tecken).');
                    till('/admin/installningar');
                }
                break;
        }
        flash('Sparat.');
        till('/admin/installningar');
    }
    admin_start('Inställningar', ['karta' => true]);
    echo '<section class="kort"><h1>Inställningar</h1>'
        . ($huvud ? '<p class="hjalp">Adress, betalning och e-postavsändare ställs in i config/config.php på servern.</p>' : '')
        . '<h2>Tipset</h2><form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="slinga">'
        . '<p>Adress: <a href="' . h(tips_url($s)) . '" target="_blank">' . h(tips_url($s)) . '</a></p>'
        . '<label class="falt"><span>Namn</span><input name="namn" value="' . h($s['namn']) . '"></label>'
        . '<label class="falt"><span>Ort</span><input name="ort" value="' . h($s['ort']) . '"></label>'
        . '<label class="falt"><span>Rundans längd (visas på startsidan och kartan, tomt = visas inte)</span><input name="langd" value="' . h($s['langd'] ?? '') . '" placeholder="t.ex. 2,5 km" maxlength="30"></label>'
        . '<label class="falt"><span>Pris vuxen (kr)</span><input name="pris" value="' . (int)$s['pris_vuxen'] . '" inputmode="numeric"></label>'
        . '<label class="falt"><span>Facebook-sida (tomt = visas inte)</span><input type="url" name="facebook" value="' . h(installning('facebook_' . $s['id'])) . '" placeholder="https://www.facebook.com/..."></label>'
        . '<label class="falt"><span>Instagram-sida (tomt = visas inte)</span><input type="url" name="instagram" value="' . h(installning('instagram_' . $s['id'])) . '" placeholder="https://www.instagram.com/..."></label>'
        . '<p class="hjalp">Länkarna visas i sidfoten, på avslutningen och på resultatsidan.</p>'
        . '<label class="falt"><span>Arrangör (visas i sidfoten, t.ex. klubbens namn)</span><input name="arrangor" value="' . h($s['arrangor']) . '" placeholder="' . h((string)konfig('organisation')) . '"></label>'
        . '<label class="falt"><span>Presentation (rutan på registreringen och efter sista frågan)</span><textarea name="presentation" rows="5">'
        . h(trim((string)$s['presentation']) ?: standard_presentation()) . '</textarea></label>'
        . '<p class="hjalp">Skriv t.ex. vart intäkterna går. Töm rutan för att få standardtexten tillbaka.</p>'
        . '<p class="hjalp">Var tipset startar, för kartan över alla tips på ' . h(rtrim(konfig('bas_url'), '/')) . '. Klicka på kartan för att flytta.</p>'
        . '<div class="platsval" data-platsval></div>'
        . '<div class="formular rad"><label class="falt"><span>Latitud</span><input name="lat" data-lat value="' . h((string)($s['lat'] ?? '')) . '" inputmode="decimal"></label>'
        . '<label class="falt"><span>Longitud</span><input name="lng" data-lng value="' . h((string)($s['lng'] ?? '')) . '" inputmode="decimal"></label></div>'
        . '<button class="knapp">Spara</button></form>'
        . utseende_installning($s)
        . swish_installning($s, $huvud)
        . kallor_installning($s)
        . '<h2>Admins för ' . h($s['namn']) . '</h2>' . admin_lista((int)$s['id'], $a)
        . '<form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="atgard" value="admin">'
        . '<input name="namn" placeholder="Namn" required><input type="email" name="epost" placeholder="E-post" required><button class="knapp">Bjud in admin</button></form>'
        . '<p class="hjalp">Personen får ett mejl med en länk där den väljer lösenord. Den kan sköta lappar, resultat och inställningar för ' . h($s['namn']) . '.</p>';
    if ($huvud) {
        $vardar = rader('SELECT vard FROM slinga_vardar WHERE slinga_id = ?', [$s['id']]);
        echo '<h2>Villkor och integritetstext</h2><p class="hjalp">Gäller alla tips.</p><form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="texter">'
            . '<textarea name="text_villkor" rows="14">' . h(installning('text_villkor', standardtext_villkor())) . '</textarea><button class="knapp">Spara text</button></form>';
        // Frågeagenten hämtar granskningen med den här nyckeln (frageagent/data/sajt.json)
        echo '<h2>Frågeagenten</h2><p class="hjalp">Agenterna hämtar granskningen och beställningarna och laddar upp veckopaketet med den här adressen och nyckeln. '
            . 'Lokalt ligger de i <code>frageagent/data/sajt.json</code>, i molnet i miljövariablerna VECKOTIPSET_BAS_URL och VECKOTIPSET_NYCKEL.</p><pre class="kod">{"bas_url": "' . h(rtrim(konfig('bas_url'), '/')) . '", "nyckel": "' . h(agent_nyckel()) . '"}</pre>';
        $tjanst = strtolower((string)(konfig('epost_tjanst') ?? 'mail'));
        echo '<h2 id="epost">E-post</h2><p class="hjalp">Sajten skickar mejl som <code>' . h((string)konfig('epost_fran')) . '</code> via '
            . ($tjanst === 'brevo' ? 'Brevo' : 'serverns mail()') . ' (ställs in i <code>config.php</code>). Testmejlet går till din adress, '
            . h($a['epost']) . '.</p><form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="testmejl">'
            . '<button class="knapp sekundar">Skicka testmejl</button></form>';
        echo '<details><summary>Äldre: värdnamn som visar det här tipset</summary><p class="hjalp">Används inte längre – tipsen har egna sökvägar. '
            . 'Ett värdnamn här styr bara vilket tips admin och agenterna utgår från.</p><ul>';
        foreach ($vardar as $v) {
            echo '<li><code>' . h($v['vard']) . '</code></li>';
        }
        echo '</ul><form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="atgard" value="vard">'
            . '<input name="vard" placeholder="t.ex. ronneby.veckotipset.se"><button class="knapp">Lägg till</button></form></details>';
    }
    echo '<h2>Byt ditt lösenord</h2><form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="losen">'
        . '<label class="falt"><span>Nuvarande</span><input type="password" name="nuvarande" autocomplete="current-password"></label>'
        . '<label class="falt"><span>Nytt (minst 12 tecken)</span><input type="password" name="nytt" autocomplete="new-password"></label><button class="knapp">Byt lösenord</button></form>';
    echo '</section>';
    sida_slut();
}

// ================================================================== API för sociala medier-agenten
/** Facebook-agenten lokalt har api_nyckel, agenterna i molnet agent_nyckel (2026-12-21). Båda räcker här. */
function sammanstallning_nyckel_ok(): bool
{
    $n = (string)($_GET['nyckel'] ?? '');
    return $n !== '' && (hash_equals((string)konfig('api_nyckel'), $n) || hash_equals(agent_nyckel(), $n));
}

function api_sammanstallning(): void
{
    if (!sammanstallning_nyckel_ok()) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    $s = slinga();
    foreach (jobb_autopublicera($s) as $rad) { // ifall jobbet inte har gått sedan kl. 04
        logg('sammanställning: ' . $rad);
    }
    // ?vecka=ÅÅÅÅ-MM-DD (rundans lördag) väljer en viss vecka; annars den senast publicerade.
    $vecka = (string)($_GET['vecka'] ?? '');
    $runda = preg_match('/^\d{4}-\d{2}-\d{2}$/', $vecka)
        ? rad("SELECT * FROM rundor WHERE slinga_id = ? AND status = 'publicerad' AND vecka = ?", [$s['id'], $vecka])
        : rad("SELECT * FROM rundor WHERE slinga_id = ? AND status = 'publicerad' ORDER BY vecka DESC LIMIT 1", [$s['id']]);
    if (!$runda) {
        json_svar(['fel' => 'Inget publicerat resultat'], 404);
    }
    $ut = ['slinga' => $s['namn'], 'vecka' => $runda['vecka'], 'priser' => $runda['priser'], 'resultat_url' => url('/resultat/' . $runda['vecka'])];
    // Publika flöden: bara vuxna, och bara förnamn + initial. Barnens listor och antalet deltagare lämnar aldrig sajten här.
    $lista = veckoresultat($runda, 'Vuxen');
    $ut['topp10'] = array_map(fn($r) => ['placering' => $r['placering'], 'namn' => namn_med_initial($r['namn']), 'poang' => $r['poang']],
        array_slice($lista, 0, 10));
    $ut['tioveckor'] = array_map(fn($r) => ['placering' => $r['placering'], 'namn' => namn_med_initial($r['namn']), 'summa' => $r['summa']],
        array_slice(tioveckorslista((int)$s['id'], $runda['vecka'], 'Vuxen'), 0, 10));
    $ut['overlamningar'] = rader('SELECT mottagare, belopp, datum FROM overlamningar WHERE publicerad = 1 AND (slinga_id IS NULL OR slinga_id = ?) ORDER BY datum DESC LIMIT 5', [$s['id']]);
    $ut['bilder'] = array_map(fn($b) => url('/api/bild/' . $runda['id'] . '/' . rawurlencode($b['fil']) . '?nyckel=' . rawurlencode((string)$_GET['nyckel'])),
        rader('SELECT b.fil FROM bilder b JOIN registreringar rg ON rg.id = b.registrering_id WHERE rg.runda_id = ?', [$runda['id']]));
    json_svar($ut);
}

/** "Anna-Karin von Schmidt" -> "Anna-Karin S." (förnamn + initial i efternamnet). */
function namn_med_initial(string $namn): string
{
    // Bara ord med bokstäver räknas, så att emojis och tecken ("Martin ✌️") aldrig blir en initial.
    $delar = array_values(array_filter(preg_split('/\s+/u', trim($namn)) ?: [], fn($d) => preg_match('/\p{L}/u', $d) === 1));
    $fornamn = $delar[0] ?? trim($namn);
    if (count($delar) < 2 || !preg_match('/\p{L}/u', $delar[count($delar) - 1], $m)) {
        return $fornamn;
    }
    return $fornamn . ' ' . mb_strtoupper($m[0]) . '.';
}

function api_bild_fil(int $runda_id, string $fil): void
{
    if (!sammanstallning_nyckel_ok() || !preg_match('/^[0-9]+-[a-f0-9]+\.(jpg|jpeg|png|webp)$/', $fil)) {
        http_response_code(403);
        exit;
    }
    $sokvag = __DIR__ . '/../data/bilder/' . $runda_id . '/' . $fil;
    if (!is_file($sokvag)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . (mime_content_type($sokvag) ?: 'image/jpeg'));
    readfile($sokvag);
    exit;
}

/** Swish-delen av Inställningar: nummer, certifikat, prov och (för huvudadmin) att slå på betalningen. */
function swish_installning(array $s, bool $huvud): string
{
    $info = swish_cert_info($s);
    $pa = betalning_aktiv($s);
    $ut = '<h2 id="swish">Swish</h2>'
        . '<p>Betalning: <strong>' . ($pa ? 'Påslagen – vuxna betalar ' . (int)$s['pris_vuxen'] . ' kr till ' . h(chunk_split($s['swish_nummer'], 3, ' ')) : 'Testläge – ingen betalning, alla går gratis') . '</strong></p>'
        . '<p class="hjalp">Pengarna går direkt till tipsets eget Swish Handel-nummer. Klubben skaffar Swish Handel via sin bank och hämtar ett '
        . 'certifikat i Swish Certificate Management. Ladda upp det här, antingen som .p12-fil eller som certifikat och privat nyckel (.pem). '
        . 'Nyckeln sparas krypterad på servern.</p>'
        . ($info ? '<p>Certifikat: <strong>' . h($info['agare'] ?: $info['cn']) . '</strong>' . ($info['cn'] && $info['agare'] ? ' (' . h($info['cn']) . ')' : '')
            . ', gäller till ' . h($info['giltig_till']) . (strtotime($info['giltig_till']) < nu()->modify('+30 days')->getTimestamp() ? ' <strong class="fel">– förnya snart!</strong>' : '') . '</p>'
            : '<p>Certifikat: <em>inget uppladdat</em></p>')
        . '<form method="post" enctype="multipart/form-data" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="swish">'
        . '<label class="falt"><span>Swish Handel-nummer</span><input name="swish_nummer" value="' . h($s['swish_nummer']) . '" placeholder="123xxxxxxx" inputmode="numeric"></label>'
        . '<details' . ($info ? '' : ' open') . '><summary>' . ($info ? 'Byt certifikat' : 'Ladda upp certifikat') . '</summary>'
        . '<label class="falt"><span>.p12-fil</span><input type="file" name="p12" accept=".p12,.pfx"></label>'
        . '<p class="hjalp">… eller båda dessa:</p>'
        . '<label class="falt"><span>Certifikat (.pem)</span><input type="file" name="cert" accept=".pem,.crt,.cer"></label>'
        . '<label class="falt"><span>Privat nyckel (.pem/.key)</span><input type="file" name="nyckel" accept=".pem,.key"></label>'
        . '<label class="falt"><span>Lösenord till filen (om den har ett)</span><input type="password" name="cert_losen" autocomplete="off"></label></details>'
        . '<button class="knapp">Spara Swish</button></form>';
    if ($info) {
        $ut .= '<div class="knapprad"><form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="swish_prova"><button class="knapp liten sekundar">Prova certifikatet mot Swish</button></form>'
            . '<form method="post" class="inline" onsubmit="return confirm(\'Ta bort certifikatet? Tipset går över till testläge.\')">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="swish_ta_bort"><button class="knapp liten fara">Ta bort certifikatet</button></form></div>';
    }
    if ($huvud) {
        $ut .= '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="betalning">'
            . '<input type="hidden" name="lage" value="' . ($s['betalning'] === 'swish' ? 'test' : 'swish') . '">'
            . '<button class="knapp ' . ($s['betalning'] === 'swish' ? 'fara' : '') . '"' . (!$info || $s['swish_nummer'] === '' ? ' disabled' : '') . '>'
            . ($s['betalning'] === 'swish' ? 'Stäng av betalningen (testläge)' : 'Slå på Swish-betalningen') . '</button>'
            . '<p class="hjalp">Bara huvudadmin. Slå på först när en provbetalning har gått igenom.</p></form>';
    } else {
        $ut .= '<p class="hjalp">Huvudadmin slår på betalningen när certifikatet är provat.</p>';
    }
    return $ut;
}

/** Sorter av källor för tipsets lokala frågor, med förklaring till lokal admin. */
const KALLSORTER = [
    'klubb' => ['Klubbens nyheter', 'T.ex. idrottsklubbens egen nyhetssida.'],
    'nyheter' => ['Nyheter', 'Lokaltidning, kommunens nyheter, föreningar – för positiva lokala nyheter.'],
    'evenemang' => ['Evenemang', 'Evenemangskalendrar – för frågor om kommande evenemang i orten.'],
    'fakta' => ['Fakta om orten', 'Hembygdsförening, historia, natur – för "visste du att"-frågor.'],
    'undvik' => ['Undvik', 'Källor eller ämnen frågeagenten inte ska använda. Adress behövs inte.'],
];

/** Inställningar: källor som frågeagenten använder för tipsets lokala fråga. */
function kallor_installning(array $s): string
{
    $lista = rader('SELECT * FROM tips_kallor WHERE slinga_id = ? ORDER BY FIELD(sort, \'klubb\', \'nyheter\', \'evenemang\', \'fakta\', \'undvik\'), namn', [$s['id']]);
    $ut = '<h2 id="kallor">Källor för lokala frågor</h2>'
        . '<p class="hjalp">Frågeagenten tar varje vecka fram en lokal fråga för vuxna och en för barn, på en ny lapp varje vecka, med de här källorna. '
        . 'Den använder bara positiva nyheter – aldrig brott, olyckor eller sjukdom – och kontrollerar fakta mot minst två källor.</p>';
    if ($lista) {
        $ut .= '<table class="tabell"><tr><th>Sort</th><th>Källa</th><th>Bra för</th><th></th></tr>';
        foreach ($lista as $k) {
            $ut .= '<tr><td>' . h(KALLSORTER[$k['sort']][0] ?? $k['sort']) . '</td><td>'
                . ($k['adress'] !== '' ? '<a href="' . h($k['adress']) . '" target="_blank" rel="noopener">' . h($k['namn']) . '</a>' : h($k['namn'])) . '</td>'
                . '<td>' . h($k['kommentar']) . '</td><td><form method="post" class="inline">' . csrf_falt()
                . '<input type="hidden" name="atgard" value="ta_bort_kalla"><input type="hidden" name="id" value="' . (int)$k['id'] . '">'
                . '<button class="knapp liten fara">Ta bort</button></form></td></tr>';
        }
        $ut .= '</table>';
    } else {
        $ut .= '<p><em>Inga källor än.</em> Utan källor får tipset ingen egen lokal fråga – lappen får då en gemensam fråga.</p>';
    }
    $ut .= '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="kalla">'
        . '<label class="falt"><span>Sort</span><select name="sort">';
    foreach (KALLSORTER as $k => [$namn, $hjalp]) {
        $ut .= '<option value="' . $k . '">' . h($namn) . ' – ' . h($hjalp) . '</option>';
    }
    return $ut . '</select></label>'
        . '<div class="formular rad"><label class="falt"><span>Namn</span><input name="namn" required placeholder="T.ex. Karlskrona IK – nyheter"></label>'
        . '<label class="falt"><span>Webbadress</span><input name="adress" placeholder="https://…"></label></div>'
        . '<label class="falt"><span>Bra för (frivilligt)</span><input name="kommentar" placeholder="T.ex. matchresultat, jubileer, ungdomsverksamhet"></label>'
        . '<button class="knapp">Lägg till källa</button></form>';
}

/** Inställningar: tipsets logga och temafärg, med förhandsvisning. */
function utseende_installning(array $s): string
{
    $farg = $s['farg'] !== '' ? $s['farg'] : STANDARD_FARG;
    $lu = logga_url($s);
    $ut = '<h2 id="utseende">Logga och färg</h2>'
        . '<p class="hjalp">Loggan visas i sidhuvudet, på tipsets startsida och i listan över alla tips. Färgen används för sidhuvud, knappar och länkar. '
        . 'Är färgen för ljus för vit text gör sajten den lite mörkare.</p>'
        . '<div class="utseende-forhand" data-forhand><div class="topp" style="background:' . h($farg) . '"><span class="logga">'
        . ($lu !== '' ? '<img class="loggabild" src="' . h($lu) . '" alt="">' : '') . h($s['namn']) . '</span></div>'
        . '<span class="knapp" style="background:' . h($farg) . '">Så här ser en knapp ut</span></div>'
        . '<form method="post" enctype="multipart/form-data" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="utseende">'
        . '<label class="falt"><span>' . ($lu !== '' ? 'Byt logga' : 'Logga') . ' (PNG, JPG eller WebP – helst med genomskinlig bakgrund)</span>'
        . '<input type="file" name="logga" accept="image/png,image/jpeg,image/webp"></label>'
        . '<div class="falt"><span>Temafärg</span><div class="fargrad"><input type="color" name="farg" value="' . h($farg) . '" data-farg>'
        . '<label><input type="checkbox" name="standardfarg" value="1"> Återställ till Veckotipsets blå</label></div></div>'
        . '<button class="knapp">Spara logga och färg</button></form>';
    if ($lu !== '') {
        $ut .= '<form method="post" class="inline" onsubmit="return confirm(\'Ta bort loggan?\')">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="ta_bort_logga"><button class="knapp liten fara">Ta bort loggan</button></form>';
    }
    return $ut;
}
