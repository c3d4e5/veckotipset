<?php
declare(strict_types=1);

/**
 * Skickar ett mejl. Vilken tjänst som används styrs av 'epost_tjanst' i config.php (2026-12-19):
 * 'brevo' = Brevos API (kräver 'epost_api_nyckel' och en verifierad avsändardomän), annars PHP:s mail().
 * Avsändarnamnet är tipsets namn (t.ex. "Karlskrona-tipset"), eller $avsandare om det anges.
 * $bilagor: [['namn' => 'kollage.jpg', 'data' => <filens innehåll>], …] (2026-12-21).
 */
function skicka_mejl(string $till, string $amne, string $text, array $extra_huvuden = [], string $avsandare = '', array $bilagor = []): bool
{
    if (!filter_var($till, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $fran = (string)konfig('epost_fran');
    $avsandare = $avsandare !== '' ? $avsandare : (!empty($GLOBALS['vt_slinga']['namn']) ? $GLOBALS['vt_slinga']['namn'] : (string)konfig('epost_fran_namn'));
    $tjanst = strtolower((string)(konfig('epost_tjanst') ?? 'mail'));
    if ($tjanst === 'brevo') {
        $fel = skicka_via_brevo($till, $amne, $text, $extra_huvuden, $fran, $avsandare, $bilagor);
        if ($fel !== null) {
            logg("Mejl misslyckades till $till: $amne – Brevo: $fel");
        }
        $GLOBALS['vt_senaste_mejlfel'] = $fel;
        return $fel === null;
    }
    $namn = '=?UTF-8?B?' . base64_encode($avsandare) . '?=';
    if ($bilagor) {
        // multipart/mixed: texten först, sedan varje bilaga base64-kodad
        $grans = 'vt-' . bin2hex(random_bytes(12));
        $delar = "--$grans\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text)) . "\r\n";
        foreach ($bilagor as $b) {
            $fil = '=?UTF-8?B?' . base64_encode((string)$b['namn']) . '?=';
            $delar .= "--$grans\r\nContent-Type: " . bilaga_typ((string)$b['namn']) . "; name=\"$fil\"\r\n"
                . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fil\"\r\n\r\n"
                . chunk_split(base64_encode((string)$b['data'])) . "\r\n";
        }
        $text = $delar . "--$grans--\r\n";
        $extra_huvuden = array_merge($extra_huvuden, ['Content-Type' => "multipart/mixed; boundary=\"$grans\"",
            'Content-Transfer-Encoding' => '7bit']);
    }
    $huvuden = array_merge([
        'From' => "$namn <$fran>",
        'Reply-To' => $fran,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ], $extra_huvuden);
    if (!function_exists('mail')) {
        logg("mail() är avstängd på servern – mejlet till $till skickades inte: $amne");
        $GLOBALS['vt_senaste_mejlfel'] = 'mail() är avstängd på servern';
        return false;
    }
    try {
        $ok = mail($till, '=?UTF-8?B?' . base64_encode($amne) . '?=', $text, $huvuden, '-f' . $fran);
    } catch (Throwable $e) {
        logg("mail() gav fel: " . $e->getMessage());
        $ok = false;
    }
    if (!$ok) {
        logg("Mejl misslyckades till $till: $amne");
    }
    $GLOBALS['vt_senaste_mejlfel'] = $ok ? null : 'mail() på servern skickade inte mejlet';
    return $ok;
}

/** Skickar ett mejl via Brevos API. Returnerar null om Brevo tog emot det, annars en kort felbeskrivning (aldrig nyckeln). */
function skicka_via_brevo(string $till, string $amne, string $text, array $extra_huvuden, string $fran, string $avsandare, array $bilagor = []): ?string
{
    $nyckel = trim((string)(konfig('epost_api_nyckel') ?? ''));
    if ($nyckel === '') {
        return 'epost_api_nyckel saknas i config.php';
    }
    if (!function_exists('curl_init')) {
        return 'curl saknas på servern';
    }
    $data = [
        'sender' => ['name' => $avsandare, 'email' => $fran],
        'to' => [['email' => $till]],
        'subject' => $amne,
        'textContent' => $text,
    ];
    if ($bilagor) {
        $data['attachment'] = array_map(fn($b) => ['name' => (string)$b['namn'], 'content' => base64_encode((string)$b['data'])], $bilagor);
    }
    $huvuden = array_diff_key($extra_huvuden, array_flip(['From', 'Reply-To', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding']));
    if ($huvuden) {
        $data['headers'] = array_map('strval', $huvuden);
    }
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $nyckel],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $bilagor ? 60 : 10,
    ]);
    $svar = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlfel = curl_error($ch);
    curl_close($ch);
    if ($svar === false) {
        return 'kunde inte nå Brevo (' . $curlfel . ')';
    }
    if ($status >= 200 && $status < 300) {
        return null;
    }
    $j = json_decode((string)$svar, true);
    $orsak = is_array($j) ? trim(($j['code'] ?? '') . ' ' . ($j['message'] ?? '')) : mb_substr((string)$svar, 0, 200);
    return "HTTP $status" . ($orsak !== '' ? " $orsak" : '');
}

/** MIME-typ för en bilaga utifrån filändelsen. */
function bilaga_typ(string $namn): string
{
    return match (strtolower(pathinfo($namn, PATHINFO_EXTENSION))) {
        'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'txt' => 'text/plain; charset=UTF-8',
        default => 'application/octet-stream',
    };
}

/**
 * Skickar en inloggningslänk och en sexsiffrig kod per person som har e-postadressen (en förälder kan ha flera barn
 * på samma adress). Koden skrivs in på inloggningssidan – det behövs i appen på hemskärmen, eftersom mejllänken
 * öppnas i webbläsaren och inte i appen på iPhone.
 */
function skicka_inloggningslankar(string $epost): void
{
    $personer = rader('SELECT * FROM deltagare WHERE epost = ? ORDER BY ar_barn, namn', [$epost]);
    if (!$personer) {
        return;
    }
    $s = slinga();
    $lankar = '';
    $koder = '';
    foreach ($personer as $d) {
        $n = skapa_nyckel((int)$d['id'], 'engang', '+30 minutes');
        $lankar .= $d['namn'] . ($d['ar_barn'] ? ' (barn)' : '') . ":\n" . url('/in?n=' . rawurlencode($n)) . "\n\n";
        if (($kod = skapa_inloggningskod((int)$d['id'], $epost)) !== '') {
            $koder .= $d['namn'] . ($d['ar_barn'] ? ' (barn)' : '') . ': ' . $kod . "\n";
        }
    }
    // Koden först: länken kan öppnas i en annan webbläsare än den man höll på i, och då känns man inte igen där
    $text = "Hej!\n\n" . ($koder !== '' ? "Skriv koden på sidan där du loggar in på {$s['namn']}:\n\n" . $koder . "\nDu kan också klicka på länken i stället:\n\n"
        : "Klicka på länken för att logga in på {$s['namn']}:\n\n") . $lankar;
    $text .= "Länkarna och koderna gäller i 30 minuter och kan bara användas en gång.\n"
        . "Om du inte bad om att logga in kan du strunta i det här mejlet.\n";
    skicka_mejl($epost, "Logga in på {$s['namn']}", $text);
}
