<?php
declare(strict_types=1);

/*
 * Granskning av veckans frågor, en i taget (Martin 2026-12-17).
 * Frågan visas som deltagaren ser den men med redigerbara texter. Godkänn sparar ändringarna,
 * Ta bort kastar frågan och lägger in nästa reserv av samma sort på lappen, Byt bild söker på Wikimedia Commons.
 * Frågeagenten hämtar resultatet via /api/agent/granskning (se api_agent_granskning()).
 */

const GRANSKA_UA = 'Veckotipset/1.0 (tipspromenad; granskning av frågor)';

/**
 * Valda frågor i den ordning de granskas: vuxen lapp 1–13, sedan barn lapp 1–13.
 * Lokal admin granskar bara tipsets egen fråga på veckans lokala lapp.
 */
function granska_ordning(int $runda_id): array
{
    $alla = array_merge(valda_fragor($runda_id, 'Vuxen'), valda_fragor($runda_id, 'Barn'));
    return empty($GLOBALS['vt_lokal_admin']) ? $alla : array_values(array_filter($alla, pa_lokal_lapp(...)));
}

/**
 * Gemensam fråga = likadan i alla tips (alla lappar utom den lokala, och gemensamma reserver). Det huvudadmin gör med den förs över
 * till samma fråga i de andra tipsens rundor samma vecka. Den lokala lappen är tipsets egen och påverkar bara det tipset.
 */
function granska_gemensam(array $f): bool
{
    return !$f['lokal'] && !pa_lokal_lapp($f);
}

/** Samma veckas rundor i de andra aktiva tipsen. */
function andra_rundor(array $runda): array
{
    return rader('SELECT r.* FROM rundor r JOIN slingor s ON s.id = r.slinga_id WHERE r.vecka = ? AND r.id <> ? AND s.aktiv = 1',
        [$runda['vecka'], $runda['id']]);
}

/** För över en gemensam frågas texter, bild, granskning och plats till samma fråga i de andra tipsen. */
function sprid_fraga(array $runda, int $id): void
{
    $f = rad('SELECT * FROM fragor WHERE id = ?', [$id]);
    if (!$f || $f['lokal'] || $f['extern_id'] === '') {
        return;
    }
    foreach (andra_rundor($runda) as $r) {
        if (granska_last($r)) {
            continue;
        }
        $m = rad('SELECT * FROM fragor WHERE runda_id = ? AND extern_id = ?', [$r['id'], $f['extern_id']]);
        if (!$m || (pa_lokal_lapp($m) && !pa_lokal_lapp($f))) {
            continue; // finns inte där, eller används som det tipsets lokala fråga
        }
        q('UPDATE fragor SET intro = ?, fraga = ?, alt = ?, visste_du_att = ?, bild = ?, bildlicens = ?, bild_kalla = ?, andrad = ?,
                            granskning = ?, kommentar = ?, vald = ?, nr = ?, veckans = ? WHERE id = ?',
            [$f['intro'], $f['fraga'], $f['alt'], $f['visste_du_att'], $f['bild'], $f['bildlicens'], $f['bild_kalla'], $f['andrad'],
                $f['granskning'], $f['kommentar'], $f['vald'], $f['nr'], $f['veckans'], $m['id']]);
        if ($f['bild'] !== '') {
            kopiera_media($runda, $r, $f['bild']);
        }
    }
}

function granska_url(string $vecka, string $extra = ''): string
{
    return '/admin/granska?vecka=' . $vecka . $extra;
}

/** Rundan kan inte ändras när någon har svarat eller när den är publicerad. */
function granska_last(array $runda): string
{
    if ($runda['status'] === 'publicerad') {
        return 'Rundan är publicerad – frågorna kan inte ändras.';
    }
    if ((int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ?', [$runda['id']]) > 0) {
        return 'Någon har redan svarat på rundans frågor – de kan inte ändras.';
    }
    return '';
}

function admin_granska(): void
{
    $admin = krav_admin();
    $lokal_admin = $admin['slinga_id'] !== null;
    $s = slinga();
    $vecka = admin_vecka();
    $runda = hamta_runda((int)$s['id'], $vecka);
    if (!$runda || !varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$runda['id']])) {
        admin_start('Granska frågorna');
        echo '<section class="kort"><h1>Granska frågorna</h1>' . veckoval($vecka, '/admin/granska')
            . '<p>Inga frågor för den här veckan än. <a href="' . h(url('/admin/fragor?vecka=' . $vecka)) . '">Ladda upp veckopaketet</a>.</p></section>';
        sida_slut();
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $id = (int)post('id');
        $vidare = granska_url($vecka, $id ? '&id=' . $id : '');
        try {
            if ($last = granska_last($runda)) {
                throw new RuntimeException($last);
            }
            $f = $id ? rad('SELECT * FROM fragor WHERE id = ? AND runda_id = ?', [$id, $runda['id']]) : null;
            if ($lokal_admin && (($f && !pa_lokal_lapp($f)) || post('atgard') === 'godkann_rundan')) {
                throw new RuntimeException('De gemensamma frågorna granskas av huvudadmin. Du granskar tipsets lokala fråga på lapp ' . lokal_lapp($vecka) . '.');
            }
            if ($f && $f['granskning'] === 'parkerad' && !str_starts_with(post('atgard'), 'parkerad_')) {
                throw new RuntimeException('Frågan är parkerad av granskningsagenten. Lägg tillbaka den eller kasta den under Parkerade i översikten.');
            }
            switch (post('atgard')) {
                case 'godkann':
                    if (!$f) {
                        throw new RuntimeException('Frågan finns inte.');
                    }
                    granska_spara($f);
                    q("UPDATE fragor SET granskning = 'godkand', kommentar = ? WHERE id = ?", [granska_text('kommentar') ?: null, $f['id']]);
                    if (granska_gemensam($f)) {
                        sprid_fraga($runda, (int)$f['id']);
                    }
                    $nasta = granska_nasta((int)$runda['id'], (int)$f['id']);
                    $vidare = granska_url($vecka, $nasta ? '&id=' . $nasta : '&oversikt=1');
                    break;
                case 'ta_bort':
                    if (!$f) {
                        throw new RuntimeException('Frågan finns inte.');
                    }
                    // Kommentaren sparas även på en borttagen fråga – den säger agenten varför
                    q('UPDATE fragor SET kommentar = ? WHERE id = ?', [granska_text('kommentar') ?: null, $f['id']]);
                    [$ny, $text] = granska_ersatt($runda, $f);
                    flash($text);
                    $vidare = granska_url($vecka, $ny ? '&id=' . $ny : '&oversikt=1');
                    break;
                case 'byt_bild':
                    if (!$f) {
                        throw new RuntimeException('Frågan finns inte.');
                    }
                    granska_byt_bild($runda, $f, post('titel'));
                    if (granska_gemensam($f)) {
                        sprid_fraga($runda, (int)$f['id']);
                    }
                    flash('Bilden är bytt. Tryck Godkänn när frågan ser bra ut.');
                    break;
                case 'parkerad_tillbaka':
                case 'parkerad_kasta':
                    // En fråga som granskningsagenten bytte ut: tillbaka som reserv (kan användas en annan vecka) eller kasta
                    if (!$f || $f['granskning'] !== 'parkerad') {
                        throw new RuntimeException('Frågan är inte parkerad.');
                    }
                    $kasta = post('atgard') === 'parkerad_kasta';
                    q('UPDATE fragor SET granskning = ?, kommentar = ? WHERE id = ?',
                        [$kasta ? 'kastad' : '', granska_text('kommentar') ?: null, $f['id']]);
                    if (!$f['lokal']) {
                        sprid_fraga($runda, (int)$f['id']);
                    }
                    flash($kasta ? 'Frågan är kastad.' : 'Frågan är tillbaka i banken och kan användas en annan vecka.');
                    $vidare = granska_url($vecka, '&oversikt=1#parkerade');
                    break;
                case 'godkann_rundan':
                    // Huvudadmin godkänner de gemensamma frågorna. Den lokala behöver inte vara granskad.
                    // Granskningsagenten ska ha granskat rundan först, men huvudadmin kan godkänna utan (2026-12-19).
                    if ($runda['granskar_status'] !== 'klar' && post('utan_granskning') !== '1') {
                        throw new RuntimeException('Granskningsagenten har inte granskat rundan än. Vänta på den, eller välj Godkänn utan granskning.');
                    }
                    $kvar = count(array_filter(granska_ordning((int)$runda['id']), fn($x) => $x['granskning'] !== 'godkand' && granska_gemensam($x)));
                    if ($kvar) {
                        throw new RuntimeException("$kvar gemensamma frågor är inte godkända än.");
                    }
                    $oppna = $problem = [];
                    foreach (array_merge([$runda], andra_rundor($runda)) as $r) {
                        $namn = (string)varde('SELECT namn FROM slingor WHERE id = ?', [$r['slinga_id']]);
                        if ($r['status'] !== 'utkast' || !varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$r['id']])) {
                            continue;
                        }
                        fyll_lokal_lapp($r);
                        if ($fel = kontrollera_runda($r)) {
                            $problem[] = $namn . ': ' . implode(' ', $fel);
                            continue;
                        }
                        q("UPDATE rundor SET status = 'klar' WHERE id = ?", [$r['id']]);
                        $oppna[] = $namn;
                    }
                    if ($oppna && $runda['granskar_status'] !== 'klar') {
                        logg('granskning: rundan ' . $vecka . ' godkändes utan granskningsagenten');
                    }
                    flash(($oppna ? 'Godkänd i ' . implode(', ', $oppna) . '. Rundan öppnar ' . veckodag_text($vecka) . ' kl. 00.00.' : 'Ingen runda godkändes.')
                        . ($problem ? ' Kunde inte godkännas: ' . implode(' · ', $problem) : ''));
                    $vidare = granska_url($vecka, '&oversikt=1');
                    break;
            }
        } catch (RuntimeException $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            flash($e->getMessage());
        }
        till($vidare);
    }

    $ordning = granska_ordning((int)$runda['id']);
    $id = (int)($_GET['id'] ?? 0);
    if (!$id && !isset($_GET['oversikt'])) {
        foreach ($ordning as $x) {
            if ($x['granskning'] !== 'godkand') {
                $id = (int)$x['id'];
                break;
            }
        }
    }
    $f = $id ? rad('SELECT * FROM fragor WHERE id = ? AND runda_id = ?', [$id, $runda['id']]) : null;
    if (!$f) {
        granska_oversikt($runda, $ordning);
        return;
    }
    granska_fraga($runda, $f, $ordning);
}

/** Nästa ej godkända fråga efter $id i granskningsordningen (eller från början). */
function granska_nasta(int $runda_id, int $id): ?int
{
    $ordning = granska_ordning($runda_id);
    $pos = array_search($id, array_map(fn($x) => (int)$x['id'], $ordning), true);
    $pos = $pos === false ? -1 : $pos;
    $n = count($ordning);
    for ($i = 1; $i <= $n; $i++) {
        $x = $ordning[($pos + $i) % $n];
        if ($x['granskning'] !== 'godkand' && (int)$x['id'] !== $id) {
            return (int)$x['id'];
        }
    }
    return null;
}

function granska_text(string $namn): string
{
    return trim(str_replace("\r\n", "\n", post($namn)));
}

/** Sparar ändrade texter (och borttagen bild) från formuläret. Markerar frågan som ändrad. */
function granska_spara(array $f): void
{
    $ny = ['intro' => granska_text('intro'), 'fraga' => granska_text('fraga'), 'visste_du_att' => granska_text('visste_du_att')];
    if ($ny['fraga'] === '') {
        throw new RuntimeException('Frågan får inte vara tom.');
    }
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    if (in_array($f['svarstyp'], ['Flerval', 'Musik'], true)) {
        foreach (array_keys($alt) as $k) {
            $t = trim((string)($_POST['alt'][$k] ?? ''));
            if ($t === '') {
                throw new RuntimeException("Alternativ $k får inte vara tomt.");
            }
            $alt[$k] = $t;
        }
        $ny['alt'] = json_encode($alt, JSON_UNESCAPED_UNICODE);
    }
    if (post('bort_bild') && $f['bild'] !== '') {
        $ny['bild'] = '';
        $ny['bildlicens'] = '';
        $ny['bild_kalla'] = '';
    }
    $andrat = false;
    foreach ($ny as $k => $v) {
        $gammal = $k === 'alt' ? json_encode(json_decode($f['alt'] ?? '', true) ?: [], JSON_UNESCAPED_UNICODE) : trim(str_replace("\r\n", "\n", (string)$f[$k]));
        if ($v !== $gammal) {
            $andrat = true;
        }
    }
    if (!$andrat) {
        return;
    }
    $satt = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($ny)));
    q("UPDATE fragor SET $satt, andrad = 1 WHERE id = ?", [...array_values($ny), $f['id']]);
}

/** Sort som en reserv ska matcha: geo, musik och bildval ersätts helst med samma typ. */
function granska_sort(array $f): string
{
    return str_starts_with($f['svarstyp'], 'Geo') ? 'geo' : ($f['svarstyp'] === 'Musik' ? 'musik' : ($f['svarstyp'] === 'Bildval' ? 'bildval' : 'flerval'));
}

/**
 * Kastar frågan och lägger nästa reserv av samma sort på samma lapp.
 * Ordning: samma sort och kategori, samma sort, en vanlig flervalsfråga i samma kategori, valfri vanlig flervalsfråga.
 * @return array{0: ?int, 1: string} ny frågas id och ett meddelande
 */
function granska_ersatt(array $runda, array $f): array
{
    $gemensam = granska_gemensam($f);
    // Reserver som inte redan används i något tips den här veckan (en gemensam reserv kan sitta på ett tips lokala lapp)
    $reserver = rader("SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 0 AND granskning NOT IN ('kastad', 'parkerad')
                       AND svarstyp IN ('Flerval', 'Bildval', 'Musik', 'GeoPunkt', 'GeoOmråde')
                       AND (lokal = 1 OR extern_id NOT IN (SELECT f2.extern_id FROM fragor f2 JOIN rundor r2 ON r2.id = f2.runda_id
                                                          WHERE r2.vecka = ? AND f2.vald = 1 AND f2.extern_id <> ''))
                       ORDER BY lokal DESC, id", [$runda['id'], $f['grupp'], $runda['vecka']]);
    // Gemensam lapp: bara gemensamma reserver. Lokal lapp: tipsets lokala reserver först, annars en gemensam.
    $reserver = array_values(array_filter($reserver, fn($r) => $gemensam ? !$r['lokal'] : true));
    $sort = granska_sort($f);
    $val = null;
    $samma = true;
    foreach ([
        fn($r) => granska_sort($r) === $sort && $r['kategori'] === $f['kategori'],
        fn($r) => granska_sort($r) === $sort,
        fn($r) => granska_sort($r) === 'flerval' && $r['kategori'] === $f['kategori'],
        fn($r) => granska_sort($r) === 'flerval',
    ] as $i => $villkor) {
        foreach ($reserver as $r) {
            if ($villkor($r)) {
                $val = $r;
                $samma = $i < 2 || $sort === 'flerval';
                break 2;
            }
        }
    }
    // En godkänd runda förblir godkänd när en fråga byts (Martin 2026-12-19) – men lappen får aldrig bli tom
    if (!$val && $runda['status'] !== 'utkast' && $f['vald']) {
        throw new RuntimeException('Det finns ingen reserv att sätta in, så frågan kan inte tas bort ur den godkända rundan. '
            . 'Ändra texten i stället, eller välj en annan fråga i frågelistan.');
    }
    db()->beginTransaction();
    q("UPDATE fragor SET granskning = 'kastad', vald = 0, nr = NULL WHERE id = ?", [$f['id']]);
    if ($val) {
        // Ersättaren tar över lappen och etiketten (t.ex. "Veckans geografifråga") om den är av samma sort
        q("UPDATE fragor SET vald = 1, nr = ?, veckans = ?, granskning = '' WHERE id = ?",
            [$f['nr'], $samma ? (int)$f['veckans'] : 0, $val['id']]);
    }
    db()->commit();
    if ($gemensam) {
        sprid_fraga($runda, (int)$f['id']);
        if ($val) {
            sprid_fraga($runda, (int)$val['id']);
        }
    }
    $lapp = $f['grupp'] . ' lapp ' . (int)$f['nr'];
    if (!$val) {
        return [null, "Frågan är borttagen. Det finns inga fler reserver – $lapp är tom. Välj en fråga i frågelistan eller kör frågeagenten igen."];
    }
    return [(int)$val['id'], $samma ? "Frågan är borttagen. Här är nästa förslag för $lapp."
        : 'Frågan är borttagen. Det fanns ingen reserv av samma sort (' . $sort . "), så $lapp fick en vanlig fråga i stället."];
}

// ------------------------------------------------------------------ Wikimedia Commons

/** GET mot en extern adress. @return array{0:int,1:string,2:string} status, innehåll, content-type */
function granska_hamta(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => GRANSKA_UA]);
    $kropp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $typ = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $fel = curl_error($ch);
    curl_close($ch);
    if ($kropp === false) {
        throw new RuntimeException('Kunde inte nå Wikimedia Commons (' . $fel . ').');
    }
    return [$status, (string)$kropp, $typ];
}

function commons_api(array $param): array
{
    // Commons svarar ibland "too busy" (med status 200): vänta lite och försök igen innan vi ger upp
    for ($forsok = 1; ; $forsok++) {
        [$status, $kropp] = granska_hamta('https://commons.wikimedia.org/w/api.php?' . http_build_query($param + ['action' => 'query', 'format' => 'json']));
        $j = $status === 200 ? (json_decode($kropp, true) ?: []) : [];
        if ($status === 200 && empty($j['error'])) {
            return $j;
        }
        if ($forsok >= 3) {
            throw new RuntimeException('Wikimedia Commons ' . (!empty($j['error']) ? 'är upptaget just nu' : "svarade $status")
                . '. Försök igen om en stund.');
        }
        sleep(2);
    }
}

/** Licens och fotograf ur Commons metadata. null om licensen inte tillåter publicering (samma regel som frågeagenten). */
function commons_licens(array $info): ?array
{
    $meta = $info['extmetadata'] ?? [];
    $text = fn($k) => trim(html_entity_decode(strip_tags((string)($meta[$k]['value'] ?? '')), ENT_QUOTES | ENT_HTML5));
    $licens = $text('LicenseShortName');
    if (!preg_match('/CC0|CC BY|CC-BY|Public domain|PD/i', $licens) || preg_match('/NC|ND/', $licens)) {
        return null;
    }
    $fotograf = preg_replace('/\s+/', ' ', strtok($text('Artist') ?: 'Okänd', "\n"));
    $fotograf = mb_substr(preg_replace('/^(Photograph|Photo|Foto) by\s+/i', '', trim($fotograf)), 0, 80) ?: 'Okänd';
    return ['licens' => $licens, 'fotograf' => $fotograf];
}

/** Sökning efter bilder med fri licens (JSON till granskningssidan). */
function admin_bildsok(): void
{
    krav_admin();
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        json_svar(['bilder' => []]);
    }
    try {
        $j = commons_api(['generator' => 'search', 'gsrsearch' => $q . ' filetype:bitmap', 'gsrnamespace' => 6, 'gsrlimit' => 30,
            'prop' => 'imageinfo', 'iiprop' => 'url|extmetadata', 'iiurlwidth' => 400, 'iiextmetadatafilter' => 'LicenseShortName|Artist']);
    } catch (RuntimeException $e) {
        json_svar(['fel' => $e->getMessage()], 502);
    }
    $sidor = $j['query']['pages'] ?? [];
    uasort($sidor, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
    $ut = [];
    foreach ($sidor as $s) {
        $info = $s['imageinfo'][0] ?? null;
        if (!$info || !($l = commons_licens($info))) {
            continue;
        }
        $ut[] = ['titel' => $s['title'], 'bild' => $info['thumburl'] ?? $info['url'], 'licens' => $l['licens'], 'fotograf' => $l['fotograf']];
        if (count($ut) >= 12) {
            break;
        }
    }
    json_svar(['bilder' => $ut]);
}

/** Hämtar vald Commons-bild (ca 1000 px bred) till rundans mediemapp och sätter den på frågan. */
function granska_byt_bild(array $runda, array $f, string $titel): void
{
    if (!preg_match('/^File:.+\.(jpe?g|png|webp|tiff?|gif)$/i', $titel)) {
        throw new RuntimeException('Välj en bild i sökresultatet.');
    }
    $j = commons_api(['titles' => $titel, 'prop' => 'imageinfo', 'iiprop' => 'url|extmetadata', 'iiurlwidth' => 1000]);
    $sidor = $j['query']['pages'] ?? [];
    $sida = $sidor ? reset($sidor) : null;
    $info = $sida['imageinfo'][0] ?? null;
    if (!$info) {
        throw new RuntimeException('Hittade inte bilden på Wikimedia Commons.');
    }
    $l = commons_licens($info);
    if (!$l) {
        throw new RuntimeException('Bildens licens tillåter inte publicering – välj en annan bild.');
    }
    $data = '';
    for ($forsok = 0; $forsok < 3; $forsok++) {
        [$status, $data, $typ] = granska_hamta($info['thumburl'] ?? $info['url']);
        if ($status !== 429) {
            break;
        }
        sleep(3);
    }
    if ($status !== 200 || !preg_match('~^image/(jpeg|png|webp)~', $typ, $m)) {
        throw new RuntimeException("Kunde inte hämta bilden ($status). Försök igen om en stund.");
    }
    $andelse = ['jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp'][$m[1]];
    $bas = preg_replace('/[^A-Za-z0-9-]/', '', $f['extern_id']) ?: 'fraga' . $f['id'];
    $namn = $bas . '-' . substr(md5($titel), 0, 6) . '.' . $andelse;
    $mapp = __DIR__ . '/../media/' . media_mapp((int)$runda['id']);
    if (!is_dir($mapp)) {
        mkdir($mapp, 0775, true);
    }
    if (file_put_contents("$mapp/$namn", $data) === false) {
        throw new RuntimeException('Kunde inte spara bilden på servern.');
    }
    q('UPDATE fragor SET bild = ?, bildlicens = ?, bild_kalla = ?, andrad = 1 WHERE id = ?',
        [$namn, "Foto: {$l['fotograf']}, {$l['licens']}, Wikimedia Commons", (string)($info['descriptionurl'] ?? ''), $f['id']]);
}

/** Förslag på sökord till bildsökningen: de längsta orden i frågan. */
function granska_sokord(array $f): string
{
    $stopp = ['vilken', 'vilket', 'vilka', 'heter', 'kallas', 'finns', 'många', 'mycket', 'kommer', 'gjorde', 'svenska', 'sverige', 'brukar', 'första', 'största'];
    preg_match_all('/[\p{L}]{5,}/u', $f['fraga'], $m);
    $ord = array_values(array_unique(array_filter($m[0], fn($o) => !in_array(mb_strtolower($o), $stopp, true))));
    // Namn (stor bokstav, inte första ordet) ger bäst träffar på Commons, annars det längsta ordet. Ett ord: sökningen kräver alla ord.
    $forsta = $m[0][0] ?? '';
    $namn = array_values(array_filter($ord, fn($o) => $o !== $forsta && mb_strtoupper(mb_substr($o, 0, 1)) === mb_substr($o, 0, 1)));
    usort($ord, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    return $namn[0] ?? ($ord[0] ?? '');
}

// ------------------------------------------------------------------ sidor

/** Rad med en ruta per fråga: grön = godkänd, markerad = den som visas. */
function granska_framsteg(string $vecka, array $ordning, int $aktuell): string
{
    $ut = '<nav class="granskrad">';
    foreach ($ordning as $x) {
        $klass = ($x['granskning'] === 'godkand' ? 'ok' : '') . ((int)$x['id'] === $aktuell ? ' aktuell' : '');
        $ut .= '<a class="' . trim($klass) . '" href="' . h(url(granska_url($vecka, '&id=' . $x['id']))) . '" title="' . h($x['grupp'] . ' lapp ' . $x['nr']) . '">'
            . ($x['grupp'] === 'Barn' ? 'B' : '') . (int)$x['nr'] . '</a>';
    }
    return $ut . '<a href="' . h(url(granska_url($vecka, '&oversikt=1'))) . '">Översikt</a></nav>';
}

function granska_fraga(array $runda, array $f, array $ordning): void
{
    $vecka = $runda['vecka'];
    $godkanda = count(array_filter($ordning, fn($x) => $x['granskning'] === 'godkand'));
    $last = granska_last($runda);
    $st = $f['svarstyp'];
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    admin_start('Granska frågorna', ['karta' => str_starts_with($st, 'Geo')]);
    $lokal_admin = !empty($GLOBALS['vt_lokal_admin']);
    $egen = pa_lokal_lapp($f);
    if ($lokal_admin && !$egen) {
        $last = 'Den här frågan granskas av huvudadmin.';
    }
    if ($f['granskning'] === 'parkerad') {
        $last = 'Frågan är parkerad av granskningsagenten: ' . (string)$f['granskare'] . ' Lägg tillbaka den eller kasta den under Parkerade i översikten.';
    }
    echo '<section class="kort granska-huvud"><h1>' . ($lokal_admin ? 'Granska tipsets lokala fråga' : 'Granska frågorna') . '</h1>' . veckoval($vecka, '/admin/granska')
        . '<p>' . $godkanda . ' av ' . count($ordning) . ' godkända' . ($lokal_admin ? '' : ' · <a href="' . h(url('/admin/fragor?vecka=' . $vecka)) . '">Frågelistan</a>') . '</p>'
        . ($egen ? '<p class="hjalp">Lapp 13 är ' . h(slinga()['namn']) . 's egen fråga. Ändringar här gäller bara det här tipset'
            . ($f['lokal'] ? '' : ' (tipset saknade en lokal fråga, så det här är en gemensam reservfråga)') . '.</p>'
            : ($lokal_admin ? '' : '<p class="hjalp">Gemensam fråga: det du gör här gäller alla tips.</p>'))
        . granska_framsteg($vecka, $ordning, (int)$f['id'])
        . ($last ? '<p class="varning">' . h($last) . '</p>' : '') . '</section>';

    // Frågan som deltagaren ser den – texterna går att redigera
    echo '<form method="post" class="kort fraga granska" data-granska>' . csrf_falt()
        . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="id" value="' . (int)$f['id'] . '">'
        . '<p class="lappnr">' . ($f['vald'] ? 'Lapp ' . (int)$f['nr'] . ' av 13' : 'Reserv') . ' · ' . h($f['grupp'] === 'Barn' ? 'Barnfråga' : 'Vuxenfråga')
        . ' · ' . h($f['kategori']) . ' · ' . h($st)
        . ($f['granskning'] === 'godkand' ? ' · <strong class="ok">✓ godkänd</strong>' : '') . ($f['andrad'] ? ' · ändrad' : '') . '</p>';
    if ($f['veckans'] && in_array($f['kategori'], ['Sport', 'Geografi', 'Musik', 'Lokal'], true)) {
        echo '<p class="etikett">Veckans ' . h(mb_strtolower($f['kategori'])) . 'fråga</p>';
    }
    if ($f['bild']) {
        echo '<figure class="bild topbild" data-bildram><img src="' . h(media_url((int)$f['runda_id'], $f['bild'])) . '" alt="">'
            . ($f['bildlicens'] ? '<figcaption>' . h($f['bildlicens']) . '</figcaption>' : '') . '</figure>'
            . '<label class="kryss liten"><input type="checkbox" name="bort_bild" value="1" data-bort-bild> Ta bort bilden</label>';
    } else {
        echo '<p class="varning liten">Frågan saknar bild. Tryck Byt bild för att välja en.</p>';
    }
    echo '<textarea class="intro redigera" name="intro" rows="1" placeholder="Intro (frivilligt)">' . h((string)$f['intro']) . '</textarea>';
    if ($f['spotify'] && preg_match('~track/([A-Za-z0-9]+)~', $f['spotify'], $m)) {
        echo '<iframe class="spotify" src="https://open.spotify.com/embed/track/' . h($m[1]) . '?utm_source=generator" height="152" frameborder="0" allow="encrypted-media" loading="lazy"></iframe>';
    }
    echo '<textarea class="fragetext redigera" name="fraga" rows="2" required>' . h($f['fraga']) . '</textarea>';
    if (str_starts_with($st, 'Geo') && $f['lat'] === null) {
        // Landfråga (GeoOmråde med landskod): ingen punkt att visa, rätt svar står under
        echo '<p class="hjalp">Deltagaren markerar landet på kartan.</p>';
    } elseif (str_starts_with($st, 'Geo')) {
        echo '<div class="facitkarta" data-ratt="' . h((float)$f['lat'] . ',' . (float)$f['lon']) . '" data-radie="' . h((float)($f['grans_km'] ?? 0))
            . '" data-svar="" data-namn="' . h(ratt_svar_text($f)) . '"></div>';
    } elseif ($st === 'Bildval') {
        echo '<div class="alternativ">';
        foreach ($alt as $k => $b) {
            echo '<div class="alt' . ($k === $f['ratt'] ? ' rattalt' : '') . '"><span class="tecken">' . h($k) . '</span><img src="' . h(media_url((int)$f['runda_id'], (string)$b)) . '" alt=""></div>';
        }
        echo '</div>';
    } else {
        echo '<div class="alternativ">';
        foreach ($alt as $k => $t) {
            echo '<label class="alt' . ($k === $f['ratt'] ? ' rattalt' : '') . '"><span class="tecken">' . h($k) . '</span>'
                . '<input class="redigera" name="alt[' . h($k) . ']" value="' . h((string)$t) . '" required></label>';
        }
        echo '</div>';
    }
    echo '<p class="rattsvar">Rätt svar: <strong>' . h(ratt_svar_text($f)) . '</strong></p>'
        . '<label class="visste"><strong>Visste du att</strong><textarea class="redigera" name="visste_du_att" rows="2">' . h((string)$f['visste_du_att']) . '</textarea></label>'
        . ($f['kallor'] ? '<p class="hjalp">Källor: ' . h($f['kallor']) . '</p>' : '')
        . '<label class="kommentar"><strong>Kommentar till frågeagenten</strong> <small>(frivilligt – varför du tar bort eller ändrar, vad du gillar)</small>'
        . '<textarea class="redigera" name="kommentar" rows="2" placeholder="T.ex. För svår för barn, eller: Mer sådana här!">' . h((string)($f['kommentar'] ?? '')) . '</textarea></label>';
    if (!$last) {
        echo '<div class="granskknappar">'
            . '<button class="knapp stor" name="atgard" value="godkann">Godkänn</button>'
            . '<button class="knapp sekundar" type="button" data-byt-bild>Byt bild</button>'
            . '<button class="knapp fara" name="atgard" value="ta_bort" formnovalidate onclick="return confirm(\'Ta bort frågan och visa nästa förslag?\')">Ta bort</button>'
            . '</div>';
    }
    echo '</form>';

    // Bildsökning på Wikimedia Commons (bara bilder med fri licens visas)
    if (!$last) {
        echo '<section class="kort bildsok" data-bildsok hidden><h2>Byt bild</h2>'
            . '<p class="hjalp">Bilder med fri licens från Wikimedia Commons. Kontrollera att bilden inte avslöjar svaret.</p>'
            . '<form class="formular rad" data-bildsok-form><label class="falt"><span>Sök</span><input name="q" value="' . h(granska_sokord($f)) . '"></label>'
            . '<button class="knapp">Sök</button></form><p class="hjalp" data-bildsok-status></p><div class="bildrutnat" data-bildsok-resultat></div>'
            . '<form method="post" data-bildval>' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="id" value="' . (int)$f['id'] . '">'
            . '<input type="hidden" name="atgard" value="byt_bild"><input type="hidden" name="titel"></form></section>';
    }
    sida_slut();
}

function granska_oversikt(array $runda, array $ordning): void
{
    $vecka = $runda['vecka'];
    $last = granska_last($runda);
    $fel = kontrollera_runda($runda);
    $lokal_admin = !empty($GLOBALS['vt_lokal_admin']);
    $kvar = count(array_filter($ordning, fn($x) => $x['granskning'] !== 'godkand' && ($lokal_admin || granska_gemensam($x))));
    admin_start('Granska frågorna');
    echo '<section class="kort"><h1>Granskning – översikt</h1>' . veckoval($vecka, '/admin/granska', '&oversikt=1')
        . ($lokal_admin ? '<p class="hjalp">Du granskar ' . h(slinga()['namn']) . 's lokala fråga på lapp ' . lokal_lapp($vecka) . ', för vuxna och barn. '
            . 'De gemensamma frågorna på de andra lapparna granskas av huvudadmin. Granska fram till att rundan öppnar – en ogranskad lokal fråga används ändå.</p>'
            : '<p class="hjalp">Lapp ' . lokal_lapp($vecka) . ' är det valda tipsets lokala fråga den här veckan, som tipsets admin granskar. Övriga lappar är gemensamma för alla tips.</p>')
        . granska_framsteg($vecka, $ordning, 0)
        . '<p>Status: <strong>' . h($runda['status']) . '</strong> · ' . count(array_filter($ordning, fn($x) => $x['granskning'] === 'godkand')) . ' av ' . count($ordning) . ' godkända'
            . ($kvar ? ' · ' . $kvar . ($lokal_admin ? ' kvar att granska' : ' gemensamma kvar') : '') . '</p>';
    if ($fel && !$lokal_admin) {
        echo '<div class="varning"><strong>Behöver åtgärdas innan rundan kan godkännas:</strong><ul><li>' . implode('</li><li>', array_map('h', $fel)) . '</li></ul></div>';
    }
    // Granskningsagenten (2026-12-19): granskar omgången före huvudadmin och byter ut frågor som bryter mot reglerna
    $gstatus = (string)($runda['granskar_status'] ?? '');
    if (!$lokal_admin) {
        if ($gstatus === 'klar') {
            echo '<p class="ok">✓ Granskningsagenten granskade rundan ' . h(substr((string)$runda['granskar_tid'], 0, 16)) . '.</p>';
        } elseif ($gstatus === 'misslyckad') {
            echo '<p class="varning">Granskningsagenten blev inte klar (' . h(substr((string)$runda['granskar_tid'], 0, 16)) . '). Se rapporten nedan. '
                . 'Den försöker igen på torsdag kl. 21. Är rundan inte godkänd ' . SKYDDSNAT_TEXT . ' godkänner sajten den själv.</p>';
        } elseif ($runda['status'] === 'utkast') {
            echo '<p class="varning">Granskningsagenten har inte granskat rundan än (den körs onsdag och torsdag kl. 21). '
                . 'Du kan börja själv: det du har godkänt eller ändrat rör den inte.</p>';
        }
        if (!empty($runda['granskar_rapport'])) {
            echo '<details class="granskarrapport"' . ($gstatus === 'misslyckad' || $kvar ? ' open' : '') . '><summary><strong>Granskningsagentens rapport</strong></summary>'
                . '<div style="white-space: pre-wrap; margin-top: .5rem">' . h((string)$runda['granskar_rapport']) . '</div></details>';
        }
    }
    foreach (['Vuxen', 'Barn'] as $g) {
        echo '<h2>' . $g . '</h2><table class="tabell"><tr><th>Lapp</th><th>Status</th><th>Kategori</th><th>Fråga</th><th>Rätt svar</th></tr>';
        foreach (array_filter($ordning, fn($x) => $x['grupp'] === $g) as $x) {
            echo '<tr><td>' . (int)$x['nr'] . (pa_lokal_lapp($x) ? ' <small>lokal</small>' : '') . '</td><td>' . ($x['granskning'] === 'godkand' ? '<span class="ok">✓ godkänd</span>' : 'väntar')
                . ($x['andrad'] ? ' · ändrad' : '') . (!empty($x['kommentar']) ? ' · 💬' : '') . '</td><td>' . h($x['kategori']) . ($x['veckans'] ? ' ★' : '') . '</td>'
                . '<td><a href="' . h(url(granska_url($vecka, '&id=' . $x['id']))) . '">' . h($x['fraga']) . '</a></td><td>' . h(ratt_svar_text($x)) . '</td></tr>';
        }
        echo '</table>';
    }
    $kastade = rader("SELECT grupp, kategori, fraga, kommentar FROM fragor WHERE runda_id = ? AND granskning = 'kastad'" . ($lokal_admin ? ' AND lokal = 1' : '') . ' ORDER BY grupp DESC, id', [$runda['id']]);
    if ($kastade) {
        echo '<h2>Borttagna (' . count($kastade) . ')</h2><ul class="hjalp">';
        foreach ($kastade as $x) {
            echo '<li>' . h($x['grupp'] . ' · ' . $x['kategori'] . ' · ' . $x['fraga']) . ($x['kommentar'] ? ' <em>💬 ' . h($x['kommentar']) . '</em>' : '') . '</li>';
        }
        echo '</ul>';
    }
    granska_parkerade($runda, $lokal_admin, $last);
    if ($lokal_admin) {
        echo '<p>' . ($runda['status'] === 'utkast' ? 'De gemensamma frågorna är inte godkända än.' : '✓ Veckans runda är godkänd' . ($kvar ? '' : ' och den lokala frågan är granskad') . '.') . '</p>';
        if ($kvar) {
            echo '<p><a class="knapp" href="' . h(url(granska_url($vecka))) . '">Granska den lokala frågan (' . $kvar . ' kvar)</a></p>';
        }
    } elseif ($runda['status'] === 'klar') {
        echo '<p class="ok">✓ Rundan är godkänd' . ($gstatus === 'klar' ? ' (av granskningsagenten)' : '') . ' och öppnar '
            . h(veckodag_text($vecka)) . ' kl. 00.00. Du kan granska och ändra frågorna fram till dess.</p>';
    } elseif (!$last && !$kvar && !$fel) {
        $form = '<form method="post" class="knapprad">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '">';
        if ($gstatus === 'klar') {
            echo $form . '<button class="knapp stor" name="atgard" value="godkann_rundan">Godkänn rundan i alla tips</button></form>';
        } else {
            echo '<p class="hjalp">Godkänn är spärrat tills granskningsagenten har granskat rundan.</p>'
                . $form . '<input type="hidden" name="utan_granskning" value="1">'
                . '<button class="knapp fara" name="atgard" value="godkann_rundan" onclick="return confirm(\'Godkänna rundan utan att granskningsagenten har granskat den?\')">Godkänn utan granskning</button></form>';
        }
    } elseif ($kvar) {
        echo '<p><a class="knapp" href="' . h(url(granska_url($vecka))) . '">Fortsätt granska (' . $kvar . ' kvar)</a></p>';
    }
    echo '</section>';
    sida_slut();
}

/**
 * Frågor som granskningsagenten har bytt ut. Huvudadmin lägger tillbaka dem i banken (frågeagenten kan använda dem
 * en annan vecka) eller kastar dem. Parkerade frågor från tidigare veckor följer med i paketet tills de är avgjorda.
 */
function granska_parkerade(array $runda, bool $lokal_admin, string $last): void
{
    $lista = rader("SELECT * FROM fragor WHERE runda_id = ? AND granskning = 'parkerad'" . ($lokal_admin ? ' AND lokal = 1' : '')
        . ' ORDER BY grupp DESC, id', [$runda['id']]);
    if (!$lista) {
        return;
    }
    echo '<h2 id="parkerade">Parkerade av granskningsagenten (' . count($lista) . ')</h2>'
        . '<p class="hjalp">Frågor som granskningsagenten bytte ut. Lägg tillbaka dem i banken så kan frågeagenten använda dem en annan vecka, '
        . 'eller kasta dem. Din kommentar går till frågeagenten.</p>';
    foreach ($lista as $f) {
        $alt = json_decode($f['alt'] ?? '', true) ?: [];
        echo '<div class="kort" style="margin: .75rem 0">'
            . ($f['bild'] ? '<img src="' . h(media_url((int)$f['runda_id'], $f['bild'])) . '" alt="" style="max-width: 220px; border-radius: 6px; float: right; margin: 0 0 .5rem .75rem">' : '')
            . '<p class="lappnr">' . h($f['grupp'] . ' · ' . $f['kategori'] . ' · ' . $f['svarstyp']) . ($f['lokal'] ? ' · lokal' : '') . '</p>'
            . ($f['intro'] ? '<p><em>' . h((string)$f['intro']) . '</em></p>' : '')
            . '<p><strong>' . h($f['fraga']) . '</strong></p>';
        if ($alt && !str_starts_with($f['svarstyp'], 'Geo')) {
            echo '<ul>';
            foreach ($alt as $k => $t) {
                echo '<li>' . ($k === $f['ratt'] ? '<strong>' . h($k . ': ' . $t) . ' ✓</strong>' : h($k . ': ' . $t)) . '</li>';
            }
            echo '</ul>';
        } else {
            echo '<p>Rätt svar: <strong>' . h(ratt_svar_text($f)) . '</strong></p>';
        }
        echo '<p class="varning" style="clear: both"><strong>Granskningsagenten:</strong> ' . h((string)($f['granskare'] ?: 'ingen motivering')) . '</p>';
        if (!$last && !$lokal_admin) {
            echo '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($runda['vecka']) . '">'
                . '<input type="hidden" name="id" value="' . (int)$f['id'] . '">'
                . '<label class="falt"><span>Kommentar till frågeagenten (frivilligt)</span><input name="kommentar" value="' . h((string)($f['kommentar'] ?? '')) . '"></label>'
                . '<div class="knapprad"><button class="knapp" name="atgard" value="parkerad_tillbaka">Tillbaka till banken</button> '
                . '<button class="knapp fara" name="atgard" value="parkerad_kasta">Kasta</button></div></form>';
        }
        echo '</div>';
    }
}

// ------------------------------------------------------------------ frågeagenten

/**
 * Granskningen för en vecka som JSON till frågeagenten: vilka frågor som användes, kastades eller ligger kvar som reserv,
 * med texterna och bilden som de ser ut efter granskningen. Skyddas med agent_nyckel().
 */
function api_agent_granskning(): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    $vecka = (string)($_GET['vecka'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $vecka)) {
        json_svar(['fel' => 'Ange vecka=ÅÅÅÅ-MM-DD'], 400);
    }
    // Alla tips rundor för veckan. Gemensamma frågor hämtas från standardtipset (eller första tipset med frågor) – de är
    // likadana överallt – och räknas som använda om de är valda i något tips. Lokala frågor hämtas från sitt eget tips.
    $rundor = rader('SELECT r.*, s.slug FROM rundor r JOIN slingor s ON s.id = r.slinga_id WHERE r.vecka = ?
                     AND EXISTS (SELECT 1 FROM fragor f WHERE f.runda_id = r.id) ORDER BY s.slug = ? DESC, s.id', [$vecka, (string)konfig('standard_slinga')]);
    if (!$rundor) {
        json_svar(['vecka' => $vecka, 'finns' => false, 'fragor' => []]);
    }
    $ut = [];
    $valda = array_flip(array_column(rader("SELECT DISTINCT f.extern_id FROM fragor f JOIN rundor r ON r.id = f.runda_id WHERE r.vecka = ? AND f.vald = 1", [$vecka]), 'extern_id'));
    foreach ($rundor as $i => $runda) {
        foreach (rader('SELECT * FROM fragor WHERE runda_id = ? AND (lokal = 1 OR ? = 0) ORDER BY grupp, nr IS NULL, nr, id', [$runda['id'], $i]) as $f) {
            if (isset($ut[$f['extern_id']])) {
                continue;
            }
            $ut[$f['extern_id']] = ['id' => $f['extern_id'], 'slinga' => $f['lokal'] ? $runda['slug'] : '', 'grupp' => $f['grupp'],
                'vald' => $f['lokal'] ? (bool)$f['vald'] : isset($valda[$f['extern_id']]), 'nr' => $f['nr'] === null ? null : (int)$f['nr'],
                'granskning' => $f['granskning'], 'andrad' => (bool)$f['andrad'], 'veckans' => (bool)$f['veckans'],
                'intro' => (string)$f['intro'], 'fraga' => $f['fraga'], 'alt' => json_decode($f['alt'] ?? '', true) ?: new stdClass(),
                'visste_du_att' => (string)$f['visste_du_att'], 'kommentar' => (string)($f['kommentar'] ?? ''),
                'granskare' => (string)($f['granskare'] ?? ''), 'bild' => $f['bild'], 'bildlicens' => $f['bildlicens'], 'bild_kalla' => $f['bild_kalla'],
                'bild_url' => $f['bild'] !== '' ? media_url((int)$runda['id'], $f['bild']) : ''];
        }
    }
    json_svar(['vecka' => $vecka, 'finns' => true, 'status' => $rundor[0]['status'], 'fragor' => array_values($ut)]);
}

/**
 * Granskningsagenten är klar (2026-12-19): POST /api/agent/granskad?nyckel=… med JSON {vecka, rapport, misslyckad}.
 * Sparar rapporten i veckans rundor som är utkast och markerar dem granskade (eller misslyckade), så att huvudadmin kan
 * godkänna rundan. Huvudadmins får ett mejl med länk till granskningen.
 */
function api_agent_granskad(): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $vecka = (string)($in['vecka'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $vecka)) {
        json_svar(['fel' => 'vecka ska vara YYYY-MM-DD'], 400);
    }
    $rapport = trim(str_replace("\r\n", "\n", (string)($in['rapport'] ?? '')));
    if ($rapport === '') {
        json_svar(['fel' => 'rapport saknas'], 400);
    }
    $rapport = mb_substr($rapport, 0, 100000);
    $misslyckad = !empty($in['misslyckad']);
    $status = $misslyckad ? 'misslyckad' : 'klar';
    $rundor = array_values(array_filter(veckans_rundor($vecka), fn($r) => $r['status'] === 'utkast'));
    // Granskningsagenten godkänner rundan (Martin 2026-12-19): klarar den sajtens kontroll blir den 'klar' och öppnar på
    // lördagen. Huvudadmin kan granska och ändra efteråt. En runda som redan har öppnat godkänns aldrig här.
    $godkanda = $problem = $lagade = [];
    if (!$rundor) { // admin har redan godkänt, eller så finns ingen runda: inget att göra och inget att mejla om
        json_svar(['ok' => true, 'godkand' => [], 'problem' => [], 'meddelande' => "Ingen runda $vecka är ett utkast. Inget ändrades."]);
    }
    foreach ($rundor as $r) {
        q('UPDATE rundor SET granskar_status = ?, granskar_tid = ?, granskar_rapport = ? WHERE id = ?', [$status, nu_sql(), $rapport, $r['id']]);
        if ($misslyckad || $vecka <= rundans_lordag()) {
            continue;
        }
        $namn = (string)varde('SELECT namn FROM slingor WHERE id = ?', [$r['slinga_id']]);
        fyll_lokal_lapp($r);
        if (($fel = kontrollera_runda($r)) && !runda_har_svar($r)) {
            foreach (laga_runda($r) as $rad) { // trasiga frågor byts mot reserver, så att rundan inte väntar på någon
                $lagade[] = "$namn: $rad";
            }
            $fel = kontrollera_runda($r);
        }
        if ($fel) {
            $problem[] = $namn . ': ' . implode(' ', $fel);
            continue;
        }
        q("UPDATE rundor SET status = 'klar' WHERE id = ? AND status = 'utkast'", [$r['id']]);
        $godkanda[] = $namn;
    }
    $s = rad('SELECT * FROM slingor WHERE slug = ? AND aktiv = 1', [(string)konfig('standard_slinga')])
        ?: rad('SELECT * FROM slingor WHERE aktiv = 1 ORDER BY id LIMIT 1');
    $lank = url('/admin/granska?vecka=' . $vecka . '&oversikt=1' . ($s ? '&tips=' . rawurlencode($s['slug']) : ''));
    $forsta = strtok($rapport, "\n");
    $amne = $misslyckad ? "Veckotipset: granskningsagenten blev inte klar ($vecka)"
        : ($problem ? "Veckotipset: rundan $vecka är granskad men kunde inte godkännas" : "Veckotipset: rundan $vecka är granskad och godkänd");
    $text = ($misslyckad
            ? "Granskningsagenten kunde inte granska rundan som öppnar $vecka. Du behöver inte göra något: agenten försöker igen på torsdag kl. 21, "
              . 'och är rundan inte godkänd ' . SKYDDSNAT_TEXT . " godkänner sajten den själv. Vill du granska den själv går det bra.\n\n"
            : "Granskningsagenten har granskat rundan som öppnar $vecka.\n"
              . ($godkanda ? 'Rundan är godkänd i ' . implode(', ', $godkanda) . ' och öppnar ' . veckodag_text($vecka) . " kl. 00.00. Du kan granska och ändra fram till dess.\n" : '')
              . ($lagade ? "Sajten bytte frågor som inte gick att använda:\n- " . implode("\n- ", $lagade) . "\n" : '')
              . ($problem ? 'Kunde inte godkännas än: ' . implode(' · ', $problem) . "\nSajten försöker igen " . SKYDDSNAT_TEXT . ", med reservomgången om det behövs.\n" : '') . "\n")
        . $forsta . "\n\nGranskningen: $lank\n\nHela rapporten finns överst i granskningens översikt.\n";
    $mejlade = 0;
    foreach (rader('SELECT epost FROM admins WHERE slinga_id IS NULL') as $a) {
        if (skicka_mejl($a['epost'], $amne, $text, [], 'Veckotipset')) {
            $mejlade++;
        }
    }
    logg("granskningsagenten: vecka $vecka $status, " . count($rundor) . ' rundor, godkänd i ' . count($godkanda) . ", $mejlade mejl"
        . ($problem ? ' – kunde inte godkännas: ' . implode(' · ', $problem) : ''));
    json_svar(['ok' => true, 'godkand' => $godkanda, 'problem' => $problem,
        'meddelande' => "Vecka $vecka markerad som " . ($misslyckad ? 'misslyckad' : 'granskad') . ' i ' . count($rundor) . ' tips. '
        . ($godkanda ? 'Godkänd i ' . implode(', ', $godkanda) . '. ' : '')
        . ($problem ? 'KUNDE INTE GODKÄNNAS: ' . implode(' · ', $problem) . '. ' : '')
        . "Mejl skickat till $mejlade admin."]);
}

/** Aktiva tips till frågeagenten, så att den vet vilka orter som ska ha lokala frågor. */
function api_agent_tips(): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    // Lappen med den lokala frågan för de närmaste veckorna – agenten bygger omgången efter den (2026-12-31)
    $lappar = [];
    for ($i = -3; $i < 8; $i++) {
        $v = (new DateTimeImmutable(rundans_lordag()))->modify(($i * 7) . ' days')->format('Y-m-d');
        $lappar[$v] = lokal_lapp($v);
    }
    json_svar(['lokal_lappar' => $lappar, 'reserv' => reservomgang(), 'tips' => array_map(fn($t) => ['slug' => $t['slug'], 'namn' => $t['namn'], 'ort' => $t['ort'],
        'lat' => $t['lat'] === null ? null : (float)$t['lat'], 'lng' => $t['lng'] === null ? null : (float)$t['lng'],
        // Källor som tipsets admin har fyllt i – godkända för frågeagenten (sort: klubb, nyheter, evenemang, fakta, undvik)
        'kallor' => array_map(fn($k) => ['sort' => $k['sort'], 'namn' => $k['namn'], 'adress' => $k['adress'], 'kommentar' => $k['kommentar']],
            rader('SELECT * FROM tips_kallor WHERE slinga_id = ? ORDER BY sort, id', [$t['id']]))],
        rader('SELECT * FROM slingor WHERE aktiv = 1 ORDER BY id'))]);
}
