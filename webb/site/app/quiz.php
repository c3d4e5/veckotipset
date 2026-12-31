<?php
declare(strict_types=1);

/*
 * Egna quiz (2026-12-18). Tipsets admin skapar ett quiz med egna frågor. En enda QR-kod leder till quizet, och
 * frågorna kommer direkt efter varandra, var och en i egen takt.
 * Kartfrågor (2026-12-21): hur många som helst, var som helst i ordningen. Punktfråga (GeoPunkt): poäng inom gränsen.
 * Landfråga (GeoOmråde med landskod i ratt): poäng om nålen hamnar i rätt land. Quizet behöver minst en punktfråga.
 * Vid lika poäng vinner den som har kortast sammanlagt avstånd i punktfrågorna (den som saknar svar på någon hamnar
 * efter dem som svarat på alla); vid lika även där avgör den kortaste totala tiden.
 */

const QUIZ_TID = 30;        // förifylld tidsgräns per fråga (sekunder)
const QUIZ_TID_KARTA = 60;  // förifylld tidsgräns för kartfrågan
const QUIZ_GRANS_KM = 50;   // förifylld gräns för poäng på kartfrågan
const QUIZ_ORDNING = 'qd.poang DESC, qd.geo_saknas, qd.geo_km IS NULL, qd.geo_km, qd.total_tid, qd.klar'; // topplistans rangordning

// ================================================================== gemensamt
function ny_quizkod(): string
{
    $tecken = 'abcdefghijkmnpqrstuvwxyz23456789';
    do {
        $k = '';
        for ($i = 0; $i < 8; $i++) {
            $k .= $tecken[random_int(0, strlen($tecken) - 1)];
        }
    } while (varde('SELECT COUNT(*) FROM quiz WHERE kod = ?', [$k]));
    return $k;
}

/** Quizet i det aktuella tipset. */
function hamta_quiz(string $kod): ?array
{
    return rad('SELECT * FROM quiz WHERE kod = ? AND slinga_id = ?', [$kod, slinga()['id']]);
}

function quiz_adress(array $q): string
{
    return url('/q/' . $q['kod']);
}

/** 'fore', 'oppet' eller 'stangt' (utkast räknas som inte öppnat). */
function quiz_lage(array $q): string
{
    $nu = nu_sql();
    if ($q['status'] !== 'klar' || $nu < $q['start']) {
        return 'fore';
    }
    return $nu <= $q['slut'] ? 'oppet' : 'stangt';
}

function quiz_fragor(int $quiz_id): array
{
    return rader('SELECT * FROM quizfragor WHERE quiz_id = ? ORDER BY nr, id', [$quiz_id]);
}

/** Är frågan en kartfråga (punkt eller land)? */
function quiz_ar_karta(array $f): bool
{
    return $f['svarstyp'] === 'GeoPunkt' || $f['svarstyp'] === 'GeoOmråde';
}

/** Numrerar quizets frågor 1, 2, 3 … i nuvarande ordning, så att luckor försvinner. */
function quiz_numrera(int $quiz_id): void
{
    foreach (rader('SELECT id FROM quizfragor WHERE quiz_id = ? ORDER BY nr, id', [$quiz_id]) as $i => $r) {
        q('UPDATE quizfragor SET nr = ? WHERE id = ?', [$i + 1, $r['id']]);
    }
}

/** Nummer för en ny fråga: sist i quizet. */
function quiz_nasta_nr(int $quiz_id): int
{
    return (int)varde('SELECT COALESCE(MAX(nr), 0) FROM quizfragor WHERE quiz_id = ?', [$quiz_id]) + 1;
}

function quiz_tid_text(string $dt): string
{
    $t = strtotime($dt);
    $dagar = ['', 'måndag', 'tisdag', 'onsdag', 'torsdag', 'fredag', 'lördag', 'söndag'];
    $man = ['', 'januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december'];
    return $dagar[(int)date('N', $t)] . ' ' . (int)date('j', $t) . ' ' . $man[(int)date('n', $t)] . ' kl. ' . date('H.i', $t);
}

/** Vad som saknas innan quizet kan publiceras. */
function quiz_kontroll(array $q): array
{
    $fel = [];
    $fragor = quiz_fragor((int)$q['id']);
    $vanliga = array_filter($fragor, fn($f) => $f['svarstyp'] === 'Flerval');
    if (count($vanliga) < 1) {
        $fel[] = 'Lägg till minst en fyrvalsfråga.';
    }
    if (!array_filter($fragor, fn($f) => $f['svarstyp'] === 'GeoPunkt')) {
        $fel[] = 'Quizet behöver minst en punktfråga på kartan (avståndet avgör vid lika poäng).';
    }
    foreach ($fragor as $f) {
        if (quiz_ar_karta($f) && trim($f['fraga']) === '') {
            $fel[] = 'Kartfråga ' . (int)$f['nr'] . ' saknar frågetext.';
        }
        if ($f['svarstyp'] === 'GeoPunkt' && ($f['lat'] === null || $f['grans_km'] === null)) {
            $fel[] = 'Kartfråga ' . (int)$f['nr'] . ' saknar plats eller gräns.';
        }
        if ($f['svarstyp'] === 'GeoOmråde' && !preg_match('/^[A-Z]{2}$/', $f['ratt'])) {
            $fel[] = 'Landfråga ' . (int)$f['nr'] . ' saknar rätt land.';
        }
    }
    foreach ($vanliga as $f) {
        $alt = json_decode($f['alt'] ?? '', true) ?: [];
        if (count(array_filter($alt, fn($a) => trim((string)$a) !== '')) !== 4 || !isset($alt[$f['ratt']])) {
            $fel[] = 'Fråga ' . (int)$f['nr'] . ' behöver fyra alternativ och ett rätt svar.';
        }
    }
    if ($q['slut'] <= $q['start']) {
        $fel[] = 'Sluttiden måste vara efter starttiden.';
    }
    return $fel;
}

/** Rangordnad lista över dem som är klara: flest rätt, sedan kortast sammanlagt avstånd i punktfrågorna, sedan kortast tid. */
function quiz_topplista(array $q, int $max = 0): array
{
    quiz_ratta_om_land((int)$q['id']);
    return rader('SELECT qd.*, d.namn FROM quizdeltagare qd JOIN deltagare d ON d.id = qd.deltagare_id
                  WHERE qd.quiz_id = ? AND qd.klar IS NOT NULL
                  ORDER BY ' . QUIZ_ORDNING . ($max ? ' LIMIT ' . (int)$max : ''), [$q['id']]);
}

/**
 * Räknar om dem som har en landfråga som inte gick att rätta när de svarade (landsuppslaget svarade inte).
 * Högst en gång i minuten per quiz, så att topplistans uppdateringar inte väntar på ett uppslag som ligger nere.
 */
function quiz_ratta_om_land(int $quiz_id): void
{
    if (!varde("SELECT COUNT(*) FROM quizsvar s JOIN quizfragor f ON f.id = s.fraga_id
                WHERE f.quiz_id = ? AND f.svarstyp = 'GeoOmråde' AND s.svarad IS NOT NULL AND s.ratt IS NULL", [$quiz_id])) {
        return;
    }
    $nyckel = 'quiz_omrattning:' . $quiz_id;
    if ((int)installning($nyckel) > time() - 60) {
        return;
    }
    satt_installning($nyckel, (string)time());
    foreach (rader("SELECT DISTINCT qd.* FROM quizdeltagare qd JOIN quizsvar s ON s.quizdeltagare_id = qd.id JOIN quizfragor f ON f.id = s.fraga_id
                    WHERE qd.quiz_id = ? AND s.svarad IS NOT NULL AND s.ratt IS NULL AND f.svarstyp = 'GeoOmråde'", [$quiz_id]) as $qd) {
        quiz_summera($qd);
    }
}

/** Får deltagarna se topplistan nu? */
function quiz_lista_synlig(array $q): bool
{
    return $q['topplista'] === 'live' ? quiz_lage($q) !== 'fore' : quiz_lage($q) === 'stangt';
}

function quiz_lista_data(array $q, ?int $mitt_id = null): array
{
    $ut = [];
    foreach (quiz_topplista($q, 50) as $i => $r) {
        $ut[] = ['plats' => $i + 1, 'namn' => fornamn($r['namn']), 'poang' => (int)$r['poang'],
            'km' => $r['geo_km'] === null ? null : (float)$r['geo_km'], 'tid' => (int)$r['total_tid'],
            'jag' => $mitt_id !== null && (int)$r['deltagare_id'] === $mitt_id];
    }
    return $ut;
}

/** Har deltagaren betalat, eller behövs ingen betalning? ('vantar' = Swish inte klar). */
function quiz_upplast(array $qd): bool
{
    return in_array($qd['betalstatus'], ['gratis', 'test', 'betald'], true);
}

/** Vad det kostar, i en mening för startsidan. */
function quiz_kostnad_text(array $q): string
{
    if ((int)$q['kostnad'] <= 0) {
        return 'Gratis att vara med.';
    }
    return 'Kostar ' . (int)$q['kostnad'] . ' kr, som du betalar med Swish när du startar.'
        . (betalning_aktiv() ? '' : ' (Testläge: betalningen är avstängd, så du behöver inte betala.)');
}

/** 1:a, 2:a, 3:e … */
function placering_text(int $n): string
{
    return $n . (in_array($n % 10, [1, 2], true) && !in_array($n % 100, [11, 12], true) ? ':a' : ':e');
}

function quiz_priser(int $quiz_id): array
{
    return rader('SELECT * FROM quizpriser WHERE quiz_id = ? ORDER BY placering, id', [$quiz_id]);
}

/** Priserna med bild, för startsidan och storbilden. */
function quiz_priser_html(array $q, array $priser): string
{
    if (!$priser) {
        return '';
    }
    $ut = '<ul class="quizpriser">';
    foreach ($priser as $p) {
        $ut .= '<li>' . ($p['bild'] !== '' ? '<img src="' . h(quiz_bild_url($q, $p['bild'])) . '" alt="">' : '<span class="utanbild">🏆</span>')
            . '<div><strong>' . h(placering_text((int)$p['placering'])) . ' plats</strong><span>' . h($p['text']) . '</span></div></li>';
    }
    return $ut . '</ul>';
}

function quiz_bildmapp(array $q): string
{
    return __DIR__ . '/../media/quiz/' . substr(hash_hmac('sha256', 'quiz' . $q['id'], (string)konfig('jobb_nyckel')), 0, 20);
}

function quiz_bild_url(array $q, string $fil): string
{
    return rtrim(konfig('bas_url'), '/') . '/media/quiz/' . basename(quiz_bildmapp($q)) . '/' . rawurlencode($fil);
}

/** Sparar en uppladdad frågebild, förminskad till högst 1200 px. Returnerar filnamnet. */
function spara_quizbild(array $q, array $fil): string
{
    if (($fil['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $fil['size'] > 15 * 1048576) {
        throw new RuntimeException('Bilden kom inte fram eller är för stor (högst 15 MB).');
    }
    $info = @getimagesize($fil['tmp_name']);
    if (!in_array($info[2] ?? 0, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
        throw new RuntimeException('Bilden måste vara en JPG-, PNG- eller WebP-bild.');
    }
    $mapp = quiz_bildmapp($q);
    if (!is_dir($mapp)) {
        mkdir($mapp, 0775, true);
    }
    $namn = bin2hex(random_bytes(8)) . '.jpg';
    $bild = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string)file_get_contents($fil['tmp_name'])) : false;
    if (!$bild) {
        throw new RuntimeException('Bilden gick inte att läsa.');
    }
    [$b, $h] = [imagesx($bild), imagesy($bild)];
    $skala = min(1, 1200 / max($b, $h));
    $ny = imagecreatetruecolor(max(1, (int)round($b * $skala)), max(1, (int)round($h * $skala)));
    imagefill($ny, 0, 0, imagecolorallocate($ny, 255, 255, 255)); // genomskinligt blir vitt i JPG
    imagecopyresampled($ny, $bild, 0, 0, 0, 0, imagesx($ny), imagesy($ny), $b, $h);
    imagejpeg($ny, $mapp . '/' . $namn, 82);
    return $namn;
}

function ta_bort_quizbild(array $q, string $fil): void
{
    if ($fil !== '' && preg_match('/^[0-9a-f]{16}\.jpg$/', $fil)) {
        @unlink(quiz_bildmapp($q) . '/' . $fil);
    }
}

// ================================================================== admin
/**
 * Raderar ett quiz med frågor, svar, priser, frågebilder och vinnarbilder. Betalningarna finns kvar (bokföringen).
 * Ett quiz som är öppet just nu går inte att ta bort.
 */
function quiz_radera(array $q): void
{
    if (quiz_lage($q) === 'oppet') {
        throw new RuntimeException('Quizet är öppet och kan tas bort när det har stängt.');
    }
    $id = (int)$q['id'];
    foreach (array_merge(glob(quiz_bildmapp($q) . '/*') ?: [], glob(quizbild_mapp($id) . '/*') ?: []) as $fil) {
        @unlink($fil);
    }
    @rmdir(quiz_bildmapp($q));
    @rmdir(quizbild_mapp($id));
    q('DELETE FROM installningar WHERE nyckel IN (?, ?, ?)', ['quiz_resultatrubrik_' . $id, 'quiz_resultattext_' . $id, 'quiz_resultattext_storbild_' . $id]);
    q('DELETE FROM quiz WHERE id = ?', [$id]);
}

function admin_quiz(): void
{
    krav_admin();
    $s = slinga();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        if (post('atgard') === 'ta_bort' && ($q = rad('SELECT * FROM quiz WHERE id = ? AND slinga_id = ?', [(int)post('id'), $s['id']]))) {
            try {
                quiz_radera($q);
                flash('Quizet "' . $q['namn'] . '" är borttaget, med alla svar.');
            } catch (RuntimeException $e) {
                flash($e->getMessage());
            }
        }
        if (post('atgard') === 'nytt') {
            $start = nu()->modify('+1 day')->setTime(18, 0);
            q('INSERT INTO quiz (slinga_id, kod, namn, kostnad, start, slut, skapad) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$s['id'], ny_quizkod(), mb_substr(post('namn') ?: 'Nytt quiz', 0, 120), max(0, (int)$s['pris_vuxen']), $start->format('Y-m-d H:i:s'),
                    $start->modify('+3 hours')->format('Y-m-d H:i:s'), nu_sql()]);
            till('/admin/quiz/redigera?id=' . (int)db()->lastInsertId());
        }
        till('/admin/quiz');
    }
    admin_start('Quiz');
    echo '<section class="kort"><h1>Quiz</h1>'
        . '<p>Ett quiz har en enda QR-kod. Deltagarna svarar på frågorna efter varandra, var och en i egen takt, när quizet är öppet. '
        . 'Kartfrågorna avgör vid lika poäng: den som sammanlagt var närmast rätt plats vinner.</p>'
        . quiz_vilande_info($s)
        . '<form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="atgard" value="nytt">'
        . '<label class="falt"><span>Namn på quizet</span><input name="namn" required placeholder="T.ex. Julquiz i klubbstugan"></label>'
        . '<button class="knapp">Skapa quiz</button></form>';
    $lista = rader("SELECT q.*, (SELECT COUNT(*) FROM quizfragor f WHERE f.quiz_id = q.id) AS fragor,
                           (SELECT COUNT(*) FROM quizdeltagare d WHERE d.quiz_id = q.id AND d.betalstatus <> 'vantar') AS deltagare
                    FROM quiz q WHERE q.slinga_id = ? ORDER BY q.start DESC", [$s['id']]);
    if ($lista) {
        echo '<table class="tabell"><tr><th>Quiz</th><th>Tid</th><th>Status</th><th>Frågor</th><th>Deltagare</th><th></th></tr>';
        foreach ($lista as $q) {
            $lage = ['fore' => $q['status'] === 'klar' ? 'publicerat, inte öppnat' : 'utkast', 'oppet' => '🟢 öppet', 'stangt' => 'stängt'][quiz_lage($q)];
            echo '<tr><td><a href="' . h(url('/admin/quiz/redigera?id=' . $q['id'])) . '">' . h($q['namn']) . '</a></td>'
                . '<td>' . h(quiz_tid_text($q['start'])) . '<br><small>till ' . h(quiz_tid_text($q['slut'])) . '</small></td>'
                . '<td>' . h($lage) . '</td><td>' . (int)$q['fragor'] . '</td><td>' . (int)$q['deltagare'] . '</td>'
                . '<td><a href="' . h(url('/admin/quiz/resultat?id=' . $q['id'])) . '">Resultat</a> '
                . (quiz_lage($q) === 'oppet' ? '<small class="hjalp">öppet – kan inte tas bort</small>'
                    : '<form method="post" class="inline" onsubmit="return confirm(\'' . h(addslashes('Ta bort ' . $q['namn'] . ' med frågor'
                        . ((int)$q['deltagare'] ? ', ' . (int)$q['deltagare'] . ' deltagares svar' : '') . ' och bilder? Det går inte att ångra.')) . '\')">'
                    . csrf_falt() . '<input type="hidden" name="atgard" value="ta_bort"><input type="hidden" name="id" value="' . (int)$q['id'] . '">'
                    . '<button class="knapp liten fara">Ta bort</button></form>') . '</td></tr>';
        }
        echo '</table>';
    }
    echo '</section>';
    sida_slut();
}

function admin_quiz_hamta(): array
{
    $q = rad('SELECT * FROM quiz WHERE id = ? AND slinga_id = ?', [(int)($_GET['id'] ?? $_POST['id'] ?? 0), slinga()['id']]);
    if (!$q) {
        felsida(404, 'Quizet finns inte', '<a href="' . h(url('/admin/quiz')) . '">Till quizlistan</a>');
    }
    return $q;
}

/** Datum och tid från ett datetime-local-fält. */
function quiz_datum(string $v): ?string
{
    $t = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $v, new DateTimeZone(konfig('tidszon')));
    return $t ? $t->format('Y-m-d H:i:00') : null;
}

function admin_quiz_redigera(): void
{
    krav_admin();
    $q = admin_quiz_hamta();
    $id = (int)$q['id'];
    $har_svar = (bool)varde("SELECT COUNT(*) FROM quizdeltagare WHERE quiz_id = ? AND betalstatus <> 'vantar'", [$id]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $tillbaka = '/admin/quiz/redigera?id=' . $id;
        try {
            if (quiz_bestallning_post($q)) {
                till($tillbaka . '#bestall');
            }
            switch (post('atgard')) {
                case 'installningar':
                    $start = quiz_datum(post('start'));
                    $slut = quiz_datum(post('slut'));
                    if (!$start || !$slut || $slut <= $start) {
                        throw new RuntimeException('Fyll i start och slut, med slutet efter starten.');
                    }
                    q('UPDATE quiz SET namn = ?, beskrivning = ?, malgrupp = ?, kostnad = ?, start = ?, slut = ?, topplista = ? WHERE id = ?',
                        [mb_substr(post('namn') ?: $q['namn'], 0, 120), mb_substr(trim(str_replace("\r\n", "\n", post('beskrivning'))), 0, 2000) ?: null,
                            in_array(post('malgrupp'), ['Alla', 'Vuxna', 'Barn'], true) ? post('malgrupp') : 'Alla',
                            max(0, min(10000, (int)post('kostnad'))), $start, $slut, post('topplista') === 'efter' ? 'efter' : 'live', $id]);
                    satt_installning('quiz_resultatrubrik_' . $id, mb_substr(trim(post('resultatrubrik')), 0, 120));
                    satt_installning('quiz_resultattext_' . $id, mb_substr(trim(str_replace("\r\n", "\n", post('resultattext'))), 0, 1000));
                    satt_installning('quiz_resultattext_storbild_' . $id, post('resultattext_storbild') === '1' ? '1' : '0');
                    flash('Inställningarna är sparade.');
                    break;
                case 'alla_tider':
                    $t = max(5, min(600, (int)post('tid')));
                    q("UPDATE quizfragor SET tid_sek = ? WHERE quiz_id = ? AND svarstyp = 'Flerval'", [$t, $id]);
                    flash("Alla fyrvalsfrågor har nu $t sekunder (kartfrågorna är oförändrade).");
                    break;
                case 'spara_fraga':
                    $fid = (int)post('fraga_id');
                    $f = $fid ? rad('SELECT * FROM quizfragor WHERE id = ? AND quiz_id = ?', [$fid, $id]) : null;
                    if ($har_svar && $f) {
                        throw new RuntimeException('Någon har redan börjat quizet – frågorna kan inte ändras.');
                    }
                    if ($har_svar && !$f) {
                        throw new RuntimeException('Någon har redan börjat quizet – frågor kan inte läggas till.');
                    }
                    $typ = $f['svarstyp'] ?? (in_array(post('svarstyp'), ['GeoPunkt', 'GeoOmråde'], true) ? post('svarstyp') : 'Flerval');
                    $karta = $typ !== 'Flerval';
                    $text = mb_substr(trim(post('fraga')), 0, 1000);
                    if ($text === '') {
                        throw new RuntimeException('Skriv frågan.');
                    }
                    $bild = $f['bild'] ?? '';
                    $licens = mb_substr(post('bildlicens'), 0, 255);
                    if (!empty($_FILES['bild']['name'])) {
                        $ny = spara_quizbild($q, $_FILES['bild']);
                        ta_bort_quizbild($q, $bild);
                        $bild = $ny;
                    } elseif (post('ta_bort_bild') === '1') {
                        ta_bort_quizbild($q, $bild);
                        $bild = '';
                        $licens = '';
                    }
                    $tid = max(5, min(600, (int)post('tid') ?: ($karta ? QUIZ_TID_KARTA : QUIZ_TID)));
                    $visste = mb_substr(trim(post('visste_du_att')), 0, 1000) ?: null;
                    $dela = post('dela') === '1' ? 1 : 0;
                    if ($karta) {
                        if ($typ === 'GeoOmråde') {
                            $ratt = strtoupper(trim(post('ratt')));
                            if (!preg_match('/^[A-Z]{2}$/', $ratt)) {
                                throw new RuntimeException('Klicka i rätt land på kartan.');
                            }
                            [$lat, $lon, $grans] = [null, null, null];
                        } else {
                            $ratt = '';
                            $lat = post('lat') === '' ? null : (float)str_replace(',', '.', post('lat'));
                            $lon = post('lng') === '' ? null : (float)str_replace(',', '.', post('lng'));
                            $grans = max(0.1, (float)str_replace(',', '.', post('grans_km') ?: (string)QUIZ_GRANS_KM));
                        }
                        if ($f) {
                            q('UPDATE quizfragor SET fraga = ?, ratt = ?, lat = ?, lon = ?, grans_km = ?, tid_sek = ?, bild = ?, bildlicens = ?, visste_du_att = ?, dela = ? WHERE id = ?',
                                [$text, $ratt, $lat, $lon, $grans, $tid, $bild, $licens, $visste, $dela, $fid]);
                        } else {
                            q('INSERT INTO quizfragor (quiz_id, nr, svarstyp, fraga, ratt, lat, lon, grans_km, tid_sek, bild, bildlicens, visste_du_att, dela) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                                [$id, quiz_nasta_nr($id), $typ, $text, $ratt, $lat, $lon, $grans, $tid, $bild, $licens, $visste, $dela]);
                        }
                    } else {
                        $alt = [];
                        foreach (['A', 'B', 'C', 'D'] as $k) {
                            $alt[$k] = mb_substr(trim(post('alt_' . $k)), 0, 200);
                        }
                        $ratt = in_array(post('ratt'), ['A', 'B', 'C', 'D'], true) ? post('ratt') : '';
                        if (in_array('', $alt, true) || $ratt === '') {
                            throw new RuntimeException('Fyll i alla fyra alternativen och välj rätt svar.');
                        }
                        $json = json_encode($alt, JSON_UNESCAPED_UNICODE);
                        if ($f) {
                            q('UPDATE quizfragor SET fraga = ?, alt = ?, ratt = ?, tid_sek = ?, bild = ?, bildlicens = ?, visste_du_att = ?, dela = ? WHERE id = ?',
                                [$text, $json, $ratt, $tid, $bild, $licens, $visste, $dela, $fid]);
                        } else {
                            q("INSERT INTO quizfragor (quiz_id, nr, svarstyp, fraga, alt, ratt, tid_sek, bild, bildlicens, visste_du_att, dela) VALUES (?, ?, 'Flerval', ?, ?, ?, ?, ?, ?, ?, ?)",
                                [$id, quiz_nasta_nr($id), $text, $json, $ratt, $tid, $bild, $licens, $visste, $dela]);
                        }
                    }
                    flash('Frågan är sparad.');
                    $tillbaka .= '#fragor';
                    break;
                case 'ta_bort_fraga':
                case 'upp':
                case 'ner':
                    if ($har_svar) {
                        throw new RuntimeException('Någon har redan börjat quizet – frågorna kan inte ändras.');
                    }
                    quiz_numrera($id); // först, så att två frågor aldrig har samma nummer
                    $f = rad('SELECT * FROM quizfragor WHERE id = ? AND quiz_id = ?', [(int)post('fraga_id'), $id]);
                    if ($f && post('atgard') === 'ta_bort_fraga') {
                        ta_bort_quizbild($q, $f['bild']);
                        q('DELETE FROM quizfragor WHERE id = ?', [$f['id']]);
                    } elseif ($f) {
                        $granne = rad('SELECT * FROM quizfragor WHERE quiz_id = ? AND nr ' . (post('atgard') === 'upp' ? '< ? ORDER BY nr DESC' : '> ? ORDER BY nr') . ' LIMIT 1',
                            [$id, $f['nr']]);
                        if ($granne) {
                            q('UPDATE quizfragor SET nr = ? WHERE id = ?', [$granne['nr'], $f['id']]);
                            q('UPDATE quizfragor SET nr = ? WHERE id = ?', [$f['nr'], $granne['id']]);
                        }
                    }
                    quiz_numrera($id);
                    $tillbaka .= '#fragor';
                    break;
                case 'spara_pris':
                    $pid = (int)post('pris_id');
                    $p = $pid ? rad('SELECT * FROM quizpriser WHERE id = ? AND quiz_id = ?', [$pid, $id]) : null;
                    $text = mb_substr(trim(post('text')), 0, 300);
                    if ($text === '') {
                        throw new RuntimeException('Skriv vad priset är.');
                    }
                    $plac = max(1, min(99, (int)post('placering') ?: 1));
                    $bild = $p['bild'] ?? '';
                    if (!empty($_FILES['bild']['name'])) {
                        $ny = spara_quizbild($q, $_FILES['bild']);
                        ta_bort_quizbild($q, $bild);
                        $bild = $ny;
                    } elseif (post('ta_bort_bild') === '1') {
                        ta_bort_quizbild($q, $bild);
                        $bild = '';
                    }
                    if ($p) {
                        q('UPDATE quizpriser SET placering = ?, text = ?, bild = ? WHERE id = ?', [$plac, $text, $bild, $pid]);
                    } else {
                        q('INSERT INTO quizpriser (quiz_id, placering, text, bild) VALUES (?, ?, ?, ?)', [$id, $plac, $text, $bild]);
                    }
                    flash('Priset är sparat.');
                    $tillbaka .= '#priser';
                    break;
                case 'ta_bort_pris':
                    $p = rad('SELECT * FROM quizpriser WHERE id = ? AND quiz_id = ?', [(int)post('pris_id'), $id]);
                    if ($p) {
                        ta_bort_quizbild($q, $p['bild']);
                        q('DELETE FROM quizpriser WHERE id = ?', [$p['id']]);
                    }
                    $tillbaka .= '#priser';
                    break;
                case 'publicera':
                    $fel = quiz_kontroll($q);
                    if ($fel) {
                        throw new RuntimeException('Quizet kan inte publiceras: ' . implode(' ', $fel));
                    }
                    q("UPDATE quiz SET status = 'klar' WHERE id = ?", [$id]);
                    flash('Quizet är publicerat och öppnar ' . quiz_tid_text($q['start']) . '. Skriv ut QR-koden!');
                    break;
                case 'utkast':
                    q("UPDATE quiz SET status = 'utkast' WHERE id = ?", [$id]);
                    flash('Quizet är ett utkast igen och syns inte för deltagarna.');
                    break;
                case 'ta_bort':
                    quiz_radera($q);
                    flash('Quizet "' . $q['namn'] . '" är borttaget, med alla svar.');
                    till('/admin/quiz');
            }
        } catch (RuntimeException $e) {
            flash($e->getMessage());
        }
        till($tillbaka);
    }

    $fragor = quiz_fragor($id);
    $lage = quiz_lage($q);
    admin_start('Quiz – ' . $q['namn'], ['karta' => true]);
    $dt = fn(string $v) => str_replace(' ', 'T', substr($v, 0, 16));
    echo '<section class="kort"><p><a href="' . h(url('/admin/quiz')) . '">← Alla quiz</a></p><h1>' . h($q['namn']) . '</h1>'
        . '<p>Status: <strong>' . h(['fore' => $q['status'] === 'klar' ? 'publicerat – öppnar ' . quiz_tid_text($q['start']) : 'utkast', 'oppet' => 'öppet', 'stangt' => 'stängt'][$lage]) . '</strong>'
        . ' · Adress: <a href="' . h(quiz_adress($q)) . '" target="_blank">' . h(quiz_adress($q)) . '</a></p>'
        . quiz_vilande_info(slinga())
        . '<p><a class="knapp sekundar" href="' . h(url('/admin/quiz/affisch?id=' . $id)) . '" target="_blank">Skriv ut QR-kod</a> '
        . '<a class="knapp sekundar" href="' . h(url('/q/' . $q['kod'] . '/storbild')) . '" target="_blank">Storbild (projektor/TV)</a> '
        . '<a class="knapp sekundar" href="' . h(url('/admin/quiz/resultat?id=' . $id)) . '">Resultat</a></p>';
    if ($har_svar) {
        echo '<p class="varning">Någon har redan börjat quizet, så frågorna går inte att ändra längre. Tider och texter går att ändra.</p>';
    }
    $fel = quiz_kontroll($q);
    if ($q['status'] === 'utkast') {
        echo $fel ? '<div class="varning"><strong>Innan quizet kan publiceras:</strong><ul><li>' . implode('</li><li>', array_map('h', $fel)) . '</li></ul></div>'
            : '<form method="post">' . csrf_falt() . '<input type="hidden" name="id" value="' . $id . '"><button class="knapp stor" name="atgard" value="publicera">Publicera quizet</button></form>';
    } else {
        echo '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="id" value="' . $id . '"><button class="knapp liten sekundar" name="atgard" value="utkast">Gör till utkast igen</button></form>';
    }
    echo '</section>';

    // Inställningar
    echo '<section class="kort"><h2>Inställningar</h2><form method="post" class="formular">' . csrf_falt()
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="atgard" value="installningar">'
        . '<label class="falt"><span>Namn</span><input name="namn" value="' . h($q['namn']) . '" required></label>'
        . '<label class="falt"><span>Beskrivning (visas på quizets startsida)</span><textarea name="beskrivning" rows="3">' . h((string)$q['beskrivning']) . '</textarea></label>'
        . '<label class="falt"><span>Rubrik på resultatsidan (frivillig)</span><input name="resultatrubrik" maxlength="120" value="' . h(quiz_resultattext($id)[0]) . '"></label>'
        . '<label class="falt"><span>Text på resultatsidan (frivillig, visas med en knapp till tipspromenaden – töm fältet för att ta bort rutan)</span>'
        . '<textarea name="resultattext" rows="5" maxlength="1000">' . h(quiz_resultattext($id)[1]) . '</textarea></label>'
        . '<label class="kryss"><input type="checkbox" name="resultattext_storbild" value="1"' . (quiz_resultattext_storbild($id) ? ' checked' : '') . '><span><strong>Visa även på storbilden</strong>'
        . ' – överst, ovanför topplistan. Är storbilden redan öppen behöver den laddas om när texten har ändrats.</span></label>'
        . '<div class="formular rad"><label class="falt"><span>Öppnar</span><input type="datetime-local" name="start" value="' . h($dt($q['start'])) . '" required></label>'
        . '<label class="falt"><span>Stänger</span><input type="datetime-local" name="slut" value="' . h($dt($q['slut'])) . '" required></label>'
        . '<label class="falt"><span>För</span><select name="malgrupp">';
    foreach (['Alla' => 'Alla', 'Vuxna' => 'Vuxna', 'Barn' => 'Barn'] as $k => $t) {
        echo '<option value="' . $k . '"' . ($q['malgrupp'] === $k ? ' selected' : '') . '>' . $t . '</option>';
    }
    echo '</select></label></div>'
        . '<fieldset class="val"><legend>Topplistan</legend>'
        . '<label class="kryss"><input type="radio" name="topplista" value="live"' . ($q['topplista'] === 'live' ? ' checked' : '') . '><span><strong>Synlig och live</strong> – deltagarna och storbilden ser listan medan quizet pågår</span></label>'
        . '<label class="kryss"><input type="radio" name="topplista" value="efter"' . ($q['topplista'] === 'efter' ? ' checked' : '') . '><span><strong>Dold tills quizet stängt</strong> – listan visas först efter sluttiden</span></label></fieldset>'
        . '<label class="falt kort-falt"><span>Kostnad att vara med (kr, 0 = gratis)</span><input type="number" name="kostnad" min="0" max="10000" value="' . (int)$q['kostnad'] . '"></label>'
        . '<p class="hjalp">' . (betalning_aktiv()
            ? 'Betalas med Swish till ' . h(slinga()['swish_nummer']) . ' när deltagaren trycker Starta. Klockan startar först efter betalningen.'
            : 'Tipsets Swish är inte påslaget än, så quizet är gratis (testläge) tills det är det. Beloppet visas ändå för deltagarna.') . '</p>'
        . '<button class="knapp">Spara</button></form></section>';

    // Priser
    $priser = quiz_priser($id);
    echo '<section class="kort" id="priser"><h2>Priser</h2><p class="hjalp">Ett pris per placering, med text och en bild om du vill. Visas på quizets startsida och på storbilden.</p>';
    foreach ($priser as $p) {
        echo '<div class="kort inre quizpris">' . ($p['bild'] !== '' ? '<img class="quizbild-liten" src="' . h(quiz_bild_url($q, $p['bild'])) . '" alt="">' : '')
            . '<p><strong>' . h(placering_text((int)$p['placering'])) . ' plats:</strong> ' . h($p['text']) . '</p>'
            . '<details><summary>Ändra</summary>' . quiz_prisform($q, $p) . '</details>'
            . '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="pris_id" value="' . (int)$p['id'] . '">'
            . '<button class="knapp liten sekundar fara" name="atgard" value="ta_bort_pris" onclick="return confirm(\'Ta bort priset?\')">Ta bort</button></form></div>';
    }
    $nasta = $priser ? (int)max(array_column($priser, 'placering')) + 1 : 1;
    echo '<details class="kort inre"' . ($priser ? '' : ' open') . '><summary><strong>+ Nytt pris</strong></summary>'
        . quiz_prisform($q, ['id' => 0, 'placering' => $nasta, 'text' => '', 'bild' => '']) . '</details></section>';

    // Frågor
    $vanliga = array_values(array_filter($fragor, fn($f) => $f['svarstyp'] === 'Flerval'));
    $antal_karta = count($fragor) - count($vanliga);
    echo '<section class="kort" id="fragor"><h2>Frågor (' . count($fragor) . ($antal_karta ? ', varav ' . $antal_karta . ' på kartan' : '') . ')</h2>'
        . '<p class="hjalp">Kartfrågor kan ligga var som helst. <strong>Punktfråga:</strong> deltagaren drar nålen till en plats och får poäng inom gränsen. '
        . '<strong>Landfråga:</strong> poäng om nålen hamnar i rätt land. Vid lika poäng vinner den som sammanlagt var närmast i punktfrågorna, '
        . 'och vid lika även där den som hade kortast total tid. Quizet behöver minst en punktfråga.</p>';
    if (!$har_svar) {
        echo '<p><a class="knapp sekundar" href="' . h(url('/admin/quiz/bank?id=' . $id)) . '">Hämta frågor ur quizbanken</a> '
            . '<a class="knapp sekundar" href="#bestall">Beställ frågor av frågeagenten</a></p>';
    }
    if (!$har_svar && $vanliga) {
        echo '<form method="post" class="formular rad">' . csrf_falt() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="atgard" value="alla_tider">'
            . '<label class="falt"><span>Samma tidsgräns för alla frågor (sekunder)</span><input name="tid" type="number" min="5" max="600" value="' . QUIZ_TID . '"></label>'
            . '<button class="knapp sekundar">Sätt för alla</button></form>';
    }
    foreach ($fragor as $i => $f) {
        echo quiz_fragekort($q, $f, $har_svar, $i === 0, $i === count($fragor) - 1);
    }
    if (!$har_svar) {
        echo '<details class="kort inre"' . ($fragor ? '' : ' open') . '><summary><strong>+ Ny fyrvalsfråga</strong></summary>' . quiz_frageform($q, null) . '</details>'
            . '<details class="kort inre"><summary><strong>+ Ny punktfråga på kartan</strong></summary>' . quiz_frageform($q, null, 'GeoPunkt') . '</details>'
            . '<details class="kort inre"><summary><strong>+ Ny landfråga på kartan</strong></summary>' . quiz_frageform($q, null, 'GeoOmråde') . '</details>';
    }
    echo '</section>';

    echo quiz_bestallning_html($q, $har_svar);

    echo '<section class="kort"><h2>Ta bort quizet</h2>' . ($lage === 'oppet' ? '<p>Quizet är öppet och kan tas bort när det har stängt.</p>'
        : '<form method="post" onsubmit="return confirm(\'Quizet, alla frågor och alla svar tas bort. Det går inte att ångra. Fortsätta?\')">'
        . csrf_falt() . '<input type="hidden" name="id" value="' . $id . '"><button class="knapp fara" name="atgard" value="ta_bort">Ta bort quizet</button></form>') . '</section>';
    sida_slut();
}

function quiz_prisform(array $q, array $p): string
{
    return '<form method="post" enctype="multipart/form-data" class="formular">' . csrf_falt()
        . '<input type="hidden" name="id" value="' . (int)$q['id'] . '"><input type="hidden" name="atgard" value="spara_pris"><input type="hidden" name="pris_id" value="' . (int)$p['id'] . '">'
        . '<div class="formular rad"><label class="falt kort-falt"><span>Placering</span><input type="number" name="placering" min="1" max="99" value="' . (int)$p['placering'] . '" required></label>'
        . '<label class="falt"><span>Priset</span><input name="text" value="' . h($p['text']) . '" maxlength="300" required placeholder="T.ex. Presentkort 500 kr hos Sportshopen"></label></div>'
        . '<label class="falt"><span>' . ($p['bild'] !== '' ? 'Byt bild' : 'Bild (valfri)') . '</span><input type="file" name="bild" accept="image/jpeg,image/png,image/webp"></label>'
        . ($p['bild'] !== '' ? '<label class="kryss"><input type="checkbox" name="ta_bort_bild" value="1"><span>Ta bort bilden</span></label>' : '')
        . '<button class="knapp">' . ($p['id'] ? 'Spara priset' : 'Lägg till priset') . '</button></form>';
}

/** En fråga i admins lista: visning och, om inget svar finns, ett redigeringsformulär. */
function quiz_fragekort(array $q, array $f, bool $last, bool $forst, bool $sist): string
{
    $sort = ['GeoPunkt' => '🗺️ Punktfråga: ', 'GeoOmråde' => '🗺️ Landfråga: '][$f['svarstyp']] ?? '';
    $ut = '<div class="kort inre quizfraga"><div class="quizfraga-huvud"><strong>' . (int)$f['nr'] . '.</strong> ' . h($sort)
        . (trim($f['fraga']) !== '' ? h($f['fraga']) : '<em class="fel">frågetext saknas</em>') . ' <small>(' . (int)$f['tid_sek'] . ' s)</small>';
    if (!$last) {
        $knapp = fn(string $atg, string $t, bool $av = false) => '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="id" value="' . (int)$q['id'] . '">'
            . '<input type="hidden" name="fraga_id" value="' . (int)$f['id'] . '"><button class="knapp liten sekundar' . ($atg === 'ta_bort_fraga' ? ' fara' : '') . '" name="atgard" value="' . $atg . '"'
            . ($av ? ' disabled' : '') . ($atg === 'ta_bort_fraga' ? ' onclick="return confirm(\'Ta bort frågan?\')"' : '') . '>' . $t . '</button></form>';
        $ut .= ' <span class="knapprad">' . $knapp('upp', '↑', $forst) . $knapp('ner', '↓', $sist) . $knapp('ta_bort_fraga', 'Ta bort') . '</span>';
    }
    $ut .= '</div>' . quiz_fragevisning($q, $f, false);
    if (!$last) {
        $ut .= '<details><summary>Ändra</summary>' . quiz_frageform($q, $f) . '</details>';
    }
    return $ut . '</div>';
}

function quiz_fragevisning(array $q, array $f, bool $med_text = true): string
{
    $ut = $med_text ? '<p><strong>' . h($f['fraga']) . '</strong></p>' : '';
    if ($f['bild'] !== '') {
        $ut .= '<img class="quizbild-liten" src="' . h(quiz_bild_url($q, $f['bild'])) . '" alt="">';
    }
    if ($f['svarstyp'] === 'GeoPunkt') {
        $ut .= '<p>' . ($f['lat'] === null ? '<strong class="fel">Ingen plats vald</strong>' : 'Plats: ' . h(sprintf('%.4f, %.4f', $f['lat'], $f['lon'])))
            . ' · gräns ' . h((string)(float)$f['grans_km']) . ' km · ' . (int)$f['tid_sek'] . ' s</p>';
    } elseif ($f['svarstyp'] === 'GeoOmråde') {
        $ut .= '<p>' . (preg_match('/^[A-Z]{2}$/', $f['ratt']) ? 'Rätt land: <strong>' . h(landnamn($f['ratt'])) . '</strong>' : '<strong class="fel">Inget land valt</strong>')
            . ' · ' . (int)$f['tid_sek'] . ' s</p>';
    } else {
        $ut .= '<ul class="altlista">';
        foreach (json_decode($f['alt'] ?? '', true) ?: [] as $k => $a) {
            $ut .= '<li' . ($k === $f['ratt'] ? ' class="ratt"' : '') . '>' . h($k) . ': ' . h($a) . ($k === $f['ratt'] ? ' ✓' : '') . '</li>';
        }
        $ut .= '</ul>';
    }
    return $ut;
}

/** Sökruta ovanför en kartfrågas karta (admin.js gör sökningen och sätter nålen). */
function quiz_platssok(string $hjalp): string
{
    return '<div class="platssok" data-platssok="' . h(url('/admin/quiz/sok-plats')) . '"><input type="search" placeholder="T.ex. Brunnsparken Ronneby" data-platssok-text>'
        . '<button type="button" class="knapp liten sekundar" data-platssok-knapp>Sök</button></div><ul class="platstraffar" data-platssok-traffar hidden></ul>'
        . '<p class="hjalp">' . h($hjalp) . '</p>';
}

function quiz_frageform(array $q, ?array $f, string $typ = 'Flerval'): string
{
    $typ = $f['svarstyp'] ?? $typ;
    $karta = $typ !== 'Flerval';
    $alt = $f ? (json_decode($f['alt'] ?? '', true) ?: []) : [];
    $ut = '<form method="post" enctype="multipart/form-data" class="formular">' . csrf_falt()
        . '<input type="hidden" name="id" value="' . (int)$q['id'] . '"><input type="hidden" name="atgard" value="spara_fraga">'
        . '<input type="hidden" name="fraga_id" value="' . (int)($f['id'] ?? 0) . '"><input type="hidden" name="svarstyp" value="' . h($typ) . '">'
        . '<label class="falt"><span>' . ($typ === 'GeoPunkt' ? 'Frågan (t.ex. "Var ligger klubbens första hemmaplan?")'
            : ($typ === 'GeoOmråde' ? 'Frågan (t.ex. "I vilket land ligger Machu Picchu?")' : 'Frågan')) . '</span>'
        . '<textarea name="fraga" rows="2" required>' . h($f['fraga'] ?? '') . '</textarea></label>';
    if ($typ === 'GeoOmråde') {
        $kod = preg_match('/^[A-Z]{2}$/', (string)($f['ratt'] ?? '')) ? $f['ratt'] : '';
        $ut .= quiz_platssok('Sök ett land eller en plats i landet, eller klicka någonstans i rätt land på kartan.')
            . '<div class="platsval" data-platsval data-land="' . h(url('/admin/quiz/land')) . '"></div>'
            . '<input type="hidden" name="ratt" value="' . h($kod) . '" data-landkod>'
            . '<p>Rätt land: <strong data-landnamn>' . ($kod !== '' ? h(landnamn($kod)) : 'inget valt än') . '</strong></p>';
    } elseif ($karta) {
        $ut .= quiz_platssok('Sök platsen, eller klicka på kartan där rätt plats är. Klicka igen för att flytta nålen.')
            . '<div class="platsval" data-platsval></div>'
            . '<div class="formular rad"><label class="falt"><span>Latitud</span><input name="lat" data-lat value="' . h(($f['lat'] ?? null) === null ? '' : (string)(float)$f['lat']) . '" inputmode="decimal"></label>'
            . '<label class="falt"><span>Longitud</span><input name="lng" data-lng value="' . h(($f['lon'] ?? null) === null ? '' : (string)(float)$f['lon']) . '" inputmode="decimal"></label>'
            . '<label class="falt"><span>Poäng inom (km)</span><input name="grans_km" value="' . h((string)(float)($f['grans_km'] ?? QUIZ_GRANS_KM)) . '" inputmode="decimal"></label></div>';
    } else {
        $ut .= '<div class="altfalt">';
        foreach (['A', 'B', 'C', 'D'] as $k) {
            $ut .= '<label class="altrad"><input type="radio" name="ratt" value="' . $k . '"' . (($f['ratt'] ?? '') === $k ? ' checked' : '') . ' required title="Rätt svar">'
                . '<span>' . $k . '</span><input name="alt_' . $k . '" value="' . h($alt[$k] ?? '') . '" required maxlength="200"></label>';
        }
        $ut .= '</div><p class="hjalp">Markera rätt svar med rundeln framför alternativet. Korta alternativ går snabbast att läsa.</p>';
    }
    $ut .= '<div class="formular rad"><label class="falt"><span>Tidsgräns (sekunder)</span><input type="number" name="tid" min="5" max="600" value="'
        . (int)($f['tid_sek'] ?? ($karta ? QUIZ_TID_KARTA : QUIZ_TID)) . '"></label>'
        . '<label class="falt"><span>' . (($f['bild'] ?? '') !== '' ? 'Byt bild' : 'Bild (valfri)') . '</span><input type="file" name="bild" accept="image/jpeg,image/png,image/webp"></label></div>';
    if (($f['bild'] ?? '') !== '') {
        $ut .= '<label class="kryss"><input type="checkbox" name="ta_bort_bild" value="1"><span>Ta bort bilden</span></label>';
    }
    $ut .= '<label class="falt"><span>Bildens fotograf/licens (om bilden inte är din egen)</span><input name="bildlicens" value="' . h($f['bildlicens'] ?? '') . '"></label>'
        . '<label class="falt"><span>"Visste du att" (valfritt, visas med rätt svar när quizet stängt)</span><textarea name="visste_du_att" rows="2">' . h((string)($f['visste_du_att'] ?? '')) . '</textarea></label>'
        . (($f['bank_id'] ?? null) === null
            ? '<label class="kryss"><input type="checkbox" name="dela" value="1"' . (!empty($f['dela']) ? ' checked' : '') . '><span>Dela med andra tips i quizbanken när quizet har stängt '
                . '(inte frågor som bara handlar om er ort)</span></label>'
            : '<p class="hjalp">Frågan kommer från quizbanken.</p>')
        . '<button class="knapp">' . ($f ? 'Spara frågan' : 'Lägg till frågan') . '</button></form>';
    return $ut;
}

/** Landet där admin klickade på kartan (landfrågor). JSON: kod och namn. */
function admin_quiz_land(): void
{
    krav_admin();
    $lat = (float)($_GET['lat'] ?? 0);
    $lon = (float)($_GET['lon'] ?? 0);
    $kod = land_for_punkt($lat, $lon);
    if ($kod === null) {
        json_svar(['fel' => 'Kartan kunde inte slå upp landet just nu. Försök igen om en stund.'], 503);
    }
    if ($kod === '') {
        json_svar(['fel' => 'Där finns inget land (havet?). Klicka inne i landet.'], 404);
    }
    json_svar(['ok' => true, 'kod' => $kod, 'namn' => landnamn($kod)]);
}

/**
 * Söker en plats på namn (kartfrågornas sökruta), via Nominatim. Svaren sparas ett dygn.
 * JSON: traffar = [{namn, lat, lon, land}], högst fem.
 */
function admin_quiz_sok_plats(): void
{
    krav_admin();
    $fraga = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
    if (mb_strlen($fraga) < 2) {
        json_svar(['fel' => 'Skriv minst två tecken.'], 400);
    }
    $nyckel = 'platssok:' . md5(mb_strtolower($fraga));
    $cache = json_decode(installning($nyckel), true);
    if (is_array($cache) && ($cache['tid'] ?? 0) > time() - 86400) {
        json_svar(['ok' => true, 'traffar' => $cache['traffar']]);
    }
    $url = preg_replace('~/reverse(\.php)?$~', '/search', (string)konfig('nominatim_url')) . '?'
        . http_build_query(['q' => $fraga, 'format' => 'jsonv2', 'limit' => 5, 'addressdetails' => 1]);
    $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' =>
        'User-Agent: Veckotipset/1.0 (' . (konfig('nominatim_kontakt') ?: 'tipspromenad') . ")\r\nAccept-Language: sv\r\n"]]);
    $svar = @file_get_contents($url, false, $ctx);
    $data = $svar === false ? null : json_decode($svar, true);
    if (!is_array($data)) {
        json_svar(['fel' => 'Kartsökningen svarar inte just nu. Försök igen om en stund, eller klicka på kartan.'], 503);
    }
    $traffar = [];
    foreach ($data as $t) {
        if (!isset($t['lat'], $t['lon'])) {
            continue;
        }
        $traffar[] = ['namn' => mb_substr((string)($t['display_name'] ?? ''), 0, 200), 'lat' => round((float)$t['lat'], 6), 'lon' => round((float)$t['lon'], 6),
            'land' => strtoupper((string)($t['address']['country_code'] ?? ''))];
    }
    satt_installning($nyckel, json_encode(['tid' => time(), 'traffar' => $traffar], JSON_UNESCAPED_UNICODE));
    json_svar(['ok' => true, 'traffar' => $traffar]);
}

/** Utskrivbar affisch med quizets QR-kod. */
function admin_quiz_affisch(): void
{
    krav_admin();
    $q = admin_quiz_hamta();
    $s = slinga();
    $adress = quiz_adress($q);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="sv"><head><meta charset="utf-8"><title>QR – ' . h($q['namn']) . '</title>'
        . '<link rel="stylesheet" href="' . h(url('/assets/app.css?v=' . TILLGANGSVERSION)) . '">' . tema_css($s)
        . '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script></head><body class="utskrift">'
        . '<div class="quizaffisch">' . (logga_url($s) !== '' ? '<img class="presentationslogga" src="' . h(logga_url($s)) . '" alt="">' : '')
        . '<div class="lappnamn">' . h($q['namn']) . '</div><p class="affischtid">' . h(quiz_tid_text($q['start'])) . ' – ' . h(quiz_tid_text($q['slut'])) . '</p>'
        . '<div class="qr" data-qr="' . h($adress) . '"></div><div class="lapptext">Skanna med mobilkameran eller appen och var med!</div>'
        . '<div class="lapptext">' . h($s['namn']) . '</div></div>'
        . '<script>document.querySelectorAll("[data-qr]").forEach(function(e){new QRCode(e,{text:e.dataset.qr,width:460,height:460,correctLevel:QRCode.CorrectLevel.M})});</script></body></html>';
}

/**
 * Raderar en deltagares svar, poäng, tid och vinnarbild i quizet, för gott. Är quizet öppet kan deltagaren göra om det.
 * Har deltagaren betalat behålls raden utan svar, så att hen inte behöver betala igen. Pågår betalningen (vantar) görs inget.
 * Returnerar deltagarens namn, eller null om inget raderades.
 */
function quizdeltagare_radera(array $q, int $qd_id): ?string
{
    $qd = rad('SELECT qd.*, d.namn FROM quizdeltagare qd JOIN deltagare d ON d.id = qd.deltagare_id WHERE qd.id = ? AND qd.quiz_id = ?', [$qd_id, $q['id']]);
    if (!$qd || $qd['betalstatus'] === 'vantar') {
        return null;
    }
    foreach (rader('SELECT * FROM quizbilder WHERE quizdeltagare_id = ?', [$qd['id']]) as $b) {
        quizbild_ta_bort($b);
    }
    q('DELETE FROM quizsvar WHERE quizdeltagare_id = ?', [$qd['id']]);
    if ($qd['betalstatus'] === 'betald') {
        q('UPDATE quizdeltagare SET klar = NULL, poang = 0, geo_km = NULL, geo_saknas = 0, total_tid = 0 WHERE id = ?', [$qd['id']]);
    } else {
        q('DELETE FROM quizdeltagare WHERE id = ?', [$qd['id']]);
    }
    return $qd['namn'];
}

/** Raderaknappen på en rad i quizets resultatlista. */
function quizdeltagare_radera_knapp(array $q, array $r): string
{
    $fraga = 'Radera resultatet för ' . $r['namn'] . ' i ' . $q['namn'] . '? Svaren, poängen och en eventuell vinnarbild försvinner. Det går inte att ångra.';
    return '<form method="post" class="inline" onsubmit="return confirm(\'' . h(addslashes($fraga)) . '\')">' . csrf_falt()
        . '<input type="hidden" name="radera_deltagare" value="' . (int)$r['id'] . '"><button class="knapp liten fara">Radera</button></form>';
}

function admin_quiz_resultat(): void
{
    krav_admin();
    $q = admin_quiz_hamta();
    admin_quizbilder_atgard($q);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('radera_deltagare') !== '') {
        kontrollera_csrf();
        $namn = quizdeltagare_radera($q, (int)post('radera_deltagare'));
        flash($namn === null ? 'Resultatet hittades inte, eller så pågår betalningen.'
            : 'Resultatet för ' . $namn . ' är raderat.' . (quiz_lage($q) === 'oppet' ? ' Quizet är öppet, så det går att göra om från början.' : ''));
        till('/admin/quiz/resultat?id=' . $q['id']);
    }
    quiz_ratta_om_land((int)$q['id']);
    $antal = count(quiz_fragor((int)$q['id']));
    admin_start('Resultat – ' . $q['namn']);
    echo '<section class="kort"><p><a href="' . h(url('/admin/quiz/redigera?id=' . $q['id'])) . '">← ' . h($q['namn']) . '</a></p><h1>Resultat</h1>'
        . '<p>' . (int)varde('SELECT COUNT(*) FROM quizdeltagare WHERE quiz_id = ?', [$q['id']]) . ' har startat, '
        . (int)varde('SELECT COUNT(*) FROM quizdeltagare WHERE quiz_id = ? AND klar IS NOT NULL', [$q['id']]) . ' är klara. '
        . 'Rangordning: flest rätt, sedan kortast sammanlagt avstånd i punktfrågorna på kartan (den som saknar svar på någon hamnar efter), sedan kortast total tid.</p>';
    $bet = rad("SELECT COUNT(*) n, COALESCE(SUM(belopp), 0) kr FROM betalningar WHERE quiz_id = ? AND status = 'PAID'", [$q['id']]);
    $vantar = (int)varde("SELECT COUNT(*) FROM quizdeltagare WHERE quiz_id = ? AND betalstatus = 'vantar'", [$q['id']]);
    if ((int)$bet['n'] || $vantar) {
        echo '<p>Swish: <strong>' . (int)$bet['n'] . ' betalningar, ' . (int)$bet['kr'] . ' kr</strong>'
            . ($vantar ? ' · ' . $vantar . ' har inte betalat klart' : '') . '.</p>';
    }
    $lista = rader('SELECT qd.*, d.namn, d.telefon, d.epost FROM quizdeltagare qd JOIN deltagare d ON d.id = qd.deltagare_id
                    WHERE qd.quiz_id = ? AND qd.klar IS NOT NULL ORDER BY ' . QUIZ_ORDNING, [$q['id']]);
    if ($lista) {
        echo '<table class="tabell"><tr><th>#</th><th>Namn</th><th>Poäng</th><th>Avstånd på kartan</th><th>Tid</th><th>Kontakt</th><th></th></tr>';
        foreach ($lista as $i => $r) {
            echo '<tr><td>' . ($i + 1) . '</td><td>' . h($r['namn']) . '</td><td>' . (int)$r['poang'] . ' av ' . $antal . '</td>'
                . '<td>' . ($r['geo_km'] === null ? '–' : h(number_format((float)$r['geo_km'], 1, ',', ' ')) . ' km')
                . ((int)$r['geo_saknas'] ? ' <small>(' . (int)$r['geo_saknas'] . ' utan svar)</small>' : '') . '</td>'
                . '<td>' . h(quiz_tid_format((int)$r['total_tid'])) . '</td>'
                . '<td>' . h(visa_telefon($r['telefon'])) . ($r['epost'] !== '' ? '<br><small>' . h($r['epost']) . '</small>' : '') . '</td>'
                . '<td>' . quizdeltagare_radera_knapp($q, $r) . '</td></tr>';
        }
        echo '</table>';
    } else {
        echo '<p>Ingen är klar än.</p>';
    }
    $ej_klara = rader('SELECT qd.*, d.namn, d.telefon, d.epost,
                           (SELECT COUNT(*) FROM quizsvar s WHERE s.quizdeltagare_id = qd.id AND s.svarad IS NOT NULL) AS besvarade
                       FROM quizdeltagare qd JOIN deltagare d ON d.id = qd.deltagare_id
                       WHERE qd.quiz_id = ? AND qd.klar IS NULL ORDER BY qd.startad DESC', [$q['id']]);
    if ($ej_klara) {
        echo '<h2>Har börjat men är inte klara</h2><table class="tabell"><tr><th>Namn</th><th>Började</th><th>Besvarade</th><th>Kontakt</th><th></th></tr>';
        foreach ($ej_klara as $r) {
            $betald = $r['betalstatus'] === 'betald';
            echo '<tr><td>' . h($r['namn']) . '</td><td>' . h(substr($r['startad'], 0, 16)) . '</td>'
                . '<td>' . ($r['betalstatus'] === 'vantar' ? 'Väntar på betalning' : (int)$r['besvarade'] . ' av ' . $antal . ($betald ? ' <small>(betald)</small>' : '')) . '</td>'
                . '<td>' . h(visa_telefon($r['telefon'])) . ($r['epost'] !== '' ? '<br><small>' . h($r['epost']) . '</small>' : '') . '</td>'
                // En betald rad utan svar finns bara kvar för att betalningen ska gälla: inget mer att radera
                . '<td>' . ($r['betalstatus'] === 'vantar' || ($betald && !(int)$r['besvarade']) ? '' : quizdeltagare_radera_knapp($q, $r)) . '</td></tr>';
        }
        echo '</table>';
    }
    if ($lista || $ej_klara) {
        echo '<p class="hjalp">Radera tar bort svaren i det här quizet för gott. Är quizet öppet kan personen göra om det från början. '
            . 'Den som har betalat behöver inte betala igen. Kontot och andra resultat påverkas inte.</p>';
    }
    echo '</section>' . admin_quizbilder($q);
    sida_slut();
}

/** Upplysning i admin när tipset är vilande: quizen fungerar ändå, men inte promenaden. */
function quiz_vilande_info(array $s): string
{
    return $s['aktiv'] ? '' : '<p class="varning">⏸ ' . h($s['namn']) . ' är vilande. Quizen fungerar ändå: deltagarna kan registrera sig, '
        . 'logga in och spela när quizet är öppet. Tipspromenaden och tipsets övriga sidor är stängda.</p>';
}

function quiz_tid_format(int $s): string
{
    return intdiv($s, 60) . ':' . str_pad((string)($s % 60), 2, '0', STR_PAD_LEFT);
}

// ================================================================== deltagare
/** Quizets startsida: beskrivning, tider, och start- eller registreringsknapp. */
function sida_quiz(string $kod): void
{
    $q = hamta_quiz($kod);
    if (!$q || $q['status'] !== 'klar') {
        felsida(404, 'Quizet finns inte', 'QR-koden pekar på ett quiz som inte finns eller inte är publicerat än.');
    }
    $d = deltagare();
    $qd = $d ? rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]) : null;
    if ($qd && quiz_upplast($qd) && quiz_lage($q) === 'oppet') {
        till('/q/' . $q['kod'] . ($qd['klar'] ? '/resultat' : '/spela'));
    }
    $lage = quiz_lage($q);
    $antal = count(quiz_fragor((int)$q['id']));
    sida_start($q['namn'], ['nocache' => true]);
    $lu = logga_url(slinga());
    echo '<section class="kort hero quizstart">' . ($lu !== '' ? '<img class="presentationslogga" src="' . h($lu) . '" alt="">' : '')
        . '<h1>' . h($q['namn']) . '</h1>'
        . ($q['beskrivning'] ? '<p>' . nl2br(h($q['beskrivning'])) . '</p>' : '')
        . '<p class="status">' . $antal . ' frågor, en i taget, med tidsgräns. Kartfrågorna avgör vid lika poäng. '
        . ($q['malgrupp'] !== 'Alla' ? 'För ' . h(mb_strtolower($q['malgrupp'])) . '. ' : '') . h(quiz_kostnad_text($q)) . '</p>'
        . '<p>Öppet <strong>' . h(quiz_tid_text($q['start'])) . '</strong> till <strong>' . h(quiz_tid_text($q['slut'])) . '</strong>.</p>';
    if ($lage === 'fore') {
        echo '<p class="varning">Quizet har inte öppnat än. Kom tillbaka ' . h(quiz_tid_text($q['start'])) . '.</p>';
    } elseif ($lage === 'stangt') {
        echo '<p class="varning">Quizet är stängt.</p><p><a class="knapp stor" href="' . h(url('/q/' . $q['kod'] . '/resultat')) . '">Se resultatet</a></p>';
    } elseif ($d) {
        $betala = (int)$q['kostnad'] > 0 && betalning_aktiv();
        if ($qd && !quiz_upplast($qd)) {
            echo '<p class="varning">Betalningen är inte klar än. Försök igen, så öppnas Swish.</p>';
        }
        echo '<form method="post" action="' . h(url('/q/' . $q['kod'] . '/start')) . '">' . csrf_falt()
            . '<button class="knapp stor">' . ($betala ? 'Betala ' . (int)$q['kostnad'] . ' kr med Swish och starta' : 'Starta quizet') . '</button></form>'
            . '<p class="hjalp">Du är med som <strong>' . h($d['namn']) . '</strong>. Inte du? <a href="' . h(url('/logga-ut?quiz=' . $q['kod'])) . '">Byt person</a>. '
            . 'Klockan för varje fråga startar först när du trycker Visa frågan.</p>';
    } else {
        echo '<p><a class="knapp stor" href="' . h(url('/q/' . $q['kod'] . '/registrera')) . '">Var med</a></p>'
            . '<p class="hjalp">Har du gått ' . h(slinga()['namn']) . ' förut? <a href="' . h(url('/logga-in?quiz=' . $q['kod'])) . '">Logga in med e-post</a>.</p>';
    }
    if (quiz_lista_synlig($q) && $lage !== 'stangt') {
        echo '<p><a href="' . h(url('/q/' . $q['kod'] . '/resultat')) . '">Se topplistan</a></p>';
    }
    echo '</section>';
    if ($priser = quiz_priser((int)$q['id'])) {
        echo '<section class="kort"><h2>Priser</h2>' . quiz_priser_html($q, $priser) . '</section>';
    }
    sida_slut();
}

/** Registrering till quizet med samma konto som i tipset (namn, telefon, e-post, villkor). */
function sida_quiz_registrera(string $kod): void
{
    $q = hamta_quiz($kod);
    if (!$q || $q['status'] !== 'klar') {
        felsida(404, 'Quizet finns inte', '');
    }
    $d = deltagare();
    if ($d) {
        till('/q/' . $q['kod']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_GET['ny'])) {
        sida_varit_med($q['namn'], '/logga-in?quiz=' . $q['kod'], '/q/' . $q['kod'] . '/registrera?ny=1');
        return;
    }
    $v = ['namn' => '', 'telefon' => '', 'epost' => ''];
    $fel = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        kontrollera_csrf();
        $v = ['namn' => preg_replace('/\s+/', ' ', post('namn')), 'telefon' => post('telefon'), 'epost' => mb_strtolower(post('epost'))];
        $tel = normalisera_telefon($v['telefon']);
        if (mb_strlen($v['namn']) < 2 || !str_contains($v['namn'], ' ')) {
            $fel['namn'] = 'Skriv för- och efternamn.';
        }
        if (!preg_match('/^\d{8,15}$/', $tel)) {
            $fel['telefon'] = 'Skriv ett giltigt telefonnummer.';
        }
        if (!filter_var($v['epost'], FILTER_VALIDATE_EMAIL)) {
            $fel['epost'] = 'Skriv en giltig e-postadress.';
        }
        if (post('villkor') !== '1') {
            $fel['villkor'] = 'Du behöver godkänna villkoren.';
        }
        if (!$fel) {
            $finns = rad('SELECT * FROM deltagare WHERE namn = ? AND telefon = ?', [$v['namn'], $tel]);
            if ($finns && $finns['epost'] !== '') {
                // Personen finns redan – logga in via mejl i stället för att ta över kontot
                if (sparr('inlogg:' . ip(), 5, 3600)) {
                    skicka_inloggningslankar($finns['epost']);
                }
                sessionsstart();
                $_SESSION['efter_inlogg'] = '/q/' . $q['kod'];
                sida_kanns_igen($finns, 'så kommer du till quizet.');
                return;
            }
            if ($finns) {
                $id = (int)$finns['id'];
                q('UPDATE deltagare SET epost = ?, senast_aktiv = ? WHERE id = ?', [$v['epost'], nu_sql(), $id]);
            } else {
                q('INSERT INTO deltagare (namn, telefon, epost, ar_barn, epost_utskick, avreg_token, skapad, senast_aktiv) VALUES (?, ?, ?, 0, 0, ?, ?, ?)',
                    [$v['namn'], $tel, $v['epost'], bin2hex(random_bytes(16)), nu_sql(), nu_sql()]);
                $id = (int)db()->lastInsertId();
            }
            q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, \'villkor\', 1, ?)', [$id, nu_sql()]);
            logga_in_deltagare($id);
            till('/q/' . $q['kod']);
        }
    }
    sida_start('Var med – ' . $q['namn'], ['nocache' => true]);
    echo '<section class="kort"><h1>' . h($q['namn']) . '</h1><p>Fyll i dina uppgifter en gång. Samma uppgifter gäller i ' . h(slinga()['namn']) . '.</p>'
        . '<form method="post" class="formular">' . csrf_falt()
        . falt('namn', 'Namn', $v['namn'], $fel, 'text', 'autocomplete="name" required')
        . falt('telefon', 'Telefonnummer', $v['telefon'], $fel, 'tel', 'autocomplete="tel" inputmode="tel" required')
        . falt('epost', 'E-post', $v['epost'], $fel, 'email', 'autocomplete="email" required')
        . '<label class="kryss' . (isset($fel['villkor']) ? ' fel' : '') . '"><input type="checkbox" name="villkor" value="1" required>'
        . '<span>Jag godkänner <a href="' . h(url('/villkor')) . '" target="_blank">villkoren och integritetstexten</a>.</span></label>'
        . (isset($fel['villkor']) ? '<p class="felmeddelande">' . h($fel['villkor']) . '</p>' : '')
        . '<button class="knapp stor">Fortsätt</button></form>'
        . '<p class="hjalp">Har du varit med förut men känns inte igen? <a href="' . h(url('/logga-in?quiz=' . $q['kod'])) . '">Logga in med e-post</a>.</p></section>';
    sida_slut();
}

/** Startar quizet för den inloggade deltagaren (en gång per quiz). */
function quiz_starta(string $kod): void
{
    kontrollera_csrf();
    $q = hamta_quiz($kod);
    $d = deltagare();
    if (!$q || !$d) {
        till('/q/' . $kod);
    }
    if (quiz_lage($q) !== 'oppet') {
        flash('Quizet är inte öppet.');
        till('/q/' . $q['kod']);
    }
    $kostar = (int)$q['kostnad'] > 0;
    q('INSERT IGNORE INTO quizdeltagare (quiz_id, deltagare_id, startad, betalstatus) VALUES (?, ?, ?, ?)',
        [$q['id'], $d['id'], nu_sql(), !$kostar ? 'gratis' : (betalning_aktiv() ? 'vantar' : 'test')]);
    $qd = rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]);
    if ($qd['betalstatus'] === 'vantar') {
        if (!$kostar || !betalning_aktiv()) {
            // Admin har gjort quizet gratis, eller betalningen är avstängd, sedan deltagaren började betala
            q('UPDATE quizdeltagare SET betalstatus = ? WHERE id = ?', [$kostar ? 'test' : 'gratis', $qd['id']]);
        } elseif (!swish_quiz_redan_betald($qd)) {
            try {
                till(swish_quiz_begaran($q, $qd, $d));
            } catch (RuntimeException $e) {
                flash($e->getMessage());
                till('/q/' . $q['kod']);
            }
        }
    }
    q('UPDATE quizdeltagare SET startad = ? WHERE id = ? AND NOT EXISTS (SELECT 1 FROM quizsvar WHERE quizdeltagare_id = ?)', [nu_sql(), $qd['id'], $qd['id']]);
    till('/q/' . $q['kod'] . '/spela');
}

/** Återhopp från Swish-appen. Engångsnyckeln loggar in webbläsaren (Swish kan öppna en annan än den man började i). */
function sida_quiz_betald(string $kod): void
{
    if (!empty($_GET['n'])) {
        los_in_engangsnyckel((string)$_GET['n']);
    }
    $q = hamta_quiz($kod);
    $d = deltagare();
    $qd = ($q && $d) ? rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]) : null;
    if (!$qd) {
        till('/q/' . $kod);
    }
    if (quiz_upplast($qd)) {
        till('/q/' . $kod . '/spela');
    }
    sida_start('Väntar på betalning', ['nocache' => true]);
    echo '<section class="kort"><h1>Väntar på Swish …</h1><p>Quizet startar när betalningen har gått igenom. Klockan har inte börjat gå.</p>'
        . '<meta http-equiv="refresh" content="3"><p><a href="' . h(url('/q/' . $kod)) . '">Försök igen</a></p></section>';
    sida_slut();
}

/** Frågesidan. Själva frågorna hämtas en i taget av app.js från /api/quiz/…. */
function sida_quiz_spela(string $kod): void
{
    $q = hamta_quiz($kod);
    $d = deltagare();
    $qd = ($q && $d) ? rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]) : null;
    if (!$qd || !quiz_upplast($qd)) {
        till('/q/' . $kod);
    }
    if ($qd['klar']) {
        till('/q/' . $kod . '/resultat');
    }
    sida_start($q['namn'], ['nocache' => true, 'karta' => true]);
    echo '<section class="kort fraga quizspel" data-quiz="' . h($q['kod']) . '">'
        . '<p class="lappnr" data-quiz-nr>' . h($q['namn']) . '</p>'
        . '<div class="startruta" data-quiz-start><p data-quiz-info>Laddar …</p><button class="knapp stor" data-quiz-visa disabled>Laddar …</button></div>'
        . '<div class="fragedel" data-quiz-fraga hidden>'
        . '<figure class="bild topbild" data-quiz-bildram hidden><img data-quiz-bild alt=""><figcaption data-quiz-licens></figcaption></figure>'
        . '<div class="nedrakning" data-nedrakning><div class="stapel"><span></span></div><strong data-sek></strong></div>'
        . '<h2 class="fragetext" data-quiz-text></h2>'
        . '<div class="alternativ" data-quiz-alt></div>'
        . '<div data-quiz-karta hidden><div class="kartram"><div class="karta" data-start="Sverige"></div>'
        . '<svg class="kartnal" viewBox="0 0 32 44" aria-hidden="true"><path d="M16 0C7.2 0 0 7 0 15.7 0 27.5 16 44 16 44s16-16.5 16-28.3C32 7 24.8 0 16 0z" fill="#d32f2f" stroke="#fff" stroke-width="2"/><circle cx="16" cy="15.5" r="5.5" fill="#fff"/></svg></div>'
        . '<p class="hjalp" data-quiz-kartinfo>Dra kartan så att nålen pekar dit du tror. Zooma med två fingrar.</p>'
        . '<button class="knapp stor" data-quiz-geo disabled>Svara här</button></div>'
        . '</div><div class="kvitto" data-quiz-kvitto hidden></div></section>';
    sida_slut();
}

/** Quizets egen text på resultatsidan, t.ex. reklam för tipspromenaden: [rubrik, text]. Ligger i installningar, inte i tabellen quiz. */
function quiz_resultattext(int $id): array
{
    return [installning('quiz_resultatrubrik_' . $id), installning('quiz_resultattext_' . $id)];
}

/** Ska texten även visas på storbilden? Ja, om det inte har kryssats ur. */
function quiz_resultattext_storbild(int $id): bool
{
    return installning('quiz_resultattext_storbild_' . $id, '1') !== '0';
}

/** Rutan med texten och en knapp till tipspromenaden. Tom när texten är tom. På en projektor behövs ingen knapp. */
function quiz_resultattext_html(array $q, bool $knapp = true): string
{
    [$rubrik, $text] = quiz_resultattext((int)$q['id']);
    if ($text === '') {
        return '';
    }
    $s = slinga();
    return '<div class="quizreklam">' . ($rubrik !== '' ? '<h2>' . h($rubrik) . '</h2>' : '') . '<p>' . nl2br(h($text)) . '</p>'
        . ($knapp && $s['aktiv'] ? '<p><a class="knapp stor" href="' . h(url('/')) . '">Till tipspromenaden</a></p>' : '') . '</div>';
}

/** Deltagarens resultat och topplistan (live eller när quizet stängt). */
function sida_quiz_resultat(string $kod): void
{
    $q = hamta_quiz($kod);
    if (!$q || $q['status'] !== 'klar') {
        felsida(404, 'Quizet finns inte', '');
    }
    quiz_ratta_om_land((int)$q['id']);
    $d = deltagare();
    $qd = $d ? rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]) : null;
    $fragor = quiz_fragor((int)$q['id']);
    $stangt = quiz_lage($q) === 'stangt';
    sida_start('Resultat – ' . $q['namn'], ['nocache' => true, 'karta' => $stangt]);
    if ($qd && $qd['klar']) {
        echo quizbild_ruta($q, $qd, $d);
    }
    echo '<section class="kort"><h1>' . h($q['namn']) . '</h1>' . quizbild_bildspel($q);
    if ($qd && $qd['klar']) {
        echo '<p class="status oppen">Du fick <strong>' . (int)$qd['poang'] . ' av ' . count($fragor) . '</strong> rätt'
            . ($qd['geo_km'] !== null ? ', ' . h(number_format((float)$qd['geo_km'], 1, ',', ' ')) . ' km från rätt plats'
                . (count(array_filter($fragor, fn($f) => $f['svarstyp'] === 'GeoPunkt')) > 1 ? ' sammanlagt på kartfrågorna' : ' på kartfrågan') : '')
            . ', total tid ' . h(quiz_tid_format((int)$qd['total_tid'])) . '.</p>';
        if (!$stangt) {
            echo '<p class="hjalp">Rätt svar visas här när quizet har stängt, ' . h(quiz_tid_text($q['slut'])) . '.</p>';
        }
    } elseif ($qd && quiz_upplast($qd)) {
        echo '<p><a class="knapp stor" href="' . h(url('/q/' . $q['kod'] . '/spela')) . '">Fortsätt quizet</a></p>';
    }
    echo quiz_resultattext_html($q);
    if (quiz_lista_synlig($q)) {
        echo '<h2>Topplista' . ($stangt ? '' : ' <small>(uppdateras direkt)</small>') . '</h2>'
            . '<div data-quiz-lista="' . h($q['kod']) . '"' . ($stangt ? '' : ' data-live') . '>' . quiz_lista_html(quiz_lista_data($q, $d ? (int)$d['id'] : null)) . '</div>';
        if ($qd && $qd['klar'] && $q['topplista'] === 'live') {
            echo '<p><a class="knapp stor sekundar" href="' . h(quiz_storbild_url($q)) . '">Visa topplistan på storbild</a></p>';
        }
    } else {
        echo '<p>Topplistan visas när quizet har stängt, ' . h(quiz_tid_text($q['slut'])) . '.</p>';
    }
    if ($stangt) {
        // Rätt svar, med deltagarens eget svar
        $mina = $qd ? array_column(rader('SELECT * FROM quizsvar WHERE quizdeltagare_id = ?', [$qd['id']]), null, 'fraga_id') : [];
        echo '<h2>Rätt svar</h2><ol class="quizfacit">';
        foreach ($fragor as $f) {
            $sv = $mina[$f['id']] ?? null;
            $alt = json_decode($f['alt'] ?? '', true) ?: [];
            $utan = !$sv || $sv['svar'] === null || $sv['svar'] === '';
            if ($f['svarstyp'] === 'GeoPunkt') {
                $ratt = '';
                $eget = !$sv ? '' : ($utan ? 'Inget svar' : ($sv['avstand_km'] !== null ? 'Ditt svar var ' . number_format((float)$sv['avstand_km'], 1, ',', ' ') . ' km från rätt plats' : ''));
            } elseif ($f['svarstyp'] === 'GeoOmråde') {
                $ratt = 'Rätt land: ' . landnamn($f['ratt']);
                $land = $utan ? null : quiz_svarsland((string)$sv['svar']);
                $eget = !$sv ? '' : ($utan ? 'Inget svar' : ($land === null ? '' : 'Ditt svar: ' . ($land === '' ? 'i havet' : landnamn($land))));
            } else {
                $ratt = $f['ratt'] . ': ' . ($alt[$f['ratt']] ?? '');
                $eget = !$sv ? '' : ($utan ? 'Inget svar' : 'Ditt svar: ' . $sv['svar'] . ': ' . ($alt[$sv['svar']] ?? ''));
            }
            echo '<li><p><strong>' . h($f['fraga']) . '</strong></p><p class="' . ($sv && $sv['ratt'] ? 'ok' : '') . '">' . h($ratt)
                . ($eget !== '' ? ($ratt !== '' ? ' · ' : '') . '<span>' . h($eget) . ($sv && $sv['ratt'] ? ' ✓' : '') . '</span>' : '') . '</p>'
                . (quiz_ar_karta($f) ? quiz_facitkarta($f, $sv) : '')
                . ($f['visste_du_att'] ? '<p class="visste">' . h($f['visste_du_att']) . '</p>' : '') . '</li>';
        }
        echo '</ol>';
    }
    echo '</section>';
    sida_slut();
}

/** Landet där deltagaren satte nålen ('' = havet), eller null om uppslaget inte går just nu. */
function quiz_svarsland(string $svar): ?string
{
    if (!preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/', $svar, $m)) {
        return null;
    }
    return land_for_punkt((float)$m[1], (float)$m[2]);
}

/** Kartbild för en kartfråga: rätt plats, godkänt område och deltagarens svar (ritas av app.js som i tipsets facit). Landfrågor visar bara svaret. */
function quiz_facitkarta(array $f, ?array $sv): string
{
    $egen = (string)($sv['svar'] ?? '');
    $egen = preg_match('/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/', $egen) ? $egen : '';
    if ($f['svarstyp'] === 'GeoOmråde') {
        return $egen === '' ? '' : '<div class="facitkarta" data-ratt="" data-radie="0" data-svar="' . h($egen) . '"></div>'
            . '<p class="kartforklaring"><span class="pr egen"></span> ditt svar</p>';
    }
    if ($f['lat'] === null) {
        return '';
    }
    return '<div class="facitkarta" data-ratt="' . h((float)$f['lat'] . ',' . (float)$f['lon']) . '" data-radie="' . h((string)(float)$f['grans_km'])
        . '" data-svar="' . h($egen) . '" data-namn="Rätt plats"></div>'
        . '<p class="kartforklaring"><span class="pr ratt"></span> rätt plats' . ((float)$f['grans_km'] > 0 ? ' <span class="pr ring"></span> poäng inom ' . h(str_replace('.', ',', (string)(float)$f['grans_km'])) . ' km' : '')
        . ($egen !== '' ? ' <span class="pr egen"></span> ditt svar' : '') . '</p>';
}

function quiz_lista_html(array $lista): string
{
    if (!$lista) {
        return '<p>Ingen är klar än.</p>';
    }
    $ut = '<ol class="topplista quizlista">';
    foreach ($lista as $r) {
        $ut .= '<li' . ($r['jag'] ? ' class="egen"' : '') . '><span class="plats">' . $r['plats'] . '</span><span class="namn">' . h($r['namn']) . '</span>'
            . '<span class="poang">' . $r['poang'] . ' p</span><span class="km">' . ($r['km'] === null ? '' : h(number_format($r['km'], 1, ',', ' ')) . ' km') . '</span>'
            . '<span class="tid">' . h(quiz_tid_format($r['tid'])) . '</span></li>';
    }
    return $ut . '</ol>';
}

/** Storbilden för en deltagare: ?deltagare=1 ger en tillbakalänk och topplistan först i telefonen. Projektorvyn har inget av det. */
function quiz_storbild_url(array $q): string
{
    return url('/q/' . $q['kod'] . '/storbild?deltagare=1');
}

/** Rubriken "Quiz" på Mina sidor: quiz som deltagaren har gjort klart i det här tipset, senaste först. Tom om det inte finns några. */
function mina_quiz_html(int $deltagare_id): string
{
    $ut = '';
    foreach (rader('SELECT q.*, qd.poang, (SELECT COUNT(*) FROM quizfragor f WHERE f.quiz_id = q.id) AS antal
                    FROM quizdeltagare qd JOIN quiz q ON q.id = qd.quiz_id
                    WHERE qd.deltagare_id = ? AND q.slinga_id = ? AND q.status = \'klar\' AND qd.klar IS NOT NULL
                    ORDER BY qd.klar DESC LIMIT 10', [$deltagare_id, slinga()['id']]) as $q) {
        $ut .= '<li><strong>' . h($q['namn']) . '</strong> – ' . (int)$q['poang'] . ' av ' . (int)$q['antal'] . ' rätt<br>'
            . '<a href="' . h(url('/q/' . $q['kod'] . '/resultat')) . '">Resultat</a>'
            . ($q['topplista'] === 'live' && quiz_lista_synlig($q) ? ' · <a href="' . h(quiz_storbild_url($q)) . '">Storbild</a>' : '') . '</li>';
    }
    return $ut === '' ? '' : '<h2>Quiz</h2><ul class="minaquiz">' . $ut . '</ul>';
}

/** Storbild för projektor eller TV: QR-koden och topplistan, som uppdateras av sig själv. */
function sida_quiz_storbild(string $kod): void
{
    $q = hamta_quiz($kod);
    if (!$q) {
        felsida(404, 'Quizet finns inte', '');
    }
    $s = slinga();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $lu = logga_url($s);
    $fran_deltagare = !empty($_GET['deltagare']);
    echo '<!DOCTYPE html><html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . h($q['namn']) . '</title><link rel="stylesheet" href="' . h(url('/assets/app.css?v=' . TILLGANGSVERSION)) . '">' . tema_css($s)
        . '<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>'
        . '<script>window.VT = {bas: ' . json_encode(url('')) . '};</script><script src="' . h(url('/assets/app.js?v=' . TILLGANGSVERSION)) . '" defer></script></head>'
        . '<body class="storbild' . ($fran_deltagare ? ' fran-deltagare' : '') . '">'
        . ($fran_deltagare ? '<p class="storbild-tillbaka"><a href="' . h(url('/q/' . $q['kod'] . '/resultat')) . '">← Tillbaka till resultatet</a></p>' : '')
        . '<div class="storbild-ram"><div class="storbild-qr">' . ($lu !== '' ? '<img class="storbild-logga" src="' . h($lu) . '" alt="">' : '')
        . '<h1>' . h($q['namn']) . '</h1><div class="qr" data-qr="' . h(quiz_adress($q)) . '"></div><p>Skanna och var med!</p>'
        . '<p class="storbild-tid">Öppet till ' . h(quiz_tid_text($q['slut'])) . '</p>'
        . (($priser = quiz_priser((int)$q['id'])) ? '<div class="storbild-priser"><h2>Priser</h2>' . quiz_priser_html($q, $priser) . '</div>' : '') . '</div>'
        . '<div class="storbild-lista">' . (quiz_resultattext_storbild((int)$q['id']) ? quiz_resultattext_html($q, $fran_deltagare) : '') . quizbild_bildspel($q) . '<h2>Topplista</h2><div data-quiz-lista="' . h($q['kod']) . '" data-live data-storbild>'
        . (quiz_lista_synlig($q) ? quiz_lista_html(quiz_lista_data($q)) : '<p>Topplistan visas när quizet har stängt.</p>') . '</div></div></div>'
        . '<script>document.querySelectorAll("[data-qr]").forEach(function(e){new QRCode(e,{text:e.dataset.qr,width:360,height:360,correctLevel:QRCode.CorrectLevel.M})});</script></body></html>';
}

// ================================================================== API för frågorna (JSON)
/** Deltagarens quizrad, eller ett JSON-fel. */
function quiz_api_kontext(): array
{
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) {
        json_svar(['fel' => 'Ogiltigt anrop'], 400);
    }
    kontrollera_csrf();
    $q = hamta_quiz((string)($in['quiz'] ?? ''));
    $d = deltagare();
    if (!$q || !$d) {
        json_svar(['fel' => 'Du är inte inloggad. Skanna QR-koden igen.'], 401);
    }
    $qd = rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]);
    if (!$qd || !quiz_upplast($qd)) {
        json_svar(['fel' => 'Du har inte startat quizet.'], 403);
    }
    return [$in, $q, $qd];
}

/** Frågor där tiden gått ut utan svar räknas som fel. */
function quiz_stang_utgangna(array $qd): void
{
    foreach (rader('SELECT * FROM quizsvar WHERE quizdeltagare_id = ? AND svarad IS NULL', [$qd['id']]) as $sv) {
        $slut = strtotime($sv['visad']) + (int)$sv['tid_sek'] + TID_MARGINAL;
        if (nu()->getTimestamp() > $slut) {
            q("UPDATE quizsvar SET svar = '', ratt = 0, svarad = ? WHERE id = ? AND svarad IS NULL", [date('Y-m-d H:i:s', $slut), $sv['id']]);
        }
    }
}

/**
 * Räknar ihop poäng, kartavstånd och tid, och markerar quizet klart när alla frågor är besvarade.
 * geo_km = summan av avstånden i punktfrågorna, geo_saknas = punktfrågor utan svar.
 * Landfrågor som inte gick att rätta (landsuppslaget svarade inte) försöker rättas igen här.
 */
function quiz_summera(array $qd): array
{
    $fragor = rader('SELECT id, svarstyp FROM quizfragor WHERE quiz_id = ?', [$qd['quiz_id']]);
    $antal = count($fragor);
    $punkter = count(array_filter($fragor, fn($f) => $f['svarstyp'] === 'GeoPunkt'));
    foreach (rader("SELECT f.*, s.id AS svar_id, s.svar AS deltagarsvar FROM quizsvar s JOIN quizfragor f ON f.id = s.fraga_id
                    WHERE s.quizdeltagare_id = ? AND s.svarad IS NOT NULL AND s.ratt IS NULL AND f.svarstyp = 'GeoOmråde'", [$qd['id']]) as $r) {
        [$ratt] = ratta($r, (string)$r['deltagarsvar']);
        if ($ratt !== null) {
            q('UPDATE quizsvar SET ratt = ? WHERE id = ?', [$ratt, $r['svar_id']]);
        }
    }
    $sv = rader('SELECT s.*, f.svarstyp FROM quizsvar s JOIN quizfragor f ON f.id = s.fraga_id WHERE s.quizdeltagare_id = ? AND s.svarad IS NOT NULL', [$qd['id']]);
    $poang = $tid = $med_avstand = 0;
    $km = null;
    foreach ($sv as $s) {
        $poang += (int)$s['ratt'];
        $tid += max(0, min((int)$s['tid_sek'], strtotime($s['svarad']) - strtotime($s['visad'])));
        if ($s['svarstyp'] === 'GeoPunkt' && $s['avstand_km'] !== null) {
            $km = ($km ?? 0) + (float)$s['avstand_km'];
            $med_avstand++;
        }
    }
    $klar = count($sv) >= $antal;
    q('UPDATE quizdeltagare SET poang = ?, geo_km = ?, geo_saknas = ?, total_tid = ? WHERE id = ?',
        [$poang, $km === null ? null : round($km, 2), max(0, $punkter - $med_avstand), $tid, $qd['id']]);
    if ($klar) {
        q('UPDATE quizdeltagare SET klar = COALESCE(klar, ?) WHERE id = ?', [nu_sql(), $qd['id']]);
    }
    return ['klar' => $klar, 'besvarade' => count($sv), 'antal' => $antal];
}

/** Nästa fråga: nummer, typ, bild och tid – men inte texten, så att bilden hinner laddas innan klockan startar. */
function api_quiz_nasta(): void
{
    [, $q, $qd] = quiz_api_kontext();
    quiz_stang_utgangna($qd);
    $fragor = quiz_fragor((int)$q['id']);
    $besvarade = array_flip(array_column(rader('SELECT fraga_id FROM quizsvar WHERE quizdeltagare_id = ? AND svarad IS NOT NULL', [$qd['id']]), 'fraga_id'));
    $sum = quiz_summera($qd);
    foreach ($fragor as $i => $f) {
        if (isset($besvarade[$f['id']])) {
            continue;
        }
        if (quiz_lage($q) === 'stangt') {
            json_svar(['fel' => 'Quizet har stängt.', 'klar' => true, 'url' => url('/q/' . $q['kod'] . '/resultat')], 409);
        }
        $visad = rad('SELECT * FROM quizsvar WHERE quizdeltagare_id = ? AND fraga_id = ?', [$qd['id'], $f['id']]);
        json_svar(['ok' => true, 'fraga' => (int)$f['id'], 'nr' => $i + 1, 'antal' => count($fragor), 'karta' => quiz_ar_karta($f),
            'kartsort' => $f['svarstyp'] === 'GeoOmråde' ? 'land' : 'punkt',
            'tid' => (int)$f['tid_sek'], 'bild' => $f['bild'] !== '' ? quiz_bild_url($q, $f['bild']) : '', 'licens' => $f['bildlicens'],
            'redan_visad' => (bool)$visad]);
    }
    json_svar(['ok' => true, 'klar' => true, 'url' => url('/q/' . $q['kod'] . '/resultat')] + $sum);
}

/** Startar klockan för frågan och skickar texten och alternativen. */
function api_quiz_visa(): void
{
    [$in, $q, $qd] = quiz_api_kontext();
    $f = rad('SELECT * FROM quizfragor WHERE id = ? AND quiz_id = ?', [(int)($in['fraga'] ?? 0), $q['id']]);
    if (!$f) {
        json_svar(['fel' => 'Frågan finns inte.'], 404);
    }
    if (quiz_lage($q) !== 'oppet') {
        json_svar(['fel' => 'Quizet är inte öppet.'], 409);
    }
    quiz_stang_utgangna($qd);
    q('INSERT IGNORE INTO quizsvar (quizdeltagare_id, fraga_id, visad, tid_sek) VALUES (?, ?, ?, ?)', [$qd['id'], $f['id'], nu_sql(), $f['tid_sek']]);
    $sv = rad('SELECT * FROM quizsvar WHERE quizdeltagare_id = ? AND fraga_id = ?', [$qd['id'], $f['id']]);
    if ($sv['svarad'] !== null) {
        json_svar(['fel' => 'Frågan är redan besvarad eller tiden har tagit slut.', 'kod' => 'besvarad'], 409);
    }
    $alt = [];
    foreach (json_decode($f['alt'] ?? '', true) ?: [] as $k => $t) {
        $alt[] = ['k' => (string)$k, 'text' => (string)$t];
    }
    $kvar = (int)$sv['tid_sek'] - (nu()->getTimestamp() - strtotime($sv['visad']));
    json_svar(['ok' => true, 'fraga' => $f['fraga'], 'alt' => $alt, 'karta' => quiz_ar_karta($f), 'kartsort' => $f['svarstyp'] === 'GeoOmråde' ? 'land' : 'punkt',
        'kvar' => max(0, $kvar), 'tid' => (int)$sv['tid_sek']]);
}

function api_quiz_svar(): void
{
    [$in, $q, $qd] = quiz_api_kontext();
    $f = rad('SELECT * FROM quizfragor WHERE id = ? AND quiz_id = ?', [(int)($in['fraga'] ?? 0), $q['id']]);
    $sv = $f ? rad('SELECT * FROM quizsvar WHERE quizdeltagare_id = ? AND fraga_id = ?', [$qd['id'], $f['id']]) : null;
    if (!$sv) {
        json_svar(['fel' => 'Tryck på Visa frågan först.'], 409);
    }
    if ($sv['svarad'] !== null) {
        json_svar(['ok' => true, 'redan' => true] + quiz_summera($qd));
    }
    $svar = substr(trim((string)($in['svar'] ?? '')), 0, 60);
    $sent = nu()->getTimestamp() > strtotime($sv['visad']) + (int)$sv['tid_sek'] + TID_MARGINAL;
    $ratt = 0;
    $km = null;
    if (!$sent && $svar !== '') {
        if ($f['svarstyp'] === 'GeoPunkt') {
            if (preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)$/', $svar, $m) && $f['lat'] !== null) {
                $km = round(avstand_m((float)$m[1], (float)$m[2], (float)$f['lat'], (float)$f['lon']) / 1000, 2);
                $ratt = $km <= (float)$f['grans_km'] ? 1 : 0;
            }
        } elseif ($f['svarstyp'] === 'GeoOmråde') {
            [$ratt] = ratta($f, $svar); // null = landsuppslaget svarade inte, rättas igen i quiz_summera
        } else {
            $ratt = $svar === $f['ratt'] ? 1 : 0;
        }
    }
    $svarad = $sent ? date('Y-m-d H:i:s', strtotime($sv['visad']) + (int)$sv['tid_sek'] + TID_MARGINAL) : nu_sql();
    q('UPDATE quizsvar SET svar = ?, ratt = ?, avstand_km = ?, svarad = ? WHERE id = ? AND svarad IS NULL',
        [$sent ? '' : $svar, $ratt, $km, $svarad, $sv['id']]);
    json_svar(['ok' => true, 'tid_slut' => $sent] + quiz_summera($qd));
}

/** Topplistan som JSON, för live-uppdatering i telefonen och på storbilden. */
function api_quiz_topplista(): void
{
    $q = hamta_quiz((string)($_GET['quiz'] ?? ''));
    if (!$q || $q['status'] !== 'klar') {
        json_svar(['fel' => 'Quizet finns inte.'], 404);
    }
    if (!quiz_lista_synlig($q)) {
        json_svar(['synlig' => false, 'html' => '<p>Topplistan visas när quizet har stängt.</p>']);
    }
    $d = deltagare();
    json_svar(['synlig' => true, 'stangt' => quiz_lage($q) === 'stangt', 'html' => quiz_lista_html(quiz_lista_data($q, $d ? (int)$d['id'] : null))]);
}
