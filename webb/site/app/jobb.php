<?php
declare(strict_types=1);

/*
 * Schemalagda jobb. Körs av /jobb?nyckel=... (anropas av cron eller en extern tjänst som cron-job.org var 10:e minut)
 * och dessutom "latt" efter vanliga sidvisningar, högst var 10:e minut, ifall cron saknas.
 * Varje jobb håller själv reda på om det redan är gjort.
 */

function kor_jobb(bool $tvinga = false): array
{
    $senast = varde("SELECT senast FROM jobb WHERE namn = 'tick'");
    if (!$tvinga && $senast && strtotime($senast) > nu()->getTimestamp() - 600) {
        return [];
    }
    q("REPLACE INTO jobb (namn, senast) VALUES ('tick', ?)", [nu_sql()]);
    $logg = [];
    foreach (rader('SELECT * FROM slingor WHERE aktiv = 1') as $s) {
        satt_slinga($s); // länkar i mejlen ska gå till rätt tips
        $logg = array_merge($logg, jobb_fredag($s), jobb_autopublicera($s), jobb_lordagsmejl($s), jobb_push($s));
    }
    try {
        $logg = array_merge($logg, jobb_skyddsnat());
    } catch (Throwable $e) {
        logg('jobbfel, skyddsnätet: ' . $e->getMessage()); // de andra jobben ska gå ändå
    }
    $logg = array_merge($logg, jobb_rensning());
    foreach ($logg as $rad) {
        logg('jobb: ' . $rad);
    }
    return $logg;
}

function gjort(string $namn): bool
{
    return (bool)varde('SELECT COUNT(*) FROM jobb WHERE namn = ?', [$namn]);
}

function markera(string $namn): void
{
    q('REPLACE INTO jobb (namn, senast) VALUES (?, ?)', [$namn, nu_sql()]);
}

function avmarkera(string $namn): void
{
    q('DELETE FROM jobb WHERE namn = ?', [$namn]);
}

// ------------------------------------------------------------------ automatisk publicering av resultatet
const AUTOPUBLICERING_TEXT = 'lördag kl. 04.00';

/** Från när sajten själv publicerar resultatet för rundan som öppnade $lordag: lördagen efter kl. 04, före Facebook-agenten kl. 05. */
function autopublicering_tid(string $lordag): DateTimeImmutable
{
    return (new DateTimeImmutable($lordag . ' 00:00:00', nu()->getTimezone()))->modify('+7 days')->setTime(4, 0);
}

/** Admin har tryckt på "Vänta med publiceringen" eller avpublicerat: då publicerar sajten inte själv. */
function publicering_vantar(int $runda_id): bool
{
    return gjort('vanta-publicering:' . $runda_id);
}

/** Rättar det som återstår och publicerar resultatet. Falskt om rundan inte var godkänd eller redan var publicerad. */
function publicera_resultat(int $runda_id): bool
{
    ratta_om_saknade($runda_id);
    return q("UPDATE rundor SET status = 'publicerad', publicerad_tid = ? WHERE id = ? AND status = 'klar'", [nu_sql(), $runda_id])->rowCount() > 0;
}

/**
 * Lördag från kl. 04: publicerar förra rundans resultat om admin inte har gjort det (Martin 2027-01-02). Admin får mejlet
 * i jobb_fredag() och kan granska innan. Körs också när Facebook-agenten hämtar resultatet, ifall jobbet inte har hunnit gå.
 */
function jobb_autopublicera(array $s): array
{
    $forra = (new DateTimeImmutable(rundans_lordag()))->modify('-7 days')->format('Y-m-d');
    if (!(int)$s['aktiv'] || nu() < autopublicering_tid($forra)) {
        return [];
    }
    $runda = hamta_runda((int)$s['id'], $forra);
    if (!$runda || $runda['status'] !== 'klar' || publicering_vantar((int)$runda['id'])
        || !(int)varde('SELECT COUNT(*) FROM registreringar WHERE runda_id = ? AND borttagen_tid IS NULL', [$runda['id']])) {
        return []; // en runda utan deltagare har inget resultat att visa
    }
    return publicera_resultat((int)$runda['id']) ? ["{$s['slug']}: resultatet för runda $forra publicerades automatiskt"] : [];
}

/**
 * Fredag från kl. 20.30 (rundan stängde kl. 20): rätta om det som inte gick att rätta direkt, och tala om för admin att
 * resultatet väntar. Kördes inget jobb på fredagskvällen tas det igen på lördagen.
 */
function jobb_fredag(array $s): array
{
    $t = nu();
    $dag = (int)$t->format('N');
    if ($dag === 5 && $t->format('H:i') >= '20:30') {
        $lordag = rundans_lordag($t);
    } elseif ($dag === 6) {
        $lordag = rundans_lordag($t->modify('-1 day'));
    } else {
        return [];
    }
    $runda = hamta_runda((int)$s['id'], $lordag);
    if (!$runda || $runda['status'] !== 'klar' || gjort('fredag:' . $runda['id'])) {
        return [];
    }
    $n = ratta_om_saknade((int)$runda['id']);
    markera('fredag:' . $runda['id']);
    $deltagare = (int)varde('SELECT COUNT(*) FROM registreringar WHERE runda_id = ?', [$runda['id']]);
    $flaggade = (int)varde("SELECT COUNT(*) FROM svar s JOIN registreringar r ON r.id = s.registrering_id WHERE r.runda_id = ? AND s.flaggor <> '' AND s.granskad = 0", [$runda['id']]);
    $auto = match (true) {
        publicering_vantar((int)$runda['id']) => 'Publiceringen är pausad: resultatet publiceras först när du gör det själv.',
        $deltagare === 0 => 'Ingen har gått rundan, så resultatet publiceras inte automatiskt.',
        nu() >= autopublicering_tid($lordag) => 'Resultatet publiceras automatiskt nu. Du kan granska och rätta efteråt.',
        default => 'Du behöver inte göra något: resultatet publiceras automatiskt ' . AUTOPUBLICERING_TEXT . ".\n"
            . 'Vill du hinna granska mer? Tryck på "Vänta med publiceringen" på sidan nedan.',
    };
    foreach (rader('SELECT epost FROM admins WHERE slinga_id IS NULL OR slinga_id = ?', [$s['id']]) as $a) {
        skicka_mejl($a['epost'], "{$s['namn']}: resultatet är klart att granska",
            "Rundan som öppnade {$runda['vecka']} är stängd.\n\nDeltagare: $deltagare\nFlaggade svar att granska: $flaggade\n\n$auto\n\n"
            . "Granska och publicera: " . url('/admin/resultat?tips=' . rawurlencode($s['slug']) . '&vecka=' . $runda['vecka']) . "\n");
    }
    return ["{$s['slug']}: fredag klar för runda {$runda['vecka']} ($n svar omrättade)"];
}

/** Lördag från kl. 07: mejl till dem som vill ha utskick – förra veckans vinnare, topplistor och att nya frågor är ute. */
function jobb_lordagsmejl(array $s): array
{
    $t = nu();
    if ((int)$t->format('N') !== 6 || (int)$t->format('G') < 7) {
        return [];
    }
    $forra = (new DateTimeImmutable(rundans_lordag($t)))->modify('-7 days')->format('Y-m-d');
    $runda = hamta_runda((int)$s['id'], $forra);
    if (!$runda || $runda['status'] !== 'publicerad' || $runda['utskick_tid']) {
        return [];
    }
    $ny = hamta_runda((int)$s['id'], rundans_lordag($t));
    $text = "Hej!\n\nHär är resultatet från förra veckans {$s['namn']}.\n";
    foreach (['Vuxen' => 'Vuxna', 'Barn' => 'Barn'] as $g => $rubrik) {
        $lista = array_slice(veckoresultat($runda, $g), 0, 10);
        $text .= "\n$rubrik – veckans topp 10:\n";
        foreach ($lista as $r) {
            $text .= "  {$r['placering']}. {$r['visningsnamn']} – {$r['poang']} p\n";
        }
        $tio = array_slice(tioveckorslista((int)$s['id'], $runda['vecka'], $g), 0, 10);
        $text .= "\n$rubrik – 10-veckorslistan:\n";
        foreach ($tio as $r) {
            $text .= "  {$r['placering']}. {$r['namn']} – {$r['summa']} p\n";
        }
    }
    $text .= "\nRätt svar och hela resultatet: " . url('/resultat/' . $runda['vecka']) . "\n";
    if ($ny && $ny['status'] !== 'utkast') {
        $text .= "\nNya frågor ligger ute nu! Rundan är öppen till " . RUNDA_STANGER_TEXT . ".\n";
    }
    $skickade = 0;
    // En gång per e-postadress (en förälder med flera barn får ett mejl), bara de som gått den här slingan senaste 10 veckorna.
    $mottagare = rader('SELECT d.epost, MIN(d.avreg_token) AS avreg_token FROM deltagare d
                        WHERE d.epost_utskick = 1 AND d.epost <> \'\' AND EXISTS (
                          SELECT 1 FROM registreringar rg JOIN rundor ru ON ru.id = rg.runda_id
                          WHERE rg.deltagare_id = d.id AND ru.slinga_id = ? AND ru.vecka > ?)
                        GROUP BY d.epost', [$s['id'], (new DateTimeImmutable($forra))->modify('-70 days')->format('Y-m-d')]);
    foreach ($mottagare as $d) {
        $avreg = url('/avregistrera?t=' . $d['avreg_token']);
        if (skicka_mejl($d['epost'], "{$s['namn']}: veckans resultat och nya frågor", $text . "\nVill du inte få fler mejl? $avreg\n",
            ['List-Unsubscribe' => "<$avreg>"])) {
            $skickade++;
        }
        usleep(200000); // skonsamt mot webbhotellets e-postgräns
    }
    q('UPDATE rundor SET utskick_tid = ? WHERE id = ?', [nu_sql(), $runda['id']]);
    return ["{$s['slug']}: lördagsmejl skickat till $skickade"];
}

/** Rensning enligt lagringstiderna i integritetstexten. En gång per dygn. */
function jobb_rensning(): array
{
    $dag = 'rensning:' . nu()->format('Y-m-d');
    if (gjort($dag)) {
        return [];
    }
    markera($dag);
    $ar = nu()->modify('-12 months')->format('Y-m-d H:i:s');
    $tva = nu()->modify('-24 months')->format('Y-m-d H:i:s');
    $gps = q('UPDATE svar SET lat = NULL, lon = NULL, noggrannhet_m = NULL WHERE tid < ? AND lat IS NOT NULL', [$ar])->rowCount();
    $forslag = q('UPDATE forslag SET deltagare_id = NULL WHERE skapad < ? AND deltagare_id IS NOT NULL', [$ar])->rowCount();
    $gamla = rader('SELECT id FROM deltagare WHERE senast_aktiv < ?', [$tva]);
    foreach ($gamla as $g) {
        radera_deltagare((int)$g['id']);
    }
    q('DELETE FROM nycklar WHERE giltig_till < ?', [nu_sql()]);
    q('DELETE FROM sparr WHERE fran < ?', [nu()->modify('-2 days')->format('Y-m-d H:i:s')]);
    q("DELETE FROM jobb WHERE namn LIKE 'rensning:%' AND senast < ?", [nu()->modify('-30 days')->format('Y-m-d H:i:s')]);
    $quizbilder = quizbilder_rensa();
    return ["rensning: $gps svar utan GPS, $forslag förslag avkopplade, " . count($gamla) . " inaktiva deltagare raderade, $quizbilder vinnarbilder raderade"];
}
