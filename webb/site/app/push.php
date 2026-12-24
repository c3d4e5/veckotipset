<?php
declare(strict_types=1);

/*
 * Push-notiser till appen (Web Push med VAPID), utan externa bibliotek (2026-12-18).
 *
 * Notiserna skickas utan innehåll ("tickle"). Telefonens service worker (sw.js) hämtar sedan texten från
 * /api/push/meddelande. Då behövs ingen kryptering av innehållet, bara en signerad VAPID-token (ES256).
 *
 * Nycklarna (VAPID) skapas automatiskt första gången och sparas i tabellen installningar. Byts de ut slutar alla
 * befintliga prenumerationer att fungera, så låt dem vara.
 *
 * Sorter: runda (nya frågor, lördag från kl. 8), paminnelse (torsdag kl. 17 till den som har frågor kvar),
 * resultat (när resultatet publicerats), test (knappen "Skicka en testnotis").
 */

const PUSH_SORTER = ['runda', 'paminnelse', 'resultat'];
const PUSH_PER_KORNING = 400; // resten skickas vid nästa jobbkörning

function b64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** VAPID-nycklarna: ['privat' => PEM, 'publik' => base64url av den okomprimerade publika punkten]. Skapas vid behov. */
function vapid_nycklar(): ?array
{
    static $par = null;
    if ($par) {
        return $par;
    }
    $sparat = json_decode((string)varde("SELECT varde FROM installningar WHERE nyckel = 'vapid'"), true);
    if (!empty($sparat['privat']) && !empty($sparat['publik'])) {
        return $par = $sparat;
    }
    if (!function_exists('openssl_pkey_new')) {
        return null;
    }
    $k = @openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if (!$k || !openssl_pkey_export($k, $pem)) {
        logg('push: kunde inte skapa VAPID-nycklar: ' . openssl_error_string());
        return null;
    }
    $d = openssl_pkey_get_details($k);
    if (empty($d['ec']['x']) || empty($d['ec']['y'])) {
        return null;
    }
    $punkt = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    // INSERT IGNORE + läs tillbaka: skapar två anrop nycklar samtidigt vinner det första, och båda använder det paret
    q("INSERT IGNORE INTO installningar (nyckel, varde) VALUES ('vapid', ?)", [json_encode(['privat' => $pem, 'publik' => b64url($punkt)])]);
    $sparat = json_decode((string)varde("SELECT varde FROM installningar WHERE nyckel = 'vapid'"), true);
    return !empty($sparat['privat']) && !empty($sparat['publik']) ? $par = $sparat : null;
}

/** Publika nyckeln till sidan (window.VT.vapid), eller '' om push inte går på servern. */
function vapid_publik(): string
{
    try {
        return vapid_nycklar()['publik'] ?? '';
    } catch (Throwable $e) {
        return '';
    }
}

/** ECDSA-signatur i DER (från openssl_sign) till de 64 byte (r||s) som JWT med ES256 kräver. */
function der_till_es256(string $der): string
{
    $pos = 2;
    if (ord($der[1]) & 0x80) {
        $pos += ord($der[1]) & 0x7f; // lång längdkod (förekommer inte för P-256, men säkert är säkert)
    }
    $delar = [];
    for ($i = 0; $i < 2; $i++) {
        if (!isset($der[$pos]) || ord($der[$pos]) !== 0x02) {
            return '';
        }
        $len = ord($der[$pos + 1]);
        $delar[] = str_pad(ltrim(substr($der, $pos + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $delar[0] . $delar[1];
}

/** VAPID-huvudet för en push-tjänst (aud = tjänstens ursprung). Token gäller 12 timmar och återanvänds under anropet. */
function vapid_huvud(string $endpoint, array $nycklar): string
{
    static $cache = [];
    $u = parse_url($endpoint);
    $aud = ($u['scheme'] ?? 'https') . '://' . ($u['host'] ?? '') . (isset($u['port']) ? ':' . $u['port'] : '');
    if (isset($cache[$aud])) {
        return $cache[$aud];
    }
    $avs = (string)konfig('epost_fran');
    $sub = filter_var($avs, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $avs : rtrim((string)konfig('bas_url'), '/');
    $data = b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.'
        . b64url(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $sub], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($data, $der, $nycklar['privat'], OPENSSL_ALGO_SHA256)) {
        return '';
    }
    $sig = der_till_es256($der);
    if ($sig === '') {
        return '';
    }
    return $cache[$aud] = 'vapid t=' . $data . '.' . b64url($sig) . ', k=' . $nycklar['publik'];
}

/**
 * Skickar tomma push-meddelanden till prenumerationerna (rader ur push_prenumerationer), 30 åt gången parallellt.
 * Prenumerationer som tjänsten säger inte finns längre (404/410) tas bort. Returnerar antalet som togs emot.
 */
function skicka_push(array $prenumerationer): int
{
    $nycklar = vapid_nycklar();
    if (!$nycklar || !$prenumerationer || !function_exists('curl_multi_init')) {
        return 0;
    }
    $ok = 0;
    foreach (array_chunk($prenumerationer, 30) as $grupp) {
        $mh = curl_multi_init();
        $handtag = [];
        $vardar = [];
        foreach ($grupp as $p) {
            $huvud = vapid_huvud($p['endpoint'], $nycklar);
            if ($huvud === '') {
                continue;
            }
            $ch = curl_init($p['endpoint']);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => '',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Authorization: ' . $huvud, 'TTL: 86400', 'Urgency: normal', 'Content-Length: 0'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handtag[(int)$p['id']] = $ch;
            $vardar[(int)$p['id']] = (string)parse_url($p['endpoint'], PHP_URL_HOST);
        }
        do {
            $status = curl_multi_exec($mh, $aktiva);
            if ($aktiva) {
                curl_multi_select($mh, 1.0);
            }
        } while ($aktiva && $status === CURLM_OK);
        foreach ($handtag as $id => $ch) {
            $kod = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($kod >= 200 && $kod < 300) {
                $ok++;
                q('UPDATE push_prenumerationer SET senast_skickad = ?, fel = 0 WHERE id = ?', [nu_sql(), $id]);
            } elseif ($kod === 404 || $kod === 410) {
                q('DELETE FROM push_prenumerationer WHERE id = ?', [$id]); // avinstallerad app eller avstängda notiser
            } else {
                // Tillfälligt fel (eller fel nyckel: 401/403). Efter 10 fel i rad tas prenumerationen bort.
                q('UPDATE push_prenumerationer SET fel = fel + 1 WHERE id = ?', [$id]);
                if ($kod !== 0) {
                    logg("push: svar $kod från " . ($vardar[$id] ?: 'tjänsten') . ' ' . substr((string)curl_multi_getcontent($ch), 0, 200));
                }
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }
    q('DELETE FROM push_prenumerationer WHERE fel >= 10');
    return $ok;
}

/**
 * Skickar meddelandet $nyckel (t.ex. "runda:12") till tipsets prenumeranter som vill ha sorten och inte redan fått det.
 * $villkor begränsar mottagarna (SQL på p.*). Returnerar [skickade, klart] – klart = inga fler kvar att skicka till.
 */
function push_till_alla(array $s, string $sort, string $nyckel, string $villkor = '1=1', array $param = []): array
{
    // $sort '*' = alla som har notiser påslagna (adminens egna meddelanden)
    $mottagare = rader("SELECT p.* FROM push_prenumerationer p WHERE p.slinga_id = ? AND (? = '*' OR FIND_IN_SET(?, p.sorter))
                        AND p.senast_meddelande <> ? AND ($villkor) ORDER BY p.id LIMIT " . PUSH_PER_KORNING,
        array_merge([$s['id'], $sort, $sort, $nyckel], $param));
    if (!$mottagare) {
        return [0, true];
    }
    $ids = array_map(fn($p) => (int)$p['id'], $mottagare);
    // Markeras före sändningen: hämtar telefonen meddelandet direkt ska det redan stå rätt
    q('UPDATE push_prenumerationer SET senast_meddelande = ? WHERE id IN (' . implode(',', $ids) . ')', [$nyckel]);
    return [skicka_push($mottagare), count($mottagare) < PUSH_PER_KORNING];
}

/** Jobbet: skickar veckans notiser för ett tips. Anropas från kor_jobb() var 10:e minut. */
function jobb_push(array $s): array
{
    try {
        return jobb_push_inre($s);
    } catch (Throwable $e) {
        return ["{$s['slug']}: push-fel: " . $e->getMessage()]; // får inte stoppa de andra jobben
    }
}

function jobb_push_inre(array $s): array
{
    if (!tabell_finns('push_prenumerationer') || !(int)varde('SELECT COUNT(*) FROM push_prenumerationer WHERE slinga_id = ?', [$s['id']])) {
        return [];
    }
    $t = nu();
    $dag = (int)$t->format('N');
    $timme = (int)$t->format('G');
    $logg = [];
    if ($timme < 8 || $timme >= 21) {
        return []; // inga notiser på natten
    }
    $lordag = rundans_lordag($t);
    $runda = hamta_runda((int)$s['id'], $lordag);

    // Nya frågor: rundan är godkänd och öppen (lördag–fredag kl. 20). Godkänns den sent skickas notisen då.
    if ($runda && $runda['status'] !== 'utkast' && runda_oppen($lordag) && !gjort('push-runda:' . $runda['id'])) {
        [$n, $klart] = push_till_alla($s, 'runda', 'runda:' . $runda['id']);
        if ($klart) {
            markera('push-runda:' . $runda['id']);
        }
        $logg[] = "{$s['slug']}: push om ny runda till $n";
        // Telefonen hämtar bara det senaste meddelandet. Publicerades resultatet sent på fredagen väntar den notisen till
        // nästa körning (minst 10 minuter), annars skriver den över notisen om nya frågor.
        return $logg;
    }

    // Påminnelse torsdag från kl. 17 till inloggade som har betalat/registrerat sig men har frågor kvar
    if ($runda && $dag === 4 && $timme >= 17 && runda_oppen($lordag) && !gjort('push-paminnelse:' . $runda['id'])) {
        [$n, $klart] = push_till_alla($s, 'paminnelse', 'paminnelse:' . $runda['id'],
            "p.deltagare_id IN (SELECT rg.deltagare_id FROM registreringar rg WHERE rg.runda_id = ?
               AND rg.betalstatus IN ('betald','gratis','test')
               AND (SELECT COUNT(*) FROM svar sv WHERE sv.registrering_id = rg.id)
                 < (SELECT COUNT(*) FROM fragor f WHERE f.runda_id = rg.runda_id AND f.grupp = rg.grupp AND f.vald = 1 AND f.nr >= 1))",
            [$runda['id']]);
        if ($klart) {
            markera('push-paminnelse:' . $runda['id']);
        }
        $logg[] = "{$s['slug']}: push-påminnelse till $n";
    }

    // Resultatet publicerat (senaste veckan)
    $pub = rad("SELECT * FROM rundor WHERE slinga_id = ? AND status = 'publicerad' AND publicerad_tid > ? ORDER BY vecka DESC LIMIT 1",
        [$s['id'], $t->modify('-3 days')->format('Y-m-d H:i:s')]);
    if ($pub && !gjort('push-resultat:' . $pub['id'])) {
        [$n, $klart] = push_till_alla($s, 'resultat', 'resultat:' . $pub['id']);
        if ($klart) {
            markera('push-resultat:' . $pub['id']);
        }
        $logg[] = "{$s['slug']}: push om resultatet till $n";
    }
    return $logg;
}

function tabell_finns(string $namn): bool
{
    static $finns = [];
    return $finns[$namn] ??= (bool)varde('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$namn]);
}

/** Texten som telefonen visar för prenumerationens senaste meddelande. */
function push_meddelande(array $p): array
{
    $s = rad('SELECT * FROM slingor WHERE id = ?', [$p['slinga_id']]);
    if (!$s) {
        return [];
    }
    satt_slinga($s);
    [$sort, $id] = array_pad(explode(':', (string)$p['senast_meddelande'], 2), 2, '');
    $runda = $id !== '' ? rad('SELECT * FROM rundor WHERE id = ? AND slinga_id = ?', [(int)$id, $s['id']]) : null;
    $namn = $s['namn'];
    $m = match ($sort) {
        'runda' => ['titel' => "Nya frågor på $namn!", 'text' => 'Veckans runda är öppen till ' . RUNDA_STANGER_TEXT . '. Ta en promenad och skanna lapparna.', 'url' => url('/')],
        'paminnelse' => ['titel' => "$namn stänger snart", 'text' => push_kvar_text($p, $runda), 'url' => url('/')],
        'resultat' => ['titel' => "Resultatet är klart – $namn", 'text' => 'Se rätt svar, din poäng och veckans vinnare.',
            'url' => $runda ? url('/resultat/' . $runda['vecka']) : url('/resultat')],
        'admin' => push_admin_text($id) + ['url' => url('/')],
        'test' => ['titel' => "Notiserna fungerar!", 'text' => "Du får en notis när det finns nya frågor på $namn.", 'url' => url('/')],
        default => ['titel' => $namn, 'text' => 'Nya frågor varje lördag.', 'url' => url('/')],
    };
    return $m + ['tag' => $sort !== '' ? $sort : 'veckotipset'];
}

function push_kvar_text(array $p, ?array $runda): string
{
    if ($runda && $p['deltagare_id']) {
        $reg = registrering((int)$p['deltagare_id'], (int)$runda['id']);
        if ($reg) {
            $kvar = count(valda_fragor((int)$runda['id'], $reg['grupp']))
                - (int)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ?', [$reg['id']]);
            if ($kvar > 0) {
                return 'Du har ' . $kvar . ' ' . ($kvar === 1 ? 'fråga' : 'frågor') . ' kvar. Rundan stänger ' . RUNDA_STANGER_TEXT . '.';
            }
        }
    }
    return 'Rundan stänger ' . RUNDA_STANGER_TEXT . '. Hinner du gå klart?';
}

/** GET /api/push/meddelande?e=<sha256 av endpoint> – service workern hämtar notisens text. */
function api_push_meddelande(): never
{
    $e = $_GET['e'] ?? '';
    $p = is_string($e) && preg_match('/^[0-9a-f]{64}$/', $e) ? rad('SELECT * FROM push_prenumerationer WHERE endpoint_hash = ?', [$e]) : null;
    json_svar($p ? push_meddelande($p) : []);
}

/**
 * POST /<tips>/api/push – slå på, ändra eller stänga av notiser för den här telefonen.
 * {endpoint, keys: {p256dh, auth}, sorter: [...]} sparar; {avsluta: endpoint} tar bort; {test: endpoint} skickar en testnotis.
 */
function api_push(): never
{
    kontrollera_csrf();
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if (!sparr('push:' . ip(), 30, 3600)) {
        json_svar(['fel' => 'För många försök. Vänta en stund.'], 429);
    }
    $giltig = fn($e) => is_string($e) && strlen($e) <= 1000 && preg_match('~^https://[^\s]+$~', $e);
    if (isset($in['avsluta'])) {
        if ($giltig($in['avsluta'])) {
            q('DELETE FROM push_prenumerationer WHERE endpoint_hash = ?', [hash('sha256', $in['avsluta'])]);
        }
        json_svar(['ok' => true]);
    }
    if (isset($in['test'])) {
        $p = $giltig($in['test']) ? rad('SELECT * FROM push_prenumerationer WHERE endpoint_hash = ?', [hash('sha256', $in['test'])]) : null;
        if (!$p || !sparr('pushtest:' . $p['id'], 5, 3600)) {
            json_svar(['fel' => $p ? 'Vänta en stund innan du testar igen.' : 'Notiserna är inte påslagna på den här telefonen.'], 400);
        }
        q("UPDATE push_prenumerationer SET senast_meddelande = 'test' WHERE id = ?", [$p['id']]);
        json_svar(skicka_push([$p]) ? ['ok' => true] : ['fel' => 'Notisen kunde inte skickas. Försök igen senare.'], 200);
    }
    $endpoint = $in['endpoint'] ?? '';
    if (!$giltig($endpoint)) {
        json_svar(['fel' => 'Ogiltig prenumeration.'], 400);
    }
    $sorter = array_values(array_intersect(PUSH_SORTER, is_array($in['sorter'] ?? null) ? $in['sorter'] : PUSH_SORTER));
    if (!$sorter) {
        json_svar(['fel' => 'Välj minst en sorts notis.'], 400);
    }
    $d = deltagare();
    $s = slinga();
    $hash = hash('sha256', $endpoint);
    $finns = rad('SELECT * FROM push_prenumerationer WHERE endpoint_hash = ?', [$hash]);
    if ($finns) {
        q('UPDATE push_prenumerationer SET slinga_id = ?, deltagare_id = ?, sorter = ?, fel = 0 WHERE id = ?',
            [$s['id'], $d['id'] ?? $finns['deltagare_id'], implode(',', $sorter), $finns['id']]);
    } else {
        if ((int)varde('SELECT COUNT(*) FROM push_prenumerationer') > 100000) {
            json_svar(['fel' => 'Notiser går inte att slå på just nu.'], 503);
        }
        q('INSERT INTO push_prenumerationer (slinga_id, deltagare_id, endpoint, endpoint_hash, p256dh, auth, sorter, skapad)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$s['id'], $d['id'] ?? null, $endpoint, $hash, mb_substr((string)($in['keys']['p256dh'] ?? ''), 0, 200),
                mb_substr((string)($in['keys']['auth'] ?? ''), 0, 100), implode(',', $sorter), nu_sql()]);
        // Ingen gammal "ny runda"-notis: den som slår på efter att veckans notis gått ut har redan sett att rundan är öppen
        if (($r = hamta_runda((int)$s['id'], rundans_lordag())) && gjort('push-runda:' . $r['id'])) {
            q('UPDATE push_prenumerationer SET senast_meddelande = ? WHERE endpoint_hash = ?', ['runda:' . $r['id'], $hash]);
        }
    }
    json_svar(['ok' => true, 'sorter' => $sorter]);
}

/** Antal prenumeranter per tips (admin). */
function push_antal(int $slinga_id): int
{
    return tabell_finns('push_prenumerationer') ? (int)varde('SELECT COUNT(*) FROM push_prenumerationer WHERE slinga_id = ?', [$slinga_id]) : 0;
}

// ------------------------------------------------------------------ eget meddelande från admin
function push_admin_text(string $id): array
{
    $m = json_decode(installning('push_admin_' . preg_replace('/\D/', '', $id)), true);
    return is_array($m) && !empty($m['titel']) ? ['titel' => (string)$m['titel'], 'text' => (string)($m['text'] ?? '')]
        : ['titel' => slinga()['namn'], 'text' => 'Nytt meddelande från tipspromenaden.'];
}

/** Admin → Översikt: antal med notiser påslagna och ett formulär för ett eget meddelande till dem. */
function admin_push_sektion(array $s): string
{
    $meddelande = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('atgard') === 'push') {
        kontrollera_csrf();
        $titel = mb_substr(post('titel'), 0, 60);
        $text = mb_substr(post('text'), 0, 180);
        if ($titel === '') {
            $meddelande = '<p class="felmeddelande">Skriv en rubrik.</p>';
        } elseif (!sparr('pushadmin:' . $s['id'], 5, 86400)) {
            $meddelande = '<p class="felmeddelande">Högst 5 egna notiser per dygn.</p>';
        } else {
            $id = (string)time();
            satt_installning('push_admin_' . $id, json_encode(['titel' => $titel, 'text' => $text], JSON_UNESCAPED_UNICODE));
            $totalt = 0;
            for ($i = 0; $i < 25; $i++) { // högst 25 × 400 telefoner i ett svep
                [$n, $klart] = push_till_alla($s, '*', 'admin:' . $id);
                $totalt += $n;
                if ($klart) {
                    break;
                }
            }
            logg("push: eget meddelande \"$titel\" till $totalt ({$s['slug']})");
            $meddelande = '<p class="ok">Notisen är skickad till ' . $totalt . ' ' . ($totalt === 1 ? 'telefon' : 'telefoner') . '.</p>';
        }
    }
    $antal = push_antal((int)$s['id']);
    return '<section class="kort"><h2>Notiser i appen</h2><p>' . $antal . ' ' . ($antal === 1 ? 'telefon har' : 'telefoner har')
        . ' slagit på notiser för ' . h($s['namn']) . '. Notiser om nya frågor (lördag från kl. 8), påminnelse (torsdag kl. 17) '
        . 'och resultat skickas automatiskt.</p>' . $meddelande
        . '<details><summary>Skicka ett eget meddelande</summary><form method="post" class="formular">' . csrf_falt()
        . '<input type="hidden" name="atgard" value="push">'
        . '<label class="falt"><span>Rubrik (högst 60 tecken)</span><input name="titel" maxlength="60" required placeholder="Lapp 7 har flyttats"></label>'
        . '<label class="falt"><span>Text (högst 180 tecken)</span><textarea name="text" maxlength="180" rows="2"></textarea></label>'
        . '<button class="knapp" onclick="return confirm(\'Skicka notisen till alla ' . $antal . '?\')">Skicka till alla</button></form></details></section>';
}
