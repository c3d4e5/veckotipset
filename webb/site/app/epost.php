<?php
declare(strict_types=1);

/** Skickar ett mejl med PHP:s mail() (one.com:s utgående e-post). Byts mot t.ex. Brevo vid volymgräns. */
/** Avsändarnamnet är tipsets namn (t.ex. "Karlskrona-tipset"), eller $avsandare om det anges. */
function skicka_mejl(string $till, string $amne, string $text, array $extra_huvuden = [], string $avsandare = ''): bool
{
    if (!filter_var($till, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $fran = konfig('epost_fran');
    $avsandare = $avsandare !== '' ? $avsandare : (!empty($GLOBALS['vt_slinga']['namn']) ? $GLOBALS['vt_slinga']['namn'] : (string)konfig('epost_fran_namn'));
    $namn = '=?UTF-8?B?' . base64_encode($avsandare) . '?=';
    $huvuden = array_merge([
        'From' => "$namn <$fran>",
        'Reply-To' => $fran,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ], $extra_huvuden);
    if (!function_exists('mail')) {
        logg("mail() är avstängd på servern – mejlet till $till skickades inte: $amne");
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
    return $ok;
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
    $text = "Hej!\n\nKlicka på länken för den som ska logga in på {$s['namn']} i den här telefonen:\n\n";
    $koder = '';
    foreach ($personer as $d) {
        $n = skapa_nyckel((int)$d['id'], 'engang', '+30 minutes');
        $text .= $d['namn'] . ($d['ar_barn'] ? ' (barn)' : '') . ":\n" . url('/in?n=' . rawurlencode($n)) . "\n\n";
        if (($kod = skapa_inloggningskod((int)$d['id'], $epost)) !== '') {
            $koder .= $d['namn'] . ($d['ar_barn'] ? ' (barn)' : '') . ': ' . $kod . "\n";
        }
    }
    if ($koder !== '') {
        $text .= "Använder du tipset som app på hemskärmen? Skriv då in koden på inloggningssidan i appen i stället:\n\n" . $koder . "\n";
    }
    $text .= "Länkarna och koderna gäller i 30 minuter och kan bara användas en gång.\n"
        . "Om du inte bad om att logga in kan du strunta i det här mejlet.\n";
    skicka_mejl($epost, "Logga in på {$s['namn']}", $text);
}
