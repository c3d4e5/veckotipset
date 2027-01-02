<?php
declare(strict_types=1);

const TILLGANGSVERSION = '65'; // versionsnummer för css/js, höj vid ändring

function sida_start(string $titel, array $val = []): void
{
    $hem = !empty($GLOBALS['vt_hem']); // huvudadressen med alla tips
    $s = $hem ? ['namn' => 'Veckotipset'] : slinga();
    $admin = !empty($val['admin']);
    csrf(); // startar sessionen innan något skrivs ut
    deltagare(); // kan förnya kakan, måste ske före utskrift
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    if (!empty($val['nocache'])) {
        header('Cache-Control: no-store');
    }
    $v = TILLGANGSVERSION;
    ?><!DOCTYPE html>
<html lang="sv">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title><?= h($titel) ?> – <?= h($s['namn']) ?></title>
<link rel="stylesheet" href="<?= url('/assets/app.css?v=' . $v) ?>">
<?= $hem ? '' : tema_css($s) ?>
<?php if (!$hem && ($fi = logga_url($s)) !== ''): ?><link rel="icon" href="<?= h($fi) ?>"><?php else: ?><link rel="icon" href="<?= url('/assets/ikon-192.png?v=' . $v) ?>"><?php endif; ?>
<?php if (!$admin): // installerbar app (PWA): en gemensam Veckotipset-app för alla tips (2026-12-18) – ikon, namn och manifest är Veckotipsets, bara temafärgen följer sidan ?>
<link rel="apple-touch-icon" href="<?= url('/assets/apple-touch-icon.png?v=' . $v) ?>">
<link rel="manifest" href="<?= h(rtrim(konfig('bas_url'), '/') . '/manifest.webmanifest') ?>">
<meta name="theme-color" content="<?= h(app_farg($hem ? [] : $s)) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Veckotipset">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<?php endif; ?>
<?php if (!empty($val['karta'])): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<?php endif; ?>
<script>window.VT = {csrf: <?= json_encode(csrf()) ?>, bas: <?= json_encode($admin || $hem ? rtrim(konfig('bas_url'), '/') : url('')) ?>, rot: <?= json_encode(rtrim(konfig('bas_url'), '/')) ?>, inloggad: <?= !$admin && deltagare() ? 'true' : 'false' ?>, vapid: <?= json_encode($admin || $hem || !function_exists('vapid_publik') ? '' : vapid_publik()) ?>};<?php
    if (!empty($_SESSION['ny_nyckel'])) {
        echo 'try{localStorage.setItem("vt_nyckel",' . json_encode($_SESSION['ny_nyckel']) . ')}catch(e){}';
        unset($_SESSION['ny_nyckel']);
    } ?></script>
<script src="<?= url('/assets/' . ($admin ? 'admin' : 'app') . '.js?v=' . $v) ?>" defer></script>
</head>
<body class="<?= $admin ? 'admin' : 'deltagare' ?>">
<?php if (konfig('testlage')): ?>
<div class="testlage">Testläge – betalning är avstängd och resultat räknas inte på riktigt.</div>
<?php endif; ?>
<header class="topp">
  <div class="sokvag">
    <a class="logga hemlogga" href="<?= h(rtrim(konfig('bas_url'), '/') . '/') ?>" aria-label="Veckotipset – alla tips"><img class="hemikon" src="<?= url('/assets/ikon-192.png?v=' . $v) ?>" alt=""><span class="hemnamn">Veckotipset</span></a>
    <?php if (!$hem): ?><span class="sokvag-snedstreck" aria-hidden="true">/</span>
    <a class="logga" href="<?= url($admin ? '/admin' : '/') ?>"><?php if (($lu = logga_url($s)) !== ''): ?><img class="loggabild" src="<?= h($lu) ?>" alt=""><?php endif; ?><?= h($s['namn']) ?><?= $admin ? ' · admin' : '' ?></a><?php endif; ?>
  </div>
  <?php if ($admin && !empty($_SESSION['admin_id'])): $huvud = empty($GLOBALS['vt_lokal_admin']); ?>
    <nav class="adminmeny">
      <?php if ($huvud): ?><a href="<?= url('/admin/tips') ?>">Stad/Klubb att administrera</a><?php endif; ?>
      <a href="<?= url('/admin') ?>">Översikt</a>
      <?php if ($huvud): ?><a href="<?= url('/admin/fragor') ?>">Frågor</a><?php else: ?><a href="<?= url('/admin/granska') ?>">Lokal fråga</a><?php endif; ?>
      <a href="<?= url('/admin/lappar') ?>">Lappar</a>
      <a href="<?= url('/admin/quiz') ?>">Quiz</a>
      <a href="<?= url('/admin/svar') ?>">Svar</a>
      <a href="<?= url('/admin/karta') ?>">Karta</a>
      <a href="<?= url('/admin/resultat') ?>">Resultat</a>
      <a href="<?= url('/admin/deltagare') ?>">Deltagare</a>
      <a href="<?= url('/admin/betalningar') ?>">Betalningar</a>
      <a href="<?= url('/admin/bilder') ?>">Bilder</a>
      <a href="<?= url('/admin/forslag') ?>">Handlare</a>
      <a href="<?= url('/admin/andamal') ?>">Ändamål</a>
      <a href="<?= url('/admin/installningar') ?>">Inställningar</a>
      <a href="<?= url('/admin/logga-ut') ?>">Logga ut</a>
    </nav>
  <?php elseif (!$admin && deltagare()): ?>
    <a class="mina" href="<?= url('/mina-sidor') ?>">Mina sidor</a>
  <?php endif; ?>
</header>
<main class="<?= h($val['klass'] ?? '') ?>">
<?php if ($f = flash()): ?><p class="flash"><?= h($f) ?></p><?php endif;
}

function sida_slut(): void
{
    $hem = !empty($GLOBALS['vt_hem']);
    ?>
</main>
<footer class="fot">
  <?= $hem ? '' : sociala_lankar() ?>
  <?php if (!$hem): ?><a href="<?= url('/resultat') ?>">Resultat</a> ·
  <a href="<?= url('/donationer') ?>">Donationer</a> ·<?php endif; ?>
  <a href="<?= url('/villkor') ?>">Villkor och integritet</a> ·
  <span><?= $hem || slinga()['arrangor'] === '' ? h(konfig('organisation')) : 'Arrangör: ' . h(slinga()['arrangor']) ?></span>
</footer>
</body>
</html>
<?php
}

/** Slingans sidor i sociala medier (Inställningar i admin). Tom sträng om inga adresser finns. */
function sociala_lankar(string $rubrik = ''): string
{
    $id = (int)slinga()['id'];
    $ikoner = [
        'Facebook' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="12" fill="#1877f2"/><path fill="#fff" d="M13.4 19.5v-6.6h2.2l.3-2.6h-2.5V8.7c0-.7.2-1.3 1.3-1.3h1.3V5.1c-.2 0-1-.1-2-.1-2 0-3.3 1.2-3.3 3.4v1.9H8.5v2.6h2.2v6.6z"/></svg>',
        'Instagram' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect width="24" height="24" rx="6" fill="#d62976"/><rect x="5" y="5" width="14" height="14" rx="4" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="12" cy="12" r="3.3" fill="none" stroke="#fff" stroke-width="1.8"/><circle cx="16.2" cy="7.8" r="1.1" fill="#fff"/></svg>',
    ];
    $lankar = '';
    foreach ($ikoner as $namn => $svg) {
        $adress = installning(strtolower($namn) . '_' . $id);
        if ($adress !== '') {
            $lankar .= '<a href="' . h($adress) . '" target="_blank" rel="noopener">' . $svg . '<span>' . $namn . '</span></a>';
        }
    }
    if ($lankar === '') {
        return '';
    }
    return '<div class="sociala">' . ($rubrik !== '' ? '<p>' . h($rubrik) . '</p>' : '') . '<div class="sociala-lankar">' . $lankar . '</div></div>';
}

function felsida(int $kod, string $rubrik, string $text): never
{
    http_response_code($kod);
    sida_start($rubrik);
    echo '<section class="kort"><h1>' . h($rubrik) . '</h1><p>' . $text . '</p></section>';
    sida_slut();
    exit;
}

/** Visar en fråga (text, bild, Spotify, karta, alternativ). $svarbar=false på resultatsidan. */
function visa_fraga(array $f, bool $svarbar, ?string $valt = null): void
{
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    if ($f['bild']) {
        // Frågans bild högst upp
        echo '<figure class="bild topbild"><img src="' . h(media_url((int)$f['runda_id'], $f['bild'])) . '" alt="">'
            . ($f['bildlicens'] ? '<figcaption>' . h($f['bildlicens']) . '</figcaption>' : '') . '</figure>';
    }
    if (!empty($f['intro'])) {
        echo '<p class="intro">' . nl2br(h($f['intro'])) . '</p>';
    }
    if ($f['spotify'] && preg_match('~track/([A-Za-z0-9]+)~', $f['spotify'], $m)) {
        echo '<iframe class="spotify" src="https://open.spotify.com/embed/track/' . h($m[1])
            . '?utm_source=generator" height="152" frameborder="0" allow="autoplay; clipboard-write; encrypted-media; picture-in-picture" loading="lazy"></iframe>';
    }
    echo '<h2 class="fragetext">' . nl2br(h($f['fraga'])) . '</h2>';
    if (!$svarbar) {
        return;
    }
    $st = $f['svarstyp'];
    if ($st === 'GeoPunkt' || $st === 'GeoOmråde') {
        echo '<div class="kartram"><div id="karta" class="karta" data-start="' . h($f['kartstart'] ?: 'Sverige') . '"></div>'
            . '<svg class="kartnal" viewBox="0 0 32 44" aria-hidden="true"><path d="M16 0C7.2 0 0 7 0 15.7 0 27.5 16 44 16 44s16-16.5 16-28.3C32 7 24.8 0 16 0z" fill="#d32f2f" stroke="#fff" stroke-width="2"/><circle cx="16" cy="15.5" r="5.5" fill="#fff"/></svg></div>'
            . '<p class="hjalp">Dra kartan så att nålen pekar dit du tror. Zooma med två fingrar.</p>'
            . '<button class="knapp stor" data-geo-svar disabled>Svara här</button>';
        return;
    }
    if ($st === 'JaNej') {
        $alt = ['Ja' => 'Ja', 'Nej' => 'Nej'];
    }
    echo '<div class="alternativ">';
    foreach ($alt as $k => $text) {
        $bild = $st === 'Bildval' ? '<img src="' . h(media_url((int)$f['runda_id'], (string)$text)) . '" alt="">' : h($text);
        $etikett = $st === 'JaNej' ? '' : '<span class="tecken">' . h($k) . '</span>';
        echo '<button class="alt' . ($valt === (string)$k ? ' valt' : '') . '" data-svar="' . h($k) . '">' . $etikett . '<span class="text">' . $bild . '</span></button>';
    }
    echo '</div>';
}

function ratt_svar_text(array $f): string
{
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    return match ($f['svarstyp']) {
        '1X2', 'Musik', 'Flerval' => $f['ratt'] . ': ' . ($alt[$f['ratt']] ?? ''), // 1X2 finns bara kvar i gamla rundor
        'Bildval' => $f['ratt'],
        'GeoPunkt' => ($f['ratt'] ?: 'Platsen') . ' (godkänt inom ' . rtrim(rtrim((string)$f['grans_km'], '0'), '.') . ' km)',
        'GeoOmråde' => landnamn($f['ratt']) ?: ($f['ratt'] . ' (inom ' . rtrim(rtrim((string)$f['grans_km'], '0'), '.') . ' km)'),
        default => (string)$f['ratt'],
    };
}

function landnamn(string $kod): string
{
    static $namn = ['SE' => 'Sverige', 'NO' => 'Norge', 'DK' => 'Danmark', 'FI' => 'Finland', 'IS' => 'Island', 'DE' => 'Tyskland',
        'FR' => 'Frankrike', 'IT' => 'Italien', 'ES' => 'Spanien', 'PT' => 'Portugal', 'GB' => 'Storbritannien', 'IE' => 'Irland',
        'NL' => 'Nederländerna', 'BE' => 'Belgien', 'PL' => 'Polen', 'AT' => 'Österrike', 'CH' => 'Schweiz', 'GR' => 'Grekland',
        'EG' => 'Egypten', 'KH' => 'Kambodja', 'US' => 'USA', 'CA' => 'Kanada', 'MX' => 'Mexiko', 'BR' => 'Brasilien',
        'AR' => 'Argentina', 'CN' => 'Kina', 'JP' => 'Japan', 'IN' => 'Indien', 'AU' => 'Australien', 'NZ' => 'Nya Zeeland',
        'ZA' => 'Sydafrika', 'RU' => 'Ryssland', 'TR' => 'Turkiet', 'EE' => 'Estland', 'LV' => 'Lettland', 'LT' => 'Litauen',
        'CZ' => 'Tjeckien', 'HU' => 'Ungern', 'HR' => 'Kroatien', 'TH' => 'Thailand', 'PE' => 'Peru', 'KE' => 'Kenya', 'MA' => 'Marocko'];
    return preg_match('/^[A-Z]{2}$/', $kod) ? ($namn[$kod] ?? $GLOBALS['vt_landnamn'][$kod] ?? (installning('landnamn:' . $kod) ?: $kod)) : '';
}
