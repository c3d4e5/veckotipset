<?php
declare(strict_types=1);

/** Läser första bladet i en xlsx-fil till en lista av rader (assoc på rubrikraden). Kräver ZipArchive. */
function las_xlsx(string $fil): array
{
    $zip = new ZipArchive();
    if ($zip->open($fil) !== true) {
        throw new RuntimeException('fragor.xlsx går inte att öppna.');
    }
    $delade = [];
    if (($x = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($x);
        foreach ($sx->si as $si) {
            $t = '';
            if (isset($si->t)) {
                $t = (string)$si->t;
            }
            foreach ($si->r as $r) {
                $t .= (string)$r->t;
            }
            $delade[] = $t;
        }
    }
    $bladfil = 'xl/worksheets/sheet1.xml';
    if (($wb = $zip->getFromName('xl/workbook.xml')) !== false && ($rels = $zip->getFromName('xl/_rels/workbook.xml.rels')) !== false) {
        $wbx = simplexml_load_string($wb);
        $wbx->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $forsta = $wbx->xpath('//m:sheets/m:sheet')[0] ?? null;
        if ($forsta) {
            $rid = (string)$forsta->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach (simplexml_load_string($rels)->Relationship as $rel) {
                if ((string)$rel['Id'] === $rid) {
                    $mal = ltrim((string)$rel['Target'], '/');
                    $bladfil = str_starts_with($mal, 'xl/') ? $mal : 'xl/' . $mal;
                }
            }
        }
    }
    $blad = $zip->getFromName($bladfil);
    $zip->close();
    if ($blad === false) {
        throw new RuntimeException('Hittade inget blad i fragor.xlsx.');
    }
    $sx = simplexml_load_string($blad);
    $tabell = [];
    foreach ($sx->sheetData->row as $row) {
        $rad = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $kol = kolumnindex(preg_replace('/\d+/', '', $ref));
            $typ = (string)$c['t'];
            $v = match ($typ) {
                's' => $delade[(int)$c->v] ?? '',
                'inlineStr' => (string)($c->is->t ?? ''),
                'b' => ((string)$c->v) === '1' ? 'TRUE' : 'FALSE',
                default => (string)$c->v,
            };
            $rad[$kol] = $v;
        }
        $tabell[] = $rad;
    }
    if (!$tabell) {
        return [];
    }
    $rubriker = array_map('trim', $tabell[0]);
    $ut = [];
    foreach (array_slice($tabell, 1) as $rad) {
        $post = [];
        foreach ($rubriker as $i => $namn) {
            $post[$namn] = trim((string)($rad[$i] ?? ''));
        }
        if (implode('', $post) !== '') {
            $ut[] = $post;
        }
    }
    return $ut;
}

function kolumnindex(string $bokstaver): int
{
    $n = 0;
    foreach (str_split(strtoupper($bokstaver)) as $b) {
        $n = $n * 26 + (ord($b) - 64);
    }
    return $n - 1;
}

/**
 * Flera tips (2026-12-17): tolv lappar har gemensamma frågor som är likadana i alla tips, en lapp har tipsets egen lokala fråga.
 * Paketet läses in i varje aktivt tips runda för veckan. Rader med kolumnen Slinga satt hör bara till det tipset.
 *
 * Lokalfrågan byter lapp varje vecka (Martin 2026-12-31), samma lapp i alla tips. Lapp 3 är alltid "Vilket djur"-frågan.
 * Frågeagenten hämtar lappen härifrån (/api/agent/tips), så ordningen finns bara här. Ändra den inte för en vecka som
 * redan har fått sina frågor. Rundor före LOKAL_LAPP_FRAN har lokalfrågan på lapp 13.
 */
const LOKAL_LAPP_FRAN = '2027-01-16';
const LOKAL_LAPP_ORDNING = [6, 11, 2, 9, 13, 4, 8, 1, 12, 5, 10, 7];

/** Lappen med tipsets lokala fråga i veckans runda ($vecka = rundans lördag). */
function lokal_lapp(string $vecka): int
{
    if ($vecka < LOKAL_LAPP_FRAN) {
        return 13;
    }
    $dagar = (int)(new DateTimeImmutable(LOKAL_LAPP_FRAN . ' UTC'))->diff(new DateTimeImmutable($vecka . ' UTC'))->days;
    return LOKAL_LAPP_ORDNING[intdiv($dagar, 7) % count(LOKAL_LAPP_ORDNING)];
}

/** Ligger frågan på den lokala lappen i sin runda? */
function pa_lokal_lapp(array $f): bool
{
    static $lappar = [];
    $rid = (int)$f['runda_id'];
    $lappar[$rid] ??= lokal_lapp((string)varde('SELECT vecka FROM rundor WHERE id = ?', [$rid]));
    return (int)$f['nr'] === $lappar[$rid];
}

/** Veckans rundor i alla aktiva tips. $skapa: skapa rundor som saknas. */
function veckans_rundor(string $vecka, bool $skapa = false): array
{
    $ut = [];
    foreach (rader('SELECT * FROM slingor WHERE aktiv = 1 ORDER BY id') as $s) {
        if ($r = hamta_runda((int)$s['id'], $vecka, $skapa)) {
            $ut[] = $r;
        }
    }
    return $ut;
}

function runda_har_svar(array $runda): bool
{
    return (int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ?', [$runda['id']]) > 0;
}

/** Läser in paketet i alla aktiva tips. Rundor där någon redan har svarat hoppas över. $behall: se importera_veckopaket(). */
function importera_veckopaket_alla(string $vecka, string $zipfil, bool $behall = false): string
{
    $klara = $hoppade = [];
    $antal = ['fragor' => 0, 'bilder' => 0];
    foreach (veckans_rundor($vecka, true) as $r) {
        $namn = (string)varde('SELECT namn FROM slingor WHERE id = ?', [$r['slinga_id']]);
        if (runda_har_svar($r)) {
            $hoppade[] = $namn;
            continue;
        }
        $antal = importera_veckopaket($r, $zipfil, $behall);
        $lokala = (int)varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ? AND lokal = 1 AND vald = 1', [$r['id']]);
        $klara[] = $namn . ($lokala ? '' : ' (ingen egen lokal fråga – lapp ' . lokal_lapp($vecka) . ' fick en gemensam reserv)');
    }
    return "Importerade {$antal['fragor']} frågor och {$antal['bilder']} bilder till " . implode(', ', $klara) . '.'
        . ($hoppade ? ' Hoppade över ' . implode(', ', $hoppade) . ' – där har någon redan svarat.' : '')
        . ' Granska och godkänn de gemensamma frågorna.';
}

/**
 * Frågeagenten laddar upp veckans paket (2026-12-19): POST /api/agent/veckopaket?nyckel=…&vecka=YYYY-MM-DD med zip-filen
 * i fältet "paket". Läses in som utkast i alla aktiva tips, precis som uppladdningen under Admin → Frågor. En vecka där
 * någon runda redan är godkänd eller publicerad rörs inte – då måste admin göra om den till utkast först. Har admin börjat
 * granska behålls det admin har gjort. Med reserv=1&namn=… är det i stället den granskade reservomgången (skyddsnat.php).
 */
function api_agent_veckopaket(): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    if (($_GET['reserv'] ?? '') === '1') {
        $fil = $_FILES['paket'] ?? null;
        if (!$fil || $fil['error'] !== UPLOAD_ERR_OK) {
            json_svar(['fel' => 'Ingen fil kom fram i fältet "paket" (max ' . ini_get('upload_max_filesize') . ').'], 400);
        }
        try {
            $text = spara_reservomgang($fil['tmp_name'], mb_substr((string)($_GET['namn'] ?? ''), 0, 60));
        } catch (RuntimeException $e) {
            json_svar(['fel' => $e->getMessage()], 422);
        }
        logg('reservomgång uppladdad');
        json_svar(['ok' => true, 'meddelande' => $text]);
    }
    $vecka = (string)($_GET['vecka'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $vecka) || (new DateTimeImmutable($vecka))->format('N') !== '6') {
        json_svar(['fel' => 'vecka ska vara en lördag, YYYY-MM-DD'], 400);
    }
    if ($vecka < rundans_lordag()) {
        json_svar(['fel' => "Rundan $vecka har redan börjat eller är över – paketet laddas inte upp."], 409);
    }
    $fil = $_FILES['paket'] ?? null;
    if (!$fil || $fil['error'] !== UPLOAD_ERR_OK) {
        json_svar(['fel' => 'Ingen fil kom fram i fältet "paket" (max ' . ini_get('upload_max_filesize') . ').'], 400);
    }
    $lasta = [];
    foreach (veckans_rundor($vecka) as $r) {
        if ($r['status'] !== 'utkast') {
            $lasta[] = (string)varde('SELECT namn FROM slingor WHERE id = ?', [$r['slinga_id']]) . " ({$r['status']})";
        }
    }
    if ($lasta) {
        json_svar(['fel' => 'Rundan är redan godkänd i ' . implode(', ', $lasta) . ' – paketet laddas inte upp. '
            . 'Admin kan göra om rundan till utkast och ladda upp paketet själv.'], 409);
    }
    try {
        $text = importera_veckopaket_alla($vecka, $fil['tmp_name'], true);
    } catch (Throwable $e) {
        json_svar(['fel' => $e->getMessage()], 422);
    }
    json_svar(['ok' => true, 'vecka' => $vecka, 'meddelande' => $text]);
}

/**
 * Den lokala lappen utan fråga (tipset saknar lokal fråga): lägg dit en gemensam reserv som inte används i något tips den veckan.
 */
function fyll_lokal_lapp(array $runda, ?array $lappar = null): void
{
    foreach (['Vuxen', 'Barn'] as $g) {
      foreach ($lappar ?? [lokal_lapp((string)$runda['vecka'])] as $lapp) {
        if (varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ?', [$runda['id'], $g, $lapp])) {
            continue;
        }
        $r = rad("SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 0 AND lokal = 0 AND granskning NOT IN ('kastad', 'parkerad') AND svarstyp = 'Flerval' AND kategori <> 'Vilket djur'
                  AND extern_id NOT IN (SELECT f2.extern_id FROM fragor f2 JOIN rundor r2 ON r2.id = f2.runda_id WHERE r2.vecka = ? AND f2.vald = 1 AND f2.extern_id <> '')
                  ORDER BY id LIMIT 1", [$runda['id'], $g, $runda['vecka']]);
        if ($r) {
            q('UPDATE fragor SET vald = 1, nr = ?, veckans = 0 WHERE id = ?', [$lapp, $r['id']]);
        }
      }
    }
}

/**
 * Lägger in veckans gemensamma frågor i ett tips som saknar dem (t.ex. ett tips som skapats efter uppladdningen).
 * Kopierar från ett annat tips runda samma vecka, med granskningen, men utan det tipsets lokala frågor.
 */
function fordela_fragor(array $fran, array $till): void
{
    if (runda_har_svar($till)) {
        throw new RuntimeException('Någon har redan svarat i det tipset – frågorna kan inte bytas ut.');
    }
    $kol = array_values(array_filter(array_column(rader('SHOW COLUMNS FROM fragor'), 'Field'), fn($k) => !in_array($k, ['id', 'runda_id'], true)));
    $lista = implode(', ', array_map(fn($k) => "`$k`", $kol));
    db()->beginTransaction();
    q('DELETE FROM fragor WHERE runda_id = ?', [$till['id']]);
    q("INSERT INTO fragor (runda_id, $lista) SELECT ?, $lista FROM fragor WHERE runda_id = ? AND lokal = 0", [$till['id'], $fran['id']]);
    q('UPDATE fragor SET vald = 0, nr = NULL, granskning = \'\' WHERE runda_id = ? AND nr = ?', [$till['id'], lokal_lapp((string)$till['vecka'])]);
    q("UPDATE rundor SET status = 'utkast' WHERE id = ?", [$till['id']]);
    db()->commit();
    kopiera_media($fran, $till);
    // Äldre rundor kan ha flera lokala frågor – de lapparna får också gemensamma reserver
    fyll_lokal_lapp($till, range(1, 13));
    // Godkänd i det andra tipset och komplett här: godkänd även här
    if ($fran['status'] !== 'utkast' && !kontrollera_runda($till = hamta_runda((int)$till['slinga_id'], $till['vecka']))) {
        q("UPDATE rundor SET status = 'klar' WHERE id = ?", [$till['id']]);
    }
}

function kopiera_media(array $fran, array $till, ?string $fil = null): void
{
    $kalla = __DIR__ . '/../media/' . media_mapp((int)$fran['id']);
    $mal = __DIR__ . '/../media/' . media_mapp((int)$till['id']);
    if (!is_dir($mal)) {
        mkdir($mal, 0775, true);
    }
    $filer = $fil !== null ? [$kalla . '/' . $fil] : (glob($kalla . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG}', GLOB_BRACE) ?: []);
    foreach ($filer as $f) {
        if (is_file($f) && !is_file($mal . '/' . basename($f))) {
            copy($f, $mal . '/' . basename($f));
        }
    }
}

/** Frågor som admin själv har granskat eller ändrat (SQL-villkor). Agenterna rör dem aldrig (Martin 2027-01-02). */
const FRAGA_RORD = "granskning <> 'parkerad' AND (granskning IN ('godkand', 'kastad') OR andrad = 1 OR COALESCE(kommentar, '') <> '')";

/**
 * Importerar ett veckopaket (zip) till rundan. Ersätter rundans frågor om ingen har svarat än.
 * Rader med Status "Förslag" (eller alla rader om Status saknas) blir valda; övriga är reserver.
 * Tipsets lokala valda fråga får veckans lokala lapp (lokal_lapp()), de gemensamma de andra lapparna i ordning.
 * $behall: frågor som admin redan har godkänt, ändrat, kommenterat eller kastat behålls precis som de är (agenternas uppladdning).
 */
function importera_veckopaket(array $runda, string $zipfil, bool $behall = false): array
{
    if ((int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ?', [$runda['id']]) > 0) {
        throw new RuntimeException('Någon har redan svarat på rundans frågor – paketet kan inte bytas ut.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipfil) !== true) {
        throw new RuntimeException('Filen är ingen giltig zip-fil.');
    }
    $tmp = sys_get_temp_dir() . '/vt_' . bin2hex(random_bytes(6)) . '.xlsx';
    $xlsx = $zip->getFromName('fragor.xlsx');
    if ($xlsx === false) {
        throw new RuntimeException('fragor.xlsx saknas i zip-filen.');
    }
    file_put_contents($tmp, $xlsx);
    try {
        $rader = las_xlsx($tmp);
    } finally {
        @unlink($tmp);
    }

    // Bilder till rundans mediamapp
    $mapp = __DIR__ . '/../media/' . media_mapp((int)$runda['id']);
    if (!is_dir($mapp)) {
        mkdir($mapp, 0775, true);
    }
    $bilder = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $namn = $zip->getNameIndex($i);
        if (preg_match('~^media/([A-Za-z0-9._-]+\.(jpe?g|png|webp))$~i', $namn, $m)) {
            $data = $zip->getFromIndex($i);
            if (strlen($data) > 600 * 1024 || !@getimagesizefromstring($data)) {
                continue;
            }
            file_put_contents($mapp . '/' . $m[1], $data);
            $bilder[] = $m[1];
        }
    }
    $zip->close();

    $slug = slinga_for_runda($runda)['slug'];
    $harStatus = $rader && array_key_exists('Status', $rader[0]);
    $rorda = $behall ? rader("SELECT * FROM fragor WHERE runda_id = ? AND " . FRAGA_RORD, [$runda['id']]) : [];
    db()->beginTransaction();
    q('DELETE FROM fragor WHERE runda_id = ?', [$runda['id']]);
    $lokal_lapp = lokal_lapp((string)$runda['vecka']);
    $nasta = ['Vuxen' => 1, 'Barn' => 1];
    $lokal_tagen = ['Vuxen' => false, 'Barn' => false];
    $antal = 0;
    foreach ($rader as $r) {
        $grupp = ucfirst(mb_strtolower($r['Grupp'] ?? ''));
        if (!in_array($grupp, ['Vuxen', 'Barn'], true)) {
            continue;
        }
        if (($r['Slinga'] ?? '') !== '' && mb_strtolower($r['Slinga']) !== $slug) {
            continue; // lokal fråga för en annan slinga
        }
        $lokal = ($r['Slinga'] ?? '') !== '' ? 1 : 0;
        $vald = $harStatus ? (($r['Status'] ?? '') === 'Förslag' ? 1 : 0) : 1;
        $nr = null;
        $typ = $r['Svarstyp'] ?? '';
        if ($typ === 'Tal' || strtoupper($r['Nr'] ?? '') === 'U') {
            continue; // utslagsfrågor används inte längre (2026-12-15) – lika poäng lottas
        }
        if ($vald && $lokal) {
            // Tipsets lokala fråga har veckans lokala lapp; fler lokala förslag blir reserver
            if ($lokal_tagen[$grupp]) {
                $vald = 0;
            } else {
                $nr = $lokal_lapp;
                $lokal_tagen[$grupp] = true;
            }
        } elseif ($vald) {
            if (ctype_digit($r['Nr'] ?? '')) {
                $nr = (int)$r['Nr'];
            } else {
                if ($nasta[$grupp] === $lokal_lapp && $lokal_lapp < 13) {
                    $nasta[$grupp]++; // lappen är reserverad för den lokala frågan
                }
                $nr = $nasta[$grupp]++;
            }
        }
        $alt = [];
        foreach (['A', 'B', 'C', 'D'] as $k) { // alla vanliga frågor har fyra alternativ A–D (från 2026-12-15)
            if (($r["Alt $k"] ?? '') !== '') {
                $alt[$k] = $r["Alt $k"];
            }
        }
        // Parkerad = utbytt av granskningsagenten: ingen reserv förrän admin lagt tillbaka den (2026-12-19)
        $parkerad = ($r['Status'] ?? '') === 'Parkerad';
        if ($parkerad) {
            $vald = 0;
            $nr = null;
        }
        q('INSERT INTO fragor (runda_id, extern_id, grupp, nr, vald, svarstyp, kategori, lokal, veckans, intro, fraga, bild, bildlicens, spotify, alt, ratt,
                               lat, lon, grans_km, kartstart, visste_du_att, lank_fredag, giltig_till, kallor, agent_status, granskning, granskare)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $runda['id'], $r['Id'] ?? '', $grupp, $nr, $vald, $typ, $r['Kategori'] ?? '', $lokal,
            in_array(mb_strtolower($r['Veckans'] ?? ''), ['ja', 'true', '1'], true) ? 1 : 0,
            $r['Intro'] ?? '', $r['Fråga'] ?? '', $r['Bild'] ?? '', $r['Bildlicens'] ?? '', $r['Spotify'] ?? '',
            json_encode($alt, JSON_UNESCAPED_UNICODE), $r['Rätt svar'] ?? '',
            is_numeric($r['Lat'] ?? '') ? (float)$r['Lat'] : null, is_numeric($r['Lon'] ?? '') ? (float)$r['Lon'] : null,
            is_numeric($r['Gräns (km)'] ?? '') ? (float)$r['Gräns (km)'] : null, $r['Kartstart'] ?? '',
            $r['Kommentar'] ?? '', $r['Länk på fredag'] ?? '', preg_match('/^\d{4}-\d{2}-\d{2}/', $r['Giltig till'] ?? '') ? substr($r['Giltig till'], 0, 10) : null,
            $r['Källor'] ?? '', $r['Status'] ?? '', $parkerad ? 'parkerad' : '', $parkerad ? (($r['Granskaren'] ?? '') ?: null) : null,
        ]);
        $antal++;
    }
    foreach ($rorda as $f) {
        q("DELETE FROM fragor WHERE runda_id = ? AND extern_id = ? AND extern_id <> ''", [$runda['id'], $f['extern_id']]);
        if ($f['vald']) {
            q('UPDATE fragor SET vald = 0, nr = NULL WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ?', [$runda['id'], $f['grupp'], $f['nr']]);
        }
        unset($f['id']);
        q('INSERT INTO fragor (`' . implode('`, `', array_keys($f)) . '`) VALUES (' . implode(', ', array_fill(0, count($f), '?')) . ')', array_values($f));
    }
    // Gemensamma frågor som hamnat på lapp 13 (äldre paket med 13 gemensamma) får ligga kvar där.
    // Ett nytt paket ska granskas på nytt av granskningsagenten innan rundan kan godkännas.
    q("UPDATE rundor SET status = 'utkast', granskar_status = '', granskar_tid = NULL, granskar_rapport = NULL WHERE id = ?", [$runda['id']]);
    db()->commit();
    fyll_lokal_lapp($runda);
    return ['fragor' => $antal, 'bilder' => count($bilder)];
}

function slinga_for_runda(array $runda): array
{
    return rad('SELECT * FROM slingor WHERE id = ?', [$runda['slinga_id']]);
}

/** Felen i en enskild fråga (tom lista = går att använda i rundan som öppnar $vecka). */
function fraga_fel(array $q, string $vecka): array
{
    $fel = [];
    $mapp = __DIR__ . '/../media/' . media_mapp((int)$q['runda_id']);
    $alt = json_decode($q['alt'], true) ?: [];
    switch ($q['svarstyp']) {
        case 'Flerval':
        case 'Bildval':
        case 'Musik':
            if (array_keys($alt) != ['A', 'B', 'C', 'D'] || !isset($alt[$q['ratt']])) {
                $fel[] = 'kräver exakt fyra alternativ A–D och rätt svar bland dem.';
            }
            if ($q['svarstyp'] === 'Musik' && !preg_match('~open\.spotify\.com/(intl-\w+/)?track/[A-Za-z0-9]+~', $q['spotify'])) {
                $fel[] = 'musikfrågan saknar Spotify-länk till ett spår.';
            }
            if ($q['svarstyp'] === 'Bildval') {
                foreach ($alt as $b) {
                    if (!is_file("$mapp/$b")) {
                        $fel[] = "bilden $b saknas.";
                    }
                }
            }
            break;
        case '1X2':
        case 'JaNej':
            $fel[] = 'svarstypen ' . $q['svarstyp'] . ' används inte längre – frågan ska ha fyra alternativ A–D.';
            break;
        case 'GeoPunkt':
            if ($q['lat'] === null || $q['lon'] === null || !$q['grans_km']) {
                $fel[] = 'GeoPunkt kräver Lat, Lon och Gräns (km).';
            }
            break;
        case 'GeoOmråde':
            if (!preg_match('/^[A-Z]{2}$/', $q['ratt']) && ($q['lat'] === null || !$q['grans_km'])) {
                $fel[] = 'GeoOmråde kräver landskod (t.ex. SE) eller Lat/Lon + Gräns (km).';
            }
            break;
        case 'Tal':
            if (!is_numeric(str_replace(',', '.', $q['ratt']))) {
                $fel[] = 'utslagsfrågans svar ska vara ett tal.';
            }
            break;
        default:
            $fel[] = 'okänd svarstyp ' . $q['svarstyp'] . '.';
    }
    if ($q['bild'] && !is_file("$mapp/{$q['bild']}")) {
        $fel[] = "bilden {$q['bild']} saknas i paketet.";
    }
    if ($q['giltig_till'] && $q['giltig_till'] < (new DateTimeImmutable($vecka))->modify('+6 days')->format('Y-m-d')) {
        $fel[] = "frågan gäller bara till {$q['giltig_till']}, men rundan pågår till fredag.";
    }
    return $fel;
}

/** Kontrollerar rundans valda frågor. Returnerar en lista med fel (tom = klar att godkänna). */
function kontrollera_runda(array $runda): array
{
    $fel = [];
    $lappar = (int)varde('SELECT COUNT(DISTINCT nr) FROM lappar WHERE slinga_id = ? AND aktiv = 1', [$runda['slinga_id']]);
    foreach (['Vuxen', 'Barn'] as $g) {
        $f = valda_fragor((int)$runda['id'], $g);
        $vanliga = array_filter($f, fn($x) => (int)$x['nr'] > 0);
        $nr = array_map(fn($x) => (int)$x['nr'], $vanliga);
        if (count($vanliga) !== 13 || array_diff(range(1, 13), $nr)) {
            $fel[] = "$g: lapp 1–13 ska ha exakt en fråga var (har " . count($vanliga) . ' valda: ' . implode(', ', $nr) . ').';
        }
        if (count($nr) !== count(array_unique($nr))) {
            $fel[] = "$g: samma lappnummer används flera gånger.";
        }
        if (varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND (nr = 0 OR svarstyp = \'Tal\')', [$runda['id'], $g])) {
            $fel[] = "$g: utslagsfrågor används inte längre – avmarkera den (lika poäng lottas).";
        }
        foreach ($f as $q) {
            foreach (fraga_fel($q, (string)$runda['vecka']) as $x) {
                $fel[] = "$g lapp " . ((int)$q['nr'] ?: 'U') . ': ' . $x;
            }
        }
    }
    if ($lappar < 13) {
        $fel[] = "Slingan har bara $lappar aktiva lappar – skapa alla 13 under Lappar.";
    }
    return $fel;
}
