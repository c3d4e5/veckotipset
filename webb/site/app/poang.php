<?php
declare(strict_types=1);

/**
 * Rättar ett svar. Returnerar [ratt (1/0/null), avstand_km (geo) eller null].
 * null = gick inte att rätta nu (landsuppslag misslyckades) – rättas om av jobbet på fredagen.
 */
function ratta(array $f, string $svar): array
{
    switch ($f['svarstyp']) {
        case 'GeoPunkt':
        case 'GeoOmråde':
            if (!preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/', $svar, $m)) {
                return [0, null];
            }
            [$lat, $lon] = [(float)$m[1], (float)$m[2]];
            if ($f['svarstyp'] === 'GeoOmråde' && preg_match('/^[A-Z]{2}$/', $f['ratt'])) {
                $land = land_for_punkt($lat, $lon);
                if ($land === null) {
                    return [null, null];
                }
                return [$land === $f['ratt'] ? 1 : 0, null];
            }
            if ($f['lat'] === null || $f['grans_km'] === null) {
                return [null, null];
            }
            $km = avstand_m($lat, $lon, (float)$f['lat'], (float)$f['lon']) / 1000;
            return [$km <= (float)$f['grans_km'] ? 1 : 0, round($km, 2)];
        case 'Tal':
            return [null, null]; // utslagsfrågan ger inga poäng
        default:
            return [strcasecmp(trim($svar), trim($f['ratt'])) === 0 ? 1 : 0, null];
    }
}

/** Landskod (t.ex. SE) för en punkt, via OpenStreetMap Nominatim. Cachas. null om uppslaget misslyckas. */
function land_for_punkt(float $lat, float $lon): ?string
{
    $nyckel = sprintf('land:%.3f,%.3f', $lat, $lon);
    $cache = installning($nyckel);
    if ($cache !== '') {
        return $cache === '-' ? '' : $cache;
    }
    $url = konfig('nominatim_url') . '?' . http_build_query(['lat' => $lat, 'lon' => $lon, 'format' => 'jsonv2', 'zoom' => 3]);
    $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' =>
        'User-Agent: Veckotipset/1.0 (' . (konfig('nominatim_kontakt') ?: 'tipspromenad') . ")\r\nAccept-Language: sv\r\n"]]);
    $svar = @file_get_contents($url, false, $ctx);
    if ($svar === false) {
        return null;
    }
    $data = json_decode($svar, true);
    if (!is_array($data)) {
        return null;
    }
    $kod = strtoupper($data['address']['country_code'] ?? '');
    satt_installning($nyckel, $kod === '' ? '-' : $kod); // '-' = hav eller utanför alla länder
    if ($kod !== '' && !empty($data['address']['country'])) {
        // Svenska namnet, för länder som saknas i landnamn()
        $GLOBALS['vt_landnamn'][$kod] = mb_substr((string)$data['address']['country'], 0, 100);
        satt_installning('landnamn:' . $kod, $GLOBALS['vt_landnamn'][$kod]);
    }
    return $kod;
}

/** Rättar om svar som inte gick att rätta direkt (t.ex. när Nominatim inte svarade). */
function ratta_om_saknade(int $runda_id): int
{
    $n = 0;
    foreach (rader('SELECT f.*, s.id AS svar_id, s.svar AS deltagarsvar FROM svar s JOIN fragor f ON f.id = s.fraga_id
                    WHERE f.runda_id = ? AND s.ratt IS NULL AND f.svarstyp <> \'Tal\'', [$runda_id]) as $r) {
        [$ratt, $km] = ratta($r, $r['deltagarsvar']);
        if ($ratt !== null) {
            q('UPDATE svar SET ratt = ?, avstand_km = COALESCE(?, avstand_km) WHERE id = ?', [$ratt, $km, $r['svar_id']]);
            $n++;
        }
        usleep(1100000); // Nominatim tillåter högst ett anrop per sekund
    }
    return $n;
}

/**
 * Veckans resultat för en grupp, sorterat på poäng. Vuxna: lika poäng avgörs av avståndet i veckans geografifråga
 * (GeoPunkt – närmast rätt punkt vinner, Martin 2026-12-20); är även det lika, eller saknas svaret, avgör lotten.
 * Barn: lotten avgör. Lotten dras första gången resultatet räknas och sparas i registreringen.
 */
function veckoresultat(array $runda, string $grupp): array
{
    return resultatrader($runda, $grupp, false);
}

/** Resultat som admin har tagit bort ur listorna (med poäng, anledning och tid). Placering saknas. */
function borttagna_resultat(array $runda, string $grupp): array
{
    return resultatrader($runda, $grupp, true);
}

/** Deltagarens resultat en vecka även om det är borttaget ur listan: ['poang', 'placering' (null om borttaget), 'borttagen']. */
function eget_veckoresultat(array $runda, string $grupp, int $deltagare_id): ?array
{
    foreach ([false, true] as $borttagna) {
        foreach (resultatrader($runda, $grupp, $borttagna) as $r) {
            if ((int)$r['deltagare_id'] === $deltagare_id) {
                return $r + ['borttagen' => $borttagna];
            }
        }
    }
    return null;
}

/**
 * Raderar ett borttaget resultat helt så att deltagaren kan gå rundan igen: svaren, frågevisningarna (timern) och
 * veckans bilder. Anmälan och betalningen finns kvar. Returnerar false om resultatet inte är borttaget i den rundan.
 */
function radera_resultat_helt(int $reg_id, int $runda_id): bool
{
    if (!rad('SELECT id FROM registreringar WHERE id = ? AND runda_id = ? AND borttagen_tid IS NOT NULL', [$reg_id, $runda_id])) {
        return false;
    }
    foreach (rader('SELECT fil FROM bilder WHERE registrering_id = ?', [$reg_id]) as $b) {
        @unlink(__DIR__ . '/../data/bilder/' . $runda_id . '/' . basename($b['fil']));
    }
    q('DELETE FROM bilder WHERE registrering_id = ?', [$reg_id]);
    q('DELETE FROM svar WHERE registrering_id = ?', [$reg_id]);
    q('DELETE FROM visningar WHERE registrering_id = ?', [$reg_id]);
    q('UPDATE registreringar SET klar_tid = NULL, utslag_svar = NULL, lott = NULL, borttagen_tid = NULL, borttagen_anledning = NULL WHERE id = ?', [$reg_id]);
    return true;
}

function resultatrader(array $runda, string $grupp, bool $borttagna): array
{
    $rader = rader('SELECT r.id AS reg_id, r.klar_tid, r.lott, r.borttagen_tid, r.borttagen_anledning, d.id AS deltagare_id, d.namn,
                       COALESCE(SUM(s.ratt), 0) AS poang, COUNT(s.id) AS antal_svar
                    FROM registreringar r
                    JOIN deltagare d ON d.id = r.deltagare_id
                    LEFT JOIN svar s ON s.registrering_id = r.id AND s.ratt IS NOT NULL
                    WHERE r.runda_id = ? AND r.grupp = ? AND r.betalstatus IN (\'betald\',\'gratis\',\'test\')
                      AND r.borttagen_tid IS ' . ($borttagna ? 'NOT NULL' : 'NULL') . '
                    GROUP BY r.id
                    HAVING antal_svar > 0', [$runda['id'], $grupp]);
    // Vuxnas veckans geografifråga med en exakt punkt (lägsta lappen om det skulle finnas flera)
    $geo = $grupp === 'Vuxen' ? varde("SELECT id FROM fragor WHERE runda_id = ? AND grupp = 'Vuxen' AND vald = 1
                                        AND svarstyp = 'GeoPunkt' ORDER BY veckans DESC, nr LIMIT 1", [$runda['id']]) : null;
    $km = [];
    if ($geo) {
        foreach (rader('SELECT registrering_id, avstand_km FROM svar WHERE fraga_id = ? AND avstand_km IS NOT NULL', [$geo]) as $s) {
            $km[(int)$s['registrering_id']] = (float)$s['avstand_km'];
        }
    }
    foreach ($rader as &$r) {
        $r['poang'] = (int)$r['poang'];
        $r['geo_km'] = $km[(int)$r['reg_id']] ?? null;
        if ($r['lott'] === null) {
            $r['lott'] = random_int(1, 1000000);
            q('UPDATE registreringar SET lott = ? WHERE id = ?', [$r['lott'], $r['reg_id']]);
        }
        $r['klar'] = $r['klar_tid'] ?? '9999-12-31';
    }
    unset($r);
    // Saknat avstånd sorteras sist bland dem med samma poäng
    usort($rader, fn($a, $b) => [$b['poang'], $a['geo_km'] ?? INF, (int)$a['lott']] <=> [$a['poang'], $b['geo_km'] ?? INF, (int)$b['lott']]);
    foreach ($rader as $i => &$r) {
        $r['placering'] = $borttagna ? null : $i + 1;
        $r['visningsnamn'] = $grupp === 'Barn' ? fornamn($r['namn']) : $r['namn'];
    }
    return $rader;
}

function fornamn(string $namn): string
{
    return explode(' ', trim($namn))[0];
}

/**
 * 10-veckorslistan: summan av de 9 bästa rundorna av de senaste 10 publicerade veckorna (en missad vecka = 0).
 * Lika summa: flest rundor med 13 rätt, sedan bästa enskilda vecka.
 */
function tioveckorslista(int $slinga_id, string $till_lordag, string $grupp): array
{
    $rundor = rader('SELECT * FROM rundor WHERE slinga_id = ? AND vecka <= ? AND vecka > ? AND status = \'publicerad\' ORDER BY vecka DESC',
        [$slinga_id, $till_lordag, (new DateTimeImmutable($till_lordag))->modify('-70 days')->format('Y-m-d')]);
    $per = [];
    foreach ($rundor as $runda) {
        foreach (veckoresultat($runda, $grupp) as $r) {
            $per[$r['deltagare_id']]['namn'] = $r['visningsnamn'];
            $per[$r['deltagare_id']]['veckor'][] = $r['poang'];
        }
    }
    $lista = [];
    foreach ($per as $id => $p) {
        $v = $p['veckor'];
        $v = array_merge($v, array_fill(0, max(0, 10 - count($v)), 0)); // missade veckor räknas som 0
        rsort($v);
        $lista[] = ['deltagare_id' => $id, 'namn' => $p['namn'], 'summa' => array_sum(array_slice($v, 0, 9)),
            'fulla' => count(array_filter($p['veckor'], fn($x) => $x >= 13)), 'basta' => max($p['veckor']), 'antal' => count($p['veckor'])];
    }
    usort($lista, fn($a, $b) => [$b['summa'], $b['fulla'], $b['basta']] <=> [$a['summa'], $a['fulla'], $a['basta']]);
    foreach ($lista as $i => &$r) {
        $r['placering'] = $i + 1;
    }
    return $lista;
}
