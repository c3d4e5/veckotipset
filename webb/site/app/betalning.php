<?php
declare(strict_types=1);

/*
 * Betalning – utbytbart lager.
 *
 * Nu (testläge): konfig 'betalning' => 'test'. Vuxna låses upp direkt med betalstatus 'test'.
 * Senare: 'betalning' => 'swish'. Då skapar starta_betalning() en betalbegäran hos Swish Handel och
 * deltagaren skickas till Swish-appen. Frågorna låses upp först när Swish anropar /swish/callback med
 * status PAID (se swish_callback()). Allt som rör Swish är samlat här och i routen /swish/*.
 *
 * Swish-delen är ett utkast som inte är testat mot Swish (MSS-testmiljön) – det måste göras innan
 * den slås på. Se README.md, avsnittet "Slå på Swish".
 */

/**
 * Varje tips tar betalt till sin egen Swish Handel (sedan 2026-12-17). Klubbens admin laddar upp certifikatet under
 * Inställningar; huvudadmin slår på betalningen efter en provbetalning. Tills dess är tipset gratis (testläge).
 */
function betalning_aktiv(?array $s = null): bool
{
    $s ??= slinga();
    return ($s['betalning'] ?? 'test') === 'swish' && $s['swish_nummer'] !== '' && swish_cert_info($s) !== null;
}

/** Inforuta på tipsets startsida och registreringen så länge tipset inte tar betalt (Swish avstängt). */
function testinfo(array $s): string
{
    return betalning_aktiv($s) ? '' : '<p class="status testinfo">Vi kör några veckors testning, innan vi börjar samla in pengar och dela ut priser.</p>';
}

// ------------------------------------------------------------------ certifikat per tips
function swish_mapp(array $s): string
{
    return __DIR__ . '/../data/swish/' . (int)$s['id'];
}

/** Lösenordet som den sparade privata nyckeln krypteras med (härlett från serverns hemliga nyckel). */
function swish_nyckellosen(): string
{
    return hash_hmac('sha256', 'swish-nyckel', (string)konfig('jobb_nyckel'));
}

/** Certifikatets ägare och sista giltighetsdag, eller null om inget certifikat finns. */
function swish_cert_info(array $s): ?array
{
    $fil = swish_mapp($s) . '/cert.pem';
    if (!is_file($fil) || !is_file(swish_mapp($s) . '/key.pem')) {
        return null;
    }
    $c = openssl_x509_parse((string)file_get_contents($fil));
    if (!$c) {
        return null;
    }
    return ['agare' => $c['subject']['O'] ?? ($c['subject']['CN'] ?? ''), 'cn' => $c['subject']['CN'] ?? '',
        'giltig_till' => date('Y-m-d', (int)$c['validTo_time_t'])];
}

/**
 * Sparar klubbens certifikat: antingen en .p12-fil med lösenord, eller certifikat (.pem) och privat nyckel (.pem/.key).
 * Nyckeln sparas krypterad. Returnerar ett felmeddelande, eller null om det gick bra.
 */
function swish_spara_cert(array $s, array $filer, string $losen): ?string
{
    $innehall = fn(string $f) => (!empty($filer[$f]['tmp_name']) && is_uploaded_file($filer[$f]['tmp_name']) && $filer[$f]['size'] < 200000)
        ? (string)file_get_contents($filer[$f]['tmp_name']) : '';
    $p12 = $innehall('p12');
    $kedja = '';
    if ($p12 !== '') {
        $delar = [];
        if (!openssl_pkcs12_read($p12, $delar, $losen)) {
            return 'Kunde inte öppna .p12-filen. Är lösenordet rätt?';
        }
        $cert = $delar['cert'];
        $nyckel = openssl_pkey_get_private($delar['pkey']);
        $kedja = implode('', $delar['extracerts'] ?? []);
    } else {
        $cert = $innehall('cert');
        $pem = $innehall('nyckel');
        if ($cert === '' || $pem === '') {
            return 'Välj antingen en .p12-fil, eller både certifikat och privat nyckel.';
        }
        $nyckel = openssl_pkey_get_private($pem, $losen !== '' ? $losen : null);
        if (!$nyckel) {
            return 'Kunde inte läsa den privata nyckeln. Behövs ett lösenord?';
        }
    }
    if (!$nyckel || !openssl_x509_read($cert)) {
        return 'Certifikatet kunde inte läsas.';
    }
    if (!openssl_x509_check_private_key($cert, $nyckel)) {
        return 'Certifikatet och nyckeln hör inte ihop.';
    }
    $ut = '';
    if (!openssl_x509_export($cert, $ut) || !openssl_pkey_export($nyckel, $nyckel_pem, swish_nyckellosen())) {
        return 'Certifikatet kunde inte sparas.';
    }
    $mapp = swish_mapp($s);
    if (!is_dir($mapp) && !mkdir($mapp, 0700, true)) {
        return 'Mappen för certifikatet kunde inte skapas på servern.';
    }
    file_put_contents($mapp . '/cert.pem', $ut . $kedja);
    file_put_contents($mapp . '/key.pem', $nyckel_pem);
    @chmod($mapp . '/cert.pem', 0600);
    @chmod($mapp . '/key.pem', 0600);
    return null;
}

function swish_ta_bort_cert(array $s): void
{
    foreach (['cert.pem', 'key.pem'] as $f) {
        @unlink(swish_mapp($s) . '/' . $f);
    }
}

/** Provar certifikatet mot Swish genom att fråga efter en betalning som inte finns. */
function swish_prova(array $s): string
{
    [$status] = swish_anrop($s, 'GET', 'v1/paymentrequests/' . strtoupper(bin2hex(random_bytes(16))), null);
    return match (true) {
        $status === 404 => 'Certifikatet fungerar: Swish godkände anslutningen.',
        $status === 0 => 'Ingen kontakt med Swish. Certifikatet godtas troligen inte (eller är Swish-adressen fel i config).',
        $status === 401, $status === 403 => "Swish känner inte igen certifikatet ($status).",
        default => "Swish svarade med kod $status.",
    };
}

/**
 * Anropas när en vuxen har registrerat sig. Returnerar en adress att skicka webbläsaren till
 * (Swish-appen) eller null om registreringen redan är upplåst.
 */
function starta_betalning(array $reg, array $deltagare, int $belopp): ?string
{
    if (!betalning_aktiv()) {
        q("UPDATE registreringar SET betalstatus = 'test' WHERE id = ?", [$reg['id']]);
        return null;
    }
    return swish_skapa_begaran($reg, $deltagare, $belopp);
}

// ------------------------------------------------------------------ Swish Handel (ej aktiverat)
function swish_skapa_begaran(array $reg, array $deltagare, int $belopp): string
{
    $s = slinga();
    $uuid = strtoupper(bin2hex(random_bytes(16)));          // instructionUUID, 32 hex-tecken
    $referens = 'VT' . $reg['id'] . '-' . substr($uuid, 0, 8); // payeePaymentReference (max 35 tecken)
    // Återhoppslänken bär en engångsnyckel, eftersom Swish kan öppna en annan webbläsare än den man började i.
    $engang = skapa_nyckel((int)$deltagare['id'], 'engang', '+2 hours');
    $tillbaka = url('/betald?r=' . $reg['id'] . '&n=' . rawurlencode($engang));

    $token = swish_ny_begaran($s, $uuid, $referens, $belopp, $s['namn'] . ' v' . (new DateTimeImmutable(rundans_lordag()))->format('W'));
    q('INSERT INTO betalningar (registrering_id, runda_id, slinga_id, leverantor, referens, extern_id, belopp, status, skapad, uppdaterad) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$reg['id'], $reg['runda_id'], $s['id'], 'swish', $referens, $uuid, $belopp, 'CREATED', nu_sql(), nu_sql()]);
    return 'swish://paymentrequest?token=' . rawurlencode($token) . '&callbackurl=' . rawurlencode($tillbaka);
}

/** Betalning för ett quiz, till tipsets Swish. Deltagaren kommer tillbaka till /q/<kod>/betald. */
function swish_quiz_begaran(array $q, array $qd, array $deltagare): string
{
    $s = slinga();
    $uuid = strtoupper(bin2hex(random_bytes(16)));
    $referens = 'VQ' . $qd['id'] . '-' . substr($uuid, 0, 8);
    $engang = skapa_nyckel((int)$deltagare['id'], 'engang', '+2 hours');
    $tillbaka = url('/q/' . $q['kod'] . '/betald?n=' . rawurlencode($engang));
    $token = swish_ny_begaran($s, $uuid, $referens, (int)$q['kostnad'], $q['namn']);
    q('INSERT INTO betalningar (slinga_id, quiz_id, quizdeltagare_id, leverantor, referens, extern_id, belopp, status, skapad, uppdaterad) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$s['id'], $q['id'], $qd['id'], 'swish', $referens, $uuid, (int)$q['kostnad'], 'CREATED', nu_sql(), nu_sql()]);
    return 'swish://paymentrequest?token=' . rawurlencode($token) . '&callbackurl=' . rawurlencode($tillbaka);
}

/**
 * Frågar Swish om deltagarens obekräftade quizbetalningar redan är betalda (om svaret från Swish dröjer
 * och deltagaren trycker Betala igen). Returnerar true om någon var betald.
 */
function swish_quiz_redan_betald(array $qd): bool
{
    foreach (rader("SELECT * FROM betalningar WHERE quizdeltagare_id = ? AND status = 'CREATED' AND skapad > ?",
        [$qd['id'], nu()->modify('-1 hour')->format('Y-m-d H:i:s')]) as $b) {
        [$status, , $hos_swish] = swish_anrop(slinga(), 'GET', 'v1/paymentrequests/' . $b['extern_id'], null);
        if ($status === 200 && ($hos_swish['status'] ?? '') === 'PAID' && (float)($hos_swish['amount'] ?? 0) >= (float)$b['belopp']) {
            q("UPDATE betalningar SET status = 'PAID', uppdaterad = ? WHERE id = ?", [nu_sql(), $b['id']]);
            q("UPDATE quizdeltagare SET betalstatus = 'betald' WHERE id = ?", [$qd['id']]);
            return true;
        }
    }
    return false;
}

/** Skapar betalbegäran hos Swish och returnerar token för Swish-appen. */
function swish_ny_begaran(array $s, string $uuid, string $referens, int $belopp, string $meddelande): string
{
    // Swish tillåter bara vissa tecken i meddelandet (bokstäver, siffror och vanliga skiljetecken), högst 50
    $meddelande = mb_substr(trim(preg_replace('~[^\p{L}\p{N} .,:;!?()+\-/&]~u', '', $meddelande)), 0, 50);
    $data = [
        'payeePaymentReference' => $referens,
        'callbackUrl' => url('/swish/callback'),
        'payeeAlias' => $s['swish_nummer'],
        'amount' => number_format($belopp, 2, '.', ''),
        'currency' => 'SEK',
        'message' => $meddelande,
    ];
    [$status, $huvuden] = swish_anrop($s, 'PUT', 'v2/paymentrequests/' . $uuid, $data);
    if ($status !== 201) {
        logg("Swish: kunde inte skapa betalbegäran ($status) för $referens");
        throw new RuntimeException('Swish svarade inte som väntat. Försök igen om en stund.');
    }
    return $huvuden['paymentrequesttoken'] ?? '';
}

function swish_anrop(array $tips, string $metod, string $vag, ?array $data): array
{
    $s = konfig('swish'); // Swish-adressen och Swish rotcertifikat är gemensamma, klientcertifikatet är tipsets eget
    $huvuden = [];
    $ch = curl_init(rtrim($s['api_url'], '/') . '/' . $vag);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metod,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSLCERT => swish_mapp($tips) . '/cert.pem',
        CURLOPT_SSLKEY => swish_mapp($tips) . '/key.pem',
        CURLOPT_KEYPASSWD => swish_nyckellosen(),
        CURLOPT_CAINFO => $s['ca'] ?: null,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $data === null ? null : json_encode($data),
        CURLOPT_HEADERFUNCTION => function ($ch, $rad) use (&$huvuden) {
            $delar = explode(':', $rad, 2);
            if (count($delar) === 2) {
                $huvuden[strtolower(trim($delar[0]))] = trim($delar[1]);
            }
            return strlen($rad);
        },
    ]);
    $kropp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, $huvuden, is_string($kropp) ? (json_decode($kropp, true) ?: []) : []];
}

/** Swish anropar denna med betalningens status. Bara PAID låser upp frågorna (i tipset eller quizet). */
function swish_callback(array $data): void
{
    $b = rad('SELECT * FROM betalningar WHERE referens = ?', [$data['payeePaymentReference'] ?? '']);
    if (!$b) {
        logg('Swish-callback för okänd referens: ' . json_encode($data));
        return;
    }
    $tips = $b['quiz_id'] !== null
        ? rad('SELECT * FROM slingor WHERE id = ?', [$b['slinga_id']])
        : rad('SELECT s.* FROM slingor s JOIN rundor r ON r.slinga_id = s.id WHERE r.id = ?', [$b['runda_id']]);
    if (!$tips) {
        return;
    }
    satt_slinga($tips);
    // Kontrollera alltid hos Swish i stället för att lita på anropet, så att ett förfalskat anrop inte låser upp.
    [$status, , $hos_swish] = swish_anrop($tips, 'GET', 'v1/paymentrequests/' . $b['extern_id'], null);
    $bekraftad = $status === 200 && ($hos_swish['status'] ?? '') === 'PAID'
        && (float)($hos_swish['amount'] ?? 0) >= (float)$b['belopp'];
    q('UPDATE betalningar SET status = ?, uppdaterad = ?, data = ? WHERE id = ?',
        [$bekraftad ? 'PAID' : ($data['status'] ?? 'ERROR'), nu_sql(), json_encode($data), $b['id']]);
    if ($bekraftad && $b['quiz_id'] !== null) {
        q("UPDATE quizdeltagare SET betalstatus = 'betald' WHERE id = ?", [$b['quizdeltagare_id']]);
    } elseif ($bekraftad) {
        q("UPDATE registreringar SET betalstatus = 'betald' WHERE id = ?", [$b['registrering_id']]);
    }
}
