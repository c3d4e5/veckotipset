<?php
declare(strict_types=1);

/*
 * Quizbanken (steg 3, 2026-12-18). En gemensam bank med quizfrågor som tipsens admins kan hämta till sina quiz:
 *  - 'agent': frågor som frågeagenten har tagit fram på en admins beställning (levereras via /api/agent/quiz*)
 *  - 'tips':  tipsets veckofrågor (fyrval, punktfrågor och landfrågor) från rundor vars rätta svar är publicerade
 *  - 'admin': egna quizfrågor som admin har valt att dela, när quizet har stängt
 * Lokala frågor (slinga_id satt) syns bara i det tips de handlar om.
 */

const QUIZBANK_MAX_BESTALLNING = 20; // högst så många frågor per beställning (Martin 2026-12-18)

/** Bankfrågans bild som adress (bild är sökvägen under media/). */
function quizbank_bild_url(array $b): string
{
    return $b['bild'] === '' ? '' : rtrim(konfig('bas_url'), '/') . '/media/' . implode('/', array_map('rawurlencode', explode('/', $b['bild'])));
}

function quizbank_mapp(): string
{
    return __DIR__ . '/../media/quizbank';
}

/** Sparar en bild (JPG/PNG/WebP, som binärdata) i bankens mapp, förminskad till högst 1200 px. Returnerar sökvägen under media/. */
function quizbank_spara_bild(string $data): string
{
    $bild = function_exists('imagecreatefromstring') ? @imagecreatefromstring($data) : false;
    if (!$bild) {
        throw new RuntimeException('Bilden gick inte att läsa.');
    }
    if (!is_dir(quizbank_mapp())) {
        mkdir(quizbank_mapp(), 0775, true);
    }
    [$b, $h] = [imagesx($bild), imagesy($bild)];
    $skala = min(1, 1200 / max($b, $h));
    $ny = imagecreatetruecolor(max(1, (int)round($b * $skala)), max(1, (int)round($h * $skala)));
    imagefill($ny, 0, 0, imagecolorallocate($ny, 255, 255, 255));
    imagecopyresampled($ny, $bild, 0, 0, 0, 0, imagesx($ny), imagesy($ny), $b, $h);
    $namn = bin2hex(random_bytes(8)) . '.jpg';
    imagejpeg($ny, quizbank_mapp() . '/' . $namn, 82);
    return 'quizbank/' . $namn;
}

/** Kopierar en fil under media/ till quizets bildmapp. Returnerar det nya filnamnet, eller '' om filen saknas. */
function quizbank_kopiera_bild(array $q, string $sokvag): string
{
    $kalla = realpath(__DIR__ . '/../media/' . $sokvag);
    $media = realpath(__DIR__ . '/../media');
    if ($sokvag === '' || !$kalla || !$media || !str_starts_with($kalla, $media) || !is_file($kalla)) {
        return '';
    }
    if (!is_dir(quiz_bildmapp($q))) {
        mkdir(quiz_bildmapp($q), 0775, true);
    }
    $namn = bin2hex(random_bytes(8)) . '.jpg';
    return copy($kalla, quiz_bildmapp($q) . '/' . $namn) ? $namn : '';
}

/**
 * Fyller på banken med tipsets avslutade veckofrågor och med delade frågor från stängda quiz.
 * Körs när banken visas och när agenten hämtar beställningar. Varje fråga läggs bara in en gång (kalla + extern_id).
 */
function quizbank_fyll(): void
{
    // Tipsets veckofrågor: bara rundor med publicerat facit, bara frågor som användes, fyrval, punktfråga eller landfråga (med landskod)
    $fragor = rader("SELECT f.*, r.slinga_id AS tips_id FROM fragor f JOIN rundor r ON r.id = f.runda_id
                     WHERE r.status = 'publicerad' AND f.vald = 1 AND f.nr BETWEEN 1 AND 13 AND f.extern_id <> ''
                       AND f.granskning <> 'kastad' AND f.svarstyp IN ('Flerval', 'GeoPunkt', 'GeoOmråde')
                       AND (f.svarstyp <> 'GeoOmråde' OR f.ratt REGEXP '^[A-Z][A-Z]$')
                       AND NOT EXISTS (SELECT 1 FROM quizbank b WHERE b.kalla = 'tips' AND b.extern_id = f.extern_id)
                     ORDER BY f.id LIMIT 500");
    foreach ($fragor as $f) {
        $alt = json_decode($f['alt'] ?? '', true) ?: [];
        if ($f['svarstyp'] === 'Flerval' && (array_keys($alt) !== ['A', 'B', 'C', 'D'] || !isset($alt[$f['ratt']]))) {
            continue; // äldre format (1X2, Ja/Nej) passar inte i quizet
        }
        if ($f['svarstyp'] === 'GeoPunkt' && $f['lat'] === null) {
            continue;
        }
        q('INSERT IGNORE INTO quizbank (kalla, extern_id, slinga_id, grupp, kategori, svarstyp, fraga, alt, ratt, bild, bildlicens, visste_du_att, lat, lon, grans_km, kallor, skapad)
           VALUES (\'tips\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$f['extern_id'], $f['lokal'] ? $f['tips_id'] : null, $f['grupp'], $f['kategori'], $f['svarstyp'], $f['fraga'],
                $f['svarstyp'] === 'Flerval' ? json_encode($alt, JSON_UNESCAPED_UNICODE) : null, $f['svarstyp'] === 'GeoPunkt' ? '' : strtoupper($f['ratt']),
                $f['bild'] !== '' ? media_mapp((int)$f['runda_id']) . '/' . $f['bild'] : '', $f['bildlicens'], $f['visste_du_att'],
                $f['svarstyp'] === 'GeoPunkt' ? $f['lat'] : null, $f['svarstyp'] === 'GeoPunkt' ? $f['lon'] : null,
                $f['svarstyp'] === 'GeoPunkt' ? $f['grans_km'] : null, $f['kallor'], nu_sql()]);
    }
    // Delade quizfrågor, när quizet har stängt (så att svaret inte läcker medan quizet pågår)
    $delade = rader("SELECT qf.*, q.slinga_id AS tips_id, q.malgrupp FROM quizfragor qf JOIN quiz q ON q.id = qf.quiz_id
                     WHERE qf.dela = 1 AND qf.bank_id IS NULL AND q.status = 'klar' AND q.slut < ?
                       AND (qf.svarstyp = 'Flerval' OR (qf.svarstyp = 'GeoPunkt' AND qf.lat IS NOT NULL) OR (qf.svarstyp = 'GeoOmråde' AND qf.ratt <> ''))
                       AND NOT EXISTS (SELECT 1 FROM quizbank b WHERE b.kalla = 'admin' AND b.extern_id = CONCAT('qf', qf.id))", [nu_sql()]);
    foreach ($delade as $f) {
        $bild = '';
        if ($f['bild'] !== '') {
            $fil = quiz_bildmapp(['id' => $f['quiz_id']]) . '/' . $f['bild'];
            $bild = is_file($fil) ? quizbank_spara_bild((string)file_get_contents($fil)) : '';
        }
        q('INSERT IGNORE INTO quizbank (kalla, extern_id, slinga_id, grupp, kategori, svarstyp, fraga, alt, ratt, bild, bildlicens, visste_du_att, lat, lon, grans_km, skapad)
           VALUES (\'admin\', ?, NULL, ?, \'\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            ['qf' . $f['id'], $f['malgrupp'] === 'Barn' ? 'Barn' : 'Vuxen', $f['svarstyp'], $f['fraga'], $f['alt'], $f['ratt'], $bild,
                $f['bildlicens'], $f['visste_du_att'], $f['lat'], $f['lon'], $f['grans_km'], nu_sql()]);
    }
}

/**
 * Kopierar en bankfråga sist i quizet. En punktfråga fyller i stället quizets tomma kartfråga, om det finns en
 * (quiz från före 2026-12-21 fick en tom kartfråga när de skapades).
 */
function quizbank_till_quiz(array $q, array $b): void
{
    $bild = quizbank_kopiera_bild($q, $b['bild']);
    $licens = $bild !== '' ? $b['bildlicens'] : '';
    $karta = $b['svarstyp'] !== 'Flerval';
    $tom = $b['svarstyp'] === 'GeoPunkt' ? quiz_karta_tom((int)$q['id']) : null;
    if ($tom) {
        q('UPDATE quizfragor SET fraga = ?, lat = ?, lon = ?, grans_km = ?, bild = ?, bildlicens = ?, visste_du_att = ?, bank_id = ?, dela = 0 WHERE id = ?',
            [$b['fraga'], $b['lat'], $b['lon'], $b['grans_km'] ?? QUIZ_GRANS_KM, $bild, $licens, $b['visste_du_att'], $b['id'], $tom]);
        return;
    }
    q('INSERT INTO quizfragor (quiz_id, nr, svarstyp, fraga, alt, ratt, lat, lon, grans_km, tid_sek, bild, bildlicens, visste_du_att, bank_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$q['id'], quiz_nasta_nr((int)$q['id']), $b['svarstyp'], $b['fraga'], $karta ? null : $b['alt'], $b['svarstyp'] === 'GeoPunkt' ? '' : $b['ratt'],
            $b['svarstyp'] === 'GeoPunkt' ? $b['lat'] : null, $b['svarstyp'] === 'GeoPunkt' ? $b['lon'] : null,
            $b['svarstyp'] === 'GeoPunkt' ? ($b['grans_km'] ?? QUIZ_GRANS_KM) : null, $karta ? QUIZ_TID_KARTA : QUIZ_TID, $bild, $licens, $b['visste_du_att'], $b['id']]);
}

/** Har någon börjat quizet (betalat eller gratis)? Då går frågorna inte att ändra. */
function quiz_last(int $quiz_id): bool
{
    return (bool)varde("SELECT COUNT(*) FROM quizdeltagare WHERE quiz_id = ? AND betalstatus <> 'vantar'", [$quiz_id]);
}

// ================================================================== admin: banken
function admin_quizbank(): void
{
    $admin = krav_admin();
    $huvudadmin = $admin['slinga_id'] === null;
    $q = admin_quiz_hamta();
    $s = slinga();
    $last = quiz_last((int)$q['id']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (post('ta_bort') !== '' && $huvudadmin) {
            // Döljs i stället för att raderas, så att veckofrågor och delade frågor inte importeras igen. Quiz som redan använder frågan har en egen kopia.
            $b = rad('SELECT * FROM quizbank WHERE id = ? AND borttagen = 0', [(int)post('ta_bort')]);
            if ($b) {
                if (str_starts_with($b['bild'], 'quizbank/') && is_file(quizbank_mapp() . '/' . basename($b['bild']))) {
                    @unlink(quizbank_mapp() . '/' . basename($b['bild']));
                }
                q("UPDATE quizbank SET borttagen = 1, bild = '' WHERE id = ?", [$b['id']]);
                flash('Frågan är borttagen ur banken.');
            }
            till('/admin/quiz/bank?id=' . $q['id']);
        }
        if ($last) {
            flash('Någon har redan börjat quizet – frågorna kan inte ändras.');
            till('/admin/quiz/redigera?id=' . $q['id']);
        }
        $ids = array_map('intval', (array)($_POST['bank'] ?? []));
        $n = 0;
        foreach ($ids as $bid) {
            $b = rad('SELECT * FROM quizbank WHERE id = ? AND borttagen = 0 AND (slinga_id IS NULL OR slinga_id = ?)', [$bid, $s['id']]);
            if ($b && !varde('SELECT COUNT(*) FROM quizfragor WHERE quiz_id = ? AND bank_id = ?', [$q['id'], $bid])) {
                quizbank_till_quiz($q, $b);
                $n++;
            }
        }
        flash($n === 1 ? 'En fråga är tillagd sist i quizet.' : "$n frågor är tillagda sist i quizet." . ($n ? ' Flytta dem med pilarna om du vill.' : ''));
        till('/admin/quiz/redigera?id=' . $q['id'] . '#fragor');
    }

    quizbank_fyll();
    $f = ['grupp' => in_array($_GET['grupp'] ?? '', ['Vuxen', 'Barn'], true) ? $_GET['grupp'] : '',
        'kategori' => mb_substr((string)($_GET['kategori'] ?? ''), 0, 30), 'kalla' => in_array($_GET['kalla'] ?? '', ['agent', 'tips', 'admin'], true) ? $_GET['kalla'] : '',
        'typ' => in_array($_GET['typ'] ?? '', ['karta', 'land'], true) ? $_GET['typ'] : '', 'sok' => mb_substr(trim((string)($_GET['sok'] ?? '')), 0, 100)];
    $villkor = ['b.borttagen = 0', '(b.slinga_id IS NULL OR b.slinga_id = ?)'];
    $p = [$s['id']];
    foreach (['grupp', 'kategori', 'kalla'] as $k) {
        if ($f[$k] !== '') {
            $villkor[] = "b.$k = ?";
            $p[] = $f[$k];
        }
    }
    $villkor[] = ['karta' => "b.svarstyp = 'GeoPunkt'", 'land' => "b.svarstyp = 'GeoOmråde'"][$f['typ']] ?? "b.svarstyp = 'Flerval'";
    if ($f['sok'] !== '') {
        $villkor[] = '(b.fraga LIKE ? OR b.tema LIKE ? OR b.alt LIKE ?)';
        array_push($p, '%' . $f['sok'] . '%', '%' . $f['sok'] . '%', '%' . $f['sok'] . '%');
    }
    $lista = rader('SELECT b.*, (SELECT COUNT(*) FROM quizfragor qf JOIN quiz q ON q.id = qf.quiz_id WHERE qf.bank_id = b.id AND q.slinga_id = ?) AS anvand,
                           (SELECT COUNT(*) FROM quizfragor qf WHERE qf.bank_id = b.id AND qf.quiz_id = ?) AS har
                    FROM quizbank b WHERE ' . implode(' AND ', $villkor) . ' ORDER BY b.slinga_id IS NULL, b.skapad DESC, b.id DESC LIMIT 100',
        array_merge([$s['id'], $q['id']], $p));
    $kategorier = array_column(rader("SELECT DISTINCT kategori FROM quizbank WHERE kategori <> '' AND borttagen = 0 AND (slinga_id IS NULL OR slinga_id = ?) ORDER BY kategori", [$s['id']]), 'kategori');
    $antal = (int)varde('SELECT COUNT(*) FROM quizbank WHERE borttagen = 0 AND (slinga_id IS NULL OR slinga_id = ?)', [$s['id']]);

    admin_start('Quizbanken – ' . $q['namn']);
    echo '<section class="kort"><p><a href="' . h(url('/admin/quiz/redigera?id=' . $q['id'])) . '">← ' . h($q['namn']) . '</a></p><h1>Quizbanken</h1>'
        . '<p>' . $antal . ' frågor: agentens beställda frågor, tipsets avslutade veckofrågor och frågor som andra tips har delat. '
        . 'Frågor om en viss ort syns bara för det tipset. Frågan kopieras till quizet, och där kan du ändra den.</p>';
    if ($last) {
        echo '<p class="varning">Någon har redan börjat quizet, så frågor kan inte läggas till.</p>';
    }
    $val = fn(string $namn, array $alt, string $v) => '<select name="' . $namn . '">' . implode('', array_map(fn($k, $t) => '<option value="' . h((string)$k) . '"'
        . ((string)$k === $v ? ' selected' : '') . '>' . h($t) . '</option>', array_keys($alt), $alt)) . '</select>';
    echo '<form method="get" class="formular rad"><input type="hidden" name="id" value="' . (int)$q['id'] . '">'
        . '<label class="falt"><span>Sök</span><input name="sok" value="' . h($f['sok']) . '" placeholder="Ord i frågan eller svaren"></label>'
        . '<label class="falt"><span>Sort</span>' . $val('typ', ['' => 'Fyrval', 'karta' => 'Punktfrågor på kartan', 'land' => 'Landfrågor på kartan'], $f['typ']) . '</label>'
        . '<label class="falt"><span>För</span>' . $val('grupp', ['' => 'Alla', 'Vuxen' => 'Vuxna', 'Barn' => 'Barn'], $f['grupp']) . '</label>'
        . '<label class="falt"><span>Kategori</span>' . $val('kategori', ['' => 'Alla'] + array_combine($kategorier, $kategorier), $f['kategori']) . '</label>'
        . '<label class="falt"><span>Källa</span>' . $val('kalla', ['' => 'Alla', 'agent' => 'Beställda', 'tips' => 'Veckofrågor', 'admin' => 'Delade'], $f['kalla']) . '</label>'
        . '<button class="knapp sekundar">Visa</button></form>';
    if (!$lista) {
        echo '<p>Inga frågor matchar. Beställ frågor av frågeagenten på quizets sida.</p></section>';
        sida_slut();
        return;
    }
    echo '<form method="post">' . csrf_falt() . '<input type="hidden" name="id" value="' . (int)$q['id'] . '"><div class="banklista">';
    foreach ($lista as $b) {
        $alt = json_decode($b['alt'] ?? '', true) ?: [];
        $etikett = ['agent' => 'Beställd', 'tips' => 'Veckofråga', 'admin' => 'Delad'][$b['kalla']] ?? $b['kalla'];
        echo '<div class="kort inre bankfraga">'
            . ($b['bild'] !== '' ? '<img class="quizbild-liten" src="' . h(quizbank_bild_url($b)) . '" alt="" loading="lazy">' : '')
            . '<div><p class="bankmeta">' . h($etikett) . ' · ' . h($b['grupp'] === 'Barn' ? 'Barn' : 'Vuxna') . ($b['kategori'] !== '' ? ' · ' . h($b['kategori']) : '')
            . ($b['tema'] !== '' ? ' · ' . h($b['tema']) : '') . ($b['slinga_id'] !== null ? ' · <strong>lokal</strong>' : '')
            . ((int)$b['anvand'] ? ' · <span class="ok">använd i ' . (int)$b['anvand'] . ' av era quiz</span>' : '') . '</p>'
            . '<p><strong>' . h($b['fraga']) . '</strong></p>';
        if ($b['svarstyp'] === 'GeoPunkt') {
            echo '<p class="hjalp">Punktfråga på kartan · poäng inom ' . h(str_replace('.', ',', (string)(float)($b['grans_km'] ?? QUIZ_GRANS_KM))) . ' km</p>';
        } elseif ($b['svarstyp'] === 'GeoOmråde') {
            echo '<p class="hjalp">Landfråga på kartan · rätt land: <strong>' . h(landnamn($b['ratt'])) . '</strong></p>';
        } else {
            echo '<ul class="altlista">';
            foreach ($alt as $k => $a) {
                echo '<li' . ($k === $b['ratt'] ? ' class="ratt"' : '') . '>' . h((string)$k) . ': ' . h((string)$a) . ($k === $b['ratt'] ? ' ✓' : '') . '</li>';
            }
            echo '</ul>';
        }
        echo '</div><div class="bankval">';
        if ((int)$b['har']) {
            echo '<span class="ok">I quizet</span>';
        } elseif ($last) {
            echo '';
        } else {
            echo '<label class="kryss"><input type="checkbox" name="bank[]" value="' . (int)$b['id'] . '"><span>Välj</span></label>';
        }
        if ($huvudadmin) {
            echo '<button class="knapp liten sekundar fara" name="ta_bort" value="' . (int)$b['id'] . '" formnovalidate '
                . 'onclick="return confirm(\'Ta bort frågan ur banken för alla tips? Quiz som redan har frågan behåller sin kopia.\')">Ta bort ur banken</button>';
        }
        echo '</div></div>';
    }
    echo '</div>' . (!$last ? '<p class="bankknapp"><button class="knapp stor">Lägg till valda frågor i quizet</button></p>' : '') . '</form></section>';
    sida_slut();
}

// ================================================================== admin: beställningar till frågeagenten
/** Formulär och lista över quizets beställningar (visas på quizets sida i admin). */
function quiz_bestallning_html(array $q, bool $last): string
{
    $ut = '<section class="kort" id="bestall"><h2>Beställ frågor av frågeagenten</h2>'
        . '<p class="hjalp">Frågeagenten tar fram faktakontrollerade frågor med bild och lägger dem i quizet (och i den gemensamma banken). '
        . 'Den går igenom beställningarna en gång om dagen, så räkna med ett dygn. Du kan ändra och ta bort frågorna efteråt.</p>';
    foreach (rader('SELECT * FROM quizbestallningar WHERE quiz_id = ? ORDER BY id DESC', [$q['id']]) as $b) {
        $status = ['ny' => 'väntar på agenten', 'pagar' => 'agenten arbetar', 'levererad' => 'levererad', 'misslyckad' => 'gick inte'][$b['status']] ?? $b['status'];
        $ut .= '<div class="kort inre"><p><strong>' . (int)$b['antal'] . ' frågor: ' . h($b['tema']) . '</strong> · ' . h($b['grupp'] === 'Barn' ? 'barn' : 'vuxna')
            . ($b['lokal'] ? ' · med lokal anknytning' : '') . h(quiz_bestallning_karttext($b)) . '</p>'
            . '<p class="hjalp">Beställd ' . h(quiz_tid_text($b['skapad'])) . ' · <strong>' . h($status) . '</strong>'
            . ($b['status'] === 'levererad' ? ' ' . h(quiz_tid_text((string)$b['levererad'])) . ', ' . (int)$b['levererade'] . ' frågor' : '') . '</p>'
            . ($b['meddelande'] ? '<p class="hjalp">Agenten: ' . nl2br(h($b['meddelande'])) . '</p>' : '')
            . ($b['status'] === 'ny' ? '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="id" value="' . (int)$q['id'] . '">'
                . '<input type="hidden" name="bestallning_id" value="' . (int)$b['id'] . '"><button class="knapp liten sekundar fara" name="atgard" value="avbestall">Avbeställ</button></form>' : '')
            . '</div>';
    }
    if ($last) {
        return $ut . '<p class="hjalp">Någon har redan börjat quizet, så nya frågor kan inte läggas till.</p></section>';
    }
    if (varde("SELECT COUNT(*) FROM quizbestallningar WHERE quiz_id = ? AND status IN ('ny', 'pagar')", [$q['id']])) {
        return $ut . '</section>';
    }
    return $ut . '<form method="post" class="formular">' . csrf_falt() . '<input type="hidden" name="id" value="' . (int)$q['id'] . '"><input type="hidden" name="atgard" value="bestall">'
        . '<div class="formular rad"><label class="falt kort-falt"><span>Antal frågor (högst ' . QUIZBANK_MAX_BESTALLNING . ')</span><input type="number" name="antal" min="1" max="' . QUIZBANK_MAX_BESTALLNING . '" value="10" required></label>'
        . '<label class="falt"><span>Tema</span><input name="tema" maxlength="200" required placeholder="T.ex. fotboll, jul, 80-talet eller blandat"></label>'
        . '<label class="falt kort-falt"><span>För</span><select name="grupp"><option value="Vuxen"' . ($q['malgrupp'] !== 'Barn' ? ' selected' : '') . '>Vuxna</option>'
        . '<option value="Barn"' . ($q['malgrupp'] === 'Barn' ? ' selected' : '') . '>Barn</option></select></label></div>'
        . '<label class="kryss"><input type="checkbox" name="lokal" value="1"><span>Några frågor med anknytning till ' . h(slinga()['ort'] ?: slinga()['namn']) . '</span></label>'
        . '<div class="formular rad"><label class="falt kort-falt"><span>Punktfrågor på kartan</span><input type="number" name="karta_punkt" min="0" max="5" value="'
        . (quiz_har_punkt((int)$q['id']) ? 0 : 1) . '"></label>'
        . '<label class="falt kort-falt"><span>Landfrågor på kartan</span><input type="number" name="karta_land" min="0" max="5" value="0"></label></div>'
        . '<p class="hjalp">Kartfrågorna kommer utöver antalet frågor ovan. Quizet behöver minst en punktfråga.</p>'
        . '<label class="falt"><span>Önskemål till agenten (valfritt)</span><textarea name="kommentar" rows="2" maxlength="1000" placeholder="T.ex. lagom svåra, gärna om damfotboll"></textarea></label>'
        . '<button class="knapp">Beställ frågorna</button></form></section>';
}

/** Id för quizets tomma punktfråga (från före 2026-12-21, då varje nytt quiz fick en), eller null. */
function quiz_karta_tom(int $quiz_id): ?int
{
    $id = varde("SELECT id FROM quizfragor WHERE quiz_id = ? AND svarstyp = 'GeoPunkt' AND lat IS NULL AND fraga = '' ORDER BY nr LIMIT 1", [$quiz_id]);
    return $id ? (int)$id : null;
}

/** Har quizet en punktfråga med plats (som kan avgöra vid lika poäng)? */
function quiz_har_punkt(int $quiz_id): bool
{
    return (bool)varde("SELECT COUNT(*) FROM quizfragor WHERE quiz_id = ? AND svarstyp = 'GeoPunkt' AND lat IS NOT NULL", [$quiz_id]);
}

/** " · 1 punktfråga och 1 landfråga på kartan" för en beställning ('' om inga kartfrågor). */
function quiz_bestallning_karttext(array $b): string
{
    $delar = [];
    if ((int)$b['karta_punkt']) {
        $delar[] = (int)$b['karta_punkt'] . ((int)$b['karta_punkt'] === 1 ? ' punktfråga' : ' punktfrågor');
    }
    if ((int)$b['karta_land']) {
        $delar[] = (int)$b['karta_land'] . ((int)$b['karta_land'] === 1 ? ' landfråga' : ' landfrågor');
    }
    return $delar ? ' · ' . implode(' och ', $delar) . ' på kartan' : '';
}

/** Admins POST från quizets sida: beställ eller avbeställ. Returnerar true om åtgärden hanterades här. */
function quiz_bestallning_post(array $q): bool
{
    if (post('atgard') === 'bestall') {
        if (quiz_last((int)$q['id'])) {
            throw new RuntimeException('Någon har redan börjat quizet – frågor kan inte läggas till.');
        }
        if (varde("SELECT COUNT(*) FROM quizbestallningar WHERE quiz_id = ? AND status IN ('ny', 'pagar')", [$q['id']])) {
            throw new RuntimeException('Det finns redan en beställning som väntar för det här quizet.');
        }
        $tema = mb_substr(trim(post('tema')), 0, 200);
        if ($tema === '') {
            throw new RuntimeException('Skriv ett tema för frågorna.');
        }
        $punkt = max(0, min(5, (int)post('karta_punkt')));
        $land = max(0, min(5, (int)post('karta_land')));
        q('INSERT INTO quizbestallningar (slinga_id, quiz_id, admin_id, antal, tema, grupp, lokal, karta, karta_punkt, karta_land, kommentar, skapad) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$q['slinga_id'], $q['id'], admin()['id'] ?? null, max(1, min(QUIZBANK_MAX_BESTALLNING, (int)post('antal'))), $tema, post('grupp') === 'Barn' ? 'Barn' : 'Vuxen',
                post('lokal') === '1' ? 1 : 0, $punkt + $land > 0 ? 1 : 0, $punkt, $land, mb_substr(trim(post('kommentar')), 0, 1000) ?: null, nu_sql()]);
        flash('Beställningen är skickad. Frågeagenten tar den inom ett dygn, och frågorna dyker upp här i quizet. Du får ett mejl när de är klara.');
        return true;
    }
    if (post('atgard') === 'avbestall') {
        q("DELETE FROM quizbestallningar WHERE id = ? AND quiz_id = ? AND status = 'ny'", [(int)post('bestallning_id'), $q['id']]);
        flash('Beställningen är borttagen.');
        return true;
    }
    return false;
}

// ================================================================== frågeagentens API (skyddas med agent_nyckel())
function quizbank_agent_kontroll(): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
}

/** Öppna beställningar, med tipsets ort och källor och bankens frågor (mot dubbletter). */
function api_agent_quizbestallningar(): void
{
    quizbank_agent_kontroll();
    quizbank_fyll();
    $ut = [];
    foreach (rader("SELECT b.*, s.slug, s.namn AS tips_namn, s.ort, q.namn AS quiz_namn, q.malgrupp FROM quizbestallningar b
                    JOIN slingor s ON s.id = b.slinga_id LEFT JOIN quiz q ON q.id = b.quiz_id
                    WHERE b.status IN ('ny', 'pagar') ORDER BY b.id") as $b) {
        if ($b['quiz_id'] === null) {
            q("UPDATE quizbestallningar SET status = 'misslyckad', meddelande = 'Quizet är borttaget.' WHERE id = ?", [$b['id']]);
            continue;
        }
        $ut[] = ['id' => (int)$b['id'], 'status' => $b['status'], 'antal' => (int)$b['antal'], 'tema' => $b['tema'], 'grupp' => $b['grupp'],
            'lokal' => (bool)$b['lokal'], 'karta' => (bool)$b['karta'], 'karta_punkt' => (int)$b['karta_punkt'], 'karta_land' => (int)$b['karta_land'],
            'kommentar' => (string)$b['kommentar'], 'quiz' => $b['quiz_namn'],
            'levererade' => (int)$b['levererade'], 'skapad' => $b['skapad'],
            'tips' => ['slug' => $b['slug'], 'namn' => $b['tips_namn'], 'ort' => $b['ort'],
                'kallor' => array_map(fn($k) => ['sort' => $k['sort'], 'namn' => $k['namn'], 'adress' => $k['adress'], 'kommentar' => $k['kommentar']],
                    rader('SELECT * FROM tips_kallor WHERE slinga_id = ? ORDER BY sort, id', [$b['slinga_id']]))],
            // Frågor som redan finns i banken för samma grupp, så att agenten inte gör dubbletter
            'banken' => array_column(rader('SELECT fraga FROM quizbank WHERE grupp = ? AND (slinga_id IS NULL OR slinga_id = ?) ORDER BY id DESC LIMIT 400',
                [$b['grupp'], $b['slinga_id']]), 'fraga')];
        if ($b['status'] === 'ny') {
            q("UPDATE quizbestallningar SET status = 'pagar', hamtad = ? WHERE id = ?", [nu_sql(), $b['id']]);
        }
    }
    json_svar(['bestallningar' => $ut]);
}

/** Agenten levererar en fråga (med bilden som base64). Läggs i banken och, om det går, i beställarens quiz. */
function api_agent_quizfraga(): void
{
    quizbank_agent_kontroll();
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) {
        json_svar(['fel' => 'Ogiltig JSON'], 400);
    }
    $best = rad("SELECT * FROM quizbestallningar WHERE id = ? AND status IN ('ny', 'pagar')", [(int)($in['bestallning_id'] ?? 0)]);
    if (!$best) {
        json_svar(['fel' => 'Beställningen finns inte eller är redan avslutad'], 404);
    }
    $id = mb_substr(trim((string)($in['id'] ?? '')), 0, 60);
    $typ = in_array($in['svarstyp'] ?? '', ['GeoPunkt', 'GeoOmråde'], true) ? $in['svarstyp'] : 'Flerval';
    $fraga = mb_substr(trim((string)($in['fraga'] ?? '')), 0, 1000);
    $alt = is_array($in['alt'] ?? null) ? $in['alt'] : [];
    $ratt = (string)($in['ratt'] ?? '');
    $fel = [];
    if ($id === '' || $fraga === '') {
        $fel[] = 'id och fraga krävs';
    }
    if ($typ === 'Flerval') {
        $alt = array_map(fn($a) => mb_substr(trim((string)$a), 0, 200), array_intersect_key($alt, array_flip(['A', 'B', 'C', 'D'])));
        ksort($alt);
        if (array_keys($alt) !== ['A', 'B', 'C', 'D'] || in_array('', $alt, true) || !isset($alt[$ratt])) {
            $fel[] = 'Fyrval behöver alternativen A, B, C och D och ett rätt svar bland dem';
        }
    } elseif ($typ === 'GeoOmråde') {
        $ratt = strtoupper(trim($ratt));
        if (!preg_match('/^[A-Z]{2}$/', $ratt)) {
            $fel[] = 'Landfrågan behöver landskoden (två bokstäver, t.ex. NO) i ratt';
        }
    } elseif (!is_numeric($in['lat'] ?? null) || !is_numeric($in['lon'] ?? null)) {
        $fel[] = 'Punktfrågan behöver lat och lon';
    }
    if ($fel) {
        json_svar(['fel' => implode('. ', $fel)], 400);
    }
    if (varde("SELECT COUNT(*) FROM quizbank WHERE kalla = 'agent' AND extern_id = ?", [$id])) {
        json_svar(['ok' => true, 'redan' => true]); // samma fråga skickad två gånger (t.ex. efter ett avbrott)
    }
    $bild = '';
    if (!empty($in['bild_base64'])) {
        $data = base64_decode((string)$in['bild_base64'], true);
        if ($data === false || strlen($data) > 3 * 1048576) {
            json_svar(['fel' => 'Bilden är ogiltig eller större än 3 MB'], 400);
        }
        try {
            $bild = quizbank_spara_bild($data);
        } catch (RuntimeException $e) {
            json_svar(['fel' => $e->getMessage()], 400);
        }
    }
    $lokal = !empty($in['lokal']) && $best['lokal'];
    $kallor = is_array($in['kallor'] ?? null) ? implode("\n", array_map('strval', $in['kallor'])) : (string)($in['kallor'] ?? '');
    q("INSERT INTO quizbank (kalla, extern_id, slinga_id, grupp, kategori, tema, svarstyp, fraga, alt, ratt, bild, bildlicens, visste_du_att, lat, lon, grans_km, kallor, bestallning_id, skapad)
       VALUES ('agent', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        [$id, $lokal ? $best['slinga_id'] : null, $best['grupp'], mb_substr((string)($in['kategori'] ?? ''), 0, 30), mb_substr($best['tema'], 0, 200), $typ, $fraga,
            $typ === 'Flerval' ? json_encode($alt, JSON_UNESCAPED_UNICODE) : null, $typ === 'GeoPunkt' ? '' : $ratt, $bild,
            mb_substr((string)($in['bildlicens'] ?? ''), 0, 1000), mb_substr(trim((string)($in['visste_du_att'] ?? '')), 0, 1000) ?: null,
            $typ === 'GeoPunkt' ? (float)$in['lat'] : null, $typ === 'GeoPunkt' ? (float)$in['lon'] : null,
            $typ === 'GeoPunkt' ? max(0.1, (float)($in['grans_km'] ?? QUIZ_GRANS_KM)) : null, mb_substr($kallor, 0, 5000), $best['id'], nu_sql()]);
    $b = rad('SELECT * FROM quizbank WHERE id = ?', [(int)db()->lastInsertId()]);
    q("UPDATE quizbestallningar SET levererade = levererade + 1, status = 'pagar' WHERE id = ?", [$best['id']]);

    // In i quizet, om ingen har börjat det
    $i_quizet = false;
    $q = $best['quiz_id'] !== null ? rad('SELECT * FROM quiz WHERE id = ?', [$best['quiz_id']]) : null;
    if ($q && !quiz_last((int)$q['id'])) {
        quizbank_till_quiz($q, $b);
        $i_quizet = true;
    }
    json_svar(['ok' => true, 'bank_id' => (int)$b['id'], 'i_quizet' => $i_quizet]);
}

/** Agenten är klar med en beställning (eller kunde inte göra den). */
function api_agent_quizklar(): void
{
    quizbank_agent_kontroll();
    $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $best = rad("SELECT * FROM quizbestallningar WHERE id = ? AND status IN ('ny', 'pagar')", [(int)($in['bestallning_id'] ?? 0)]);
    if (!$best) {
        json_svar(['fel' => 'Beställningen finns inte eller är redan avslutad'], 404);
    }
    $ok = (int)$best['levererade'] > 0 && empty($in['misslyckad']);
    q('UPDATE quizbestallningar SET status = ?, meddelande = ?, levererad = ? WHERE id = ?',
        [$ok ? 'levererad' : 'misslyckad', mb_substr(trim((string)($in['meddelande'] ?? '')), 0, 2000) ?: null, nu_sql(), $best['id']]);
    $mejlade = quiz_bestallning_mejla(rad('SELECT * FROM quizbestallningar WHERE id = ?', [$best['id']]), $ok);
    json_svar(['ok' => true, 'status' => $ok ? 'levererad' : 'misslyckad', 'mejlade' => $mejlade]);
}

/**
 * Mejlar beställaren när agenten är klar med en beställning, eller inte kunde göra den (2026-12-21).
 * Beställningar utan beställare (från före 2026-12-21) går till tipsets lokala admins, annars till huvudadmin.
 */
function quiz_bestallning_mejla(array $best, bool $ok): int
{
    $t = rad('SELECT * FROM slingor WHERE id = ?', [$best['slinga_id']]);
    if (!$t) {
        return 0;
    }
    satt_slinga($t);
    $till = $best['admin_id'] !== null ? array_column(rader('SELECT epost FROM admins WHERE id = ?', [$best['admin_id']]), 'epost') : [];
    if (!$till) {
        $till = array_column(rader('SELECT epost FROM admins WHERE slinga_id = ?', [$t['id']]), 'epost')
            ?: array_column(rader('SELECT epost FROM admins WHERE slinga_id IS NULL'), 'epost');
    }
    $q = $best['quiz_id'] !== null ? rad('SELECT * FROM quiz WHERE id = ?', [$best['quiz_id']]) : null;
    $i_quizet = $q ? (int)varde('SELECT COUNT(*) FROM quizfragor qf JOIN quizbank b ON b.id = qf.bank_id WHERE qf.quiz_id = ? AND b.bestallning_id = ?',
        [$q['id'], $best['id']]) : 0;
    $lev = (int)$best['levererade'];
    $sorter = array_column(rader('SELECT svarstyp, COUNT(*) n FROM quizbank WHERE bestallning_id = ? GROUP BY svarstyp', [$best['id']]), 'n', 'svarstyp');
    $rad = fn(string $namn, int $lev, int $best) => $lev || $best ? "$namn: $lev av $best\n" : '';
    $tema = mb_strimwidth($best['tema'], 0, 60, '…');
    $amne = $ok ? "{$t['namn']}: dina quizfrågor är klara ($tema)" : "{$t['namn']}: quizbeställningen kunde inte göras ($tema)";
    $lank = $q ? url('/admin/quiz/redigera?id=' . $q['id'] . '&tips=' . rawurlencode($t['slug']) . '#fragor') : url('/admin?tips=' . rawurlencode($t['slug']));
    $text = "Hej!\n\n"
        . ($ok ? "Frågeagenten är klar med din beställning av quizfrågor.\n\n" : "Frågeagenten kunde inte göra din beställning av quizfrågor.\n\n")
        . ($q ? "Quiz: {$q['namn']}\n" : '')
        . "Tema: {$best['tema']}\nGrupp: " . ($best['grupp'] === 'Barn' ? 'barn' : 'vuxna') . "\n"
        . $rad('Fyrvalsfrågor', (int)($sorter['Flerval'] ?? 0), (int)$best['antal'])
        . $rad('Punktfrågor på kartan', (int)($sorter['GeoPunkt'] ?? 0), (int)$best['karta_punkt'])
        . $rad('Landfrågor på kartan', (int)($sorter['GeoOmråde'] ?? 0), (int)$best['karta_land']);
    if ($lev > 0) {
        $text .= $q ? "I quizet: $i_quizet" . ($i_quizet < $lev ? ' – resten ligger i quizbanken (t.ex. om någon redan hade börjat quizet)' : '') . "\n"
            : "Frågorna ligger i quizbanken.\n";
    }
    if (trim((string)$best['meddelande']) !== '') {
        $text .= "\nFrån frågeagenten:\n" . trim((string)$best['meddelande']) . "\n";
    }
    $text .= "\n" . ($ok ? 'Granska frågorna och ändra dem om du vill' : 'Du kan beställa igen, gärna med ett annat eller tydligare tema') . ":\n$lank\n";
    $n = 0;
    foreach (array_unique($till) as $e) {
        if (skicka_mejl($e, $amne, $text)) {
            $n++;
        }
    }
    logg("quizbeställning {$best['id']} " . ($ok ? 'levererad' : 'misslyckad') . ", mejl till $n av " . count($till));
    return $n;
}
