<?php
declare(strict_types=1);

// ================================================================== inloggning
function admin(): ?array
{
    sessionsstart();
    if (empty($_SESSION['admin_id'])) {
        return null;
    }
    $a = rad('SELECT * FROM admins WHERE id = ?', [$_SESSION['admin_id']]);
    if (!$a || ($a['slinga_id'] !== null && (int)$a['slinga_id'] !== (int)slinga()['id'])) {
        return null;
    }
    return $a;
}

function krav_admin(): array
{
    $a = admin();
    if (!$a) {
        till('/admin/logga-in');
    }
    return $a;
}

/** Huvudadmin sköter alla tips och de gemensamma frågorna. Lokal admin har bara sitt eget tips. */
function krav_huvudadmin(): array
{
    $a = krav_admin();
    if ($a['slinga_id'] !== null) {
        felsida(403, 'Bara för huvudadmin', 'Den här sidan sköts av huvudadmin. <a href="' . h(url('/admin')) . '">Till översikten</a>.');
    }
    return $a;
}

/**
 * Väljer vilket tips adminsidorna gäller. Lokal admin: alltid sitt eget. Huvudadmin: ?tips=sökväg byter, annars det senast valda.
 */
function admin_valj_tips(): void
{
    sessionsstart();
    $a = empty($_SESSION['admin_id']) ? null : rad('SELECT * FROM admins WHERE id = ?', [$_SESSION['admin_id']]);
    if (!$a) {
        return;
    }
    if ($a['slinga_id'] !== null) {
        $GLOBALS['vt_lokal_admin'] = true;
        if ($t = rad('SELECT * FROM slingor WHERE id = ?', [$a['slinga_id']])) {
            satt_slinga($t);
        }
        return;
    }
    if (isset($_GET['tips']) && ($t = rad('SELECT * FROM slingor WHERE slug = ?', [(string)$_GET['tips']]))) {
        $_SESSION['admin_tips'] = (int)$t['id'];
    }
    if (!empty($_SESSION['admin_tips']) && ($t = rad('SELECT * FROM slingor WHERE id = ?', [$_SESSION['admin_tips']]))) {
        satt_slinga($t);
    }
}

/**
 * Bjuder in en admin via e-post: en länk där personen väljer lösenord (gäller 7 dagar).
 * $slinga_id null = huvudadmin. Returnerar ett meddelande till den som bjöd in.
 */
function bjud_in_admin(string $epost, string $namn, ?int $slinga_id): string
{
    $epost = mb_strtolower(trim($epost));
    if (!filter_var($epost, FILTER_VALIDATE_EMAIL) || trim($namn) === '') {
        return 'Skriv namn och en giltig e-postadress.';
    }
    $finns = rad('SELECT * FROM admins WHERE epost = ?', [$epost]);
    if ($finns && $finns['losen_hash'] !== '') {
        return 'Det finns redan en admin med den e-postadressen.';
    }
    $token = slumpnyckel();
    $giltig = nu()->modify('+7 days')->format('Y-m-d H:i:s');
    if ($finns) {
        q('UPDATE admins SET namn = ?, slinga_id = ?, inbjudan_hash = ?, inbjudan_giltig = ? WHERE id = ?',
            [trim($namn), $slinga_id, hash('sha256', $token), $giltig, $finns['id']]);
    } else {
        q("INSERT INTO admins (epost, namn, losen_hash, slinga_id, skapad, inbjudan_hash, inbjudan_giltig) VALUES (?, ?, '', ?, ?, ?, ?)",
            [$epost, trim($namn), $slinga_id, nu_sql(), hash('sha256', $token), $giltig]);
    }
    $vad = $slinga_id === null ? 'huvudadmin för Veckotipset (alla tips)'
        : 'admin för ' . (string)varde('SELECT namn FROM slingor WHERE id = ?', [$slinga_id]);
    $lank = url('/admin/inbjudan?t=' . $token);
    $text = "Hej " . trim($namn) . "!\n\nDu är inbjuden som $vad.\n\nVälj ditt lösenord här (länken gäller i 7 dagar):\n$lank\n\n"
        . "Sedan loggar du in på " . url('/admin') . " med din e-postadress.\n";
    if (skicka_mejl($epost, 'Inbjudan till Veckotipset-admin', $text, [], 'Veckotipset')) {
        return "Inbjudan är mejlad till $epost.";
    }
    return "Mejlet kunde inte skickas. Skicka länken själv till $epost: $lank";
}

/** Sidan i inbjudan: välj lösenord, sedan är man inloggad. */
function admin_inbjudan(): void
{
    sessionsstart();
    $token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
    $a = $token === '' ? null : rad('SELECT * FROM admins WHERE inbjudan_hash = ? AND inbjudan_giltig > ?', [hash('sha256', $token), nu_sql()]);
    if (!$a) {
        felsida(200, 'Inbjudan gäller inte', 'Länken är för gammal eller redan använd. Be den som bjöd in dig om en ny.');
    }
    $fel = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (strlen(post('losen')) < 12) {
            $fel = 'Lösenordet behöver minst 12 tecken.';
        } elseif (post('losen') !== post('losen2')) {
            $fel = 'Lösenorden är inte lika.';
        } else {
            q('UPDATE admins SET losen_hash = ?, inbjudan_hash = NULL, inbjudan_giltig = NULL WHERE id = ?', [password_hash(post('losen'), PASSWORD_DEFAULT), $a['id']]);
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int)$a['id'];
            unset($_SESSION['admin_tips']);
            flash('Välkommen! Ditt lösenord är sparat.');
            till('/admin');
        }
    }
    $tips = $a['slinga_id'] === null ? 'alla tips' : (string)varde('SELECT namn FROM slingor WHERE id = ?', [$a['slinga_id']]);
    admin_start('Välj lösenord');
    echo '<section class="kort smal"><h1>Välkommen, ' . h($a['namn']) . '</h1><p>Du blir admin för <strong>' . h($tips) . '</strong>. '
        . 'Välj ett lösenord. Du loggar in med <strong>' . h($a['epost']) . '</strong>.</p>'
        . ($fel ? '<p class="felmeddelande">' . h($fel) . '</p>' : '')
        . '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="t" value="' . h($token) . '">'
        . '<input type="hidden" name="epost" value="' . h($a['epost']) . '" autocomplete="username">'
        . '<label class="falt"><span>Lösenord (minst 12 tecken)</span><input type="password" name="losen" autocomplete="new-password" required minlength="12"></label>'
        . '<label class="falt"><span>Samma lösenord igen</span><input type="password" name="losen2" autocomplete="new-password" required minlength="12"></label>'
        . '<button class="knapp stor">Spara och logga in</button></form></section>';
    sida_slut();
}

/** Lista över admins för ett tips (eller huvudadmins), med knapp för att ta bort. */
function admin_lista(?int $slinga_id, array $jag): string
{
    $lista = $slinga_id === null ? rader('SELECT * FROM admins WHERE slinga_id IS NULL ORDER BY namn')
        : rader('SELECT * FROM admins WHERE slinga_id = ? ORDER BY namn', [$slinga_id]);
    if (!$lista) {
        return '<p class="hjalp">Inga admins än.</p>';
    }
    $ut = '<table class="tabell"><tr><th>Namn</th><th>E-post</th><th>Status</th><th></th></tr>';
    foreach ($lista as $x) {
        $status = $x['losen_hash'] !== '' ? 'Aktiv' : ($x['inbjudan_giltig'] && strtotime($x['inbjudan_giltig']) > nu()->getTimestamp() ? 'Inbjuden' : 'Inbjudan har gått ut');
        $ut .= '<tr><td>' . h($x['namn']) . '</td><td>' . h($x['epost']) . '</td><td>' . $status . '</td><td>'
            . ((int)$x['id'] === (int)$jag['id'] ? '<small class="hjalp">du</small>'
                : '<form method="post" class="inline" onsubmit="return confirm(\'Ta bort ' . h(addslashes($x['namn'])) . ' som admin?\')">' . csrf_falt()
                . '<input type="hidden" name="atgard" value="ta_bort_admin"><input type="hidden" name="id" value="' . (int)$x['id'] . '">'
                . '<button class="knapp liten fara">Ta bort</button></form>')
            . '</td></tr>';
    }
    return $ut . '</table>';
}

/** Tar bort en admin, om den som frågar får (huvudadmin: alla utom sig själv; lokal admin: andra i samma tips). */
function ta_bort_admin(array $jag, int $id): void
{
    $x = rad('SELECT * FROM admins WHERE id = ?', [$id]);
    if (!$x || (int)$x['id'] === (int)$jag['id']) {
        return;
    }
    if ($jag['slinga_id'] === null || ($x['slinga_id'] !== null && (int)$x['slinga_id'] === (int)$jag['slinga_id'])) {
        q('DELETE FROM admins WHERE id = ?', [$id]);
        flash($x['namn'] . ' är inte längre admin.');
    }
}

/** Huvudadmin: alla tips, skapa nya, byta tips och bjuda in lokala admins. */
function admin_tips(): void
{
    $a = krav_huvudadmin();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        switch (post('atgard')) {
            case 'ny':
                $slug = strtolower(post('slug'));
                $lat = post('lat') === '' ? null : (float)str_replace(',', '.', post('lat'));
                $lng = post('lng') === '' ? null : (float)str_replace(',', '.', post('lng'));
                if (post('namn') === '' || !giltig_sokvag($slug)) {
                    flash('Skriv ett namn och en adress med små bokstäver a–z, siffror och bindestreck (inte å, ä, ö).');
                } elseif (varde('SELECT COUNT(*) FROM slingor WHERE slug = ?', [$slug])) {
                    flash("Adressen /$slug används redan av ett annat tips.");
                } else {
                    q('INSERT INTO slingor (slug, namn, ort, pris_vuxen, lat, lng, aktiv, skapad) VALUES (?, ?, ?, ?, ?, ?, 1, ?)',
                        [$slug, post('namn'), post('ort'), 30, $lat, $lng, nu_sql()]);
                    $id = (int)db()->lastInsertId();
                    $_SESSION['admin_tips'] = $id;
                    $med = post('admin_epost') !== '' ? ' ' . bjud_in_admin(post('admin_epost'), post('admin_namn') ?: post('admin_epost'), $id) : '';
                    flash(post('namn') . ' är skapat och valt.' . $med);
                }
                break;
            case 'bjud_in':
                if ($t = rad('SELECT * FROM slingor WHERE id = ?', [(int)post('id')])) {
                    flash(bjud_in_admin(post('admin_epost'), post('admin_namn'), (int)$t['id']));
                }
                break;
            case 'aktiv':
                q('UPDATE slingor SET aktiv = 1 - aktiv WHERE id = ?', [(int)post('id')]);
                flash('Sparat.');
                break;
            case 'ta_bort_admin':
                ta_bort_admin($a, (int)post('id'));
                break;
        }
        till('/admin/tips');
    }
    $tips = rader('SELECT s.*, (SELECT COUNT(*) FROM rundor r WHERE r.slinga_id = s.id) AS rundor FROM slingor s ORDER BY s.namn');
    $valt = (int)slinga()['id'];
    admin_start('Stad/Klubb att administrera', ['karta' => true]);
    echo '<section class="kort"><h1>Stad/Klubb att administrera</h1><p class="hjalp">Du arbetar nu med <strong>' . h(slinga()['namn']) . '</strong>. '
        . 'Välj ett annat tips för att se och sköta det i admin.</p>';
    foreach ($tips as $t) {
        echo '<div class="tipsrad' . ((int)$t['id'] === $valt ? ' valt' : '') . '"><h2>' . h($t['namn']) . ($t['aktiv'] ? '' : ' <small>(vilande)</small>') . '</h2>'
            . '<p><a href="' . h(tips_url($t)) . '" target="_blank">' . h(tips_url($t)) . '</a>' . ($t['ort'] ? ' · ' . h($t['ort']) : '')
            . ($t['lat'] === null ? ' · <em>ingen plats på kartan</em>' : '') . '</p><div class="knapprad">'
            . ((int)$t['id'] === $valt ? '<span class="knapp liten sekundar" aria-disabled="true">Valt</span>'
                : '<a class="knapp liten" href="' . h(url('/admin?tips=' . rawurlencode($t['slug']))) . '">Sköt det här tipset</a>')
            . '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="aktiv"><input type="hidden" name="id" value="' . (int)$t['id'] . '">'
            . '<button class="knapp liten sekundar">' . ($t['aktiv'] ? 'Gör vilande' : 'Starta igen') . '</button></form></div>'
            . '<h3>Lokala admins</h3>' . admin_lista((int)$t['id'], $a)
            . '<details><summary>Bjud in lokal admin</summary><form method="post" class="formular rad">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="bjud_in"><input type="hidden" name="id" value="' . (int)$t['id'] . '">'
            . '<input name="admin_namn" placeholder="Namn" required><input type="email" name="admin_epost" placeholder="E-post" required>'
            . '<button class="knapp liten">Skicka inbjudan</button></form></details></div>';
    }
    echo '</section><section class="kort"><h2>Nytt tips</h2>'
        . '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="ny">'
        . '<label class="falt"><span>Namn</span><input name="namn" required placeholder="Karlskrona-tipset"></label>'
        . '<label class="falt"><span>Adress (det som kommer efter ' . h(rtrim(konfig('bas_url'), '/')) . '/)</span><input name="slug" required pattern="[a-z0-9][a-z0-9-]*[a-z0-9]" placeholder="karlskrona"></label>'
        . '<label class="falt"><span>Ort</span><input name="ort" placeholder="Karlskrona"></label>'
        . '<p class="hjalp">Klicka på kartan där tipset startar. Platsen visas på kartan över alla tips.</p>'
        . '<div class="platsval" data-platsval></div>'
        . '<div class="formular rad"><label class="falt"><span>Latitud</span><input name="lat" data-lat inputmode="decimal"></label>'
        . '<label class="falt"><span>Longitud</span><input name="lng" data-lng inputmode="decimal"></label></div>'
        . '<h3>Första lokala admin (frivilligt)</h3>'
        . '<div class="formular rad"><input name="admin_namn" placeholder="Namn"><input type="email" name="admin_epost" placeholder="E-post"></div>'
        . '<p class="hjalp">Personen får ett mejl med en länk där den väljer lösenord. Den kan sedan sköta lappar, resultat och inställningar för tipset.</p>'
        . '<button class="knapp stor">Skapa tipset</button></form></section>'
        . '<section class="kort"><h2>Huvudadmins</h2><p class="hjalp">Ser och sköter alla tips och de gemensamma frågorna.</p>' . admin_lista(null, $a)
        . '<details><summary>Bjud in huvudadmin</summary><form method="post" action="' . h(url('/admin/installningar')) . '" class="formular rad">' . csrf_falt()
        . '<input type="hidden" name="atgard" value="admin"><input type="hidden" name="huvudadmin" value="1">'
        . '<input name="namn" placeholder="Namn" required><input type="email" name="epost" placeholder="E-post" required>'
        . '<button class="knapp liten">Skicka inbjudan</button></form></details></section>';
    sida_slut();
}

function admin_start(string $titel, array $val = []): void
{
    sida_start($titel, $val + ['admin' => true, 'nocache' => true, 'klass' => 'adminsida']);
}

function admin_logga_in(): void
{
    sessionsstart();
    $fel = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (!sparr('admin:' . ip(), 10, 900)) {
            $fel = 'För många försök. Vänta 15 minuter.';
        } elseif (post('steg') === 'kod' && !empty($_SESSION['admin_vantar'])) {
            $a = rad('SELECT * FROM admins WHERE id = ?', [$_SESSION['admin_vantar']]);
            if ($a && $a['kod_hash'] && $a['kod_forsok'] < 5 && strtotime($a['kod_giltig']) > nu()->getTimestamp()
                && hash_equals($a['kod_hash'], hash('sha256', preg_replace('/\D/', '', post('kod'))))) {
                q('UPDATE admins SET kod_hash = NULL, kod_forsok = 0 WHERE id = ?', [$a['id']]);
                session_regenerate_id(true);
                $_SESSION['admin_id'] = (int)$a['id'];
                unset($_SESSION['admin_vantar']);
                till('/admin');
            }
            if ($a) {
                q('UPDATE admins SET kod_forsok = kod_forsok + 1 WHERE id = ?', [$a['id']]);
            }
            $fel = 'Fel eller för gammal kod.';
        } else {
            $a = rad('SELECT * FROM admins WHERE epost = ?', [mb_strtolower(post('epost'))]);
            if ($a && password_verify(post('losen'), $a['losen_hash'])) {
                if (!konfig('admin_engangskod')) {
                    session_regenerate_id(true);
                    $_SESSION['admin_id'] = (int)$a['id'];
                    till('/admin');
                }
                $kod = (string)random_int(100000, 999999);
                q('UPDATE admins SET kod_hash = ?, kod_giltig = ?, kod_forsok = 0 WHERE id = ?',
                    [hash('sha256', $kod), nu()->modify('+10 minutes')->format('Y-m-d H:i:s'), $a['id']]);
                if (skicka_mejl($a['epost'], 'Inloggningskod: ' . $kod, "Din kod till admin för " . slinga()['namn'] . " är $kod\n\nKoden gäller i 10 minuter.\n")) {
                    $_SESSION['admin_vantar'] = (int)$a['id'];
                } else {
                    $fel = 'Koden kunde inte mejlas – servern skickar inte e-post. Sätt admin_engangskod till false i config.php tills e-posten fungerar.';
                }
            } else {
                $fel = 'Fel e-post eller lösenord.';
            }
        }
    }
    admin_start('Logga in');
    echo '<section class="kort smal"><h1>Admin</h1>' . ($fel ? '<p class="felmeddelande">' . h($fel) . '</p>' : '');
    if (!empty($_SESSION['admin_vantar'])) {
        echo '<p>Vi har mejlat en sexsiffrig kod till dig.</p><form method="post" class="formular">' . csrf_falt()
            . '<input type="hidden" name="steg" value="kod"><label class="falt"><span>Kod</span><input name="kod" inputmode="numeric" autocomplete="one-time-code" required autofocus></label>'
            . '<button class="knapp stor">Logga in</button></form><p><a href="' . url('/admin/logga-ut') . '">Börja om</a></p>';
    } else {
        echo '<form method="post" class="formular">' . csrf_falt()
            . '<label class="falt"><span>E-post</span><input type="email" name="epost" required autocomplete="username"></label>'
            . '<label class="falt"><span>Lösenord</span><input type="password" name="losen" required autocomplete="current-password"></label>'
            . '<button class="knapp stor">Fortsätt</button></form>';
    }
    echo '</section>';
    sida_slut();
}

function admin_logga_ut(): void
{
    sessionsstart();
    $_SESSION = [];
    session_destroy();
    till('/admin/logga-in');
}

/** Vilken runda adminsidan gäller: ?vecka=ÅÅÅÅ-MM-DD, annars aktuell (hela fredagen räknas till rundan som stänger då). */
function admin_vecka(): string
{
    $v = (string)($_GET['vecka'] ?? $_POST['vecka'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && (new DateTimeImmutable($v))->format('N') === '6') {
        return $v;
    }
    return rundans_lordag();
}

function veckoval(string $vecka, string $vag, string $extra = ''): string
{
    $d = new DateTimeImmutable($vecka);
    $f = $d->modify('-7 days')->format('Y-m-d');
    $n = $d->modify('+7 days')->format('Y-m-d');
    return '<p class="veckoval"><a href="' . h(url("$vag?vecka=$f$extra")) . '">← ' . $f . '</a> <strong>Rundan ' . h(veckodag_text($vecka)) . ' (v. '
        . $d->format('W') . ')</strong> <a href="' . h(url("$vag?vecka=$n$extra")) . '">' . $n . ' →</a></p>';
}

// ================================================================== översikt
/** Text för sista dagen: "idag", "i morgon", "om 5 dagar" eller "Försenat 2 dagar", och en klass för färgen. */
function steg_frist(string $datum, bool $klar): array
{
    $idag = nu()->setTime(0, 0);
    $dag = new DateTimeImmutable($datum . ' 00:00:00', $idag->getTimezone());
    $n = (int)round(($dag->getTimestamp() - $idag->getTimestamp()) / 86400);
    $text = 'senast ' . veckodag_text($datum) . ' · ' . match (true) {
        $n === 0 => 'idag',
        $n === 1 => 'i morgon',
        $n > 1 => "om $n dagar",
        default => 'försenat ' . -$n . ($n === -1 ? ' dag' : ' dagar'),
    };
    return [$text, $klar ? 'klar' : ($n < 0 ? 'forsenat' : ($n <= 1 ? 'snart' : ''))];
}

/** Veckans steg för en runda (lördag $vecka): förberedelser till fredagen innan, resultatet fredagen efter, Facebook lördagen efter. */
function admin_steglista(array $s, string $vecka, string $rubrik, bool $lokal): string
{
    $runda = hamta_runda((int)$s['id'], $vecka);
    $fore = (new DateTimeImmutable($vecka))->modify('-1 day')->format('Y-m-d');
    $efter = (new DateTimeImmutable($vecka))->modify('+6 days')->format('Y-m-d');
    $stangd = nu() >= runda_slut($vecka);
    $rid = $runda ? (int)$runda['id'] : 0;
    $antal = $rid ? (int)varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ? AND vald = 1', [$rid]) : 0;
    $lapp13 = $rid ? rader('SELECT granskning FROM fragor WHERE runda_id = ? AND vald = 1 AND nr = ?', [$rid, lokal_lapp($vecka)]) : [];
    $flaggade = $rid ? (int)varde("SELECT COUNT(*) FROM svar sv JOIN registreringar r ON r.id = sv.registrering_id WHERE r.runda_id = ? AND sv.flaggor <> '' AND sv.granskad = 0", [$rid]) : 0;
    $status = $runda['status'] ?? 'utkast';
    $v = '?vecka=' . $vecka;
    // [text, klar, länk (null = huvudadmin gör det), sista dag, extra]
    $steg = [
        ['Veckopaket uppladdat', $antal > 0, '/admin/fragor' . $v, $fore, $antal ? "$antal frågor" : '', true],
        // Granskningsagenten (onsdag kl. 21) granskar omgången före huvudadmin (2026-12-19)
        ['Granskningsagenten klar', ($runda['granskar_status'] ?? '') === 'klar' || $status !== 'utkast', '/admin/granska' . $v . '&oversikt=1', $fore,
            ($runda['granskar_status'] ?? '') === 'misslyckad' ? 'blev inte klar' : '', true],
        ['Lapp ' . lokal_lapp($vecka) . ' granskad (tipsets lokala fråga)', $lapp13 && !array_filter($lapp13, fn($r) => $r['granskning'] !== 'godkand'), '/admin/granska' . $v, $fore, 'frivilligt', false],
        ['Frågorna granskade och rundan godkänd', $status !== 'utkast', '/admin/granska' . $v, $fore,
            $status !== 'utkast' ? '' : ($rid && skyddsnat_gjort($rid) ? 'väntar på dig' : 'automatiskt senast ' . SKYDDSNAT_TEXT), true],
        ['Veckans priser ifyllda', trim((string)($runda['priser'] ?? '')) !== '', '/admin/resultat' . $v, $fore, 'frivilligt', false],
        ['Flaggade svar granskade', $stangd && $flaggade === 0, '/admin/svar' . $v . '&flaggade=1', $efter,
            $stangd ? ($flaggade ? "$flaggade kvar, frivilligt" : '') : 'efter ' . RUNDA_STANGER_TEXT . ($flaggade ? " · $flaggade flaggade hittills" : ''), false],
        ['Resultatet publicerat', $status === 'publicerad', '/admin/resultat' . $v, $efter,
            $status === 'publicerad' ? '' : ($rid && publicering_vantar($rid) ? 'väntar på dig' : 'automatiskt ' . AUTOPUBLICERING_TEXT), false],
    ];
    $ut = '<div class="steglista"><h2>' . h($rubrik) . ' <small>' . h(veckodag_text($vecka)) . '</small></h2><ol>';
    foreach ($steg as [$text, $klar, $lank, $frist, $extra, $huvud]) {
        [$fristtext, $klass] = steg_frist($frist, $klar);
        $namn = ($huvud && $lokal) ? h($text) . ' <small>(görs av huvudadmin)</small>' : '<a href="' . h(url($lank)) . '">' . h($text) . '</a>';
        $ut .= '<li class="' . $klass . '"><span class="bock" aria-hidden="true">' . ($klar ? '✓' : '○') . '</span><span>' . $namn
            . ($extra !== '' ? ' <small>· ' . h($extra) . '</small>' : '') . '<br><small class="frist">' . ($klar ? 'Klart' : h($fristtext)) . '</small></span></li>';
    }
    // Facebook-inlägget: sajten vet inte om det är publicerat, admin bockar av själv
    $fb = $runda['facebook_tid'] ?? null;
    [$fristtext, $klass] = steg_frist((new DateTimeImmutable($vecka))->modify('+7 days')->format('Y-m-d'), (bool)$fb);
    $ut .= '<li class="' . $klass . '"><span class="bock" aria-hidden="true">' . ($fb ? '✓' : '○') . '</span><span>'
        . '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="atgard" value="facebook"><input type="hidden" name="vecka" value="' . h($vecka) . '">'
        . '<label class="kryss liten"><input type="checkbox" name="klar" value="1"' . ($fb ? ' checked' : '') . ' onchange="this.form.submit()"> Facebook-inlägget publicerat</label></form>'
        . '<br><small class="frist">' . ($fb ? 'Bockat ' . h(veckodag_text(substr($fb, 0, 10))) : h($fristtext)) . '</small></span></li>';
    return $ut . '</ol></div>';
}

function admin_oversikt(): void
{
    $admin = krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('atgard') === 'facebook') {
        kontrollera_csrf();
        $r = hamta_runda((int)$s['id'], $vecka, true);
        q('UPDATE rundor SET facebook_tid = ? WHERE id = ?', [post('klar') === '1' ? nu_sql() : null, $r['id']]);
        till('/admin?vecka=' . (string)($_GET['vecka'] ?? $vecka));
    }
    $runda = hamta_runda((int)$s['id'], $vecka);
    admin_start('Översikt');
    echo '<section class="kort"><h1>Översikt</h1>' . veckoval($vecka, '/admin');
    $nasta = (new DateTimeImmutable($vecka))->modify('+7 days')->format('Y-m-d');
    $lokal = $admin['slinga_id'] !== null;
    echo '<div class="steglistor">' . admin_steglista($s, $vecka, $vecka === rundans_lordag() ? 'Veckans runda' : 'Vald runda', $lokal)
        . admin_steglista($s, $nasta, 'Nästa runda', $lokal) . '</div>';
    if (!$runda) {
        echo empty($GLOBALS['vt_lokal_admin'])
            ? '<p>Inget veckopaket uppladdat för den här veckan. <a href="' . url('/admin/fragor?vecka=' . $vecka) . '">Ladda upp frågor</a>.</p>'
            : '<p>Veckans frågor är inte klara än. Huvudadmin lägger in dem.</p>';
    } else {
        $st = ['utkast' => 'Utkast – inte godkänd', 'klar' => 'Godkänd (öppnar/öppen enligt veckocykeln)', 'publicerad' => 'Resultatet publicerat'][$runda['status']];
        $reg = rader('SELECT grupp, betalstatus, COUNT(*) n FROM registreringar WHERE runda_id = ? GROUP BY grupp, betalstatus', [$runda['id']]);
        $vux = $barn = 0;
        $intakt = 0;
        foreach ($reg as $r) {
            if ($r['grupp'] === 'Vuxen') {
                $vux += $r['n'];
            } else {
                $barn += $r['n'];
            }
            if ($r['betalstatus'] === 'betald') {
                $intakt += $r['n'] * (int)$s['pris_vuxen'];
            }
        }
        $klara = (int)varde('SELECT COUNT(*) FROM registreringar WHERE runda_id = ? AND klar_tid IS NOT NULL', [$runda['id']]);
        $flaggade = (int)varde("SELECT COUNT(*) FROM svar s JOIN registreringar r ON r.id = s.registrering_id WHERE r.runda_id = ? AND s.flaggor <> '' AND s.granskad = 0", [$runda['id']]);
        $saknade = rader("SELECT s.lapp_nr, DATE(s.tid) dag, COUNT(*) n FROM svar s JOIN registreringar r ON r.id = s.registrering_id
                          WHERE r.runda_id = ? AND FIND_IN_SET('saknad_lapp', s.flaggor) GROUP BY s.lapp_nr, DATE(s.tid) ORDER BY dag, s.lapp_nr", [$runda['id']]);
        echo '<dl class="siffror"><div><dt>Status</dt><dd>' . h($st) . '</dd></div>'
            . '<div><dt>Deltagare</dt><dd>' . ($vux + $barn) . " ($vux vuxna, $barn barn)</dd></div>"
            . '<div><dt>Klara</dt><dd>' . $klara . '</dd></div>'
            . '<div><dt>Intäkter (Swish)</dt><dd>' . $intakt . ' kr' . (betalning_aktiv($s) ? '' : ' – testläge') . '</dd></div>'
            . '<div><dt>Flaggade svar att granska</dt><dd><a href="' . url('/admin/svar?vecka=' . $vecka . '&flaggade=1') . '">' . $flaggade . '</a></dd></div></dl>';
        if ($saknade) {
            echo '<h2>Anmälda saknade lappar</h2><table class="tabell"><tr><th>Dag</th><th>Lapp</th><th>Antal</th></tr>';
            foreach ($saknade as $r) {
                echo '<tr><td>' . h($r['dag']) . '</td><td>' . (int)$r['lapp_nr'] . '</td><td>' . (int)$r['n'] . '</td></tr>';
            }
            echo '</table>';
        }
    }
    echo '</section>' . admin_push_sektion($s);
    sida_slut();
}

// ================================================================== frågor
/** Ersätter rundans frågor med kopior av en annan rundas frågor, inklusive bilderna. Bara om ingen har svarat. */
function kopiera_fragor(array $fran, array $till): void
{
    if ((int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ?', [$till['id']]) > 0) {
        throw new RuntimeException('Någon har redan svarat på rundans frågor – de kan inte bytas ut.');
    }
    // Alla kolumner utom id och runda_id, så att kopian följer med om tabellen får nya kolumner
    $kol = array_values(array_filter(array_column(rader('SHOW COLUMNS FROM fragor'), 'Field'), fn($k) => !in_array($k, ['id', 'runda_id'], true)));
    $lista = implode(', ', array_map(fn($k) => "`$k`", $kol));
    db()->beginTransaction();
    q('DELETE FROM fragor WHERE runda_id = ?', [$till['id']]);
    q("INSERT INTO fragor (runda_id, $lista) SELECT ?, $lista FROM fragor WHERE runda_id = ?", [$till['id'], $fran['id']]);
    q("UPDATE fragor SET granskning = '', andrad = 0, kommentar = NULL WHERE runda_id = ?", [$till['id']]);
    // Lokalfrågan har olika lapp olika veckor: byt plats med frågan som ligger på målveckans lokala lapp
    [$la, $lb] = [lokal_lapp((string)$fran['vecka']), lokal_lapp((string)$till['vecka'])];
    if ($la !== $lb) {
        q('UPDATE fragor SET nr = IF(nr = ?, ?, ?) WHERE runda_id = ? AND vald = 1 AND nr IN (?, ?)', [$la, $lb, $la, $till['id'], $la, $lb]);
    }
    q("UPDATE rundor SET status = 'utkast' WHERE id = ?", [$till['id']]);
    db()->commit();
    $kalla = __DIR__ . '/../media/' . media_mapp((int)$fran['id']);
    $mal = __DIR__ . '/../media/' . media_mapp((int)$till['id']);
    if (!is_dir($mal)) {
        mkdir($mal, 0775, true);
    }
    foreach (glob($kalla . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG}', GLOB_BRACE) ?: [] as $fil) {
        copy($fil, $mal . '/' . basename($fil));
    }
}

/** "8M" → 8388608 */
function ini_bytes(string $v): int
{
    $n = (int)$v;
    return match (strtoupper(substr(trim($v), -1))) {
        'G' => $n * 1073741824, 'M' => $n * 1048576, 'K' => $n * 1024, default => $n,
    };
}

/** Största fil som går att ladda upp, som text (den minsta av upload_max_filesize och post_max_size). */
function uppladdningsgrans(): string
{
    $b = min(ini_bytes((string)ini_get('upload_max_filesize')), ini_bytes((string)ini_get('post_max_size')));
    return round($b / 1048576, 1) . ' MB';
}

function admin_fragor(): void
{
    krav_admin();
    $s = slinga();
    $vecka = admin_vecka();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // För stor fil: PHP tömmer då hela formuläret (även csrf) – säg det tydligt i stället för "sidan hade gått ut"
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > ini_bytes((string)ini_get('post_max_size'))) {
            flash('Filen är för stor för webbhotellet (' . round((int)$_SERVER['CONTENT_LENGTH'] / 1048576, 1) . ' MB, gränsen är '
                . uppladdningsgrans() . '). Inget laddades upp.');
            till('/admin/fragor?vecka=' . $vecka);
        }
        kontrollera_csrf();
        $runda = hamta_runda((int)$s['id'], $vecka, true);
        try {
            switch (post('atgard')) {
                case 'ladda_upp':
                    $fil = $_FILES['paket'] ?? null;
                    if (!$fil || $fil['error'] !== UPLOAD_ERR_OK) {
                        throw new RuntimeException('Ingen fil kom fram (max ' . ini_get('upload_max_filesize') . ').');
                    }
                    flash(importera_veckopaket_alla($vecka, $fil['tmp_name']));
                    break;
                case 'fordela':
                    // Ett tips som saknar veckans frågor får kopior av de gemensamma från det valda tipset
                    $till = hamta_runda((int)post('slinga'), $vecka, true);
                    if (!varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$runda['id']])) {
                        throw new RuntimeException('Det valda tipset har inga frågor att kopiera.');
                    }
                    fordela_fragor($runda, $till);
                    flash('Veckans gemensamma frågor är inlagda i ' . varde('SELECT namn FROM slingor WHERE id = ?', [$till['slinga_id']]) . '.');
                    break;
                case 'spara_urval':
                    if ($runda['status'] === 'publicerad') {
                        throw new RuntimeException('Rundan är redan publicerad.');
                    }
                    if ((int)varde('SELECT COUNT(*) FROM svar s JOIN fragor f ON f.id = s.fraga_id WHERE f.runda_id = ?', [$runda['id']]) > 0) {
                        throw new RuntimeException('Någon har redan svarat – urvalet kan inte ändras.');
                    }
                    foreach (rader('SELECT id FROM fragor WHERE runda_id = ?', [$runda['id']]) as $f) {
                        $vald = isset($_POST['vald'][$f['id']]) ? 1 : 0;
                        $nr = $_POST['nr'][$f['id']] ?? '';
                        $nr = strtoupper(trim((string)$nr)) === 'U' ? 0 : (ctype_digit((string)$nr) ? (int)$nr : null);
                        q('UPDATE fragor SET vald = ?, nr = ? WHERE id = ?', [$vald, $vald ? $nr : null, $f['id']]);
                    }
                    q("UPDATE rundor SET status = 'utkast' WHERE id = ?", [$runda['id']]);
                    flash('Urvalet är sparat. Rundan är ett utkast tills du godkänner den. ' . utkast_text($runda));
                    break;
                case 'godkann':
                    $fel = kontrollera_runda($runda);
                    if ($fel) {
                        throw new RuntimeException('Rundan kan inte godkännas: ' . implode(' ', $fel));
                    }
                    q("UPDATE rundor SET status = 'klar' WHERE id = ? AND status = 'utkast'", [$runda['id']]);
                    flash('Rundan är godkänd och öppnar ' . veckodag_text($vecka) . ' kl. 00.00.');
                    break;
                case 'utkast':
                    q("UPDATE rundor SET status = 'utkast' WHERE id = ? AND status = 'klar'", [$runda['id']]);
                    flash('Rundan är tillbaka som utkast och syns inte för deltagarna. ' . utkast_text($runda));
                    break;
                case 'kopiera':
                    $fran = hamta_runda((int)$s['id'], post('fran'));
                    if (!$fran || (int)$fran['id'] === (int)$runda['id']) {
                        throw new RuntimeException('Välj en annan runda att kopiera från.');
                    }
                    kopiera_fragor($fran, $runda);
                    flash('Frågorna från rundan ' . veckodag_text($fran['vecka']) . ' är kopierade hit. Kontrollera urvalet och godkänn rundan.');
                    break;
            }
        } catch (RuntimeException $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            flash($e->getMessage());
        }
        till('/admin/fragor?vecka=' . $vecka);
    }

    $runda = hamta_runda((int)$s['id'], $vecka);
    admin_start('Frågor');
    echo '<section class="kort"><h1>Frågor</h1>' . veckoval($vecka, '/admin/fragor')
        . '<form method="post" enctype="multipart/form-data" class="formular rad">' . csrf_falt()
        . '<input type="hidden" name="atgard" value="ladda_upp"><input type="hidden" name="vecka" value="' . h($vecka) . '">'
        . '<label class="falt"><span>Veckopaket (zip med fragor.xlsx och media/, högst ' . h(uppladdningsgrans()) . ') – laddas upp till rundan ' . h(veckodag_text($vecka)) . ' i alla tips</span><input type="file" name="paket" accept=".zip" required></label>'
        . '<button class="knapp">Ladda upp</button></form>'
        . '<p class="hjalp">Paketet läses in i alla aktiva tips. Lapp ' . lokal_lapp($vecka) . ' får tipsets egen lokala fråga den här veckan, övriga lappar de gemensamma frågorna. '
        . 'Ett nytt paket ersätter veckans frågor i de tips där ingen har svarat. Frågor med status "Förslag" blir valda, övriga ligger som reserver.</p>';
    $res = reservomgang();
    echo '<p class="hjalp">Reservomgång: ' . ($res && $res['anvand'] === '' ? 'finns, gjord ' . h(substr($res['tid'], 0, 10)) . '. Den används om en veckas frågor saknas.'
        : ($res ? 'användes till rundan ' . h(veckodag_text($res['anvand'])) . '. Agenterna gör en ny på onsdag.' : 'finns inte än. Agenterna gör en på onsdag.')) . '</p>';
    echo tips_fragestatus($vecka, $s);
    // Kopiera en annan rundas frågor hit (t.ex. för att testa nästa veckas frågor i den pågående rundan)
    $andra = rader('SELECT r.vecka FROM rundor r WHERE r.slinga_id = ? AND r.vecka <> ? AND EXISTS (SELECT 1 FROM fragor f WHERE f.runda_id = r.id) ORDER BY r.vecka DESC LIMIT 8', [$s['id'], $vecka]);
    if ($andra) {
        echo '<form method="post" class="formular rad" onsubmit="return confirm(\'Veckans frågor ersätts med kopior. Fortsätta?\')">' . csrf_falt()
            . '<input type="hidden" name="atgard" value="kopiera"><input type="hidden" name="vecka" value="' . h($vecka) . '">'
            . '<label class="falt"><span>…eller kopiera frågorna från en annan runda</span><select name="fran">';
        foreach ($andra as $a) {
            echo '<option value="' . h($a['vecka']) . '">Rundan ' . h(veckodag_text($a['vecka'])) . ' (' . h($a['vecka']) . ')</option>';
        }
        echo '</select></label><button class="knapp sekundar">Kopiera hit</button></form>';
    }
    if (!$runda || !varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$runda['id']])) {
        echo '<p>Inga frågor för den här veckan än.</p></section>';
        sida_slut();
        return;
    }
    $fel = kontrollera_runda($runda);
    echo '<p>Status: <strong>' . h($runda['status']) . '</strong> · <a class="knapp" href="' . h(url('/admin/granska?vecka=' . $vecka)) . '">Granska frågorna en i taget</a></p>';
    if ($fel) {
        echo '<div class="varning"><strong>Behöver åtgärdas innan rundan kan godkännas:</strong><ul><li>' . implode('</li><li>', array_map('h', $fel)) . '</li></ul></div>';
    }
    echo '<form method="post">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="spara_urval">';
    foreach (['Vuxen', 'Barn'] as $g) {
        $alla = rader('SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? ORDER BY vald DESC, nr IS NULL, nr, kategori', [$runda['id'], $g]);
        echo '<h2>' . $g . ' (' . count(array_filter($alla, fn($x) => $x['vald'])) . ' valda av ' . count($alla) . ')</h2>'
            . '<table class="tabell fragelista"><tr><th>Vald</th><th>Lapp</th><th>Kategori</th><th>Typ</th><th>Fråga</th><th>Rätt svar</th><th></th></tr>';
        foreach ($alla as $f) {
            echo '<tr class="' . ($f['vald'] ? 'vald' : '') . '"><td><input type="checkbox" name="vald[' . $f['id'] . ']" value="1" ' . ($f['vald'] ? 'checked' : '') . '></td>'
                . '<td><input class="nr" name="nr[' . $f['id'] . ']" value="' . ($f['nr'] === null ? '' : ((int)$f['nr'] === 0 ? 'U' : (int)$f['nr'])) . '" size="2"></td>'
                . '<td>' . h($f['kategori']) . ($f['veckans'] ? ' ★' : '') . '</td><td>' . h($f['svarstyp']) . '</td>'
                . '<td>' . ($f['intro'] ? '<small>' . h($f['intro']) . '</small><br>' : '') . h($f['fraga']) . '</td><td>' . h(ratt_svar_text($f)) . '</td>'
                . '<td><a href="' . url('/admin/forhandsvisa?id=' . $f['id']) . '" target="_blank">Visa</a></td></tr>';
        }
        echo '</table>';
    }
    echo '<p class="hjalp">Lapp: 1–13. ★ = veckans fråga. Lika poäng: vuxna avgörs av avståndet i veckans geografifråga, sedan lottning; barn av lottning.</p>'
        . ($runda['status'] !== 'publicerad' ? '<button class="knapp">Spara urval</button>' : '') . '</form>';
    if ($runda['status'] === 'utkast' && !$fel) {
        echo '<form method="post" class="knapprad">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="godkann"><button class="knapp stor">Godkänn rundan</button></form>';
    } elseif ($runda['status'] === 'klar') {
        echo '<form method="post" class="knapprad">' . csrf_falt() . '<input type="hidden" name="vecka" value="' . h($vecka) . '"><input type="hidden" name="atgard" value="utkast"><button class="knapp sekundar">Gör till utkast igen</button></form>';
    }
    echo '</section>';
    sida_slut();
}

function admin_forhandsvisa(): void
{
    krav_admin();
    $f = rad('SELECT * FROM fragor WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
    if (!$f) {
        felsida(404, 'Hittades inte', '');
    }
    sida_start('Förhandsvisning', ['karta' => str_starts_with($f['svarstyp'], 'Geo'), 'nocache' => true, 'klass' => 'fragesida']);
    echo '<section class="kort fraga" data-forhandsvisning data-fraga="' . (int)$f['id'] . '" data-kod="" data-saknad="0" data-skannad="0"><p class="lappnr">Förhandsvisning · ' . h($f['grupp']) . ' · lapp ' . ($f['nr'] === null ? '–' : ((int)$f['nr'] ?: 'U')) . '</p>';
    visa_fraga($f, $f['svarstyp'] !== 'Tal');
    echo '<div class="skicka" hidden><button class="knapp stor" data-skicka>Skicka svar</button></div><div class="kvitto" hidden></div>';
    echo '<p class="rattsvar">Rätt svar: <strong>' . h(ratt_svar_text($f)) . '</strong></p>'
        . ($f['visste_du_att'] ? '<p class="visste"><strong>Visste du att</strong> ' . h($f['visste_du_att']) . '</p>' : '')
        . ($f['kallor'] ? '<p class="hjalp">Källor: ' . h($f['kallor']) . '</p>' : '') . '</section>';
    sida_slut();
}

/** Vad som händer med ett utkast om admin inte godkänner det (skyddsnat.php). */
function utkast_text(array $runda): string
{
    return skyddsnat_gjort((int)$runda['id']) || $runda['vecka'] < rundans_lordag()
        ? 'Den godkänns inte automatiskt igen, så godkänn den när du är klar.'
        : 'Gör du inget godkänner sajten den ' . SKYDDSNAT_TEXT . '.';
}

/** Tabell över veckans runda i varje aktivt tips: status och den lokala frågan. */
function tips_fragestatus(string $vecka, array $valt): string
{
    $tips = rader('SELECT * FROM slingor WHERE aktiv = 1 ORDER BY namn');
    if (count($tips) < 2) {
        return '';
    }
    $ut = '<h2>Alla tips den här veckan</h2><table class="tabell"><tr><th>Tips</th><th>Status</th><th>Lokal vuxenfråga (lapp ' . lokal_lapp($vecka) . ')</th><th>Lokal barnfråga (lapp ' . lokal_lapp($vecka) . ')</th><th></th></tr>';
    foreach ($tips as $t) {
        $r = hamta_runda((int)$t['id'], $vecka);
        $har = $r && varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$r['id']]);
        $cell = function (string $g) use ($r, $vecka): string {
            $f = rad('SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ?', [$r['id'], $g, lokal_lapp($vecka)]);
            if (!$f) {
                return '<span class="fel">saknas</span>';
            }
            return ($f['lokal'] ? '' : '<em>gemensam reserv</em> · ') . ($f['granskning'] === 'godkand' ? '<span class="ok">✓ godkänd</span>' : 'ej granskad')
                . '<br><small>' . h(mb_strimwidth($f['fraga'], 0, 70, '…')) . '</small>';
        };
        $ut .= '<tr><td>' . h($t['namn']) . '</td><td>' . ($har ? h($r['status']) : '–') . '</td>'
            . ($har ? '<td>' . $cell('Vuxen') . '</td><td>' . $cell('Barn') . '</td>' : '<td colspan="2">Inga frågor</td>')
            . '<td>' . ((int)$t['id'] !== (int)$valt['id'] && (!$har || ($r['status'] !== 'publicerad' && !runda_har_svar($r)))
                ? '<form method="post" class="inline"' . ($har ? ' onsubmit="return confirm(\'Tipsets frågor den här veckan ersätts, även den lokala frågan. Fortsätta?\')"' : '') . '>'
                  . csrf_falt() . '<input type="hidden" name="atgard" value="fordela"><input type="hidden" name="vecka" value="' . h($vecka) . '">'
                  . '<input type="hidden" name="slinga" value="' . (int)$t['id'] . '"><button class="knapp liten' . ($har ? ' sekundar' : '') . '">'
                  . ($har ? 'Lägg in frågorna härifrån igen' : 'Lägg in veckans frågor') . '</button></form>' : '')
            . '</td></tr>';
    }
    return $ut . '</table><p class="hjalp">Varje tips lokala admin granskar den lokala frågan (lapp ' . lokal_lapp($vecka) . ') fram till att rundan öppnar. Ogranskade lokala frågor används ändå.</p>';
}
