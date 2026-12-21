<?php
declare(strict_types=1);

/**
 * Sociala medier-agenten i molnet (2026-12-21). Skyddas med agent_nyckel().
 *
 *  GET  /api/agent/socialt?nyckel=…&tips=<slug>   Tipsets uppgifter till påminnelseinlägget (namn, adress, veckans runda)
 *  POST /api/agent/socialt?nyckel=…&tips=<slug>   JSON {typ: resultat|paminnelse, vecka, facebook, instagram,
 *                                                  bilder: [{namn, data (base64)}], igen?: bool}
 *       Mejlar inläggen till tipsets lokala admins med kopia till huvudadmin, med bilderna som bilagor.
 *       Samma tips, vecka och typ mejlas bara en gång (igen: true skickar ändå).
 *
 * Inga deltagaruppgifter skickas härifrån – topplistorna hämtar agenten via /api/sammanstallning (bara vuxna,
 * förnamn + initial).
 */

const SOCIALT_TYPER = ['resultat' => 'resultatet', 'paminnelse' => 'påminnelse'];
const SOCIALT_MAX_BILDER = 4;
const SOCIALT_MAX_BILD = 8 * 1024 * 1024;

function api_agent_socialt(string $metod): void
{
    if (!hash_equals(agent_nyckel(), (string)($_GET['nyckel'] ?? ''))) {
        json_svar(['fel' => 'Fel nyckel'], 403);
    }
    $t = rad('SELECT * FROM slingor WHERE slug = ? AND aktiv = 1', [(string)($_GET['tips'] ?? '')]);
    if (!$t) {
        json_svar(['fel' => 'Okänt eller vilande tips'], 404);
    }
    satt_slinga($t);
    $metod === 'POST' ? socialt_skicka($t) : socialt_info($t);
}

/** Uppgifter till påminnelseinlägget: tipset, veckans runda och priser. Aldrig deltagare eller antal. */
function socialt_info(array $t): void
{
    $lordag = rundans_lordag();
    $r = hamta_runda((int)$t['id'], $lordag);
    $godkand = $r && $r['status'] !== 'utkast';
    $stanger = (new DateTimeImmutable($lordag))->modify('+5 days')->format('Y-m-d');
    json_svar([
        'slug' => $t['slug'], 'namn' => $t['namn'], 'ort' => $t['ort'],
        'url' => tips_url($t, '/'),
        'antal_lappar' => (int)varde('SELECT COUNT(*) FROM lappar WHERE slinga_id = ? AND aktiv = 1', [$t['id']]),
        'runda' => [
            'vecka' => $lordag,
            'oppen' => $godkand && runda_oppen($lordag),
            'status' => $r['status'] ?? 'saknas',
            'stanger' => $stanger . ' 23:59',
            'priser' => $godkand ? (string)($r['priser'] ?? '') : '',
        ],
        'admins' => (int)varde('SELECT COUNT(*) FROM admins WHERE slinga_id = ?', [$t['id']]),
    ]);
}

function socialt_skicka(array $t): void
{
    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) {
        json_svar(['fel' => 'JSON saknas'], 400);
    }
    $typ = (string)($in['typ'] ?? '');
    $vecka = (string)($in['vecka'] ?? '');
    $fb = trim((string)($in['facebook'] ?? ''));
    $ig = trim((string)($in['instagram'] ?? ''));
    if (!isset(SOCIALT_TYPER[$typ]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vecka) || $fb === '' || $ig === '') {
        json_svar(['fel' => 'typ (resultat/paminnelse), vecka, facebook och instagram krävs'], 400);
    }
    $bilagor = [];
    foreach (array_slice((array)($in['bilder'] ?? []), 0, SOCIALT_MAX_BILDER) as $b) {
        $namn = basename((string)($b['namn'] ?? ''));
        $data = base64_decode((string)($b['data'] ?? ''), true);
        if (!preg_match('/^[\w.-]+\.(jpg|jpeg|png)$/i', $namn) || $data === false || $data === '' || strlen($data) > SOCIALT_MAX_BILD) {
            json_svar(['fel' => "Ogiltig bild: $namn"], 400);
        }
        $bilagor[] = ['namn' => $namn, 'data' => $data];
    }

    // Bara en gång per tips, vecka och typ
    $mapp = __DIR__ . '/../data/socialt';
    if (!is_dir($mapp)) {
        mkdir($mapp, 0775, true);
    }
    $kvitto = "$mapp/{$t['slug']}-$vecka-$typ.json";
    if (is_file($kvitto) && empty($in['igen'])) {
        json_svar(['ok' => false, 'redan' => true, 'meddelande' => 'Redan mejlat ' . (json_decode((string)file_get_contents($kvitto), true)['tid'] ?? '')
            . '. Skicka med "igen": true för att mejla en gång till.']);
    }

    $lokala = array_column(rader('SELECT epost FROM admins WHERE slinga_id = ?', [$t['id']]), 'epost');
    $huvud = array_column(rader('SELECT epost FROM admins WHERE slinga_id IS NULL'), 'epost');
    $mottagare = array_values(array_unique(array_merge($lokala, $huvud)));
    if (!$mottagare) {
        json_svar(['fel' => 'Tipset har inga admins att mejla'], 409);
    }

    $datum = (new DateTimeImmutable($vecka))->format('j/n');
    $amne = "{$t['namn']}: inlägg till Facebook och Instagram – " . ($typ === 'resultat' ? "resultatet $datum" : 'påminnelse');
    $bildrad = $bilagor ? 'Bilderna ligger som bilagor: ' . implode(', ', array_column($bilagor, 'namn')) . ".\n" : "Ingen bild den här gången.\n";
    $text = "Hej!\n\nHär är " . ($typ === 'resultat' ? "veckans inlägg med resultatet för rundan $datum" : 'veckans påminnelse om att gå tipset')
        . " på {$t['namn']}, framtaget av Veckotipsets agent. Läs igenom, ändra om du vill och publicera själv.\n\n"
        . $bildrad
        . "\nFacebook: skapa ett inlägg på sidan, klistra in texten nedan och lägg till "
        . ($typ === 'resultat' ? 'kollage_facebook.jpg' : 'bilden') . ".\n"
        . "Instagram: nytt inlägg med " . ($typ === 'resultat' ? 'kollage_instagram.jpg' : 'bilden') . " och texten nedan.\n\n"
        . "======== FACEBOOK ========\n\n$fb\n\n======== INSTAGRAM ========\n\n$ig\n\n"
        . "==========================\n\nTopplistorna innehåller bara vuxna med förnamn och initial. Barn och antalet deltagare publiceras aldrig.\n";

    $mejlade = [];
    $fel = [];
    foreach ($mottagare as $till) {
        if (skicka_mejl($till, $amne, $text, [], $t['namn'], $bilagor)) {
            $mejlade[] = $till;
        } else {
            $fel[] = ($GLOBALS['vt_senaste_mejlfel'] ?? 'okänt fel');
        }
    }
    if ($mejlade) {
        file_put_contents($kvitto, json_encode(['tid' => date('Y-m-d H:i'), 'mejlade' => count($mejlade)], JSON_UNESCAPED_UNICODE));
    }
    logg("socialagenten: {$t['slug']} $typ $vecka mejlad till " . count($mejlade) . ' av ' . count($mottagare)
        . ($fel ? ' (fel: ' . implode('; ', array_unique($fel)) . ')' : ''));
    json_svar(['ok' => (bool)$mejlade, 'mejlade' => count($mejlade), 'lokala_admins' => count($lokala),
        'fel' => array_values(array_unique($fel))], $mejlade ? 200 : 502);
}
