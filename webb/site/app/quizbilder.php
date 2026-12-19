<?php
/*
 * Vinnarbilder i egna quiz: deltagaren tar en bild efter sista frågan. Bilderna visas i ett bildspel på quizets
 * resultatsida och storbild när minst QUIZBILD_MIN har kommit in. Bara vuxna kan skicka, en bild per deltagare.
 * Bilderna sparas i data/quizbilder/<quiz>/ (skyddad mapp) och raderas 30 dagar efter att quizet stängde.
 */

const QUIZBILD_MIN = 5;          // så många bilder krävs innan bildspelet visas
const QUIZBILD_DAGAR = 30;       // bilderna raderas så här många dagar efter att quizet stängde

function quizbild_mapp(int $quiz_id): string
{
    return __DIR__ . '/../data/quizbilder/' . $quiz_id;
}

function quizbild_url(array $q, string $fil): string
{
    return url('/q/' . $q['kod'] . '/bild/' . $fil);
}

/** Förnamn och initial i efternamnet, t.ex. "Anna K." */
function namn_initial(string $namn): string
{
    $delar = preg_split('/\s+/', trim($namn)) ?: [''];
    $ut = $delar[0];
    if (count($delar) > 1) {
        $ut .= ' ' . mb_strtoupper(mb_substr((string)end($delar), 0, 1)) . '.';
    }
    return $ut;
}

/** Är bilderna fortfarande sparade (quizet stängde för mindre än 30 dagar sedan)? */
function quizbild_giltig(array $q): bool
{
    return strtotime($q['slut']) > nu()->modify('-' . QUIZBILD_DAGAR . ' days')->getTimestamp();
}

function quizbilder_lista(array $q): array
{
    if (!quizbild_giltig($q)) {
        return [];
    }
    return rader('SELECT qb.*, d.namn FROM quizbilder qb JOIN quizdeltagare qd ON qd.id = qb.quizdeltagare_id
                  JOIN deltagare d ON d.id = qd.deltagare_id WHERE qb.quiz_id = ? ORDER BY qb.skapad, qb.id', [$q['id']]);
}

function quizbild_ta_bort(array $b): void
{
    @unlink(quizbild_mapp((int)$b['quiz_id']) . '/' . basename($b['fil']));
    q('DELETE FROM quizbilder WHERE id = ?', [$b['id']]);
}

/** Bilden som fil (bildspelet är publikt, så bilden visas utan inloggning – namnet är ogissbart). */
function sida_quizbild(string $kod, string $fil): void
{
    $q = hamta_quiz($kod);
    $b = $q ? rad('SELECT * FROM quizbilder WHERE quiz_id = ? AND fil = ?', [$q['id'], $fil]) : null;
    $sokvag = $b ? quizbild_mapp((int)$q['id']) . '/' . basename($b['fil']) : '';
    if (!$b || !quizbild_giltig($q) || !is_file($sokvag)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=600');
    header('X-Robots-Tag: noindex');
    readfile($sokvag);
    exit;
}

/** Bildspelets bilder som JSON. Tom lista tills minst QUIZBILD_MIN bilder har kommit in. */
function api_quiz_bilder(): void
{
    $q = hamta_quiz((string)($_GET['quiz'] ?? ''));
    if (!$q || $q['status'] !== 'klar') {
        json_svar(['fel' => 'Quizet finns inte.'], 404);
    }
    $lista = quizbilder_lista($q);
    $ut = count($lista) >= QUIZBILD_MIN
        ? array_map(fn($b) => ['url' => quizbild_url($q, $b['fil'])], $lista) : [];
    json_svar(['bilder' => $ut, 'antal' => count($lista), 'min' => QUIZBILD_MIN]);
}

/** Deltagaren skickar, byter eller tar bort sin vinnarbild (multipart: quiz, bild, samtycke, csrf, ev. ta_bort=1). */
function api_quiz_bild(): void
{
    kontrollera_csrf();
    $q = hamta_quiz((string)post('quiz'));
    $d = deltagare();
    $qd = ($q && $d) ? rad('SELECT * FROM quizdeltagare WHERE quiz_id = ? AND deltagare_id = ?', [$q['id'], $d['id']]) : null;
    if (!$qd || !$qd['klar']) {
        json_svar(['fel' => 'Du kan skicka en vinnarbild när du har svarat på alla frågor.'], 403);
    }
    if ($d['ar_barn']) {
        json_svar(['fel' => 'Barn kan inte skicka bilder.'], 403);
    }
    if (!quizbild_giltig($q)) {
        json_svar(['fel' => 'Quizet är avslutat.'], 403);
    }
    $gammal = rad('SELECT * FROM quizbilder WHERE quizdeltagare_id = ?', [$qd['id']]);
    if (post('ta_bort') === '1') {
        if ($gammal) {
            quizbild_ta_bort($gammal);
        }
        json_svar(['ok' => true]);
    }
    if (post('samtycke') !== '1') {
        json_svar(['fel' => 'Bilden sparas bara om du kryssar i godkännandet.'], 400);
    }
    $fil = $_FILES['bild'] ?? null;
    if (!$fil || $fil['error'] !== UPLOAD_ERR_OK || $fil['size'] > 4 * 1024 * 1024) {
        json_svar(['fel' => 'Bilden kom inte fram eller är för stor.'], 400);
    }
    $info = @getimagesize($fil['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
        json_svar(['fel' => 'Filen är ingen bild.'], 400);
    }
    // Sparas alltid som JPEG, högst 1600 px (webbläsaren förminskar redan, men lita inte på det)
    $bild = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string)file_get_contents($fil['tmp_name'])) : false;
    if (!$bild) {
        json_svar(['fel' => 'Bilden gick inte att läsa.'], 400);
    }
    [$b, $h] = [imagesx($bild), imagesy($bild)];
    $s = min(1, 1600 / max($b, $h));
    $ny = imagecreatetruecolor(max(1, (int)round($b * $s)), max(1, (int)round($h * $s)));
    imagecopyresampled($ny, $bild, 0, 0, 0, 0, imagesx($ny), imagesy($ny), $b, $h);
    $mapp = quizbild_mapp((int)$q['id']);
    if (!is_dir($mapp)) {
        mkdir($mapp, 0770, true);
    }
    $namn = bin2hex(random_bytes(8)) . '.jpg';
    imagejpeg($ny, $mapp . '/' . $namn, 85);
    if ($gammal) {
        quizbild_ta_bort($gammal);
    }
    q('INSERT INTO quizbilder (quiz_id, quizdeltagare_id, fil, skapad) VALUES (?, ?, ?, ?)', [$q['id'], $qd['id'], $namn, nu_sql()]);
    q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, ?, 1, ?)', [$d['id'], 'quizbild', nu_sql()]);
    json_svar(['ok' => true, 'url' => quizbild_url($q, $namn)]);
}

/** Rutan på resultatsidan efter sista frågan. */
function quizbild_ruta(array $q, array $qd, array $d): string
{
    if ($d['ar_barn'] || !quizbild_giltig($q)) {
        return '';
    }
    $egen = rad('SELECT * FROM quizbilder WHERE quizdeltagare_id = ?', [$qd['id']]);
    return '<section class="kort vinnarbild" data-vinnarbild="' . h($q['kod']) . '"><h2>📸 Ta en vinnarbild!</h2>'
        . '<div data-vinnarbild-klar' . ($egen ? '' : ' hidden') . '><p class="ok">✓ Tack! Din bild är med i bildspelet.</p>'
        . '<img class="forhandsvisning" data-vinnarbild-egen src="' . ($egen ? h(quizbild_url($q, $egen['fil'])) : '') . '" alt="">'
        . '<div class="knapprad"><button type="button" class="knapp liten sekundar" data-vinnarbild-byt>Byt bild</button>'
        . '<button type="button" class="knapp liten sekundar fara" data-vinnarbild-bort>Ta bort bilden</button></div></div>'
        . '<form class="formular" data-vinnarbild-form' . ($egen ? ' hidden' : '') . '>'
        . '<p>Ta en bild på dig själv (eller er) och var med i bildspelet på storbilden och här på resultatsidan.</p>'
        . '<div class="knapprad delad">'
        . '<label class="knapp sekundar filval">📷 Ta en bild<input type="file" accept="image/*" capture="user" hidden></label>'
        . '<label class="knapp sekundar filval">🖼 Välj från bilder<input type="file" accept="image/*" hidden></label></div>'
        . '<img class="forhandsvisning" hidden alt="">'
        . '<label class="kryss"><input type="checkbox" name="samtycke" value="1"><span>Jag godkänner att bilden visas på quizets storbild och resultatsida. '
        . 'Om barn syns har jag deras vårdnadshavares godkännande. Bilden raderas ' . QUIZBILD_DAGAR . ' dagar efter att quizet har stängt.</span></label>'
        . '<button class="knapp" type="submit" disabled>Skicka bilden</button><p class="hjalp" data-bild-status></p></form></section>';
}

/** Bildspelet (fylls av app.js när minst QUIZBILD_MIN bilder finns). */
function quizbild_bildspel(array $q): string
{
    return quizbild_giltig($q) ? '<div class="bildspel" data-quiz-bildspel="' . h($q['kod']) . '" hidden><img alt=""></div>' : '';
}

/** Admin: bilderna under quizets resultat, med ta bort och zip. Returnerar HTML. */
function admin_quizbilder(array $q): string
{
    $lista = quizbilder_lista($q);
    $ut = '<section class="kort" id="bilder"><h2>Vinnarbilder (' . count($lista) . ')</h2>'
        . '<p class="hjalp">Bildspelet visas på storbilden och resultatsidan när minst ' . QUIZBILD_MIN . ' bilder har kommit in. '
        . 'En borttagen bild försvinner från storbilden inom en halv minut. Bilderna raderas automatiskt ' . QUIZBILD_DAGAR . ' dagar efter att quizet stängde.</p>';
    if (!$lista) {
        return $ut . '<p>Inga bilder än.</p></section>';
    }
    $ut .= '<p><a class="knapp sekundar" href="' . h(url('/admin/quiz/resultat?id=' . $q['id'] . '&zip=1')) . '">Ladda ner alla som zip</a></p><div class="bildrutnat">';
    foreach ($lista as $b) {
        $ut .= '<figure><img src="' . h(quizbild_url($q, $b['fil'])) . '" alt="" loading="lazy"><figcaption>' . h($b['namn'])
            . '<form method="post" class="inline">' . csrf_falt() . '<input type="hidden" name="ta_bort_bild" value="' . (int)$b['id'] . '">'
            . ' <button class="knapp liten sekundar fara" onclick="return confirm(\'Ta bort bilden?\')">Ta bort</button></form></figcaption></figure>';
    }
    return $ut . '</div></section>';
}

/** Admin: POST ta_bort_bild och GET zip. Anropas först i admin_quiz_resultat. */
function admin_quizbilder_atgard(array $q): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('ta_bort_bild') !== '') {
        kontrollera_csrf();
        $b = rad('SELECT * FROM quizbilder WHERE id = ? AND quiz_id = ?', [(int)post('ta_bort_bild'), $q['id']]);
        if ($b) {
            quizbild_ta_bort($b);
            flash('Bilden är borttagen.');
        }
        till('/admin/quiz/resultat?id=' . $q['id'] . '#bilder');
    }
    if (isset($_GET['zip'])) {
        $tmp = tempnam(sys_get_temp_dir(), 'vtq');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach (quizbilder_lista($q) as $i => $b) {
            $zip->addFile(quizbild_mapp((int)$q['id']) . '/' . basename($b['fil']), sprintf('%02d-%s.jpg', $i + 1, preg_replace('/[^A-Za-z0-9åäöÅÄÖ]+/u', '-', namn_initial($b['namn']))));
        }
        $zip->close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="vinnarbilder-' . $q['kod'] . '.zip"');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }
}

/** Rensning (dagligen): bilder för quiz som stängde för mer än 30 dagar sedan, borttagna quiz och lösa filer. */
function quizbilder_rensa(): int
{
    $n = 0;
    foreach (glob(__DIR__ . '/../data/quizbilder/*', GLOB_ONLYDIR) ?: [] as $mapp) {
        $q = rad('SELECT * FROM quiz WHERE id = ?', [(int)basename($mapp)]);
        $kvar = ($q && quizbild_giltig($q)) ? array_column(rader('SELECT fil FROM quizbilder WHERE quiz_id = ?', [$q['id']]), 'fil') : [];
        foreach (glob($mapp . '/*') ?: [] as $fil) {
            if (!in_array(basename($fil), $kvar, true)) {
                @unlink($fil);
                $n++;
            }
        }
        if (!$kvar) {
            @rmdir($mapp);
            if ($q) {
                q('DELETE FROM quizbilder WHERE quiz_id = ?', [$q['id']]);
            }
        }
    }
    return $n;
}
