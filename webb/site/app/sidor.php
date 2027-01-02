<?php
declare(strict_types=1);

// ================================================================== startsida
function sida_start_hem(): void
{
    $s = slinga();
    $runda = aktuell_runda();
    $d = deltagare();
    sida_start('Tipspromenad');
    $lu = logga_url($s);
    echo '<section class="kort hero">' . ($lu !== '' ? '<img class="presentationslogga" src="' . h($lu) . '" alt="">' : '') . '<h1>' . h($s['namn']) . '</h1>'
        . '<p>En tipspromenad med 13 lappar längs slingan' . (trim((string)($s['langd'] ?? '')) !== '' ? ', ca ' . h(trim($s['langd'])) : '') . '. Skanna en lapp med mobilkameran, svara på frågan och gå vidare. '
        . 'Nya frågor varje lördag – rätt svar och vinnare på fredagskvällen.</p>' . testinfo($s);
    if ($runda) {
        echo '<p class="status oppen">Veckans runda är öppen till ' . RUNDA_STANGER_TEXT . '.</p>';
        if ($d && ($reg = registrering((int)$d['id'], (int)$runda['id']))) {
            $svarade = array_map('intval', array_column(rader('SELECT lapp_nr FROM svar WHERE registrering_id = ?', [$reg['id']]), 'lapp_nr'));
            $antal = count(valda_fragor((int)$runda['id'], $reg['grupp'])) ?: 13;
            $n = count($svarade);
            $kvar = array_values(array_diff(range(1, $antal), $svarade));
            echo '<p data-kvar="' . (upplast($reg) ? count($kvar) : 0) . '">Du har svarat på <strong>' . $n . ' av ' . $antal . '</strong> frågor den här veckan.'
                . ($kvar && $n > 0 ? ' Kvar: lapp ' . h(implode(', ', $kvar)) . '.' : '') . '</p>'
                . (upplast($reg) ? klar_med_rundan_knapp($n, $kvar) : '');
            if (!$kvar) {
                echo '<p class="status oppen">Du har svarat på alla frågor – snyggt!</p><p><a class="knapp sekundar" href="' . url('/avslut') . '">Till avslutningen</a></p>';
            }
        } else {
            echo '<p>Gå till valfri lapp på slingan och skanna den för att börja. Vuxna betalar ' . (int)$s['pris_vuxen'] . ' kr, barn är gratis.</p>';
        }
    } elseif (!runda_oppen(rundans_lordag())) {
        echo '<p class="status">Veckans runda är stängd. Resultatet publiceras under kvällen och nästa runda öppnar '
            . h(veckodag_text(nasta_lordag())) . ' kl. 00.00.</p>';
    } else {
        echo '<p class="status">Veckans frågor är inte klara än. Titta in snart igen!</p>';
    }
    // Skannern finns alltid (2026-12-18): en lapp på slingan eller QR-koden till ett quiz. Den som skannar i appen
    // stannar i appen och känns igen. Har man svarat på alla lappar blir knappen sekundär (quiz går fortfarande).
    echo skanna_knapp(isset($kvar) && !$kvar);
    echo '<p><a class="knapp sekundar" href="' . url('/resultat') . '">Senaste resultatet</a>'
        . (lappar_med_position((int)$s['id']) ? ' <a class="knapp sekundar" href="' . url('/karta') . '">Karta över lapparna</a>' : '') . '</p>';
    if (!$d) {
        echo '<p class="hjalp">Redan registrerad? <a href="' . url('/logga-in') . '">Logga in</a> med din e-post.</p>';
    }
    echo '</section>' . installera_kort() . notis_kort();
    if ((int)varde('SELECT COUNT(*) FROM slingor WHERE aktiv = 1') > 1) {
        echo '<p class="hjalp mitten"><a href="' . h(rtrim(konfig('bas_url'), '/') . '/') . '">Alla tipspromenader</a></p>';
    }
    sida_slut();
}

/** Tipsets lappar som har en position (för kartan). */
function lappar_med_position(int $slinga_id): array
{
    return rader('SELECT nr, lat, lon FROM lappar WHERE slinga_id = ? AND aktiv = 1 AND lat IS NOT NULL ORDER BY nr', [$slinga_id]);
}

/** Vägen mellan lapparna som [[lat, lon], …], spårad när lapparna sattes upp. Tom om den inte finns. */
function slingans_spar(int $slinga_id): array
{
    return json_decode((string)varde('SELECT punkter FROM slinga_spar WHERE slinga_id = ?', [$slinga_id]), true) ?: [];
}

/** Lapparnas platser för kartan efter ett svar (app.js ritar den). $har = lappen man står vid. Tom om platserna inte är utsatta. */
function lappkartdata(int $har): string
{
    $lappar = array_map(fn($l) => ['nr' => (int)$l['nr'], 'lat' => (float)$l['lat'], 'lon' => (float)$l['lon']], lappar_med_position((int)slinga()['id']));
    return $lappar ? '<div hidden id="lappkartdata" data-har="' . $har . '" data-lappar="' . h(json_encode($lappar))
        . '" data-spar="' . h(json_encode(slingans_spar((int)slinga()['id']))) . '"></div>' : '';
}

/** Kartan över tipsets lappar (2026-12-19): var lapparna sitter, rundans längd, egen position och – för inloggade – vilka lappar man svarat på. */
function sida_karta(): void
{
    $s = slinga();
    $lappar = lappar_med_position((int)$s['id']);
    $svarade = [];
    if (($d = deltagare()) && ($runda = aktuell_runda()) && ($reg = registrering((int)$d['id'], (int)$runda['id']))) {
        $svarade = array_map('intval', array_column(rader('SELECT lapp_nr FROM svar WHERE registrering_id = ?', [$reg['id']]), 'lapp_nr'));
    }
    $data = array_map(fn($l) => ['nr' => (int)$l['nr'], 'lat' => (float)$l['lat'], 'lon' => (float)$l['lon'], 'svarad' => in_array((int)$l['nr'], $svarade, true)], $lappar);
    $langd = trim((string)($s['langd'] ?? ''));
    sida_start('Karta över lapparna', ['karta' => true]);
    echo '<section class="kort"><h1>Karta över lapparna</h1>'
        . '<p>' . h($s['namn']) . ' · ' . (int)varde('SELECT COUNT(*) FROM lappar WHERE slinga_id = ? AND aktiv = 1', [$s['id']]) . ' lappar'
        . ($langd !== '' ? ' · ca ' . h($langd) : '') . '</p>';
    if ($data) {
        echo '<div id="deltagarkarta" class="karta stor" data-lappar="' . h(json_encode($data))
            . '" data-spar="' . h(json_encode(slingans_spar((int)$s['id']))) . '"></div>'
            . '<p class="hjalp">Tryck på 📍 för att se var du är.' . ($svarade ? ' Gröna lappar har du redan svarat på den här veckan.' : '') . '</p>'
            . '<p class="hjalp" id="deltagarkarta-status" aria-live="polite"></p>';
    } else {
        echo '<p class="status">Lapparnas platser är inte utsatta på kartan än.</p>';
    }
    echo '<p><a class="knapp sekundar" href="' . url('/') . '">Tillbaka</a></p></section>';
    sida_slut();
}

/** Knappen som öppnar appens QR-skanner (lappar och quiz). */
function skanna_knapp(bool $sekundar = false): string
{
    return '<div class="skannadel"><button class="knapp stor' . ($sekundar ? ' sekundar' : '') . '" data-skanna>'
        . '<span class="skannaikon" aria-hidden="true"></span>Skanna QR-kod</button>'
        . '<p class="hjalp mitten">På en lapp längs slingan eller på affischen till ett quiz.</p></div>';
}

/**
 * Huvudadressen och appens startsida: Veckotipsets egen design (2026-12-18). Kartan med alla startplatser är huvudvalet;
 * listan under den visar bara tips utan startplats, och hela listan om kartan inte går att ladda (app.js döljer resten).
 * Tipsets egen design kommer först när man skannat en QR-kod eller valt ett tips.
 */
function sida_alla_tips(): void
{
    $GLOBALS['vt_hem'] = true;
    $tips = rader('SELECT slug, namn, ort, lat, lng, logga, farg FROM slingor WHERE aktiv = 1 ORDER BY namn');
    sida_start('Alla tipspromenader', ['karta' => true]);
    $punkter = [];
    $senast = null;
    foreach ($tips as $t) {
        if ($t['lat'] !== null && $t['lng'] !== null) {
            $punkter[] = ['namn' => $t['namn'], 'ort' => $t['ort'], 'lat' => (float)$t['lat'], 'lng' => (float)$t['lng'], 'url' => tips_url($t),
                'logga' => logga_url($t), 'farg' => app_farg($t), 'senast' => $t['slug'] === ($_COOKIE['vt_tips'] ?? '')];
        }
        if ($t['slug'] === ($_COOKIE['vt_tips'] ?? '')) {
            $senast = $t;
        }
    }
    echo '<section class="kort hero"><h1>Veckotipset</h1>'
        . '<p>Tipspromenader och quiz med nya frågor. Skanna QR-koden på en lapp eller en quizaffisch, '
        . ($punkter ? 'eller tryck på en startplats på kartan.' : 'eller välj din stad eller förening nedan.') . '</p>'
        . ($tips ? skanna_knapp() : '')
        . ($senast ? '<p><a class="knapp sekundar fortsatt" href="' . h(tips_url($senast)) . '">Fortsätt i ' . h($senast['namn']) . '</a></p>' : '')
        . '</section>';
    if ($punkter) {
        echo '<section class="kort kartkort"><h2>Startplatser</h2>'
            . '<div class="tipskarta stor" data-tipskarta="' . h(json_encode($punkter, JSON_UNESCAPED_UNICODE)) . '"></div>'
            . '<p class="knapprad"><button class="knapp sekundar liten" type="button" data-narmast hidden>Visa var jag är</button></p></section>';
    }
    $ovriga = count($tips) - count($punkter);
    echo '<section class="kort" data-tipslistkort' . ($punkter && !$ovriga ? ' data-bara-reserv' : '') . '>'
        . '<h2>' . ($punkter ? 'Fler tipspromenader' : 'Välj stad eller förening') . '</h2><ul class="tipslista">';
    foreach ($tips as $t) {
        $lu = logga_url($t);
        $plats = $t['lat'] !== null && $t['lng'] !== null;
        echo '<li' . ($plats ? ' data-pa-kartan' : '') . '><a href="' . h(tips_url($t)) . '">' . ($lu !== '' ? '<img class="tipslogga" src="' . h($lu) . '" alt="">' : '')
            . '<strong>' . h($t['namn']) . '</strong>' . ($t['ort'] ? '<span>' . h($t['ort']) . '</span>' : '') . '</a></li>';
    }
    echo '</ul>' . ($tips ? '' : '<p>Inga tipspromenader är igång just nu.</p>') . '</section>' . installera_kort();
    sida_slut();
}

// ================================================================== lappen
function sida_lapp(string $kod): void
{
    $lapp = rad('SELECT * FROM lappar WHERE kod = ? AND aktiv = 1 AND slinga_id = ?', [$kod, slinga()['id']]);
    if (!$lapp) {
        felsida(404, 'Okänd lapp', 'Den här QR-koden känns inte igen. Den kan ha bytts ut – skanna en annan lapp på slingan.');
    }
    sessionsstart();
    $_SESSION['senaste_lapp'] = $kod;
    unset($_SESSION['efter_inlogg']); // en lapp efter ett quiz: inloggningen ska tillbaka till lappen

    $runda = aktuell_runda();
    if (!$runda) {
        $rubrik = 'Rundan är stängd';
        $text = !runda_oppen(rundans_lordag())
            ? 'Rundan stängde ' . RUNDA_STANGER_TEXT . '. <a href="' . url('/resultat') . '">Se resultatet</a> när det har publicerats. Nästa runda öppnar ' . h(veckodag_text(nasta_lordag())) . ' kl. 00.00.'
            : 'Veckans frågor är inte klara än. Försök igen om en stund.';
        felsida(200, $rubrik, $text);
    }
    $d = deltagare();
    if (!$d) {
        till('/registrera?lapp=' . rawurlencode($kod));
    }
    $reg = registrering((int)$d['id'], (int)$runda['id']);
    if (!$reg) {
        till('/registrera?lapp=' . rawurlencode($kod));
    }
    if (!upplast($reg)) {
        till('/betala?lapp=' . rawurlencode($kod));
    }
    stang_utgangna($reg);

    $besvarade = rader('SELECT lapp_nr FROM svar WHERE registrering_id = ? ORDER BY tid, id', [$reg['id']]);
    $nr_lista = array_map('intval', array_column($besvarade, 'lapp_nr'));
    $antal = count(valda_fragor((int)$runda['id'], $reg['grupp']));

    // Svarar på en överhoppad lapp: lappen var borta, eller (missad=1) deltagaren gick förbi den
    $saknad = isset($_GET['saknad']) ? (int)$_GET['saknad'] : 0;
    $missad = $saknad && !empty($_GET['missad']);
    $visa_nr = $saknad ?: (int)$lapp['nr'];

    // Barn som svarar på samma telefon: barnfrågan visas efter den vuxnes svar
    $barn = medfoljande_barn($d, (int)$runda['id']);
    $barn_svarat = !$barn || (bool)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ? AND lapp_nr = ?', [$barn['reg']['id'], $visa_nr]);
    $vuxen_svarat = in_array($visa_nr, $nr_lista, true);

    if ($vuxen_svarat && $barn_svarat) {
        $kvar = $antal - count($nr_lista);
        $tid_slut = (bool)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ? AND lapp_nr = ? AND FIND_IN_SET(\'tid_slut\', flaggor)', [$reg['id'], $visa_nr]);
        sida_start('Redan besvarad', ['nocache' => true]);
        echo '<section class="kort"><h1>Lapp ' . $visa_nr . '</h1><p>'
            . ($tid_slut ? 'Tiden tog slut på den här frågan, så den räknas som besvarad.' : ($barn ? 'Ni har redan svarat här.' : 'Du har redan svarat här.')) . '</p>';
        if ($kvar > 0) {
            $ej = array_values(array_diff(range(1, $antal), $nr_lista));
            $nasta = nasta_lapp($nr_lista, $antal, (int)$lapp['nr']);
            $kartdata = lappkartdata((int)$lapp['nr']);
            echo '<p>' . ($nasta ? '<strong>Nästa: lapp ' . $nasta . '.</strong> ' : '') . 'Du har <strong>' . $kvar . '</strong> ' . ($kvar === 1 ? 'fråga' : 'frågor') . ' kvar: lapp '
                . h(implode(', ', $ej)) . '.</p>'
                . ($kartdata !== '' ? $kartdata . '<div class="karta nastakarta" data-nastakarta="' . h(json_encode(['kvar' => $ej, 'gula' => $nasta ? [$nasta] : []])) . '"></div>'
                    . '<p class="hjalp" data-kartstatus aria-live="polite"></p>' : '')
                . '<button class="knapp stor" data-skanna>Skanna nästa QR-kod</button>' . klar_med_rundan_knapp(count($nr_lista), $ej);
        } else {
            echo '<p><a class="knapp stor" href="' . url('/avslut') . '">Till avslutningen</a></p>';
        }
        echo '</section>';
        sida_slut();
        return;
    }

    // Har deltagaren hoppat över en lapp?
    if (!$vuxen_svarat && !$saknad && empty($_GET['visa'])) {
        $hoppad = hoppad_lapp($nr_lista, (int)$lapp['nr'], $antal);
        if ($hoppad !== null) {
            sida_start('Saknades lappen?', ['nocache' => true]);
            echo '<section class="kort"><h1>Saknades lapp ' . $hoppad . '?</h1>'
                . '<p>Det verkar som att du hoppade över lapp ' . $hoppad . '. Vad hände?</p>'
                . '<p><a class="knapp stor" href="' . url('/p/' . rawurlencode($kod) . '?saknad=' . $hoppad . '&missad=1') . '">Jag missade nog lappen</a></p>'
                . '<p><a class="knapp stor" href="' . url('/p/' . rawurlencode($kod) . '?saknad=' . $hoppad) . '">Ja, frågelappen var borta</a></p>'
                . '<p><a class="knapp sekundar" href="' . url('/p/' . rawurlencode($kod) . '?nej=1') . '">Nej, jag går tillbaka</a></p>';
            if (!empty($_GET['nej'])) {
                echo '<p class="hjalp">Gå tillbaka till lapp ' . $hoppad . ' och skanna den. Vill du ändå svara på lapp '
                    . (int)$lapp['nr'] . ' nu? <a href="' . url('/p/' . rawurlencode($kod) . '?visa=1') . '">Visa frågan för lapp ' . (int)$lapp['nr'] . '</a>.</p>';
            }
            echo '</section>';
            sida_slut();
            return;
        }
    }

    $hamta = function (string $grupp) use ($runda, $visa_nr): array {
        $f = rad('SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ?', [$runda['id'], $grupp, $visa_nr]);
        if (!$f) {
            felsida(500, 'Frågan saknas', 'Det finns ingen fråga för lapp ' . $visa_nr . ' den här veckan. Säg gärna till arrangören.');
        }
        return $f;
    };
    $f = $vuxen_svarat ? null : $hamta($reg['grupp']);
    $bf = $barn_svarat ? null : $hamta('Barn');
    $geo = ($f && str_starts_with($f['svarstyp'], 'Geo')) || ($bf && str_starts_with($bf['svarstyp'], 'Geo'));
    // Kartan till nästa lapp hämtar kartbiblioteket i bakgrunden (app.js), så att frågan inte väntar på det
    sida_start('Lapp ' . $visa_nr, ['nocache' => true, 'karta' => $geo, 'klass' => 'fragesida']);
    echo lappkartdata((int)$lapp['nr']);
    $ram = ['kod' => $kod, 'saknad' => $saknad, 'missad' => $missad, 'skannad' => (int)$lapp['nr'], 'antal' => $antal];
    if ($f) {
        fraga_sektion($f, $reg, $ram);
    }
    if ($bf) {
        // Barnfrågan laddas i bakgrunden medan den vuxne svarar och visas när den vuxnes svar är skickat
        fraga_sektion($bf, $barn['reg'], $ram + ['barn' => $barn, 'vantar' => (bool)$f]);
    }
    sida_slut();
}

/** Genitiv av ett förnamn: Ellen → Ellens, Lukas → Lukas. */
/** Kort presentation av tipset (registreringen och avslutningen). */
function presentation(): string
{
    $text = trim((string)(slinga()['presentation'] ?? '')) ?: standard_presentation();
    $lu = logga_url(slinga());
    return '<div class="presentation">' . ($lu !== '' ? '<img class="presentationslogga" src="' . h($lu) . '" alt="' . h(slinga()['namn']) . '">' : '')
        . '<p>' . nl2br(h($text)) . '</p></div>';
}

/** Presentationen när tipset inte har skrivit en egen. */
function standard_presentation(): string
{
    return 'En tipspromenad med nya frågor varje vecka. Priserna köper vi alltid till ordinarie pris hos lokala handlare, '
        . 'så att pengarna stannar i byn. Överskottet går till välgörande verksamhet, till exempel en idrottsklubb, '
        . 'en fritidsgård eller någon annan satsning för ungdomar. (kom gärna med tips)';
}

/** Tipsets handlare som ska visas för deltagarna. */
function handlare_html(): string
{
    $lista = rader('SELECT * FROM handlare WHERE slinga_id = ? AND synlig = 1 ORDER BY namn', [slinga()['id']]);
    if (!$lista) {
        return '';
    }
    $ut = '<h2>Priserna köps hos</h2><ul class="handlarlista">';
    foreach ($lista as $x) {
        $namn = h($x['namn']);
        $ut .= '<li>' . ($x['lank'] !== '' ? '<a href="' . h($x['lank']) . '" target="_blank" rel="noopener">' . $namn . '</a>' : $namn)
            . ($x['ort'] !== '' ? ' <span class="hjalp">' . h($x['ort']) . '</span>' : '') . '</li>';
    }
    return $ut . '</ul><p class="hjalp">Vi köper alltid priserna till ordinarie pris, för att stötta våra lokala handlare.</p>';
}

function genitiv(string $namn): string
{
    $n = fornamn($namn);
    return preg_match('/[sxz]$/iu', $n) ? $n : $n . 's';
}

/**
 * En fråga på frågesidan. $ram: kod, saknad, skannad, antal, och för ett barn på den vuxnes telefon 'barn'
 * (deltagaren) och 'vantar' (visas först efter den vuxnes svar). 'ikapp' = missade frågor efter rundan: deltagarens egna, eller barnets.
 */
function fraga_sektion(array $f, array $reg, array $ram): void
{
    $barn = $ram['barn'] ?? null;
    $ikapp = !empty($ram['ikapp']);
    $grans = tidsgrans($f, $reg['grupp']);
    $visning = rad('SELECT * FROM visningar WHERE registrering_id = ? AND fraga_id = ?', [$reg['id'], $f['id']]);
    $vantar = !empty($ram['vantar']);
    echo '<section class="' . ($vantar ? 'fraga vantar' : 'kort fraga') . '" data-lappfraga data-fraga="' . (int)$f['id'] . '" data-kod="' . h($ram['kod'])
        . '" data-saknad="' . (int)$ram['saknad'] . '"' . (!empty($ram['missad']) ? ' data-missad' : '') . ' data-skannad="' . (int)$ram['skannad'] . '" data-antal="' . (int)$ram['antal'] . '"'
        . ($reg['grupp'] === 'Barn' ? ' data-barn' : '')
        . ($barn ? ' data-medfoljande data-tur="' . h(genitiv($barn['namn'])) . '"' : '')
        . ($ikapp ? ' data-ikapp' : '') . '>';
    if ($barn) {
        echo '<h2 class="barntur">Nu är det ' . h(genitiv($barn['namn'])) . ' tur!</h2>';
        echo '<p class="lappnr">' . ($ikapp ? 'Missad fråga · lapp ' . (int)$f['nr'] : 'Lapp ' . (int)$f['nr'] . ' av ' . (int)$ram['antal'])
            . ' · Barnfråga för ' . h(fornamn($barn['namn'])) . '</p>';
    } else {
        echo '<p class="lappnr">' . ($ikapp ? 'Missad fråga · lapp ' . (int)$f['nr'] : 'Lapp ' . (int)$f['nr'] . ' av ' . (int)$ram['antal']) . ($ram['saknad'] ? (!empty($ram['missad']) ? ' · missad lapp' : ' · lappen saknades') : '') . ' · '
            . h($reg['grupp'] === 'Barn' ? 'Barnfråga' : 'Vuxenfråga') . '</p>';
    }
    if ($f['veckans'] && in_array($f['kategori'], ['Sport', 'Geografi', 'Musik', 'Lokal'], true)) {
        echo '<p class="etikett">Veckans ' . h(mb_strtolower($f['kategori'])) . 'fråga</p>';
    }
    fraga_ram($f, $grans, (bool)$visning);
    if ($reg['grupp'] !== 'Barn' && !$ikapp) { // missade frågor besvaras inte vid lappen, så positionen behövs inte
        echo '<p class="gps" data-gps>Hämtar din position …</p>';
    }
    echo '<div class="kvitto" hidden></div>';
    echo '</section>';
}

/**
 * Frågesidans skal: media (bild, Spotify, karta, bildalternativ) laddas i bakgrunden medan själva frågan och
 * alternativen hämtas från /api/visa först när deltagaren trycker "Visa frågan".
 */
function fraga_ram(array $f, ?int $grans, bool $redan_visad): void
{
    $st = $f['svarstyp'];
    $tidtext = $grans === null ? 'Det finns ingen tidsgräns – ta den tid du behöver.'
        : 'Du har <strong>' . $grans . ' sekunder</strong> på dig när frågan visas. Klockan startar när du trycker på knappen.';
    // Kort förberedelse före klicket: ljud på för musikfrågan, hur kartan fungerar för geografifrågan
    $forbered = match ($st) {
        'Musik' => '<p class="forbered">🔊 <strong>Musikfråga – sätt på ljudet!</strong> Spela låten när frågan visas.</p>',
        'GeoPunkt', 'GeoOmråde' => '<p class="forbered">🗺️ <strong>Kartfråga:</strong> dra kartan så att nålen i mitten pekar på rätt plats och tryck <em>Svara här</em>.</p>',
        default => '',
    };
    echo '<div class="startruta" data-startruta>'
        . ($redan_visad ? '<p class="varning">Du har redan öppnat den här frågan. Tiden fortsätter att räknas från första gången.</p>' : '')
        . $forbered
        . '<p>' . $tidtext . '</p>'
        . '<button class="knapp stor" data-visa disabled>Laddar frågan …</button>'
        . '<p class="hjalp" data-laddstatus></p></div>';

    // Lagt utanför skärmen (inte dolt) så att Spotify och kartan hinner ladda innan frågan visas
    echo '<div class="fragedel forladdar" data-fragedel aria-hidden="true">';
    // Frågans bild högst upp (Martin 2026-12-15), sedan nedräkningen, introt och frågan
    if ($f['bild']) {
        echo '<figure class="bild topbild"><img data-ladda onload="this.dataset.klar=1" onerror="this.dataset.klar=\'fel\'" src="' . h(media_url((int)$f['runda_id'], $f['bild'])) . '" alt="">'
            . ($f['bildlicens'] ? '<figcaption>' . h($f['bildlicens']) . '</figcaption>' : '') . '</figure>';
    }
    if ($grans !== null) {
        echo '<div class="nedrakning" data-nedrakning><div class="stapel"><span></span></div><strong data-sek>' . $grans . '</strong></div>';
    }
    echo '<p class="intro" data-intro hidden></p>';
    if ($f['spotify'] && preg_match('~track/([A-Za-z0-9]+)~', $f['spotify'], $m)) {
        echo '<iframe class="spotify" data-ladda onload="this.dataset.klar=1" src="https://open.spotify.com/embed/track/' . h($m[1])
            . '?utm_source=generator" height="152" frameborder="0" allow="autoplay; clipboard-write; encrypted-media; picture-in-picture"></iframe>';
    }
    echo '<h2 class="fragetext" data-fragetext></h2>';
    if ($st === 'GeoPunkt' || $st === 'GeoOmråde') {
        echo '<div class="kartram"><div id="karta" class="karta" data-ladda data-start="' . h($f['kartstart'] ?: 'Sverige') . '"></div>'
            . '<svg class="kartnal" viewBox="0 0 32 44" aria-hidden="true"><path d="M16 0C7.2 0 0 7 0 15.7 0 27.5 16 44 16 44s16-16.5 16-28.3C32 7 24.8 0 16 0z" fill="#d32f2f" stroke="#fff" stroke-width="2"/><circle cx="16" cy="15.5" r="5.5" fill="#fff"/></svg></div>'
            . '<p class="hjalp">Dra kartan så att nålen pekar dit du tror. Zooma med två fingrar.</p>'
            . '<button class="knapp stor" data-geo-svar disabled>Svara här</button>';
    } elseif ($st === 'Tal') {
        echo '<form class="formular" data-talform><label class="falt"><span>Ditt svar (ett tal)</span>'
            . '<input name="tal" inputmode="decimal" autocomplete="off" required></label>'
            . '<button class="knapp stor">Skicka svaret</button></form>';
    } else {
        echo '<div class="alternativ" data-alternativ></div>';
        if ($st === 'Bildval') {
            // Bildalternativen förladdas men visas först med frågan
            foreach (json_decode($f['alt'] ?? '', true) ?: [] as $b) {
                echo '<img class="forladdbild" data-ladda onload="this.dataset.klar=1" onerror="this.dataset.klar=\'fel\'" src="' . h(media_url((int)$f['runda_id'], (string)$b)) . '" alt="" hidden>';
            }
        }
        echo '<div class="skicka" hidden><button class="knapp stor" data-skicka>Skicka svar</button><p class="hjalp">Ett skickat svar går inte att ändra.</p></div>';
    }
    echo '</div>';
}

/** Frågetext och alternativ som skickas när deltagaren trycker "Visa frågan". */
function fraga_innehall(array $f): array
{
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    if ($f['svarstyp'] === 'JaNej') {
        $alt = ['Ja' => 'Ja', 'Nej' => 'Nej'];
    }
    $lista = [];
    if (!in_array($f['svarstyp'], ['GeoPunkt', 'GeoOmråde', 'Tal'], true)) {
        foreach ($alt as $k => $text) {
            $lista[] = $f['svarstyp'] === 'Bildval'
                ? ['k' => (string)$k, 'bild' => media_url((int)$f['runda_id'], (string)$text)]
                : ['k' => (string)$k, 'text' => (string)$text];
        }
    }
    return ['svarstyp' => $f['svarstyp'], 'intro' => (string)($f['intro'] ?? ''), 'fraga' => (string)$f['fraga'], 'alt' => $lista];
}

/**
 * Gemensam kontroll för /api/visa och /api/svar. Returnerar [deltagare, registrering, fråga, lapp_nr, lapp, den vuxnes registrering].
 * Med barn=1 gäller svaret barnet på den vuxnes telefon (registrering = barnets); med ikapp=1 en missad fråga efter rundan, deltagarens egen eller barnets (lapp = null).
 */
function fraga_kontext(array $in): array
{
    $d = deltagare();
    if (!$d) {
        json_svar(['fel' => 'Du är inte inloggad. Skanna lappen igen.', 'kod' => 'inloggning'], 401);
    }
    $f = rad('SELECT f.*, r.vecka, r.slinga_id, r.status FROM fragor f JOIN rundor r ON r.id = f.runda_id WHERE f.id = ?', [(int)($in['fraga'] ?? 0)]);
    $ikapp = !empty($in['ikapp']); // missade frågor efter rundan
    $lapp = $ikapp ? null : rad('SELECT * FROM lappar WHERE kod = ? AND aktiv = 1', [(string)($in['kod'] ?? '')]);
    if (!$f || (!$lapp && !$ikapp) || !$f['vald'] || $f['status'] === 'utkast' || ($lapp && (int)$lapp['slinga_id'] !== (int)$f['slinga_id'])) {
        json_svar(['fel' => 'Frågan hittades inte.'], 404);
    }
    $vreg = registrering((int)$d['id'], (int)$f['runda_id']);
    if (!$vreg || !upplast($vreg)) {
        json_svar(['fel' => 'Du är inte registrerad för den här rundan.'], 403);
    }
    $reg = $vreg;
    if (!empty($in['barn'])) {
        // Barnet som svarar på den vuxnes telefon
        $barn = medfoljande_barn($d, (int)$f['runda_id']);
        if (!$barn) {
            json_svar(['fel' => 'Inget barn är registrerat på den här telefonen den här veckan.'], 403);
        }
        $reg = $barn['reg'];
    }
    if ($reg['grupp'] !== $f['grupp']) {
        json_svar(['fel' => 'Frågan hör till den andra gruppen.'], 403);
    }
    if ($ikapp && empty($in['barn'])) {
        if (count(framsteg($vreg, (int)$f['runda_id'])['kvar']) > MISSADE_MAX) {
            json_svar(['fel' => 'Du har för många frågor kvar för att svara i efterhand. Skanna lapparna på slingan.'], 409);
        }
        return [$d, $reg, $f, (int)$f['nr'], null, $vreg];
    }
    if ($ikapp) {
        if (!framsteg($vreg, (int)$f['runda_id'])['klar']) {
            json_svar(['fel' => 'Barnets missade frågor kan besvaras efter sista lappen.'], 409);
        }
        return [$d, $reg, $f, (int)$f['nr'], null, $vreg];
    }
    $saknad = (int)($in['saknad'] ?? 0);
    if ($saknad ? (int)$f['nr'] !== $saknad : (int)$f['nr'] !== (int)$lapp['nr']) {
        json_svar(['fel' => 'Frågan hör inte till den här lappen.'], 400);
    }
    return [$d, $reg, $f, (int)$f['nr'], $lapp, $vreg];
}

/**
 * Framsteg efter ett svar. För barnet på den vuxnes telefon gäller slingan den vuxnes lappar, och barnets egna
 * obesvarade frågor skickas med som 'barn_kvar'.
 */
function framsteg_svar(array $reg, array $vreg, int $runda_id): array
{
    $egen = framsteg($reg, $runda_id);
    if ((int)$reg['id'] === (int)$vreg['id']) {
        return $egen + ['fraga_missade' => fraga_om_missade($vreg, $egen), 'nasta' => nasta_lapp(svarsordning($vreg), $egen['totalt'])];
    }
    $vuxen = framsteg($vreg, $runda_id);
    return $vuxen + ['barn_kvar' => $egen['kvar'], 'fraga_missade' => fraga_om_missade($vreg, $vuxen), 'nasta' => nasta_lapp(svarsordning($vreg), $vuxen['totalt'])];
}

const MISSADE_MAX = 5; // så många missade frågor får besvaras efter rundan utan att lappen skannas

/** Har deltagaren svarat på varvets sista lapp men missat 1–5 frågor? Då frågar vi om de ska besvaras nu. */
function fraga_om_missade(array $reg, array $framsteg): bool
{
    if (!$framsteg['kvar'] || count($framsteg['kvar']) > MISSADE_MAX) {
        return false;
    }
    $ordning = svarsordning($reg);
    $sista = varvets_sista_lapp($ordning, $framsteg['totalt']);
    return $sista !== null && in_array($sista, $ordning, true);
}

/** Lapparna deltagaren har svarat på, i den ordning de besvarades. */
function svarsordning(array $reg): array
{
    return array_map('intval', array_column(rader('SELECT lapp_nr FROM svar WHERE registrering_id = ? ORDER BY tid, id', [$reg['id']]), 'lapp_nr'));
}

/** Nästa obesvarade lapp åt det håll man går, räknat från $fran eller den senast besvarade. Okänd riktning = stigande nummer. */
function nasta_lapp(array $ordning, int $antal, ?int $fran = null): ?int
{
    $fran ??= $ordning ? $ordning[count($ordning) - 1] : null;
    if ($fran === null) {
        return null;
    }
    $riktning = gangriktning($ordning, $antal) ?: 1;
    for ($k = 1; $k < $antal; $k++) {
        $x = ((($fran - 1 + $riktning * $k) % $antal) + $antal) % $antal + 1;
        if (!in_array($x, $ordning, true)) {
            return $x;
        }
    }
    return null;
}

/** 1 = stigande nummer, -1 = fallande, 0 = inte känd än. De flesta stegen mellan svaren avgör. */
function gangriktning(array $ordning, int $antal): int
{
    $framat = 0;
    for ($i = 1; $i < count($ordning); $i++) {
        $steg = ($ordning[$i] - $ordning[$i - 1] + $antal) % $antal;
        $framat += $steg === 0 ? 0 : ($steg <= intdiv($antal, 2) ? 1 : -1);
    }
    return $framat <=> 0;
}

/** Lappen före den man började på, åt det håll man går. Slingan är en cirkel. Null när riktningen inte är känd än. */
function varvets_sista_lapp(array $ordning, int $antal): ?int
{
    $riktning = gangriktning($ordning, $antal);
    if ($riktning === 0) {
        return null;
    }
    return ($ordning[0] - 1 - $riktning + $antal) % $antal + 1;
}

/** "4", "4 och 9" eller "4, 9 och 11". */
function lapplista(array $nr): string
{
    $sist = array_pop($nr);
    return $nr ? implode(', ', $nr) . ' och ' . $sist : (string)$sist;
}

/** Knappen till de missade frågorna, när högst fem är kvar. */
function klar_med_rundan_knapp(int $svarade, array $kvar): string
{
    return $svarade > 0 && $kvar && count($kvar) <= MISSADE_MAX
        ? '<p><a class="knapp sekundar" href="' . h(url('/ikapp')) . '">Jag är klar med rundan</a></p>' : '';
}

/** Hur deltagaren ligger till: antal besvarade, totalt och vilka lappar som är kvar. */
function framsteg(array $reg, int $runda_id): array
{
    $antal = count(valda_fragor($runda_id, $reg['grupp']));
    $nr = array_map('intval', array_column(rader('SELECT lapp_nr FROM svar WHERE registrering_id = ?', [$reg['id']]), 'lapp_nr'));
    if (count($nr) >= $antal && !$reg['klar_tid']) {
        q('UPDATE registreringar SET klar_tid = ? WHERE id = ?', [nu_sql(), $reg['id']]);
    }
    $kvar = array_values(array_diff(range(1, $antal), $nr));
    $ut = ['antal' => count($nr), 'totalt' => $antal, 'klar' => count($nr) >= $antal, 'kvar' => $kvar];
    return $ut;
}

// ================================================================== visa frågan (JSON)
/** Startar klockan första gången och skickar frågetext och alternativ. */
function api_visa(): void
{
    kontrollera_csrf(); // startar klockan, så den får bara anropas från vår egen sida
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) {
        json_svar(['fel' => 'Ogiltigt anrop'], 400);
    }
    [, $reg, $f, $lapp_nr, , $vreg] = fraga_kontext($in);
    if (!runda_oppen($f['vecka'])) {
        json_svar(['fel' => 'Rundan är stängd.', 'kod' => 'stangd'], 409);
    }
    stang_utgangna($reg);
    $reg = rad('SELECT * FROM registreringar WHERE id = ?', [$reg['id']]);
    $besvarad = (bool)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ? AND fraga_id = ?', [$reg['id'], $f['id']]);
    if ($besvarad) {
        json_svar(['fel' => 'Frågan är redan besvarad eller tiden har tagit slut.', 'kod' => 'besvarad']
            + framsteg_svar($reg, $vreg, (int)$f['runda_id']), 409);
    }
    $grans = tidsgrans($f, $reg['grupp']);
    q('INSERT IGNORE INTO visningar (registrering_id, fraga_id, lapp_nr, visad, tidsgrans) VALUES (?, ?, ?, ?, ?)',
        [$reg['id'], $f['id'], $lapp_nr, nu_sql(), $grans]);
    $v = rad('SELECT * FROM visningar WHERE registrering_id = ? AND fraga_id = ?', [$reg['id'], $f['id']]);
    $kvar = null;
    if ($v['tidsgrans'] !== null) {
        $kvar = (int)$v['tidsgrans'] - (nu()->getTimestamp() - strtotime($v['visad']));
    }
    json_svar(['ok' => true, 'fraga' => fraga_innehall($f), 'grans' => $v['tidsgrans'] === null ? null : (int)$v['tidsgrans'],
        'kvar' => $kvar === null ? null : max(0, $kvar)]);
}

/**
 * Slingan är en cirkel (13 följs av 1). Efter två svar vet vi riktningen. Returnerar numret på den första
 * obesvarade lappen mellan den senaste och den nya, eller null.
 */
function hoppad_lapp(array $ordning, int $ny, int $antal): ?int
{
    if (count($ordning) < 2) {
        return null;
    }
    $sista = $ordning[count($ordning) - 1];
    $forra = $ordning[count($ordning) - 2];
    $diff = ($sista - $forra + $antal) % $antal;
    if ($diff === 0) {
        return null;
    }
    $riktning = $diff <= intdiv($antal, 2) ? 1 : -1;
    $steg = $riktning === 1 ? ($ny - $sista + $antal) % $antal : ($sista - $ny + $antal) % $antal;
    if ($steg <= 1 || $steg > intdiv($antal, 2)) {
        return null; // nästa lapp i ordning, eller man har vänt
    }
    for ($k = 1; $k < $steg; $k++) {
        $x = ((($sista - 1 + $riktning * $k) % $antal) + $antal) % $antal + 1;
        if (!in_array($x, $ordning, true)) {
            return $x;
        }
    }
    return null;
}

// ================================================================== svar (JSON)
function api_svar(): void
{
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) {
        json_svar(['fel' => 'Ogiltigt anrop'], 400);
    }
    [, $reg, $f, $lapp_nr, $lapp, $vreg] = fraga_kontext($in);
    // Svar som sparats i telefonen utan täckning får komma in i efterhand, men bara medan rundan är öppen.
    if (!runda_oppen($f['vecka'])) {
        json_svar(['fel' => 'Rundan är stängd och tar inte emot fler svar.', 'kod' => 'stangd'], 409);
    }
    $svar = substr(trim((string)($in['svar'] ?? '')), 0, 60);
    if ($svar === '') {
        json_svar(['fel' => 'Inget svar valt.'], 400);
    }

    // Tidsgränsen räknas från när deltagaren tryckte "Visa frågan"
    $v = rad('SELECT * FROM visningar WHERE registrering_id = ? AND fraga_id = ?', [$reg['id'], $f['id']]);
    if (!$v) {
        json_svar(['fel' => 'Tryck på "Visa frågan" först.', 'kod' => 'ej_visad'], 409);
    }
    $sen = false;          // svaret kom efter tidsgränsen
    $sen_tackning = false; // men telefonen mätte att det gavs i tid och skickades senare (dålig täckning)
    if ($v['tidsgrans'] !== null) {
        $gick = nu()->getTimestamp() - strtotime($v['visad']);
        if ($gick > (int)$v['tidsgrans'] + TID_MARGINAL) {
            $klient = is_numeric($in['forflutet'] ?? null) ? (float)$in['forflutet'] : null;
            if (!empty($in['koad']) && $klient !== null && $klient >= 0 && $klient <= (int)$v['tidsgrans'] + 1) {
                $sen_tackning = true;
            } else {
                $sen = true;
            }
        }
    }

    // Position och flaggor
    $flaggor = [];
    $lat = is_numeric($in['lat'] ?? null) ? (float)$in['lat'] : null;
    $lon = is_numeric($in['lon'] ?? null) ? (float)$in['lon'] : null;
    $acc = is_numeric($in['acc'] ?? null) ? (int)round((float)$in['acc']) : null;
    $avst = null;
    $efterat = !empty($in['ikapp']) && empty($in['barn']); // egen missad fråga efter rundan: ingen position, flaggas som missad lapp
    $saknad = $efterat || (int)($in['saknad'] ?? 0);
    if ($reg['grupp'] === 'Barn' || $efterat) {
        $lat = $lon = $acc = null; // barns position sparas aldrig, och barnsvar flaggas inte för position
    } elseif ($lat === null || $lon === null) {
        $flaggor[] = 'ingen_gps';
    } else {
        if ($acc !== null && $acc > 100) {
            $flaggor[] = 'osaker';
        }
        if ($lapp['lat'] !== null) {
            $avst = (int)round(avstand_m($lat, $lon, (float)$lapp['lat'], (float)$lapp['lon']));
            if ($avst > (int)$lapp['radie_m']) {
                $flaggor[] = 'fel_plats';
            }
        }
    }
    if ($saknad) {
        // Bara när deltagaren säger att lappen var borta hamnar den i admins lista "Anmälda saknade lappar"
        $flaggor[] = $efterat || !empty($in['missad']) ? 'missad_lapp' : 'saknad_lapp';
    }
    // För snabbt: tiden sedan förra svaret jämfört med avståndet mellan lapparna (inte för barn)
    $forra = ($reg['grupp'] === 'Barn' || !$lapp) ? null : rad('SELECT s.tid, l.lat, l.lon FROM svar s JOIN lappar l ON l.slinga_id = ? AND l.nr = s.lapp_nr AND l.aktiv = 1
                  WHERE s.registrering_id = ? AND s.fraga_id <> ? ORDER BY s.tid DESC, s.id DESC LIMIT 1', [$lapp['slinga_id'], $reg['id'], $f['id']]);
    if ($forra && $forra['lat'] !== null && $lapp['lat'] !== null) {
        $sek = max(1, nu()->getTimestamp() - strtotime($forra['tid']));
        $m = avstand_m((float)$forra['lat'], (float)$forra['lon'], (float)$lapp['lat'], (float)$lapp['lon']);
        if ($m > 150 && $m / $sek > 7) { // snabbare än ca 25 km/h
            $flaggor[] = 'for_snabbt';
        }
    }

    if ($sen) {
        // För sent: räknas som fel. Svaret sparas ändå så att det syns vid granskning.
        $flaggor[] = 'tid_slut';
        $ny = q('INSERT IGNORE INTO svar (registrering_id, fraga_id, lapp_nr, svar, ratt, tid, lat, lon, noggrannhet_m, avstand_lapp_m, flaggor, granskad)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)',
            [$reg['id'], $f['id'], $f['nr'], $svar, nu_sql(), $lat, $lon, $acc, $avst, implode(',', $flaggor), $flaggor === ['tid_slut'] ? 1 : 0])->rowCount();
        json_svar(['ok' => true, 'ny' => $ny > 0, 'tid_slut' => true] + framsteg_svar($reg, $vreg, (int)$f['runda_id']));
    }
    if ($sen_tackning) {
        $flaggor[] = 'sen_tackning';
    }
    [$ratt, $km] = ratta($f, $svar);
    $varden = [$svar, $ratt, $km, $lat, $lon, $acc, $avst, implode(',', $flaggor)];
    $ny = q('INSERT IGNORE INTO svar (registrering_id, fraga_id, lapp_nr, svar, ratt, avstand_km, tid, lat, lon, noggrannhet_m, avstand_lapp_m, flaggor)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$reg['id'], $f['id'], $f['nr'], $svar, $ratt, $km, nu_sql(), $lat, $lon, $acc, $avst, implode(',', $flaggor)])->rowCount();
    if (!$ny && $sen_tackning) {
        // Servern hann stänga frågan som obesvarad innan det köade svaret kom fram – ersätt den tomma raden.
        $ny = q('UPDATE svar SET svar = ?, ratt = ?, avstand_km = ?, lat = ?, lon = ?, noggrannhet_m = ?, avstand_lapp_m = ?, flaggor = ?, granskad = 0
                 WHERE registrering_id = ? AND fraga_id = ? AND svar = \'\' AND FIND_IN_SET(\'tid_slut\', flaggor)',
            array_merge($varden, [$reg['id'], $f['id']]))->rowCount();
    }
    json_svar(['ok' => true, 'ny' => $ny > 0] + framsteg_svar($reg, $vreg, (int)$f['runda_id']));
}

// ================================================================== registrering
function sida_registrera(): void
{
    $runda = aktuell_runda();
    if (!$runda) {
        felsida(200, 'Ingen öppen runda', 'Det går att registrera sig när veckans runda är öppen (lördag till ' . RUNDA_STANGER_TEXT . ').');
    }
    sessionsstart();
    $s = slinga();
    $d = deltagare();
    $kod = (string)($_GET['lapp'] ?? ($_SESSION['senaste_lapp'] ?? ''));
    $fel = [];
    $v = [
        'grupp' => $d && $d['ar_barn'] ? 'Barn' : 'Vuxen',
        'namn' => $d['namn'] ?? '', 'telefon' => $d ? visa_telefon($d['telefon']) : '', 'epost' => $d['epost'] ?? '',
        'utskick' => $d ? (bool)$d['epost_utskick'] : false,
    ];
    // Barn som svarar på den vuxnes telefon: ifyllt med barnet från förra gången
    $sb = $d ? senaste_barn($d, (int)$runda['id']) : null;
    $v['med_barn'] = $sb && $sb['var_med'];
    $v['barn_namn'] = $sb['namn'] ?? '';
    if ($d && ($reg = registrering((int)$d['id'], (int)$runda['id']))) {
        till(upplast($reg) ? ($kod ? lapp_url($kod) : '/mina-sidor') : '/betala?lapp=' . rawurlencode($kod));
    }
    // Fyllde i formuläret innan hen loggade in med koden: anmälan slutförs nu, utan att formuläret visas igen
    if ($d && ($vantande = vantande_anmalan())) {
        unset($_SESSION['vantande_anmalan']);
        if ($vantande['deltagare_id'] === (int)$d['id'] && $vantande['runda_id'] === (int)$runda['id']) {
            uppdatera_deltagare((int)$d['id'], $vantande['v']);
            slutfor_anmalan((int)$d['id'], $vantande['v'], $runda, $vantande['lapp']);
        }
    }
    // Telefonen känns inte igen: fråga först om personen har varit med förut (t.ex. i ett quiz i en annan webbläsare)
    if (!$d && $_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_GET['ny'])) {
        unset($_SESSION['efter_inlogg'], $_SESSION['vantande_anmalan']);
        sida_varit_med('Välkommen till ' . $s['namn'] . '!', '/logga-in', '/registrera?ny=1' . ($kod ? '&lapp=' . rawurlencode($kod) : ''));
        return;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $v = ['grupp' => post('grupp') === 'Barn' ? 'Barn' : 'Vuxen', 'namn' => preg_replace('/\s+/', ' ', post('namn')),
            'telefon' => post('telefon'), 'epost' => mb_strtolower(post('epost')), 'utskick' => post('utskick') === '1',
            'med_barn' => post('med_barn') === '1', 'barn_namn' => trim(preg_replace('/\s+/', ' ', post('barn_namn')))];
        $barn = $v['grupp'] === 'Barn';
        if ($barn) {
            $v['utskick'] = false; // barn får inga utskick och delar ingen position
            $v['med_barn'] = false;
        }
        if ($v['med_barn'] && mb_strlen($v['barn_namn']) < 2) {
            $fel['barn_namn'] = 'Skriv barnets namn.';
        } elseif ($v['med_barn'] && mb_strtolower($v['barn_namn']) === mb_strtolower($v['namn'])) {
            $fel['barn_namn'] = 'Barnet behöver ett annat namn än du.';
        }
        $tel = normalisera_telefon($v['telefon']);
        if (mb_strlen($v['namn']) < 2 || (!$barn && !str_contains($v['namn'], ' '))) {
            $fel['namn'] = $barn ? 'Skriv barnets namn.' : 'Skriv för- och efternamn.';
        }
        if (!preg_match('/^\d{8,15}$/', $tel)) {
            $fel['telefon'] = 'Skriv ett giltigt telefonnummer.';
        }
        if ($v['epost'] !== '' && !filter_var($v['epost'], FILTER_VALIDATE_EMAIL)) {
            $fel['epost'] = 'E-postadressen ser inte rätt ut.';
        } elseif (!$barn && $v['epost'] === '') {
            $fel['epost'] = 'E-post behövs.';
        }
        if (post('villkor') !== '1') {
            $fel['villkor'] = 'Du behöver godkänna villkoren.';
        }
        if (!$fel) {
            $finns = rad('SELECT * FROM deltagare WHERE namn = ? AND telefon = ?', [$v['namn'], $tel]);
            if ($finns && (!$d || (int)$d['id'] !== (int)$finns['id']) && $finns['epost'] !== '') {
                // Personen finns redan – logga in via mejl i stället för att ta över kontot.
                if (sparr('inlogg:' . ip(), 5, 3600)) {
                    skicka_inloggningslankar($finns['epost']);
                }
                $_SESSION['vantande_anmalan'] = ['deltagare_id' => (int)$finns['id'], 'runda_id' => (int)$runda['id'], 'v' => $v,
                    'lapp' => $kod, 'tid' => nu()->getTimestamp()];
                unset($_SESSION['efter_inlogg']);
                sida_kanns_igen($finns, 'så är anmälan klar. Du behöver inte fylla i något igen.');
                return;
            }
            if ($finns) {
                $id = (int)$finns['id'];
                uppdatera_deltagare($id, $v);
            } elseif ($d && (int)$d['id'] && $d['namn'] === $v['namn']) {
                $id = (int)$d['id']; // samma person, nytt telefonnummer
                q('UPDATE deltagare SET telefon = ?, epost = ?, ar_barn = ?, epost_utskick = ?, senast_aktiv = ? WHERE id = ?',
                    [$tel, $v['epost'], $barn ? 1 : 0, $v['utskick'] ? 1 : 0, nu_sql(), $id]);
            } else {
                q('INSERT INTO deltagare (namn, telefon, epost, ar_barn, epost_utskick, avreg_token, skapad, senast_aktiv) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$v['namn'], $tel, $v['epost'], $barn ? 1 : 0, $v['utskick'] ? 1 : 0, bin2hex(random_bytes(16)), nu_sql(), nu_sql()]);
                $id = (int)db()->lastInsertId();
            }
            if (!$d || (int)$d['id'] !== $id) {
                logga_in_deltagare($id);
            }
            slutfor_anmalan($id, $v, $runda, $kod);
        }
    }

    sida_start('Registrera dig', ['nocache' => true]);
    ?>
<section class="kort">
  <h1>Välkommen till <?= h($s['namn']) ?>!</h1>
  <?= testinfo($s) ?>
  <?= presentation() ?>
  <?php if ($d): ?><p class="status oppen">Hej <?= h(fornamn($d['namn'])) ?>! Vi känner igen dig. Kontrollera uppgifterna, godkänn villkoren och tryck på Fortsätt.</p><?php endif; ?>
  <p>Registrera dig en gång per vecka. Nästa vecka är uppgifterna ifyllda åt dig.</p>
  <?php if ($d): ?><p class="hjalp">Inte <?= h($d['namn']) ?>? <a href="<?= url('/logga-ut') ?>">Byt person</a>.</p><?php endif; ?>
  <form method="post" class="formular" data-registrera>
    <?= csrf_falt() ?>
    <fieldset class="val">
      <label class="valkort"><input type="radio" name="grupp" value="Vuxen" <?= $v['grupp'] === 'Vuxen' ? 'checked' : '' ?>>
        <span><strong>Vuxen</strong> – <?= (int)$s['pris_vuxen'] ?> kr<?= konfig('testlage') ? ' (gratis i testläget)' : ' med Swish' ?></span></label>
      <label class="valkort"><input type="radio" name="grupp" value="Barn" <?= $v['grupp'] === 'Barn' ? 'checked' : '' ?>>
        <span><strong>Barn</strong> – gratis, barnfrågor</span></label>
    </fieldset>
    <?= falt('namn', 'Namn', $v['namn'], $fel, 'text', 'autocomplete="name" required', 'data-barn-etikett="Barnets namn"') ?>
    <?= falt('telefon', 'Telefonnummer', $v['telefon'], $fel, 'tel', 'autocomplete="tel" inputmode="tel" required', 'data-barn-etikett="Förälderns telefonnummer"') ?>
    <?= falt('epost', 'E-post', $v['epost'], $fel, 'email', 'autocomplete="email"', 'data-barn-etikett="Förälderns e-post (frivilligt – behövs om ni byter telefon)"') ?>
    <label class="kryss<?= isset($fel['villkor']) ? ' fel' : '' ?>"><input type="checkbox" name="villkor" value="1" required>
      <span>Jag godkänner <a href="<?= url('/villkor') ?>" target="_blank">villkoren och integritetstexten</a>.</span></label>
    <div data-bara-vuxen data-medbarn>
      <label class="kryss"><input type="checkbox" name="med_barn" value="1" <?= $v['med_barn'] ? 'checked' : '' ?>>
        <span>Jag har ett barn med mig som svarar på barnfrågorna på den här telefonen (gratis).</span></label>
      <div data-barnfalt <?= $v['med_barn'] ? '' : 'hidden' ?>>
        <?= falt('barn_namn', 'Barnets namn', $v['barn_namn'], $fel, 'text', 'autocomplete="off"') ?>
        <p class="hjalp">Barnfrågan visas efter att du har svarat på din fråga vid varje lapp.</p>
      </div>
    </div>
    <label class="kryss" data-bara-vuxen><input type="checkbox" name="utskick" value="1" <?= $v['utskick'] ? 'checked' : '' ?>>
      <span>Mejla mig på lördagar med resultat och nya frågor (frivilligt).</span></label>
    <p class="hjalp" data-bara-barn hidden>Barnets position sparas inte, och barn får inga utskick.</p>
    <?php foreach (['villkor'] as $k): if (isset($fel[$k])): ?><p class="felmeddelande"><?= h($fel[$k]) ?></p><?php endif; endforeach; ?>
    <button class="knapp stor" type="submit">Fortsätt</button>
  </form>
  <p class="hjalp">Har du varit med förut men känns inte igen? <a href="<?= url('/logga-in') ?>">Logga in med e-post</a>.</p>
</section>
<?php
    sida_slut();
}

/** Anmälan som väntar på att personen loggar in med koden från mejlet (samma webbläsare, högst 30 minuter). */
function vantande_anmalan(): ?array
{
    sessionsstart();
    $a = $_SESSION['vantande_anmalan'] ?? null;
    return is_array($a) && nu()->getTimestamp() - $a['tid'] <= 1800 ? $a : null;
}

function uppdatera_deltagare(int $id, array $v): void
{
    q('UPDATE deltagare SET epost = ?, ar_barn = ?, epost_utskick = ?, senast_aktiv = ? WHERE id = ?',
        [$v['epost'], $v['grupp'] === 'Barn' ? 1 : 0, $v['utskick'] ? 1 : 0, nu_sql(), $id]);
}

/** Sparar samtycken och veckans anmälan för en inloggad deltagare, och skickar vidare till betalning eller frågan. */
function slutfor_anmalan(int $id, array $v, array $runda, string $kod): never
{
    $barn = $v['grupp'] === 'Barn';
    // Positionen ingår i villkoren (för vuxna), så godkända villkor sparas även som gps-samtycke
    $samtycken = $barn ? ['villkor' => 1] : ['villkor' => 1, 'gps' => 1, 'epost' => $v['utskick'] ? 1 : 0];
    foreach ($samtycken as $typ => $varde) {
        q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, ?, ?, ?)', [$id, $typ, $varde, nu_sql()]);
    }
    q('INSERT IGNORE INTO registreringar (deltagare_id, runda_id, grupp, betalstatus, skapad) VALUES (?, ?, ?, ?, ?)',
        [$id, $runda['id'], $v['grupp'], $barn ? 'gratis' : 'vantar', nu_sql()]);
    $reg = registrering($id, (int)$runda['id']);
    $_SESSION['senaste_lapp'] = $kod;
    if ($v['med_barn'] && ($bfel = koppla_barn(rad('SELECT * FROM deltagare WHERE id = ?', [$id]), $v['barn_namn'], (int)$runda['id']))) {
        flash($bfel . ' Du kan lägga till barnet på Mina sidor.');
    }
    if ($reg['betalstatus'] === 'vantar') {
        $person = rad('SELECT * FROM deltagare WHERE id = ?', [$id]);
        try {
            $swish = starta_betalning($reg, $person, (int)slinga()['pris_vuxen']);
        } catch (RuntimeException $e) {
            flash($e->getMessage());
            till('/betala?lapp=' . rawurlencode($kod));
        }
        if ($swish) {
            till($swish);
        }
    }
    till('/redo?lapp=' . rawurlencode($kod));
}

/** Första frågan när telefonen inte känns igen (tipset och quiz): varit med förut (kod via e-post) eller ny. */
function sida_varit_med(string $rubrik, string $inlogg, string $ny): void
{
    sida_start('Har du varit med förut?', ['nocache' => true]);
    echo '<section class="kort"><h1>' . h($rubrik) . '</h1>' . testinfo(slinga())
        . '<h2>Har du varit med förut?</h2><p>Det räknas även om det var i ett quiz eller i ett annat tips. '
        . 'Skriv din e-post, så mejlar vi en kod. Då slipper du fylla i allt igen.</p>'
        . '<form method="post" action="' . h(url($inlogg)) . '" class="formular">' . csrf_falt()
        . '<label class="falt"><span>E-post (för barn: förälderns)</span><input type="email" name="epost" required autocomplete="email"></label>'
        . '<button class="knapp stor">Skicka kod</button></form>'
        . '<h2>Är du ny?</h2><p><a class="knapp stor sekundar" href="' . h(url($ny)) . '">Jag är ny</a></p></section>';
    sida_slut();
}

/** Personen fyllde i uppgifter som redan finns: koden från mejlet skrivs in direkt här. Adressen visas bara delvis. */
function sida_kanns_igen(array $finns, string $sedan): void
{
    sessionsstart();
    $_SESSION['kod_epost'] = $finns['epost'];
    sida_start('Skriv koden', ['nocache' => true]);
    echo '<section class="kort"><h1>Vi känner igen dig!</h1><p>Du har varit med förut, i ett quiz eller en tidigare runda. '
        . 'Vi har mejlat en sexsiffrig kod till <strong>' . h(dold_epost($finns['epost'])) . '</strong>.</p>'
        . '<p>Skriv koden som står vid ditt namn, ' . h($sedan) . '</p>' . kod_formular(null)
        . '<p class="hjalp">Koden gäller i 30 minuter. Hittar du inte mejlet? Titta i skräpposten.</p></section>';
    sida_slut();
}

function falt(string $namn, string $etikett, string $varde, array $fel, string $typ, string $attr = '', string $etikett_attr = ''): string
{
    return '<label class="falt' . (isset($fel[$namn]) ? ' fel' : '') . '"><span ' . $etikett_attr . ' data-vuxen-etikett="' . h($etikett) . '">' . h($etikett) . '</span>'
        . '<input type="' . $typ . '" name="' . $namn . '" value="' . h($varde) . '" ' . $attr . '>'
        . (isset($fel[$namn]) ? '<em>' . h($fel[$namn]) . '</em>' : '') . '</label>';
}

function dold_epost(string $e): string
{
    [$a, $b] = explode('@', $e, 2) + ['', ''];
    return mb_substr($a, 0, 2) . str_repeat('•', max(1, mb_strlen($a) - 2)) . '@' . $b;
}

/** Efter registrering: be om GPS-tillstånd direkt, så att det är klart före första frågan. */
function sida_redo(): void
{
    $kod = (string)($_GET['lapp'] ?? '');
    $d = deltagare();
    if ($d && $d['ar_barn']) {
        // Barn delar ingen position – direkt till frågan
        till($kod ? lapp_url($kod) : '/');
    }
    sida_start('Klart!', ['nocache' => true]);
    echo '<section class="kort"><h1>' . (konfig('testlage') ? 'Klart – testläge' : 'Betalt – klart!') . '</h1>'
        . '<p>Tryck på knappen och välj <strong>Tillåt</strong> när telefonen frågar om din position.</p>'
        . '<button class="knapp stor" data-gps-tillstand data-vidare="' . h($kod ? url(lapp_url($kod)) : url('/')) . '">'
        . ($kod ? 'Tillåt position och visa frågan' : 'Tillåt position') . '</button>'
        . '<p class="hjalp" data-gps-status></p>'
        . '<p class="hjalp">Tips: skanna lapparna med telefonens vanliga kamera, så kommer sidan ihåg dig.</p></section>';
    sida_slut();
}

/** Betalsidan. I testläge låses registreringen upp direkt; med Swish startas en ny betalbegäran. */
function sida_betala(): void
{
    $d = deltagare();
    $runda = aktuell_runda();
    $kod = (string)($_GET['lapp'] ?? '');
    if (!$d || !$runda || !($reg = registrering((int)$d['id'], (int)$runda['id']))) {
        till('/registrera?lapp=' . rawurlencode($kod));
    }
    if (upplast($reg)) {
        till($kod ? lapp_url($kod) : '/');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        try {
            $swish = starta_betalning($reg, $d, (int)slinga()['pris_vuxen']);
        } catch (RuntimeException $e) {
            flash($e->getMessage());
            till('/betala?lapp=' . rawurlencode($kod));
        }
        till($swish ?: '/redo?lapp=' . rawurlencode($kod));
    }
    sida_start('Betala', ['nocache' => true]);
    echo '<section class="kort"><h1>Betala ' . (int)slinga()['pris_vuxen'] . ' kr</h1>'
        . '<p>Betalningen är inte klar än. Frågorna låses upp när betalningen har gått igenom.</p>'
        . '<form method="post">' . csrf_falt() . '<button class="knapp stor">Betala med Swish</button></form>'
        . '<p class="hjalp">Ska barnet gå? <a href="' . url('/logga-ut') . '">Registrera barnet</a> i barnets egen telefon.</p></section>';
    sida_slut();
}

/** Återhopp från Swish-appen. Engångsnyckeln loggar in webbläsaren (kan vara en annan än den man började i). */
function sida_betald(): void
{
    if (!empty($_GET['n'])) {
        los_in_engangsnyckel((string)$_GET['n']);
    }
    $d = deltagare();
    $reg = $d ? rad('SELECT * FROM registreringar WHERE id = ? AND deltagare_id = ?', [(int)($_GET['r'] ?? 0), $d['id']]) : null;
    sessionsstart();
    $kod = $_SESSION['senaste_lapp'] ?? '';
    if ($reg && upplast($reg)) {
        till('/redo?lapp=' . rawurlencode($kod));
    }
    sida_start('Väntar på betalning', ['nocache' => true]);
    echo '<section class="kort"><h1>Väntar på Swish …</h1><p>Sidan laddas om när betalningen har gått igenom.</p>'
        . '<meta http-equiv="refresh" content="3"><p><a href="' . url('/betala?lapp=' . rawurlencode($kod)) . '">Försök igen</a></p></section>';
    sida_slut();
}

// ================================================================== avslutning
function sida_avslut(): void
{
    $d = deltagare();
    $runda = aktuell_runda();
    if (!$d || !$runda || !($reg = registrering((int)$d['id'], (int)$runda['id'])) || !upplast($reg)) {
        till('/');
    }
    stang_utgangna($reg);
    $reg = rad('SELECT * FROM registreringar WHERE id = ?', [$reg['id']]);
    $antal = count(valda_fragor((int)$runda['id'], $reg['grupp']));
    $n = (int)varde('SELECT COUNT(*) FROM svar WHERE registrering_id = ?', [$reg['id']]);
    if ($n < $antal) {
        if ($antal - $n <= MISSADE_MAX) {
            till('/ikapp');
        }
        felsida(200, 'Inte klart än', 'Du har svarat på ' . $n . ' av ' . $antal . ' frågor. Avslutningen öppnas när alla är besvarade.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (post('steg') === 'handlare' && post('handlare') !== '') {
            q('INSERT INTO forslag (deltagare_id, runda_id, slinga_id, typ, text, skapad) VALUES (?, ?, ?, ?, ?, ?)',
                [$d['id'], $runda['id'], slinga()['id'], 'handlare', json_encode(['handlare' => mb_substr(post('handlare'), 0, 200),
                    'ort' => mb_substr(post('ort'), 0, 100), 'motivering' => mb_substr(post('motivering'), 0, 1000)], JSON_UNESCAPED_UNICODE), nu_sql()]);
            flash('Tack för tipset om ' . mb_substr(post('handlare'), 0, 60) . '!');
            till('/avslut');
        }
    }
    if (!$reg['klar_tid']) {
        q('UPDATE registreringar SET klar_tid = ? WHERE id = ?', [nu_sql(), $reg['id']]);
    }

    $barn = medfoljande_barn($d, (int)$runda['id']);
    $barn_kvar = $barn ? framsteg($barn['reg'], (int)$runda['id'])['kvar'] : [];

    sida_start('Avslutning', ['nocache' => true, 'karta' => true]);
    echo '<section class="kort">';
    $har_bild = (bool)varde('SELECT COUNT(*) FROM bilder WHERE registrering_id = ?', [$reg['id']]);
    if ($barn_kvar) {
        // Barnet kom med senare eller missade någon fråga: svara på resten nu, en i taget
        $n_kvar = count($barn_kvar);
        echo '<div class="barnkvar"><h2>' . h(genitiv($barn['namn'])) . ' missade frågor</h2><p>' . h(fornamn($barn['namn'])) . ' har <strong>' . $n_kvar
            . '</strong> obesvarade ' . ($n_kvar === 1 ? 'fråga' : 'frågor') . ' (lapp ' . h(implode(', ', $barn_kvar)) . '). '
            . ($n_kvar === 1 ? 'Den kan besvaras här.' : 'De kommer efter varandra.') . '</p>'
            . '<p><a class="knapp stor" href="' . url('/ikapp') . '">Svara på ' . h(genitiv($barn['namn'])) . ' ' . ($n_kvar === 1 ? 'fråga' : 'frågor') . '</a></p></div>';
    }
    echo '<p class="bekraftelse">✓ Alla dina svar är inskickade – du är med i veckans tävling.'
        . ($barn && !$barn_kvar ? ' ' . h(genitiv($barn['namn'])) . ' svar är också inskickade.' : '') . '<br>'
        . '<small>Rätt svar och vinnare kommer på fredag kväll. Resten av sidan är frivillig, du kan stänga den nu.</small></p>'
        . presentation()
        . sociala_lankar('Följ ' . slinga()['namn'] . ' – där kommer veckans svar och vinnare')
        // Barn får ingen fråga om bild
        . ($reg['grupp'] === 'Barn' ? '' : '<h2>Selfie eller gruppbild (frivilligt)</h2>'
        . ($har_bild ? '<p class="ok">✓ Tack, bilden är skickad.</p>' :
        '<form class="formular" data-bild>'
        . '<div class="knapprad delad">'
        . '<label class="knapp sekundar filval">📷 Ta en bild<input type="file" accept="image/*" capture="user" name="bild" hidden></label>'
        . '<label class="knapp sekundar filval">🖼 Välj från bilder<input type="file" accept="image/*" name="bild" hidden></label>'
        . '</div>'
        . '<img class="forhandsvisning" hidden alt="">'
        . '<label class="kryss"><input type="checkbox" name="samtycke" value="1"><span>Jag godkänner att bilden publiceras på '
        . h(slinga()['namn']) . 's Facebook och Instagram, och om barn syns har jag deras vårdnadshavares godkännande.</span></label>'
        . '<button class="knapp" type="submit" disabled>Skicka bilden</button><p class="hjalp" data-bild-status></p></form>'))
        . '<h2>Tipsa om en lokal handlare (frivilligt)</h2>'
        . '<p>Var ska vi köpa veckans priser? Vi köper alltid priserna till fullpris, för att stötta våra lokala handlare.</p>'
        . '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="steg" value="handlare">'
        . '<label class="falt"><span>Butik eller handlare</span><input name="handlare" required></label>'
        . '<label class="falt"><span>Ort</span><input name="ort"></label>'
        . '<label class="falt"><span>Varför? (frivilligt)</span><textarea name="motivering" rows="2"></textarea></label>'
        . '<button class="knapp">Skicka tipset</button></form>'
        . '<p><a class="knapp sekundar" href="' . url('/mina-sidor') . '">Till Mina sidor</a></p>';
    echo '</section>';
    // Utmana en vän (delningsmenyn i telefonen, annars kopiera länken) och notis inför nästa vecka
    echo '<section class="kort dela"><h2>Utmana en vän</h2><p>Tipsa någon om ' . h(slinga()['namn']) . ' – nya frågor varje lördag.</p>'
        . '<button class="knapp" data-dela="' . h(url('/')) . '" data-dela-titel="' . h(slinga()['namn']) . '" '
        . 'data-dela-text="' . h('Hänger du med på ' . slinga()['namn'] . '? En tipspromenad med nya frågor varje vecka.') . '">Dela tipset</button>'
        . '<p class="hjalp" data-dela-status></p></section>' . notis_kort() . installera_kort();
    sida_slut();
}

/** Deltagarens egna missade frågor efter rundan: först frågan om de ska besvaras nu, sedan en i taget med vanlig tidsgräns. */
function sida_missade(array $runda, array $reg, array $kvar): void
{
    $n = count($kvar);
    if ($n > MISSADE_MAX) {
        sida_start('Frågor kvar', ['nocache' => true]);
        echo '<section class="kort"><h1>Du har ' . $n . ' frågor kvar</h1><p>Kvar: lapp ' . h(lapplista($kvar)) . '. Skanna lapparna på slingan för att svara. '
            . 'När högst ' . MISSADE_MAX . ' frågor är kvar kan du svara på dem utan att gå tillbaka.</p>'
            . '<button class="knapp stor" data-skanna>Skanna nästa QR-kod</button></section>';
        sida_slut();
        return;
    }
    if (empty($_GET['svara'])) {
        sida_start('Missade frågor', ['nocache' => true]);
        echo '<section class="kort"><h1>Du missade lapp ' . h(lapplista($kvar)) . '</h1>'
            . '<p>Vill du svara på ' . ($n === 1 ? 'den frågan' : 'de frågorna') . ' nu? '
            . ($n === 1 ? '' : 'De kommer en i taget. ') . ($reg['grupp'] === 'Barn' ? '' : 'Klockan startar när du trycker på Visa frågan.') . '</p>'
            . '<p><a class="knapp stor" href="' . h(url('/ikapp?svara=1')) . '">Ja, svara nu</a></p>'
            . '<p><a class="knapp sekundar" href="' . h(url('/')) . '">Nej, jag går tillbaka</a></p>'
            . '<p class="hjalp">Rundan är öppen till ' . RUNDA_STANGER_TEXT . '. Du kan skanna ' . ($n === 1 ? 'lappen' : 'lapparna') . ' när som helst till dess.</p></section>';
        sida_slut();
        return;
    }
    $f = rad('SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ?', [$runda['id'], $reg['grupp'], $kvar[0]]);
    if (!$f) {
        felsida(500, 'Frågan saknas', 'Det finns ingen fråga för lapp ' . (int)$kvar[0] . '. Säg gärna till arrangören.');
    }
    sida_start('Missade frågor', ['nocache' => true, 'karta' => str_starts_with($f['svarstyp'], 'Geo'), 'klass' => 'fragesida']);
    echo '<p class="hjalp">' . $n . ' ' . ($n === 1 ? 'fråga' : 'frågor') . ' kvar.</p>';
    fraga_sektion($f, $reg, ['kod' => '', 'saknad' => 0, 'skannad' => 0, 'antal' => count(valda_fragor((int)$runda['id'], $reg['grupp'])), 'ikapp' => true]);
    sida_slut();
}

/** Barnets missade frågor efter sista lappen: nästa obesvarade fråga, utan tidsgräns. Efter svaret kommer nästa direkt. */
function sida_ikapp(): void
{
    // Först deltagarens egna missade frågor, sedan barnets på samma telefon
    $d = deltagare();
    $runda = aktuell_runda();
    $vreg = ($d && $runda) ? registrering((int)$d['id'], (int)$runda['id']) : null;
    if ($vreg && upplast($vreg)) {
        stang_utgangna($vreg);
        if ($egna = framsteg($vreg, (int)$runda['id'])['kvar']) {
            sida_missade($runda, $vreg, $egna);
            return;
        }
        $vreg = registrering((int)$d['id'], (int)$runda['id']);
    }
    $barn = $vreg ? medfoljande_barn($d, (int)$runda['id']) : null;
    if (!$barn || !upplast($vreg) || !framsteg($vreg, (int)$runda['id'])['klar']) {
        till('/avslut');
    }
    $kvar = framsteg($barn['reg'], (int)$runda['id'])['kvar'];
    if (!$kvar) {
        till('/avslut');
    }
    $f = rad('SELECT * FROM fragor WHERE runda_id = ? AND grupp = \'Barn\' AND vald = 1 AND nr = ?', [$runda['id'], $kvar[0]]);
    if (!$f) {
        felsida(500, 'Frågan saknas', 'Det finns ingen barnfråga för lapp ' . (int)$kvar[0] . '. Säg gärna till arrangören.');
    }
    sida_start(genitiv($barn['namn']) . ' frågor', ['nocache' => true, 'karta' => str_starts_with($f['svarstyp'], 'Geo'), 'klass' => 'fragesida']);
    echo '<p class="hjalp">' . count($kvar) . ' ' . (count($kvar) === 1 ? 'fråga' : 'frågor') . ' kvar för ' . h(fornamn($barn['namn'])) . '.</p>';
    fraga_sektion($f, $barn['reg'], ['kod' => '', 'saknad' => 0, 'skannad' => 0, 'antal' => count(valda_fragor((int)$runda['id'], 'Barn')),
        'barn' => $barn, 'ikapp' => true]);
    sida_slut();
}

function api_bild(): void
{
    kontrollera_csrf();
    $d = deltagare();
    $runda = aktuell_runda();
    $reg = ($d && $runda) ? registrering((int)$d['id'], (int)$runda['id']) : null;
    if (!$reg) {
        json_svar(['fel' => 'Inte inloggad.'], 401);
    }
    if ($reg['grupp'] === 'Barn') {
        json_svar(['fel' => 'Barn kan inte skicka bilder.'], 403);
    }
    if (post('samtycke') !== '1') {
        json_svar(['fel' => 'Bilden sparas bara om du kryssar i godkännandet.'], 400);
    }
    if (varde('SELECT COUNT(*) FROM bilder WHERE registrering_id = ?', [$reg['id']]) >= 3) {
        json_svar(['fel' => 'Du har redan skickat bilder.'], 400);
    }
    $fil = $_FILES['bild'] ?? null;
    if (!$fil || $fil['error'] !== UPLOAD_ERR_OK || $fil['size'] > 4 * 1024 * 1024) {
        json_svar(['fel' => 'Bilden kom inte fram eller är för stor.'], 400);
    }
    $info = @getimagesize($fil['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        json_svar(['fel' => 'Filen är ingen bild.'], 400);
    }
    $mapp = __DIR__ . '/../data/bilder/' . $runda['id'];
    if (!is_dir($mapp)) {
        mkdir($mapp, 0770, true);
    }
    $namn = $reg['id'] . '-' . bin2hex(random_bytes(6)) . image_type_to_extension($info[2]);
    move_uploaded_file($fil['tmp_name'], $mapp . '/' . $namn);
    q('INSERT INTO bilder (registrering_id, fil, skapad) VALUES (?, ?, ?)', [$reg['id'], $namn, nu_sql()]);
    q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, ?, 1, ?)', [$d['id'], 'bild', nu_sql()]);
    json_svar(['ok' => true]);
}

// ================================================================== inloggning
function sida_logga_in(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('kod') !== '') {
        // Koden från mejlet (appen på hemskärmen, där mejllänken öppnas i webbläsaren i stället)
        kontrollera_csrf();
        $dold = post('epost') === ''; // koden skrivs på sidan "Vi känner igen dig": adressen finns bara i sessionen
        $e = mb_strtolower($dold ? (string)($_SESSION['kod_epost'] ?? '') : post('epost'));
        $kod = preg_replace('/\D/', '', post('kod'));
        $id = null;
        if (strlen($kod) === 6 && filter_var($e, FILTER_VALIDATE_EMAIL) && sparr('kodinlogg:' . ip(), 20, 3600) && sparr('kodinlogg:' . $e, 6, 1800)) {
            $id = los_in_engangsnyckel(inloggningskod_nyckel($e, $kod));
        }
        if ($id) {
            efter_inloggning();
        }
        sida_start('Logga in', ['nocache' => true]);
        echo '<section class="kort"><h1>Koden stämmer inte</h1><p class="felmeddelande">Koden är fel eller har gått ut. '
            . 'Kontrollera att du skriver koden från det senaste mejlet, vid ditt namn.</p>' . kod_formular($dold ? null : $e) . '</section>';
        sida_slut();
        return;
    }
    if (preg_match('~^[a-z0-9]{6,12}$~', (string)($_GET['quiz'] ?? '')) && hamta_quiz($_GET['quiz'])) {
        sessionsstart();
        $_SESSION['efter_inlogg'] = '/q/' . $_GET['quiz']; // inloggning från ett quiz: tillbaka dit efteråt
    }
    sida_start('Logga in', ['nocache' => true]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $e = mb_strtolower(post('epost'));
        if (filter_var($e, FILTER_VALIDATE_EMAIL) && sparr('inlogg:' . ip(), 5, 3600) && sparr('inlogg:' . $e, 3, 3600)) {
            skicka_inloggningslankar($e);
        }
        $quiz = preg_match('~^/q/[a-z0-9]{6,12}$~', (string)($_SESSION['efter_inlogg'] ?? '')) ? $_SESSION['efter_inlogg'] : '';
        echo '<section class="kort"><h1>Skriv koden från mejlet</h1><p>Om adressen finns hos oss har vi mejlat en sexsiffrig kod. '
            . 'Skriv koden som står vid ditt namn här. Den gäller i 30 minuter.</p>' . kod_formular($e)
            . '<p class="hjalp">Kommer det inget mejl? Titta i skräpposten. Du kan ha varit med med en annan adress, eller så är du ny: '
            . '<a href="' . h(url(($quiz ?: '') . '/registrera?ny=1')) . '">registrera dig</a>.</p></section>';
    } else {
        echo '<section class="kort"><h1>Logga in</h1><p>Skriv e-postadressen du registrerade dig med (för barn: förälderns). '
            . 'Du får en länk och en kod som loggar in den här telefonen.</p><form method="post" class="formular">' . csrf_falt()
            . '<label class="falt"><span>E-post</span><input type="email" name="epost" required autocomplete="email"></label>'
            . '<button class="knapp stor">Skicka länk och kod</button></form></section>';
    }
    sida_slut();
}

/** Formulär för koden i inloggningsmejlet. null = adressen tas från sessionen och skrivs aldrig ut på sidan. */
function kod_formular(?string $epost): string
{
    return '<form method="post" action="' . h(url('/logga-in')) . '" class="formular">' . csrf_falt()
        . ($epost !== null ? '<input type="hidden" name="epost" value="' . h($epost) . '">' : '')
        . '<label class="falt"><span>Kod från mejlet</span><input name="kod" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" '
        . 'autocomplete="one-time-code" required placeholder="123456"></label>'
        . '<button class="knapp stor">Logga in</button></form>';
}

function sida_in(): void
{
    if (!sparr('lank:' . ip(), 20, 3600)) {
        felsida(429, 'Försök senare', 'För många försök. Vänta en stund.');
    }
    $id = los_in_engangsnyckel((string)($_GET['n'] ?? ''));
    if (!$id) {
        felsida(400, 'Länken fungerar inte', 'Länken har gått ut eller redan använts. <a href="' . url('/logga-in') . '">Be om en ny</a>.');
    }
    efter_inloggning();
}

/** Vidare efter inloggning med kod eller länk: till quizet, till den väntande anmälan, till lappen eller till Mina sidor. */
function efter_inloggning(): never
{
    sessionsstart();
    unset($_SESSION['kod_epost']);
    efter_quizinlogg();
    if (vantande_anmalan() && aktuell_runda()) {
        till('/registrera');
    }
    $kod = $_SESSION['senaste_lapp'] ?? '';
    till($kod ? lapp_url($kod) : '/mina-sidor');
}

/** Kom deltagaren till inloggningen från ett quiz går hen tillbaka dit. */
function efter_quizinlogg(): void
{
    $till = $_SESSION['efter_inlogg'] ?? '';
    unset($_SESSION['efter_inlogg']);
    if (is_string($till) && preg_match('~^/q/[a-z0-9]{6,12}$~', $till)) {
        till($till);
    }
}

function sida_logga_ut(): void
{
    if (!empty($_COOKIE[KAKA])) {
        q('DELETE FROM nycklar WHERE hash = ?', [hash('sha256', $_COOKIE[KAKA])]);
    }
    setcookie(KAKA, '', ['expires' => time() - 3600, 'path' => '/', 'domain' => konfig('kak_doman') ?: '']);
    $quiz = (string)($_GET['quiz'] ?? ''); // "Byt person" i ett quiz: vidare till quizets registrering
    $quiz = preg_match('~^[a-z0-9]{6,12}$~', $quiz) && hamta_quiz($quiz) ? $quiz : '';
    // Tar också bort appens sparade sidor (startsidan visar antal svar), sedan vidare till registreringen
    echo '<!DOCTYPE html><meta charset="utf-8"><script>try{localStorage.removeItem("vt_nyckel")}catch(e){}'
        . 'var vidare=function(){location.href=' . json_encode(url($quiz ? '/q/' . $quiz . '/registrera' : '/registrera')) . '};'
        . 'if(window.caches){caches.keys().then(function(k){return Promise.all(k.filter(function(n){return /-sidor$/.test(n)}).map(function(n){return caches.delete(n)}))}).then(vidare,vidare)}else{vidare()}</script>';
    exit;
}

// ================================================================== mina sidor
function sida_mina_sidor(): void
{
    $d = deltagare();
    if (!$d) {
        till('/logga-in');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (post('atgard') === 'utskick' && !$d['ar_barn']) {
            q('UPDATE deltagare SET epost_utskick = ? WHERE id = ?', [post('utskick') === '1' ? 1 : 0, $d['id']]);
            q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, ?, ?, ?)', [$d['id'], 'epost', post('utskick') === '1' ? 1 : 0, nu_sql()]);
            flash('Sparat.');
        } elseif (post('atgard') === 'mottagare' && post('mottagare') !== '') {
            q('INSERT INTO forslag (deltagare_id, slinga_id, typ, text, skapad) VALUES (?, ?, ?, ?, ?)', [$d['id'], slinga()['id'], 'mottagare',
                json_encode(['mottagare' => mb_substr(post('mottagare'), 0, 200), 'ort' => mb_substr(post('ort'), 0, 100),
                    'motivering' => mb_substr(post('motivering'), 0, 1000)], JSON_UNESCAPED_UNICODE), nu_sql()]);
            flash('Tack för förslaget!');
        } elseif (post('atgard') === 'barn_lagg_till' && ($r = aktuell_runda()) && ($vr = registrering((int)$d['id'], (int)$r['id']))) {
            $bfel = koppla_barn($d, post('barn_namn'), (int)$r['id']);
            flash($bfel ?? 'Klart! Barnfrågan visas efter din fråga från nästa lapp. Frågor som barnet har missat kan besvaras efter sista lappen.');
        } elseif (post('atgard') === 'barn_ta_bort' && ($r = aktuell_runda()) && ($b = medfoljande_barn($d, (int)$r['id']))) {
            q('DELETE FROM registreringar WHERE id = ?', [$b['reg']['id']]); // barnets svar den här veckan följer med
            flash(fornamn($b['namn']) . ' är borttagen från veckans tävling.');
        } elseif (post('atgard') === 'radera' && post('bekrafta') === 'RADERA') {
            radera_deltagare((int)$d['id']);
            sida_logga_ut();
        }
        till('/mina-sidor');
    }
    $runda = aktuell_runda();
    $reg = $runda ? registrering((int)$d['id'], (int)$runda['id']) : null;
    sida_start('Mina sidor', ['nocache' => true, 'karta' => true]);
    echo '<section class="kort"><h1>Hej ' . h(fornamn($d['namn'])) . '!</h1>';
    if ($reg) {
        $antal = count(valda_fragor((int)$runda['id'], $reg['grupp']));
        $besv = array_map('intval', array_column(rader('SELECT lapp_nr FROM svar WHERE registrering_id = ?', [$reg['id']]), 'lapp_nr'));
        echo '<p>Den här veckan: <strong>' . count($besv) . ' av ' . $antal . '</strong> besvarade.';
        if (count($besv) < $antal) {
            echo ' Kvar: lapp ' . h(implode(', ', array_diff(range(1, $antal), $besv))) . '.';
        }
        echo '</p>' . (upplast($reg) ? klar_med_rundan_knapp(count($besv), array_values(array_diff(range(1, $antal), $besv))) : '');
    } elseif ($runda) {
        echo '<p>Du är inte registrerad för veckans runda än. Skanna en lapp för att börja.</p>';
    }
    // Barn som svarar på den vuxnes telefon
    if ($reg && !$d['ar_barn']) {
        $barn = medfoljande_barn($d, (int)$runda['id']);
        echo '<h2>Barn på din telefon</h2>';
        if ($barn) {
            $bf = framsteg($barn['reg'], (int)$runda['id']);
            echo '<p>' . h($barn['namn']) . ' är med den här veckan: <strong>' . $bf['antal'] . ' av ' . $bf['totalt'] . '</strong> barnfrågor besvarade. '
                . 'Barnfrågan visas efter din fråga vid varje lapp. Missade frågor kan besvaras efter sista lappen.</p>'
                . '<form method="post" onsubmit="return confirm(\'' . h(addslashes(fornamn($barn['namn']))) . ' tas bort från veckans tävling, och barnets svar den här veckan raderas. Fortsätta?\')">'
                . csrf_falt() . '<input type="hidden" name="atgard" value="barn_ta_bort"><button class="knapp sekundar liten">Ta bort ' . h(fornamn($barn['namn'])) . ' från veckans tävling</button></form>';
        } else {
            $sb = senaste_barn($d, (int)$runda['id']);
            echo '<p>Har du ett barn med dig? Barnet svarar på barnfrågorna på din telefon, efter din fråga vid varje lapp. Det är gratis. '
                . 'Frågor som barnet har missat kan besvaras efter sista lappen.</p>'
                . '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="barn_lagg_till">'
                . '<label class="falt"><span>Barnets namn</span><input name="barn_namn" value="' . h($sb['namn'] ?? '') . '" required autocomplete="off"></label>'
                . '<button class="knapp">Lägg till barnet</button></form>';
        }
    }
    echo mina_quiz_html((int)$d['id']);
    // Tidigare veckor: poäng, placering och – utfällbart – frågorna med egna svar. Bara publicerade rundor,
    // så att veckans frågor och rätta svar aldrig syns innan resultatet är publicerat. Barn på den vuxnes telefon visas också.
    $personer = array_merge([$d], rader('SELECT * FROM deltagare WHERE foralder_id = ? ORDER BY id', [$d['id']]));
    foreach ($personer as $p) {
        $hist = rader('SELECT r.*, rg.id AS reg_id, rg.grupp FROM registreringar rg JOIN rundor r ON r.id = rg.runda_id
                       WHERE rg.deltagare_id = ? AND r.status = \'publicerad\' ORDER BY r.vecka DESC LIMIT 10', [$p['id']]);
        if (!$hist) {
            continue;
        }
        $jag = (int)$p['id'] === (int)$d['id'];
        echo '<h2>' . ($jag ? 'Tidigare veckor' : h(genitiv($p['namn'])) . ' tidigare veckor') . '</h2>'
            . '<p class="hjalp">Tryck på en vecka för att se frågorna och ' . ($jag ? 'dina' : h(genitiv($p['namn']))) . ' svar.</p>';
        foreach ($hist as $hr) {
            $min = eget_veckoresultat($hr, $hr['grupp'], (int)$p['id']);
            echo '<details class="vecka"><summary><strong>' . h(veckodag_text($hr['vecka'])) . '</strong>'
                . ($min ? ' – ' . $min['poang'] . ' rätt, ' . ($min['placering'] !== null ? 'plats ' . $min['placering'] : 'inte med i resultatlistan') : '') . '</summary>';
            facit((int)$hr['id'], $hr['grupp'], rad('SELECT * FROM registreringar WHERE id = ?', [$hr['reg_id']]));
            echo '<p><a href="' . url('/resultat/' . $hr['vecka']) . '">Veckans resultat och topplistor</a></p></details>';
        }
    }
    echo '<h2>Dina uppgifter</h2><dl class="uppgifter"><dt>Namn</dt><dd>' . h($d['namn']) . '</dd><dt>Telefon</dt><dd>' . h(visa_telefon($d['telefon']))
        . '</dd><dt>E-post</dt><dd>' . h($d['epost'] ?: '–') . '</dd><dt>Grupp</dt><dd>' . ($d['ar_barn'] ? 'Barn' : 'Vuxen') . '</dd></dl>'
        . ($d['ar_barn'] ? '<p class="hjalp">Barnets position sparas inte, och barn får inga utskick.</p>' :
        '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="atgard" value="utskick">'
        . '<label class="kryss"><input type="checkbox" name="utskick" value="1" ' . ($d['epost_utskick'] ? 'checked' : '') . ' onchange="this.form.submit()">'
        . '<span>Mejla mig på lördagar med resultat och nya frågor.</span></label></form>')
        . '<h2 id="foresla">Föreslå mottagare av överskottet</h2><form method="post" class="formular">' . csrf_falt()
        . '<input type="hidden" name="atgard" value="mottagare">'
        . '<label class="falt"><span>Förening eller satsning</span><input name="mottagare" required></label>'
        . '<label class="falt"><span>Ort</span><input name="ort"></label>'
        . '<label class="falt"><span>Varför?</span><textarea name="motivering" rows="2"></textarea></label>'
        . '<button class="knapp">Skicka förslag</button></form>'
        . '<h2>Radera mina uppgifter</h2>'
        . '<p>Allt om dig raderas för gott: namn, kontaktuppgifter, svar, bilder och resultat – och likadant för barn som har svarat på din telefon. '
        . '<strong>Även svaren du har skickat in den här veckan tas bort – du är då inte längre med i veckans tävling.</strong></p>'
        . '<form method="post" class="formular" onsubmit="return confirm(\'Allt om dig raderas, även veckans inskickade svar – du är inte längre med i veckans tävling. Fortsätta?\')">'
        . csrf_falt() . '<input type="hidden" name="atgard" value="radera">'
        . '<label class="falt"><span>Skriv RADERA för att bekräfta</span><input name="bekrafta" autocomplete="off"></label>'
        . '<button class="knapp fara">Radera allt om mig</button></form>'
        . '<p><a href="' . url('/logga-ut') . '">Logga ut från den här telefonen</a></p></section>';
    echo installera_kort() . notis_kort();
    sida_slut();
}

/** Raderar en deltagare med svar, bilder och samtycken. Betalningar finns kvar i 7 år (bokföringslagen) men kopplas loss. */
function radera_deltagare(int $id): void
{
    foreach (rader('SELECT id FROM deltagare WHERE foralder_id = ?', [$id]) as $b) {
        radera_deltagare((int)$b['id']); // barn som svarat på den vuxnes telefon
    }
    foreach (rader('SELECT b.fil, rg.runda_id FROM bilder b JOIN registreringar rg ON rg.id = b.registrering_id WHERE rg.deltagare_id = ?', [$id]) as $b) {
        @unlink(__DIR__ . '/../data/bilder/' . $b['runda_id'] . '/' . $b['fil']);
    }
    foreach (rader('SELECT qb.* FROM quizbilder qb JOIN quizdeltagare qd ON qd.id = qb.quizdeltagare_id WHERE qd.deltagare_id = ?', [$id]) as $b) {
        quizbild_ta_bort($b); // vinnarbilder i quiz
    }
    // Betalningarna finns kvar (registrering_id blir NULL) – de ska sparas i 7 år enligt bokföringslagen.
    q('UPDATE forslag SET deltagare_id = NULL WHERE deltagare_id = ?', [$id]);
    q('DELETE FROM deltagare WHERE id = ?', [$id]);
}

// ================================================================== donationer
/** "4 500 kr" med hårt mellanslag, så att beloppet inte bryts. */
function kronor(int $belopp): string
{
    return number_format($belopp, 0, ',', "\u{00A0}") . "\u{00A0}kr";
}

/** /<tips>/donationer: alla överlämnanden som admin har publicerat (Admin → Ändamål), nyast först och per år. */
function sida_donationer(): void
{
    $alla = rader('SELECT * FROM overlamningar WHERE publicerad = 1 AND (slinga_id IS NULL OR slinga_id = ?) ORDER BY datum DESC, id DESC', [slinga()['id']]);
    sida_start('Donationer');
    echo '<section class="kort"><h1>Hit har pengarna gått</h1><p>Överskottet från ' . h(slinga()['namn']) . ' går till välgörande ändamål.</p>';
    if (!$alla) {
        echo '<p>Inga pengar har delats ut än. Här visas mottagarna när det är dags.</p>';
    } else {
        $antal = count(array_unique(array_map(fn($o) => mb_strtolower(trim($o['mottagare'])), $alla)));
        echo '<p><strong>Totalt ' . kronor((int)array_sum(array_column($alla, 'belopp'))) . ' till ' . $antal . ' mottagare</strong></p>';
        $per_ar = [];
        foreach ($alla as $o) {
            $per_ar[substr($o['datum'], 0, 4)][] = $o;
        }
        foreach ($per_ar as $ar => $lista) {
            echo '<h2>' . h((string)$ar) . '</h2><table class="tabell"><tr><th>Datum</th><th>Mottagare</th><th>Belopp</th></tr>';
            foreach ($lista as $o) {
                echo '<tr><td>' . h($o['datum']) . '</td><td>' . h($o['mottagare']) . '</td><td>' . kronor((int)$o['belopp']) . '</td></tr>';
            }
            echo '</table>';
        }
    }
    echo '<p><a href="' . url('/mina-sidor#foresla') . '">Föreslå en mottagare</a> <small>(du behöver vara inloggad)</small></p></section>';
    sida_slut();
}

// ================================================================== resultat
function sida_resultat(?string $vecka = null): void
{
    $s = slinga();
    $runda = $vecka
        ? rad('SELECT * FROM rundor WHERE slinga_id = ? AND vecka = ? AND status = \'publicerad\'', [$s['id'], $vecka])
        : rad('SELECT * FROM rundor WHERE slinga_id = ? AND status = \'publicerad\' ORDER BY vecka DESC LIMIT 1', [$s['id']]);
    if (!$runda) {
        felsida(200, 'Inget resultat än', 'Resultatet publiceras på fredagskvällar.');
    }
    $d = deltagare();
    sida_start('Resultat ' . $runda['vecka'], ['karta' => true]);
    // Antalet deltagare visas aldrig publikt (beslut 2026-12-17) – bara i admin.
    echo '<section class="kort"><h1>Resultat – rundan ' . h(veckodag_text($runda['vecka'])) . '</h1>'
        . sociala_lankar('Följ oss för nya frågor varje vecka');
    if ($runda['priser']) {
        echo '<h2>Veckans priser</h2><p>' . nl2br(h($runda['priser'])) . '</p>';
    }
    echo handlare_html();
    $publ = rader('SELECT * FROM overlamningar WHERE publicerad = 1 AND (slinga_id IS NULL OR slinga_id = ?) ORDER BY datum DESC LIMIT 5', [$s['id']]);
    if ($publ) {
        echo '<h2>Överlämnat till goda ändamål</h2><ul>';
        foreach ($publ as $o) {
            echo '<li>' . h($o['datum']) . ': ' . kronor((int)$o['belopp']) . ' till ' . h($o['mottagare']) . '</li>';
        }
        echo '</ul><p><a href="' . url('/donationer') . '">Visa alla donationer</a></p>';
    }
    echo '</section>';
    foreach (['Vuxen' => 'Vuxna', 'Barn' => 'Barn'] as $g => $rubrik) {
        $lista = veckoresultat($runda, $g);
        $tio = tioveckorslista((int)$s['id'], $runda['vecka'], $g);
        echo '<section class="kort"><h2>' . $rubrik . ' – veckans topp 10</h2>' . topplista(array_slice($lista, 0, 10), 'poang', 'Poäng');
        echo '<h3>10-veckorslistan (9 bästa av 10)</h3>' . topplista(array_slice($tio, 0, 10), 'summa', 'Summa');
        if ($d) {
            $barn_id = ($b = medfoljande_barn($d, (int)$runda['id'])) ? (int)$b['id'] : 0;
            foreach (array_merge($lista, borttagna_resultat($runda, $g)) as $r) {
                if ((int)$r['deltagare_id'] === (int)$d['id'] || (int)$r['deltagare_id'] === $barn_id) {
                    $jag = (int)$r['deltagare_id'] === (int)$d['id'];
                    echo '<p class="egen">' . ($jag ? 'Du' : h(fornamn($r['namn']))) . ': ' . $r['poang'] . ' poäng'
                        . ($r['placering'] !== null ? ', plats ' . $r['placering'] . '.'
                            : '. ' . ($jag ? 'Ditt resultat' : 'Resultatet') . ' är inte med i listan den här veckan.') . '</p>';
                }
            }
        }
        echo '</section>';
    }
    // Rätt svar (med deltagarens egna svar om man är inloggad)
    $reg = $d ? registrering((int)$d['id'], (int)$runda['id']) : null;
    $barn = $d ? medfoljande_barn($d, (int)$runda['id']) : null;
    foreach (['Vuxen', 'Barn'] as $g) {
        echo '<section class="kort"><h2>Rätt svar – ' . ($g === 'Vuxen' ? 'vuxenfrågor' : 'barnfrågor') . '</h2>';
        if ($g === 'Barn' && $barn) {
            echo '<p class="hjalp">Med ' . h(genitiv($barn['namn'])) . ' svar.</p>';
        }
        facit((int)$runda['id'], $g, $reg && $reg['grupp'] === $g ? $reg : ($g === 'Barn' && $barn ? $barn['reg'] : null));
        echo '</section>';
    }
    sida_slut();
}

/**
 * Rundans frågor med rätt svar, och deltagarens eget svar när $reg anges. Används på resultatsidan och Mina sidor.
 * $admin = true lägger till en detaljrad per fråga (klockslag, svarstid, avstånd till lappen, flaggor) – bara i admin.
 */
function facit(int $runda_id, string $grupp, ?array $reg, bool $admin = false): void
{
    $egna = [];
    $visad = [];
    if ($reg) {
        foreach (rader('SELECT * FROM svar WHERE registrering_id = ?', [$reg['id']]) as $sv) {
            $egna[$sv['fraga_id']] = $sv;
        }
        if ($admin) {
            foreach (rader('SELECT fraga_id, visad FROM visningar WHERE registrering_id = ?', [$reg['id']]) as $v) {
                $visad[$v['fraga_id']] = $v['visad'];
            }
        }
    }
    echo '<ol class="facit">';
    foreach (valda_fragor($runda_id, $grupp) as $f) {
        echo '<li value="' . (int)$f['nr'] . '">';
        visa_fraga($f, false);
        echo '<p class="rattsvar">Rätt svar: <strong>' . h(ratt_svar_text($f)) . '</strong></p>';
        if ($reg) {
            $sv = $egna[$f['id']] ?? null;
            if (!$sv) {
                echo '<p class="miss">Inte besvarad.</p>';
            } else {
                echo '<p class="' . ($sv['ratt'] ? 'ok' : 'miss') . '">' . h(eget_svar_text($f, $sv)) . ($sv['ratt'] ? ' – rätt!' : '') . '</p>';
            }
            if ($admin) {
                echo admin_svarsdetaljer($sv, $visad[$f['id']] ?? null);
            }
        }
        if (str_starts_with($f['svarstyp'], 'Geo')) {
            // Kartbild: rätt plats, ring för godkänt avstånd och deltagarens nål (ritas av app.js med Leaflet)
            $egen = $egna[$f['id']]['svar'] ?? '';
            $egen = preg_match('/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/', $egen) ? $egen : '';
            if ($f['lat'] !== null || $egen !== '') {
                echo '<div class="facitkarta" data-ratt="' . ($f['lat'] !== null ? h((float)$f['lat'] . ',' . (float)$f['lon']) : '')
                    . '" data-radie="' . h((float)($f['grans_km'] ?? 0)) . '" data-svar="' . h($egen) . '"'
                    . ' data-namn="' . h(ratt_svar_text($f)) . '"></div>'
                    . '<p class="kartforklaring">' . ($f['lat'] !== null ? '<span class="pr ratt"></span> rätt plats' : '')
                    . ($f['lat'] !== null && (float)$f['grans_km'] > 0 ? ' <span class="pr ring"></span> godkänt område' : '')
                    . ($egen !== '' ? ' <span class="pr egen"></span> svaret' : '') . '</p>';
            }
        }
        if ($f['visste_du_att']) {
            echo '<p class="visste"><strong>Visste du att</strong> ' . h($f['visste_du_att']) . '</p>';
        }
        if ($f['lank_fredag']) {
            echo '<p><a href="' . h($f['lank_fredag']) . '" target="_blank" rel="noopener">Läs mer om evenemanget</a></p>';
        }
        echo '</li>';
    }
    echo '</ol>';
}

/** Admins detaljrad under en fråga: när svaret kom, svarstid, avstånd till lappen, GPS-noggrannhet och flaggor. */
function admin_svarsdetaljer(?array $sv, ?string $visad): string
{
    $delar = [];
    if ($visad) {
        $delar[] = 'Visad ' . substr($visad, 11, 8);
    }
    if ($sv) {
        $delar[] = 'svar ' . substr($sv['tid'], 11, 8);
        if ($visad) {
            $delar[] = 'svarstid ' . max(0, strtotime($sv['tid']) - strtotime($visad)) . ' s';
        }
        if ($sv['avstand_lapp_m'] !== null) {
            $delar[] = (int)$sv['avstand_lapp_m'] . ' m från lappen';
        }
        if ($sv['noggrannhet_m'] !== null) {
            $delar[] = 'GPS ±' . (int)$sv['noggrannhet_m'] . ' m';
        }
        if ($sv['ratt'] === null) {
            $delar[] = 'inte rättat än';
        }
    }
    $flaggor = $sv ? str_replace(['fel_plats', 'osaker', 'ingen_gps', 'for_snabbt', 'saknad_lapp', 'missad_lapp', 'tid_slut', 'sen_tackning', ','],
        ['fel plats', 'osäker position', 'ingen GPS', 'för snabbt', 'saknad lapp', 'missad lapp', 'tiden ute', 'skickat i efterhand', ', '], $sv['flaggor']) : '';
    if (!$delar && $flaggor === '') {
        return '';
    }
    return '<p class="hjalp svarsdetaljer">' . h(implode(' · ', $delar)) . ($flaggor !== '' ? ' · <strong class="flaggantal">' . h($flaggor) . '</strong>' : '') . '</p>';
}

/** Deltagarens svar i klartext, t.ex. "Ditt svar: C: 180" eller "Din nål: 12 km från rätt plats". */
function eget_svar_text(array $f, array $sv): string
{
    if ($sv['svar'] === '') {
        return 'Tiden tog slut – inget svar.';
    }
    if (str_starts_with($f['svarstyp'], 'Geo')) {
        return $sv['avstand_km'] !== null ? 'Din nål: ' . rtrim(rtrim(number_format((float)$sv['avstand_km'], 1, ',', ' '), '0'), ',') . ' km från rätt plats' : 'Din nål';
    }
    $alt = json_decode($f['alt'] ?? '', true) ?: [];
    if ($f['svarstyp'] !== 'Bildval' && isset($alt[$sv['svar']])) {
        return 'Ditt svar: ' . $sv['svar'] . ': ' . $alt[$sv['svar']];
    }
    return 'Ditt svar: ' . $sv['svar'];
}

function topplista(array $lista, string $falt, string $rubrik): string
{
    if (!$lista) {
        return '<p class="hjalp">Inga deltagare.</p>';
    }
    $html = '<table class="tabell topp"><tr><th>#</th><th>Namn</th><th>' . h($rubrik) . '</th></tr>';
    foreach ($lista as $r) {
        $html .= '<tr><td>' . $r['placering'] . '</td><td>' . h($r['visningsnamn'] ?? $r['namn']) . '</td><td>' . (int)$r[$falt] . '</td></tr>';
    }
    return $html . '</table>';
}

// ================================================================== övrigt
function sida_villkor(): void
{
    sida_start('Villkor och integritet');
    $text = installning('text_villkor', standardtext_villkor());
    echo '<section class="kort text">' . nl2br(h($text)) . '</section>';
    sida_slut();
}

function standardtext_villkor(): string
{
    $o = konfig('organisation');
    $s = slinga()['namn'];
    return "Villkor och integritet för $s\n\n"
        . "$o är personuppgiftsansvarig.\n\n"
        . "Vi sparar namn, telefonnummer och e-post för att känna igen dig, fylla i registreringen åt dig och visa topplistor. "
        . "Uppgifterna sparas tills du ber om radering, eller i 24 månader efter att du senast var med.\n\n"
        . "Position: när du godkänner villkoren som vuxen godkänner du också att telefonens position (GPS) och tiden skickas med varje svar. "
        . "Positionen används bara för att kontrollera att svaren lämnas vid lapparna, och sparas i 12 månader. "
        . "Nekar du telefonen att dela positionen räknas svaren ändå, men de markeras för kontroll. "
        . "För barn sparas ingen position, barn får inga utskick och barn kan inte skicka bilder. "
        . "Ett barn kan svara på barnfrågorna på en vuxens telefon. Barnet registreras då med den vuxnes telefonnummer, "
        . "och raderas om den vuxne raderar sina uppgifter.\n\n"
        . "Topplistor visar namn för vuxna och förnamn för barn, aldrig telefonnummer eller e-post.\n\n"
        . "Bilder sparas och publiceras bara om du har godkänt det, och tas bort om du återkallar godkännandet.\n\n"
        . "Betalningar sparas i 7 år enligt bokföringslagen.\n\n"
        . "Slår du på notiser i appen sparar vi telefonens notisadress och vilka notiser du vill ha, tills du stänger av dem "
        . "eller tar bort appen. Notiserna innehåller bara tipsets egna meddelanden.\n\n"
        . "Du kan se dina uppgifter och radera dem på Mina sidor. Sajten använder bara nödvändiga kakor.\n\n"
        . "Man kan gå rundan en gång per vecka. Överskottet går till välgörande ändamål.";
}

function sida_avregistrera(): void
{
    $epost = (string)varde('SELECT epost FROM deltagare WHERE avreg_token = ?', [(string)($_GET['t'] ?? '')]);
    $n = $epost === '' ? 0 : q('UPDATE deltagare SET epost_utskick = 0 WHERE epost = ?', [$epost])->rowCount();
    felsida(200, 'Avregistrerad', $n ? 'Du får inga fler utskick. Du kan slå på dem igen på Mina sidor.' : 'Länken känns inte igen, eller så var du redan avregistrerad.');
}

// ================================================================== appen (PWA)
/**
 * Webbappens manifest (/manifest.webmanifest): en gemensam app, Veckotipset, för alla tips (2026-12-18). Appen startar
 * på huvudadressen med skannern och listan över tips; först i ett tips (efter en skannad QR-kod eller ett val i listan)
 * får sidorna tipsets egen design. Scope är hela sajten, så att lappar, quiz och alla tips stannar i appen.
 * Den gamla adressen per tips (/ronneby/manifest.webmanifest) ger samma manifest.
 */
function sida_manifest(): never
{
    $rot = rtrim((string)parse_url(konfig('bas_url'), PHP_URL_PATH), '/');
    $start = $rot . '/';
    $ikon = fn(string $fil) => $rot . '/assets/' . $fil . '?v=' . TILLGANGSVERSION;
    $m = [
        'id' => $start,
        'name' => 'Veckotipset',
        'short_name' => 'Veckotipset',
        'description' => 'Tipspromenader och quiz med nya frågor. Skanna QR-koden och svara i appen.',
        'lang' => 'sv',
        'dir' => 'ltr',
        'start_url' => $start . '?app=1',
        'scope' => $start,
        'display' => 'standalone',
        'orientation' => 'portrait',
        'background_color' => '#f4f6f9',
        'theme_color' => STANDARD_FARG,
        'categories' => ['games', 'lifestyle', 'sports'],
        'icons' => [
            ['src' => $ikon('ikon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $ikon('ikon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $ikon('ikon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
        'shortcuts' => [
            ['name' => 'Skanna QR-kod', 'short_name' => 'Skanna', 'url' => $start . '?app=1&skanna=1',
                'icons' => [['src' => $ikon('ikon-192.png'), 'sizes' => '192x192', 'type' => 'image/png']]],
        ],
    ];
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/** Ruta som erbjuder att installera appen Veckotipset. Visas av app.js bara när det går (och inte redan är installerat). */
function installera_kort(): string
{
    return '<section class="kort installera" data-installera hidden>'
        . '<img class="appikon" src="' . h(url('/assets/ikon-192.png?v=' . TILLGANGSVERSION)) . '" alt="" width="56" height="56">'
        . '<div><h2>Ha Veckotipset som en app</h2>'
        . '<p data-installera-text>Lägg Veckotipset på hemskärmen. Appen öppnas med en knapp för att skanna QR-koden på lappar och quiz.</p>'
        . '<p class="knapprad"><button class="knapp" data-installera-knapp hidden>Installera appen</button> '
        . '<button class="knapp sekundar" data-installera-dolj>Inte nu</button></p></div></section>';
}

/** Ruta för push-notiser (slå på/av, välja sorter, testa). Visas av app.js när telefonen kan ta emot notiser. */
function notis_kort(): string
{
    $val = ['runda' => 'Nya frågor är ute (lördag morgon)', 'paminnelse' => 'Påminnelse torsdag kväll om jag har frågor kvar',
        'resultat' => 'Resultatet är klart'];
    $html = '<section class="kort notiser" data-notiser hidden><h2>Notiser</h2>'
        . '<p data-notiser-status>Få en notis i telefonen när veckans nya frågor är ute.</p><div class="notistyper" data-notiser-typer>';
    foreach ($val as $k => $text) {
        $html .= '<label class="kryss"><input type="checkbox" value="' . $k . '" checked><span>' . h($text) . '</span></label>';
    }
    return $html . '</div><p class="knapprad"><button class="knapp" data-notiser-pa>Slå på notiser</button> '
        . '<button class="knapp sekundar" data-notiser-test hidden>Skicka en testnotis</button> '
        . '<button class="knapp sekundar" data-notiser-av hidden>Stäng av</button></p></section>';
}
