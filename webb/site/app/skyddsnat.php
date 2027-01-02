<?php
declare(strict_types=1);

/*
 * Skyddsnätet (Martin 2027-01-02): ingen runda ska kräva att en människa godkänner den. Är morgondagens runda fortfarande ett
 * utkast fredag kl. 18 (granskningsagenten blev inte klar, eller admin har gjort om den till utkast) lagar sajten den och
 * godkänner den själv. Saknas frågorna används reservomgången, som agenterna har gjort och granskat i förväg.
 * Huvudadmin får alltid ett mejl. Körs av kor_jobb(); behöver veckopaket.php och granska.php.
 */

const SKYDDSNAT_TEXT = 'fredag kl. 18.00';

/** Från när sajten själv godkänner rundan som öppnar $lordag. */
function skyddsnat_tid(string $lordag): DateTimeImmutable
{
    return (new DateTimeImmutable($lordag . ' 00:00:00', nu()->getTimezone()))->modify('-1 day')->setTime(18, 0);
}

/** Har skyddsnätet redan gjort sitt för rundan? Gör admin om den till utkast efter det rörs den inte igen. */
function skyddsnat_gjort(int $runda_id): bool
{
    return gjort('skyddsnat:' . $runda_id);
}

/** Fredag från kl. 18 till och med lördagen (ifall inget jobb kördes på fredagen). Alla aktiva tips på en gång. */
function jobb_skyddsnat(): array
{
    $t = nu();
    $dag = (int)$t->format('N');
    if ($dag === 5 && (int)$t->format('G') >= 18) {
        $vecka = (new DateTimeImmutable(rundans_lordag($t)))->modify('+7 days')->format('Y-m-d');
    } elseif ($dag === 6) {
        $vecka = rundans_lordag($t);
    } else {
        return [];
    }
    require_once __DIR__ . '/veckopaket.php';
    require_once __DIR__ . '/granska.php';
    $rundor = array_filter(veckans_rundor($vecka, true), fn($r) => $r['status'] === 'utkast' && !skyddsnat_gjort((int)$r['id']));
    // Tips som har frågor först, så att de utan kan få samma gemensamma frågor
    usort($rundor, fn($a, $b) => runda_antal_fragor($b) <=> runda_antal_fragor($a));
    $klara = $problem = $logg = [];
    foreach ($rundor as $r) {
        $namn = slinga_for_runda($r)['namn'];
        try {
            [$fel, $gjort] = skyddsnat_runda($r);
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            [$fel, $gjort] = [[$e->getMessage()], []];
        }
        if ($fel) {
            $problem[$namn] = $fel;
            continue; // nytt försök nästa gång jobbet körs
        }
        q("UPDATE rundor SET status = 'klar' WHERE id = ? AND status = 'utkast'", [$r['id']]);
        markera('skyddsnat:' . $r['id']);
        $klara[$namn] = $gjort;
        $logg[] = "skyddsnätet: $namn $vecka godkändes automatiskt" . ($gjort ? ' – ' . implode(' · ', $gjort) : '');
    }
    $problemnyckel = 'skyddsnat-problem:' . $vecka;
    if (!$klara && (!$problem || gjort($problemnyckel))) {
        return $logg;
    }
    if ($problem) {
        markera($problemnyckel);
        $logg[] = "skyddsnätet: kunde inte godkänna $vecka i " . implode(', ', array_keys($problem));
    }
    skyddsnat_mejl($vecka, $klara, $problem);
    return $logg;
}

function runda_antal_fragor(array $runda): int
{
    return (int)varde('SELECT COUNT(*) FROM fragor WHERE runda_id = ?', [$runda['id']]);
}

function skyddsnat_mejl(string $vecka, array $klara, array $problem): void
{
    $text = '';
    if ($klara) {
        $text .= 'Rundan som öppnar ' . veckodag_text($vecka) . " kl. 00.00 var fortfarande ett utkast, så sajten har godkänt den. Du behöver inte göra något.\n";
        foreach ($klara as $namn => $gjort) {
            $text .= "\n$namn:\n" . ($gjort ? '- ' . implode("\n- ", $gjort) : '- Inget behövde ändras.') . "\n";
        }
        $text .= "\nDu kan granska och ändra frågorna tills någon har svarat.\n";
    }
    foreach ($problem as $namn => $fel) {
        $text .= "\n$namn kunde inte godkännas, så rundan öppnar inte:\n- " . implode("\n- ", $fel) . "\n";
    }
    $s = rad('SELECT * FROM slingor WHERE slug = ? AND aktiv = 1', [(string)konfig('standard_slinga')])
        ?: rad('SELECT * FROM slingor WHERE aktiv = 1 ORDER BY id LIMIT 1');
    $text .= "\nGranska: " . rtrim((string)konfig('bas_url'), '/') . '/admin/granska?vecka=' . $vecka . '&oversikt=1' . ($s ? '&tips=' . rawurlencode($s['slug']) : '') . "\n";
    $amne = $problem ? "Veckotipset: rundan $vecka kunde inte godkännas automatiskt" : "Veckotipset: rundan $vecka godkändes automatiskt";
    foreach (rader('SELECT epost FROM admins WHERE slinga_id IS NULL') as $a) {
        skicka_mejl($a['epost'], $amne, ltrim($text), [], 'Veckotipset');
    }
}

/**
 * Gör rundan redo att godkännas. Returnerar [fel, det som gjordes]; inga fel = klar att godkänna.
 * @return array{0: string[], 1: string[]}
 */
function skyddsnat_runda(array $runda): array
{
    $fel = kontrollera_runda($runda);
    if (!$fel) {
        return [[], []];
    }
    $lappar = (int)varde('SELECT COUNT(DISTINCT nr) FROM lappar WHERE slinga_id = ? AND aktiv = 1', [$runda['slinga_id']]);
    if ($lappar < 13 || runda_har_svar($runda)) {
        return [$fel, []]; // lapparna saknas, eller någon har svarat: frågorna hjälper inte eller får inte röras
    }
    $gjort = [];
    if (runda_antal_fragor($runda)) {
        $gjort = laga_runda($runda);
    } else {
        foreach (andra_rundor($runda) as $r) { // ett annat tips har veckans gemensamma frågor
            if ($r['status'] !== 'utkast' && runda_antal_fragor($r)) {
                fordela_fragor($r, $runda);
                $gjort = ['Tipset saknade frågor och fick de gemensamma från ' . slinga_for_runda($r)['namn'] . '.', ...laga_runda($runda)];
                break;
            }
        }
    }
    if (!($fel = kontrollera_runda($runda))) {
        return [[], $gjort];
    }
    if ($text = anvand_reservomgang($runda)) {
        $gjort = [$text];
        $fel = kontrollera_runda($runda);
    } else {
        $fel[] = 'Det finns ingen oanvänd reservomgång.';
    }
    return [$fel, $gjort];
}

/**
 * Lagar rundans lappar: en trasig fråga byts mot en reserv, en tom lapp fylls. Frågor utan fel rörs inte.
 * Returnerar en rad per ändring.
 */
function laga_runda(array $runda): array
{
    $gjort = [];
    $rid = (int)$runda['id'];
    $vecka = (string)$runda['vecka'];
    foreach (['Vuxen', 'Barn'] as $g) {
        // Valda frågor utan giltig lapp (t.ex. ett halvfärdigt urval) blir reserver
        q('UPDATE fragor SET vald = 0, nr = NULL WHERE runda_id = ? AND grupp = ? AND vald = 1 AND (nr IS NULL OR nr < 1 OR nr > 13)', [$rid, $g]);
        for ($lapp = 1; $lapp <= 13; $lapp++) {
            $ligger = $gammal = null;
            $orsak = 'lappen var tom';
            // Ligger flera frågor på lappen får den godkända stanna
            foreach (rader("SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr = ? ORDER BY granskning = 'godkand' DESC, id", [$rid, $g, $lapp]) as $f) {
                $fel = fraga_fel($f, $vecka);
                if (!$fel && !$ligger) {
                    $ligger = $f;
                    continue;
                }
                if ($fel) {
                    $gammal ??= $f;
                    $orsak = implode(' ', $fel);
                    q("UPDATE fragor SET vald = 0, nr = NULL, granskning = 'parkerad', granskare = ? WHERE id = ?", ['Skyddsnätet: ' . $orsak, $f['id']]);
                } else {
                    q('UPDATE fragor SET vald = 0, nr = NULL WHERE id = ?', [$f['id']]);
                }
            }
            if ($ligger) {
                continue;
            }
            $ny = hitta_reserv($runda, $g, $lapp, $gammal);
            if (!$ny) {
                continue; // kontrollera_runda() säger till
            }
            $samma = $gammal && granska_sort($ny) === granska_sort($gammal);
            q("UPDATE fragor SET vald = 1, nr = ?, veckans = ?, granskning = '' WHERE id = ?", [$lapp, $samma ? (int)$gammal['veckans'] : 0, $ny['id']]);
            $gjort[] = "$g lapp $lapp fick en reserv: \"{$ny['fraga']}\" ($orsak)";
        }
    }
    return $gjort;
}

/** Den bästa felfria reserven till lappen. $gammal = frågan som låg där. */
function hitta_reserv(array $runda, string $grupp, int $lapp, ?array $gammal): ?array
{
    $vecka = (string)$runda['vecka'];
    $pa_lokal = $lapp === lokal_lapp($vecka);
    $djurlapp = $lapp === 3 && $vecka >= LOKAL_LAPP_FRAN;
    $reserver = array_filter(rader("SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 0 AND granskning NOT IN ('kastad', 'parkerad') ORDER BY id",
        [$runda['id'], $grupp]), fn($r) => (!$r['lokal'] || $pa_lokal) && $r['bild'] !== '' && !fraga_fel($r, $vecka));
    $andra = []; // extern_id => lapp i de andra tipsen den här veckan
    foreach (rader('SELECT f.extern_id, f.nr FROM fragor f JOIN rundor r ON r.id = f.runda_id JOIN slingor s ON s.id = r.slinga_id
                    WHERE r.vecka = ? AND r.id <> ? AND s.aktiv = 1 AND f.grupp = ? AND f.vald = 1 AND f.extern_id <> \'\'', [$vecka, $runda['id'], $grupp]) as $x) {
        $andra[$x['extern_id']] = (int)$x['nr'];
    }
    $sort = $gammal ? granska_sort($gammal) : 'flerval';
    $ledig = fn($r) => !isset($andra[$r['extern_id']]);
    $vanlig = fn($r) => granska_sort($r) === 'flerval' && $r['kategori'] !== 'Vilket djur';
    foreach ([
        fn($r) => !$pa_lokal && ($andra[$r['extern_id']] ?? 0) === $lapp, // samma gemensamma fråga som i de andra tipsen
        fn($r) => $pa_lokal && $r['lokal'],
        fn($r) => $djurlapp && $r['kategori'] === 'Vilket djur' && $ledig($r),
        fn($r) => $gammal && granska_sort($r) === $sort && $r['kategori'] === $gammal['kategori'] && $ledig($r),
        fn($r) => $gammal && $sort !== 'flerval' && granska_sort($r) === $sort && $ledig($r),
        fn($r) => $vanlig($r) && $ledig($r),
        fn($r) => $ledig($r),
        fn($r) => true,
    ] as $villkor) {
        foreach ($reserver as $r) {
            if ($villkor($r)) {
                return $r;
            }
        }
    }
    return null;
}

// ------------------------------------------------------------------ reservomgången
/*
 * En färdig omgång med 13 gemensamma frågor per grupp, utan frågor som hör till en viss vecka. Frågeagenten sätter ihop den,
 * granskningsagenten granskar och laddar upp den (POST /api/agent/veckopaket?reserv=1). Den används en enda vecka;
 * sedan gör agenterna en ny, för då har deltagarna sett frågorna.
 */
function reservomgang_fil(): string
{
    return __DIR__ . '/../data/reservomgang.zip';
}

/** @return array{namn: string, tid: string, anvand: string}|null null = ingen uppladdad */
function reservomgang(): ?array
{
    // Läses direkt: installning() minns värdet under hela anropet
    $j = json_decode((string)varde("SELECT varde FROM installningar WHERE nyckel = 'reservomgang'"), true);
    return is_array($j) && is_file(reservomgang_fil()) ? $j + ['namn' => '', 'tid' => '', 'anvand' => ''] : null;
}

/** Ersätter rundans frågor med reservomgången. Tom text om det inte finns någon oanvänd. */
function anvand_reservomgang(array $runda): string
{
    $res = reservomgang();
    if (!$res || ($res['anvand'] !== '' && $res['anvand'] !== $runda['vecka'])) {
        return '';
    }
    $hade = runda_antal_fragor($runda) > 0;
    importera_veckopaket($runda, reservomgang_fil());
    satt_installning('reservomgang', (string)json_encode(['anvand' => $runda['vecka']] + $res));
    $text = $hade ? 'Veckans frågor gick inte att laga, så reservomgången används i stället.' : 'Veckans frågor saknades, så reservomgången används.';
    q("UPDATE rundor SET granskar_status = 'klar', granskar_tid = ?, granskar_rapport = ? WHERE id = ?",
        [nu_sql(), $text . ' Granskningsagenten granskade den när den gjordes.', $runda['id']]);
    return $text;
}

/** Tar emot reservomgången från granskningsagenten. Kastar RuntimeException om den inte går att använda. */
function spara_reservomgang(string $zipfil, string $namn): string
{
    $zip = new ZipArchive();
    if ($zip->open($zipfil) !== true) {
        throw new RuntimeException('Filen är ingen giltig zip-fil.');
    }
    $xlsx = $zip->getFromName('fragor.xlsx');
    if ($xlsx === false) {
        throw new RuntimeException('fragor.xlsx saknas i zip-filen.');
    }
    $tmp = sys_get_temp_dir() . '/vt_' . bin2hex(random_bytes(6)) . '.xlsx';
    file_put_contents($tmp, $xlsx);
    try {
        $rader = las_xlsx($tmp);
    } finally {
        @unlink($tmp);
    }
    $fel = [];
    $lappar = ['Vuxen' => [], 'Barn' => []];
    foreach ($rader as $r) {
        $id = $r['Id'] ?? '?';
        if (($r['Status'] ?? '') !== 'Förslag' || !isset($lappar[$r['Grupp'] ?? ''])) {
            $fel[] = "$id: bara valda frågor för Vuxen och Barn ska ingå.";
            continue;
        }
        $lappar[$r['Grupp']][] = (int)($r['Nr'] ?? 0);
        if (($r['Slinga'] ?? '') !== '' || ($r['Giltig till'] ?? '') !== '') {
            $fel[] = "$id: lokala och tidsbundna frågor får inte ingå.";
        }
        if (($r['Bild'] ?? '') === '' || $zip->locateName('media/' . $r['Bild']) === false) {
            $fel[] = "$id: bilden saknas i paketet.";
        }
    }
    $zip->close();
    foreach ($lappar as $g => $nr) {
        sort($nr);
        if ($nr !== range(1, 13)) {
            $fel[] = "$g: ska ha en fråga på var och en av lapp 1–13.";
        }
    }
    if ($fel) {
        throw new RuntimeException(implode(' ', $fel));
    }
    // Skriv klart filen bredvid först, så att en avbruten uppladdning aldrig förstör den som finns
    if (!copy($zipfil, reservomgang_fil() . '.ny') || !rename(reservomgang_fil() . '.ny', reservomgang_fil())) {
        throw new RuntimeException('Reservomgången gick inte att spara på servern.');
    }
    satt_installning('reservomgang', (string)json_encode(['namn' => $namn, 'tid' => nu_sql(), 'anvand' => '']));
    return 'Reservomgången är sparad och används om en veckas frågor saknas.';
}
