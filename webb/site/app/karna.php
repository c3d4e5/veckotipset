<?php
declare(strict_types=1);

// ------------------------------------------------------------------ konfig och databas
function konfig(?string $nyckel = null)
{
    static $k = null;
    if ($k === null) {
        $fil = __DIR__ . '/../config/config.php';
        if (!is_file($fil)) {
            http_response_code(500);
            exit('config/config.php saknas – kopiera config.example.php och fyll i.');
        }
        $k = require $fil;
    }
    return $nyckel === null ? $k : ($k[$nyckel] ?? null);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $d = konfig('db');
        $pdo = new PDO("mysql:host={$d['host']};dbname={$d['namn']};charset=utf8mb4", $d['anvandare'], $d['losen'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '" . (new DateTime('now', new DateTimeZone(konfig('tidszon'))))->format('P') . "'");
    }
    return $pdo;
}

function q(string $sql, array $p = []): PDOStatement
{
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}

function rad(string $sql, array $p = []): ?array
{
    $r = q($sql, $p)->fetch();
    return $r === false ? null : $r;
}

function rader(string $sql, array $p = []): array
{
    return q($sql, $p)->fetchAll();
}

function varde(string $sql, array $p = [])
{
    $v = q($sql, $p)->fetchColumn();
    return $v === false ? null : $v;
}

function installning(string $nyckel, string $standard = ''): string
{
    static $cache = [];
    if (!array_key_exists($nyckel, $cache)) {
        $cache[$nyckel] = varde('SELECT varde FROM installningar WHERE nyckel = ?', [$nyckel]);
    }
    return $cache[$nyckel] ?? $standard;
}

function satt_installning(string $nyckel, string $varde): void
{
    q('INSERT INTO installningar (nyckel, varde) VALUES (?, ?) ON DUPLICATE KEY UPDATE varde = VALUES(varde)', [$nyckel, $varde]);
}

/**
 * Databasuppgraderingar efter installationen. Körs vid varje anrop men gör bara något när schemaversionen är för låg.
 * Lägg nya steg sist och höj versionen; schema.sql ska alltid motsvara senaste versionen.
 */
function migrera(): void
{
    $v = (int)installning('schemaversion', '1');
    if ($v < 2) {
        q('ALTER TABLE forslag MODIFY typ VARCHAR(20) NOT NULL'); // förslag på lokal handlare (2026-12-07)
        satt_installning('schemaversion', '2');
    }
    if ($v < 3) {
        // När deltagaren tryckte "Visa frågan" – grunden för tidsgränsen (2026-12-15)
        q('CREATE TABLE IF NOT EXISTS visningar (
             registrering_id INT UNSIGNED NOT NULL,
             fraga_id INT UNSIGNED NOT NULL,
             lapp_nr TINYINT UNSIGNED NOT NULL,
             visad DATETIME NOT NULL,
             tidsgrans SMALLINT UNSIGNED NULL,
             PRIMARY KEY (registrering_id, fraga_id),
             FOREIGN KEY (registrering_id) REFERENCES registreringar(id) ON DELETE CASCADE,
             FOREIGN KEY (fraga_id) REFERENCES fragor(id) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '3');
    }
    if ($v < 4) {
        // Barn som svarar på en vuxens telefon (2026-12-15). Raderas den vuxne raderas barnet också.
        q('ALTER TABLE deltagare ADD COLUMN foralder_id INT UNSIGNED NULL AFTER ar_barn,
             ADD CONSTRAINT deltagare_foralder FOREIGN KEY (foralder_id) REFERENCES deltagare(id) ON DELETE CASCADE');
        satt_installning('schemaversion', '4');
    }
    if ($v < 5) {
        // Bildlicenser från Commons kan vara längre än 255 tecken (2026-12-15)
        q("ALTER TABLE fragor MODIFY bildlicens VARCHAR(1000) NOT NULL DEFAULT ''");
        satt_installning('schemaversion', '5');
    }
    if ($v < 6) {
        // Granskning fråga för fråga i admin (2026-12-17): godkänd/kastad, ändrad text och bild från Commons
        q("ALTER TABLE fragor ADD COLUMN granskning VARCHAR(10) NOT NULL DEFAULT '' AFTER agent_status,
             ADD COLUMN andrad TINYINT(1) NOT NULL DEFAULT 0 AFTER granskning,
             ADD COLUMN bild_kalla VARCHAR(255) NOT NULL DEFAULT '' AFTER andrad");
        satt_installning('schemaversion', '6');
    }
    if ($v < 7) {
        // Kommentar till frågeagenten vid granskningen (2026-12-17)
        q('ALTER TABLE fragor ADD COLUMN kommentar TEXT NULL AFTER bild_kalla');
        satt_installning('schemaversion', '7');
    }
    if ($v < 8) {
        // Flera tipspromenader (2026-12-17): startpunkt per tips för kartan, inbjudan av admins via e-post
        q('ALTER TABLE slingor ADD COLUMN lat DECIMAL(9,6) NULL AFTER pris_vuxen, ADD COLUMN lng DECIMAL(9,6) NULL AFTER lat');
        q('UPDATE slingor s SET lat = (SELECT AVG(l.lat) FROM lappar l WHERE l.slinga_id = s.id AND l.aktiv = 1),
                                lng = (SELECT AVG(l.lon) FROM lappar l WHERE l.slinga_id = s.id AND l.aktiv = 1)');
        q('ALTER TABLE admins ADD COLUMN inbjudan_hash CHAR(64) NULL, ADD COLUMN inbjudan_giltig DATETIME NULL');
        satt_installning('schemaversion', '8');
    }
    if ($v < 9) {
        // Steg 2 av flera tips (2026-12-17): egen Swish, egna texter och egna handlare per tips
        q("ALTER TABLE slingor ADD COLUMN presentation TEXT NULL, ADD COLUMN arrangor VARCHAR(150) NOT NULL DEFAULT '',
             ADD COLUMN swish_nummer VARCHAR(20) NOT NULL DEFAULT '', ADD COLUMN betalning VARCHAR(10) NOT NULL DEFAULT 'test'");
        q('CREATE TABLE IF NOT EXISTS handlare (
             id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
             slinga_id INT UNSIGNED NOT NULL,
             namn VARCHAR(150) NOT NULL,
             ort VARCHAR(100) NOT NULL DEFAULT \'\',
             lank VARCHAR(255) NOT NULL DEFAULT \'\',
             synlig TINYINT(1) NOT NULL DEFAULT 1,
             skapad DATETIME NOT NULL,
             FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        q('ALTER TABLE forslag ADD COLUMN slinga_id INT UNSIGNED NULL AFTER runda_id');
        q('UPDATE forslag f JOIN rundor r ON r.id = f.runda_id SET f.slinga_id = r.slinga_id');
        q('UPDATE forslag SET slinga_id = (SELECT id FROM slingor WHERE slug = ?) WHERE slinga_id IS NULL', [(string)konfig('standard_slinga')]);
        satt_installning('schemaversion', '9');
    }
    if ($v < 10) {
        // Steg 3 av flera tips (2026-12-17): gemensamma frågor på lapp 1–12, tipsets lokala fråga på lapp 13
        q('ALTER TABLE fragor ADD COLUMN lokal TINYINT(1) NOT NULL DEFAULT 0 AFTER kategori');
        q("UPDATE fragor SET lokal = 1 WHERE kategori IN ('Lokal', 'Evenemang')");
        satt_installning('schemaversion', '10');
    }
    if ($v < 11) {
        // Tipsets källor för lokala frågor, som lokal admin fyller i (2026-12-17)
        q('CREATE TABLE IF NOT EXISTS tips_kallor (
             id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
             slinga_id INT UNSIGNED NOT NULL,
             sort VARCHAR(20) NOT NULL,
             namn VARCHAR(150) NOT NULL,
             adress VARCHAR(255) NOT NULL DEFAULT \'\',
             kommentar VARCHAR(500) NOT NULL DEFAULT \'\',
             skapad DATETIME NOT NULL,
             FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '11');
    }
    if ($v < 12) {
        // Tipsets logga och temafärg (2026-12-17)
        q("ALTER TABLE slingor ADD COLUMN logga VARCHAR(100) NOT NULL DEFAULT '', ADD COLUMN farg VARCHAR(7) NOT NULL DEFAULT ''");
        satt_installning('schemaversion', '12');
    }
    if ($v < 13) {
        // Push-notiser till appen (2026-12-18): en rad per telefon som slagit på notiser
        q('CREATE TABLE IF NOT EXISTS push_prenumerationer (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  deltagare_id INT UNSIGNED NULL,
  endpoint VARCHAR(1000) NOT NULL,
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  p256dh VARCHAR(200) NOT NULL DEFAULT \'\',
  auth VARCHAR(100) NOT NULL DEFAULT \'\',
  sorter VARCHAR(60) NOT NULL DEFAULT \'runda,paminnelse,resultat\',
  senast_meddelande VARCHAR(40) NOT NULL DEFAULT \'\',
  senast_skickad DATETIME NULL,
  fel TINYINT UNSIGNED NOT NULL DEFAULT 0,
  skapad DATETIME NOT NULL,
  KEY (slinga_id),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE,
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '13');
    }
    if ($v < 14) {
        // Egna quiz (2026-12-18): en QR-kod, frågorna i följd
        q('CREATE TABLE IF NOT EXISTS quiz (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  kod VARCHAR(12) NOT NULL UNIQUE,
  namn VARCHAR(120) NOT NULL,
  beskrivning TEXT NULL,
  malgrupp VARCHAR(10) NOT NULL DEFAULT \'Alla\',
  kostnad INT UNSIGNED NOT NULL DEFAULT 0,
  start DATETIME NOT NULL,
  slut DATETIME NOT NULL,
  topplista VARCHAR(10) NOT NULL DEFAULT \'live\',
  status VARCHAR(10) NOT NULL DEFAULT \'utkast\',
  skapad DATETIME NOT NULL,
  KEY (slinga_id),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        q('CREATE TABLE IF NOT EXISTS quizfragor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  nr INT UNSIGNED NOT NULL,
  svarstyp VARCHAR(12) NOT NULL DEFAULT \'Flerval\',
  fraga TEXT NOT NULL,
  alt TEXT NULL,
  ratt VARCHAR(10) NOT NULL DEFAULT \'\',
  bild VARCHAR(100) NOT NULL DEFAULT \'\',
  bildlicens VARCHAR(255) NOT NULL DEFAULT \'\',
  visste_du_att TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  grans_km DECIMAL(8,2) NULL,
  tid_sek INT UNSIGNED NOT NULL DEFAULT 30,
  KEY (quiz_id, nr),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        q('CREATE TABLE IF NOT EXISTS quizdeltagare (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  deltagare_id INT UNSIGNED NOT NULL,
  startad DATETIME NOT NULL,
  klar DATETIME NULL,
  poang INT UNSIGNED NOT NULL DEFAULT 0,
  geo_km DECIMAL(10,2) NULL,
  total_tid INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY (quiz_id, deltagare_id),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE,
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        q('CREATE TABLE IF NOT EXISTS quizsvar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quizdeltagare_id INT UNSIGNED NOT NULL,
  fraga_id INT UNSIGNED NOT NULL,
  visad DATETIME NOT NULL,
  tid_sek INT UNSIGNED NOT NULL,
  svar VARCHAR(60) NULL,
  ratt TINYINT(1) NULL,
  avstand_km DECIMAL(10,2) NULL,
  svarad DATETIME NULL,
  UNIQUE KEY (quizdeltagare_id, fraga_id),
  FOREIGN KEY (quizdeltagare_id) REFERENCES quizdeltagare(id) ON DELETE CASCADE,
  FOREIGN KEY (fraga_id) REFERENCES quizfragor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '14');
    }
    if ($v < 15) {
        // Quiz steg 2: betalning med tipsets Swish, och priser per placering
        // Varje ändring kontrolleras först, så att ett avbrutet försök kan köras om
        if (!rad("SHOW COLUMNS FROM quizdeltagare LIKE 'betalstatus'")) {
            q("ALTER TABLE quizdeltagare ADD betalstatus VARCHAR(10) NOT NULL DEFAULT 'gratis'");
        }
        if (!rad("SHOW COLUMNS FROM betalningar LIKE 'quiz_id'")) q('ALTER TABLE betalningar MODIFY runda_id INT UNSIGNED NULL, ADD slinga_id INT UNSIGNED NULL, ADD quiz_id INT UNSIGNED NULL,
  ADD quizdeltagare_id INT UNSIGNED NULL, ADD KEY (quiz_id),
  ADD FOREIGN KEY (quizdeltagare_id) REFERENCES quizdeltagare(id) ON DELETE SET NULL');
        q('CREATE TABLE IF NOT EXISTS quizpriser (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  placering TINYINT UNSIGNED NOT NULL,
  text VARCHAR(300) NOT NULL,
  bild VARCHAR(100) NOT NULL DEFAULT \'\',
  KEY (quiz_id, placering),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '15');
    }
    if ($v < 16) {
        // Quiz steg 3: gemensam quizbank och beställningar till frågeagenten
        q('CREATE TABLE IF NOT EXISTS quizbank (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kalla VARCHAR(10) NOT NULL,
  extern_id VARCHAR(60) NOT NULL,
  slinga_id INT UNSIGNED NULL,
  grupp VARCHAR(5) NOT NULL DEFAULT \'Vuxen\',
  kategori VARCHAR(30) NOT NULL DEFAULT \'\',
  tema VARCHAR(200) NOT NULL DEFAULT \'\',
  svarstyp VARCHAR(12) NOT NULL DEFAULT \'Flerval\',
  fraga TEXT NOT NULL,
  alt TEXT NULL,
  ratt VARCHAR(10) NOT NULL DEFAULT \'\',
  bild VARCHAR(160) NOT NULL DEFAULT \'\',
  bildlicens VARCHAR(1000) NOT NULL DEFAULT \'\',
  visste_du_att TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  grans_km DECIMAL(8,2) NULL,
  kallor TEXT NULL,
  bestallning_id INT UNSIGNED NULL,
  skapad DATETIME NOT NULL,
  UNIQUE KEY (kalla, extern_id),
  KEY (slinga_id),
  KEY (grupp, kategori)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        q('CREATE TABLE IF NOT EXISTS quizbestallningar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  quiz_id INT UNSIGNED NULL,
  antal TINYINT UNSIGNED NOT NULL,
  tema VARCHAR(200) NOT NULL,
  grupp VARCHAR(5) NOT NULL DEFAULT \'Vuxen\',
  lokal TINYINT(1) NOT NULL DEFAULT 0,
  karta TINYINT(1) NOT NULL DEFAULT 0,
  kommentar TEXT NULL,
  status VARCHAR(12) NOT NULL DEFAULT \'ny\',
  meddelande TEXT NULL,
  levererade INT UNSIGNED NOT NULL DEFAULT 0,
  skapad DATETIME NOT NULL,
  hamtad DATETIME NULL,
  levererad DATETIME NULL,
  KEY (status),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE,
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        if (!rad("SHOW COLUMNS FROM quizfragor LIKE 'dela'")) {
            q('ALTER TABLE quizfragor ADD dela TINYINT(1) NOT NULL DEFAULT 0, ADD bank_id INT UNSIGNED NULL');
        }
        satt_installning('schemaversion', '16');
    }
    if ($v < 17) {
        // Quizbanken: huvudadmin kan ta bort frågor (raden döljs, så att den inte importeras igen)
        if (!rad("SHOW COLUMNS FROM quizbank LIKE 'borttagen'")) {
            q('ALTER TABLE quizbank ADD borttagen TINYINT(1) NOT NULL DEFAULT 0');
        }
        satt_installning('schemaversion', '17');
    }
    if ($v < 18) {
        // Vinnarbilder i egna quiz (bildspel på resultatsidan och storbilden)
        q('CREATE TABLE IF NOT EXISTS quizbilder (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  quizdeltagare_id INT UNSIGNED NOT NULL,
  fil VARCHAR(40) NOT NULL,
  skapad DATETIME NOT NULL,
  UNIQUE KEY (quizdeltagare_id),
  KEY (quiz_id),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE,
  FOREIGN KEY (quizdeltagare_id) REFERENCES quizdeltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '18');
    }
    if ($v < 19) {
        // Översiktens steglista: bocken "Facebook-inlägget publicerat"
        if (!rad("SHOW COLUMNS FROM rundor LIKE 'facebook_tid'")) {
            q('ALTER TABLE rundor ADD facebook_tid DATETIME NULL');
        }
        satt_installning('schemaversion', '19');
    }
    if ($v < 20) {
        // Rundans längd (t.ex. "2,5 km") som visas på tipsets startsida och kartsida
        if (!rad("SHOW COLUMNS FROM slingor LIKE 'langd'")) {
            q("ALTER TABLE slingor ADD langd VARCHAR(30) NOT NULL DEFAULT ''");
        }
        satt_installning('schemaversion', '20');
    }
    if ($v < 21) {
        // Familjetestet är avslutat (2026-12-19): testrundorna (vecka 2000-01-01) tas bort i alla tips med frågor,
        // registreringar, svar och bilder (kaskad), och deras bild- och mediamappar. Deltagarna finns kvar.
        $ids = array_map('intval', array_column(rader("SELECT id FROM rundor WHERE vecka = '2000-01-01'"), 'id'));
        if ($ids) {
            $lista = implode(',', $ids);
            q("DELETE FROM betalningar WHERE runda_id IN ($lista)");
            q("UPDATE forslag SET runda_id = NULL WHERE runda_id IN ($lista)");
            q("DELETE FROM rundor WHERE id IN ($lista)");
            foreach ($ids as $id) {
                foreach ([__DIR__ . '/../data/bilder/' . $id, __DIR__ . '/../media/' . media_mapp($id)] as $mapp) {
                    foreach (glob($mapp . '/*') ?: [] as $fil) {
                        @unlink($fil);
                    }
                    @rmdir($mapp);
                }
            }
        }
        satt_installning('schemaversion', '21');
    }
    if ($v < 22) {
        // Granskningsagenten (2026-12-19): granskar veckans omgång före Martin, byter ut och parkerar frågor
        if (!rad("SHOW COLUMNS FROM fragor LIKE 'granskare'")) {
            q('ALTER TABLE fragor ADD granskare TEXT NULL');
        }
        if (!rad("SHOW COLUMNS FROM rundor LIKE 'granskar_status'")) {
            q("ALTER TABLE rundor ADD granskar_status VARCHAR(12) NOT NULL DEFAULT '', ADD granskar_tid DATETIME NULL, ADD granskar_rapport MEDIUMTEXT NULL");
        }
        satt_installning('schemaversion', '22');
    }
    if ($v < 23) {
        // Beställaren av quizfrågor får mejl när agenten är klar (2026-12-21)
        if (!rad("SHOW COLUMNS FROM quizbestallningar LIKE 'admin_id'")) {
            q('ALTER TABLE quizbestallningar ADD admin_id INT UNSIGNED NULL AFTER quiz_id');
        }
        satt_installning('schemaversion', '23');
    }
    if ($v < 24) {
        // Fler kartfrågor i quiz, och landfrågor (2026-12-21). Lika poäng avgörs av summan av avstånden i punktfrågorna;
        // geo_saknas = antal punktfrågor utan svar (den som saknar svar hamnar efter dem som svarat på alla).
        if (!rad("SHOW COLUMNS FROM quizdeltagare LIKE 'geo_saknas'")) {
            q('ALTER TABLE quizdeltagare ADD geo_saknas SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER geo_km');
            q('UPDATE quizdeltagare SET geo_saknas = 1 WHERE geo_km IS NULL AND klar IS NOT NULL');
        }
        if (!rad("SHOW COLUMNS FROM quizbestallningar LIKE 'karta_punkt'")) {
            q('ALTER TABLE quizbestallningar ADD karta_punkt TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER karta, ADD karta_land TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER karta_punkt');
            q('UPDATE quizbestallningar SET karta_punkt = 1 WHERE karta = 1');
        }
        satt_installning('schemaversion', '24');
    }
    if ($v < 25) {
        // Admin kan ta bort ett resultat ur resultatlistorna (2026-12-21). Svaren finns kvar och det går att återställa.
        if (!rad("SHOW COLUMNS FROM registreringar LIKE 'borttagen_tid'")) {
            q('ALTER TABLE registreringar ADD borttagen_tid DATETIME NULL AFTER lott, ADD borttagen_anledning VARCHAR(200) NULL AFTER borttagen_tid');
        }
        satt_installning('schemaversion', '25');
    }
    if ($v < 26) {
        // Rundans väg, spårad när lapparna sattes upp (2027-01-02)
        q('CREATE TABLE IF NOT EXISTS slinga_spar (
             slinga_id INT UNSIGNED NOT NULL PRIMARY KEY,
             punkter MEDIUMTEXT NOT NULL,
             langd_m INT UNSIGNED NOT NULL,
             sparad DATE NOT NULL,
             FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci');
        satt_installning('schemaversion', '26');
    }
}

/** Nyckel som frågeagenten använder för att hämta granskningen (härledd, behöver inte sparas). */
function agent_nyckel(): string
{
    return substr(hash_hmac('sha256', 'frageagent', (string)konfig('jobb_nyckel')), 0, 32);
}

// ------------------------------------------------------------------ tidsgräns per fråga
const TID_MARGINAL = 5; // sekunder extra för mobilnätet innan ett svar räknas som för sent

/** Sekunder deltagaren har på sig efter "Visa frågan". null = ingen tidsgräns (barn). */
function tidsgrans(array $f, string $grupp): ?int
{
    if ($grupp === 'Barn') {
        return null;
    }
    return $f['svarstyp'] === 'Musik' ? (int)(konfig('tid_musik') ?? 60) : (int)(konfig('tid_fraga') ?? 30);
}

/**
 * Stänger frågor där tiden har gått ut utan svar: de räknas som besvarade med fel svar (0 poäng).
 * Utslagsfrågan (lapp 0) markerar i stället registreringen som klar utan utslagssvar.
 */
function stang_utgangna(array $reg): void
{
    foreach (rader('SELECT v.* FROM visningar v LEFT JOIN svar s ON s.registrering_id = v.registrering_id AND s.fraga_id = v.fraga_id
                    WHERE v.registrering_id = ? AND v.tidsgrans IS NOT NULL AND s.id IS NULL', [$reg['id']]) as $v) {
        $slut = strtotime($v['visad']) + (int)$v['tidsgrans'] + TID_MARGINAL;
        if (nu()->getTimestamp() <= $slut) {
            continue;
        }
        if ((int)$v['lapp_nr'] === 0) {
            q('UPDATE registreringar SET klar_tid = COALESCE(klar_tid, ?) WHERE id = ?', [date('Y-m-d H:i:s', $slut), $reg['id']]);
        } else {
            // granskad = 1: en fråga där tiden gick ut är inget misstänkt, den behöver ingen kontroll
            q('INSERT IGNORE INTO svar (registrering_id, fraga_id, lapp_nr, svar, ratt, tid, flaggor, granskad) VALUES (?, ?, ?, \'\', 0, ?, \'tid_slut\', 1)',
                [$reg['id'], $v['fraga_id'], $v['lapp_nr'], date('Y-m-d H:i:s', $slut)]);
        }
    }
}

// ------------------------------------------------------------------ tid och veckocykel
// En runda öppnar lördag 00:00 och stänger fredag 20:00 (sedan 2026-12-24, förut torsdag 23:59). Resultatet publiceras
// på fredagskvällen. Ändras tiden: ändra också texten i assets/app.js och socialagent/ och frageagent/.
const RUNDA_STANGER_TEXT = 'fredag kl. 20.00';

function nu(): DateTimeImmutable
{
    $tz = new DateTimeZone(konfig('tidszon'));
    $test = $_ENV['VECKOTIPSET_NU'] ?? getenv('VECKOTIPSET_NU'); // för tester
    return new DateTimeImmutable($test ?: 'now', $tz);
}

function nu_sql(): string
{
    return nu()->format('Y-m-d H:i:s');
}

/** Lördagen för rundan som gäller vid tidpunkten $t (hela fredagen räknas till rundan som stänger då). */
function rundans_lordag(?DateTimeImmutable $t = null): string
{
    $t = ($t ?? nu())->setTime(0, 0);
    $dagar = ((int)$t->format('N') + 1) % 7; // lör=0, sön=1 … fre=6
    return $t->modify("-$dagar days")->format('Y-m-d');
}

/** När rundan som öppnar lördag $lordag stänger: fredagen efter kl. 20.00. */
function runda_slut(string $lordag, ?DateTimeZone $tz = null): DateTimeImmutable
{
    return (new DateTimeImmutable($lordag . ' 00:00:00', $tz ?? nu()->getTimezone()))->modify('+6 days')->setTime(20, 0);
}

function runda_oppen(string $lordag, ?DateTimeImmutable $t = null): bool
{
    $t = $t ?? nu();
    $start = new DateTimeImmutable($lordag . ' 00:00:00', $t->getTimezone());
    return $t >= $start && $t < runda_slut($lordag, $t->getTimezone());
}

function nasta_lordag(?DateTimeImmutable $t = null): string
{
    return (new DateTimeImmutable(rundans_lordag($t)))->modify('+7 days')->format('Y-m-d');
}

function veckodag_text(string $datum): string
{
    $d = new DateTimeImmutable($datum);
    $dagar = ['', 'måndag', 'tisdag', 'onsdag', 'torsdag', 'fredag', 'lördag', 'söndag'];
    $man = ['', 'januari', 'februari', 'mars', 'april', 'maj', 'juni', 'juli', 'augusti', 'september', 'oktober', 'november', 'december'];
    return $dagar[(int)$d->format('N')] . ' ' . (int)$d->format('j') . ' ' . $man[(int)$d->format('n')];
}

// ------------------------------------------------------------------ slinga och runda
/**
 * Tipset (slingan) som sidan gäller. Varje tips har en egen sökväg: /ronneby, /karlskrona … (sedan 2026-12-17).
 * index.php väljer tipset från adressen, admin från inloggningen. Annars standardtipset i config.php.
 */
function slinga(): array
{
    if (empty($GLOBALS['vt_slinga'])) {
        $vard = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
        $s = rad('SELECT s.* FROM slinga_vardar v JOIN slingor s ON s.id = v.slinga_id WHERE v.vard = ?', [$vard])
            ?? rad('SELECT * FROM slingor WHERE slug = ?', [konfig('standard_slinga')]);
        if (!$s) {
            http_response_code(500);
            exit('Ingen slinga är uppsatt. Kör install.php.');
        }
        $GLOBALS['vt_slinga'] = $s;
    }
    return $GLOBALS['vt_slinga'];
}

function satt_slinga(array $s): void
{
    $GLOBALS['vt_slinga'] = $s;
}

/** Ord som inte får vara ett tips sökväg (de används av sajten själv). */
const RESERVERADE_SOKVAGAR = ['admin', 'api', 'assets', 'media', 'jobb', 'swish', 'p', 'test', 'resultat', 'registrera', 'redo',
    'betala', 'betald', 'avslut', 'ikapp', 'logga-in', 'in', 'logga-ut', 'mina-sidor', 'villkor', 'avregistrera', 'install',
    'app', 'config', 'data', 'sql', 'verktyg', 'tips', 'alla', 'om', 'hem', 'index', 'q', 'quiz'];

function giltig_sokvag(string $slug): bool
{
    return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $slug) && strlen($slug) >= 2 && !in_array($slug, RESERVERADE_SOKVAGAR, true);
}

/** Tipsets adress, t.ex. https://veckotipset.se/karlskrona */
function tips_url(array $s, string $vag = ''): string
{
    return rtrim(konfig('bas_url'), '/') . '/' . $s['slug'] . ($vag === '/' ? '' : $vag);
}

function hamta_runda(int $slinga_id, string $lordag, bool $skapa = false): ?array
{
    $r = rad('SELECT * FROM rundor WHERE slinga_id = ? AND vecka = ?', [$slinga_id, $lordag]);
    if (!$r && $skapa) {
        q('INSERT INTO rundor (slinga_id, vecka) VALUES (?, ?)', [$slinga_id, $lordag]);
        $r = rad('SELECT * FROM rundor WHERE slinga_id = ? AND vecka = ?', [$slinga_id, $lordag]);
    }
    return $r;
}

/** Rundan som är öppen just nu (bara om den har status 'klar', dvs. frågorna är godkända i admin). */
/** Adressen till en lapps fråga. */
function lapp_url(string $kod): string
{
    return '/p/' . rawurlencode($kod);
}

function aktuell_runda(): ?array
{
    $lordag = rundans_lordag();
    if (!runda_oppen($lordag)) {
        return null;
    }
    $r = hamta_runda((int)slinga()['id'], $lordag);
    return ($r && $r['status'] !== 'utkast') ? $r : null;
}

/** Rundans frågor på lapparna 1–13. (Lapp 0 var utslagsfrågan, som togs bort 2026-12-15.) */
function valda_fragor(int $runda_id, string $grupp): array
{
    return rader('SELECT * FROM fragor WHERE runda_id = ? AND grupp = ? AND vald = 1 AND nr >= 1 ORDER BY nr', [$runda_id, $grupp]);
}

// ------------------------------------------------------------------ deltagarens identitet
const KAKA = 'vt_nyckel';

function slumpnyckel(int $byte = 24): string
{
    return rtrim(strtr(base64_encode(random_bytes($byte)), '+/', '-_'), '=');
}

function satt_kaka(string $nyckel): void
{
    setcookie(KAKA, $nyckel, [
        'expires' => time() + 365 * 86400,
        'path' => '/',
        'domain' => konfig('kak_doman') ?: '',
        'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || str_starts_with(konfig('bas_url'), 'https'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function skapa_nyckel(int $deltagare_id, string $typ, string $giltighet): string
{
    $n = slumpnyckel();
    q('INSERT INTO nycklar (deltagare_id, hash, typ, skapad, senast_anvand, giltig_till) VALUES (?, ?, ?, ?, ?, ?)',
        [$deltagare_id, hash('sha256', $n), $typ, nu_sql(), nu_sql(), nu()->modify($giltighet)->format('Y-m-d H:i:s')]);
    return $n;
}

/** Loggar in den här webbläsaren som deltagaren: ny enhetsnyckel i en kaka (12 månader, förnyas vid varje besök). */
function logga_in_deltagare(int $deltagare_id): string
{
    $n = skapa_nyckel($deltagare_id, 'enhet', '+12 months');
    satt_kaka($n);
    $_COOKIE[KAKA] = $n;
    sessionsstart();
    $_SESSION['ny_nyckel'] = $n; // nästa sida lägger en reservkopia i webbläsarens lokala lagring
    return $n;
}

/** Inloggad deltagare via kakan, eller via nyckel i header (reservkopia i localStorage). */
function deltagare(): ?array
{
    static $d = false;
    if ($d !== false) {
        return $d;
    }
    $d = null;
    $nyckel = $_COOKIE[KAKA] ?? ($_SERVER['HTTP_X_VT_NYCKEL'] ?? '');
    if ($nyckel === '' || strlen($nyckel) > 64) {
        return null;
    }
    $n = rad("SELECT * FROM nycklar WHERE hash = ? AND typ = 'enhet' AND giltig_till > ?", [hash('sha256', $nyckel), nu_sql()]);
    if (!$n) {
        return null;
    }
    $d = rad('SELECT * FROM deltagare WHERE id = ?', [$n['deltagare_id']]);
    if ($d) {
        // Förnya: 12 månader från senaste besöket. Högst en gång per dygn för att spara skrivningar.
        if (substr($n['senast_anvand'], 0, 10) !== nu()->format('Y-m-d')) {
            q('UPDATE nycklar SET senast_anvand = ?, giltig_till = ? WHERE id = ?', [nu_sql(), nu()->modify('+12 months')->format('Y-m-d H:i:s'), $n['id']]);
            q('UPDATE deltagare SET senast_aktiv = ? WHERE id = ?', [nu_sql(), $d['id']]);
        }
        if (!isset($_COOKIE[KAKA]) || $_COOKIE[KAKA] !== $nyckel) {
            satt_kaka($nyckel); // återställ kakan från reservkopian
        }
    }
    return $d;
}

/**
 * Sexsiffrig inloggningskod (för appen). Sparas som en engångsnyckel vars hash bygger på e-postadressen och koden,
 * så att samma kod hos två personer inte krockar och koden bara fungerar ihop med rätt adress.
 */
function inloggningskod_nyckel(string $epost, string $kod): string
{
    return 'kod|' . mb_strtolower(trim($epost)) . '|' . $kod;
}

/** Skapar en kod som gäller i 30 minuter. Returnerar koden, eller '' om det inte gick. */
function skapa_inloggningskod(int $deltagare_id, string $epost): string
{
    for ($i = 0; $i < 5; $i++) {
        $kod = sprintf('%06d', random_int(0, 999999));
        $hash = hash('sha256', inloggningskod_nyckel($epost, $kod));
        if (varde('SELECT id FROM nycklar WHERE hash = ?', [$hash]) === null) {
            q('INSERT INTO nycklar (deltagare_id, hash, typ, skapad, senast_anvand, giltig_till) VALUES (?, ?, ?, ?, ?, ?)',
                [$deltagare_id, $hash, 'engang', nu_sql(), nu_sql(), nu()->modify('+30 minutes')->format('Y-m-d H:i:s')]);
            return $kod;
        }
    }
    return '';
}

/** Löser in en engångsnyckel (mejllänk eller återhopp från Swish). Returnerar deltagar-id eller null. */
function los_in_engangsnyckel(string $nyckel): ?int
{
    $n = rad("SELECT * FROM nycklar WHERE hash = ? AND typ = 'engang' AND anvand = 0 AND giltig_till > ?", [hash('sha256', $nyckel), nu_sql()]);
    if (!$n) {
        return null;
    }
    q('UPDATE nycklar SET anvand = 1 WHERE id = ?', [$n['id']]);
    logga_in_deltagare((int)$n['deltagare_id']);
    return (int)$n['deltagare_id'];
}

function registrering(int $deltagare_id, int $runda_id): ?array
{
    return rad('SELECT * FROM registreringar WHERE deltagare_id = ? AND runda_id = ?', [$deltagare_id, $runda_id]);
}

/**
 * Barnet som svarar på den vuxnes telefon den här rundan (högst ett), med barnets registrering i 'reg'.
 * Null om den vuxne inte har något barn med sig.
 */
function medfoljande_barn(array $d, int $runda_id): ?array
{
    if ($d['ar_barn']) {
        return null;
    }
    $b = rad('SELECT d.* FROM deltagare d JOIN registreringar rg ON rg.deltagare_id = d.id AND rg.runda_id = ?
              WHERE d.foralder_id = ? ORDER BY rg.id DESC LIMIT 1', [$runda_id, $d['id']]);
    if ($b) {
        $b['reg'] = registrering((int)$b['id'], $runda_id);
    }
    return $b;
}

/** Barnet som senast var med den vuxne (för att fylla i registreringen), och om det var med förra gången den vuxne var med. */
function senaste_barn(array $d, int $runda_id): ?array
{
    if ($d['ar_barn']) {
        return null;
    }
    $b = rad('SELECT d.*, (SELECT MAX(runda_id) FROM registreringar WHERE deltagare_id = d.id AND runda_id <> ?) AS senast
              FROM deltagare d WHERE d.foralder_id = ? ORDER BY senast DESC, d.id DESC LIMIT 1', [$runda_id, $d['id']]);
    if ($b) {
        $forra = varde('SELECT MAX(runda_id) FROM registreringar WHERE deltagare_id = ? AND runda_id <> ?', [$d['id'], $runda_id]);
        $b['var_med'] = $forra !== null && (int)$b['senast'] === (int)$forra;
    }
    return $b;
}

/**
 * Kopplar ett barn till den vuxne och registrerar det för rundan (gratis). Barnet blir en egen deltagare med den
 * vuxnes telefonnummer. Returnerar ett felmeddelande, eller null om det gick bra.
 */
function koppla_barn(array $vuxen, string $namn, int $runda_id): ?string
{
    $namn = trim(preg_replace('/\s+/', ' ', $namn));
    if (mb_strlen($namn) < 2) {
        return 'Skriv barnets namn.';
    }
    if (mb_strtolower($namn) === mb_strtolower($vuxen['namn'])) {
        return 'Barnet behöver ett annat namn än du.';
    }
    if (medfoljande_barn($vuxen, $runda_id)) {
        return 'Du har redan ett barn med dig den här veckan.';
    }
    $b = rad('SELECT * FROM deltagare WHERE namn = ? AND telefon = ?', [$namn, $vuxen['telefon']]);
    if ($b && (!$b['ar_barn'] || ($b['foralder_id'] !== null && (int)$b['foralder_id'] !== (int)$vuxen['id']))) {
        return 'Det namnet används redan med ditt telefonnummer. Skriv barnets för- och efternamn.';
    }
    if ($b) {
        $id = (int)$b['id'];
        q('UPDATE deltagare SET foralder_id = ?, senast_aktiv = ? WHERE id = ?', [$vuxen['id'], nu_sql(), $id]);
    } else {
        q('INSERT INTO deltagare (namn, telefon, epost, ar_barn, foralder_id, epost_utskick, avreg_token, skapad, senast_aktiv)
           VALUES (?, ?, \'\', 1, ?, 0, ?, ?, ?)', [$namn, $vuxen['telefon'], $vuxen['id'], bin2hex(random_bytes(16)), nu_sql(), nu_sql()]);
        $id = (int)db()->lastInsertId();
        q('INSERT INTO samtycken (deltagare_id, typ, varde, tid) VALUES (?, \'villkor\', 1, ?)', [$id, nu_sql()]);
    }
    q('INSERT IGNORE INTO registreringar (deltagare_id, runda_id, grupp, betalstatus, skapad) VALUES (?, ?, \'Barn\', \'gratis\', ?)',
        [$id, $runda_id, nu_sql()]);
    return null;
}

function upplast(array $reg): bool
{
    return in_array($reg['betalstatus'], ['betald', 'gratis', 'test'], true);
}

// ------------------------------------------------------------------ webb-hjälp
function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * Adress inom sajten. Deltagarsidor får tipsets sökväg först (/ronneby/registrera), utom på startsidan med alla tips.
 * Admin, filer och agenternas API ligger utanför tipsen.
 */
function url(string $vag = '/'): string
{
    $bas = rtrim(konfig('bas_url'), '/');
    if (!empty($GLOBALS['vt_hem']) || preg_match('~^/(admin|assets/|media/|jobb|swish/|api/agent/|api/sammanstallning|api/bild/\d)~', $vag)) {
        return $bas . $vag;
    }
    return tips_url(slinga(), $vag);
}

function till(string $vag): never
{
    // Hela adresser (https://, swish://) skickas som de är, sökvägar görs om till tipsets adress
    header('Location: ' . (preg_match('~^[a-z][a-z0-9+.-]*://~i', $vag) ? $vag : url($vag)));
    exit;
}

function json_svar(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function sessionsstart(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => str_starts_with(konfig('bas_url'), 'https')]);
        session_name('vt_sess');
        // Egen sessionsmapp: i webbhotellets gemensamma tillfälliga mapp rensas inloggningar redan efter 24 minuter utan aktivitet
        $mapp = __DIR__ . '/../data/sessioner';
        if (!is_dir($mapp)) {
            @mkdir($mapp, 0700, true);
        }
        if (is_dir($mapp) && is_writable($mapp)) {
            session_save_path($mapp);
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '200');
        }
        ini_set('session.gc_maxlifetime', (string)(14 * 86400));
        session_start();
    }
}

function csrf(): string
{
    sessionsstart();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = slumpnyckel(18);
    }
    return $_SESSION['csrf'];
}

function csrf_falt(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">';
}

function kontrollera_csrf(): void
{
    sessionsstart();
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(400);
        exit('Sidan hade gått ut. Gå tillbaka, ladda om och försök igen.');
    }
}

function flash(?string $text = null): ?string
{
    sessionsstart();
    if ($text !== null) {
        $_SESSION['flash'] = $text;
        return null;
    }
    $t = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $t;
}

function post(string $f, string $standard = ''): string
{
    $v = $_POST[$f] ?? $standard;
    return is_string($v) ? trim($v) : $standard;
}

function normalisera_telefon(string $t): string
{
    $t = preg_replace('/[^\d+]/', '', $t);
    if (str_starts_with($t, '+')) {
        $t = substr($t, 1);
    } elseif (str_starts_with($t, '00')) {
        $t = substr($t, 2);
    } elseif (str_starts_with($t, '0')) {
        $t = '46' . substr($t, 1);
    }
    return $t;
}

function visa_telefon(string $t): string
{
    return str_starts_with($t, '46') ? '0' . substr($t, 2) : '+' . $t;
}

/** Enkel spärr: högst $max försök per $sek sekunder för en nyckel (t.ex. ip+åtgärd). */
function sparr(string $nyckel, int $max, int $sek): bool
{
    $nyckel = substr($nyckel, 0, 120);
    $r = rad('SELECT * FROM sparr WHERE nyckel = ?', [$nyckel]);
    if (!$r || strtotime($r['fran']) < nu()->getTimestamp() - $sek) {
        q('REPLACE INTO sparr (nyckel, antal, fran) VALUES (?, 1, ?)', [$nyckel, nu_sql()]);
        return true;
    }
    if ($r['antal'] >= $max) {
        return false;
    }
    q('UPDATE sparr SET antal = antal + 1 WHERE nyckel = ?', [$nyckel]);
    return true;
}

function ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0';
}

function avstand_m(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $r = 6371000.0;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $dp = deg2rad($lat2 - $lat1);
    $dl = deg2rad($lon2 - $lon1);
    $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/** Frågornas bilder ligger i en mapp per runda med ogissbart namn, så att de inte kan hittas före rundan. */
function media_mapp(int $runda_id): string
{
    return substr(hash_hmac('sha256', 'runda' . $runda_id, (string)konfig('jobb_nyckel')), 0, 20);
}

function media_url(int $runda_id, string $fil): string
{
    return url('/media/' . media_mapp($runda_id) . '/' . rawurlencode($fil));
}

function logg(string $text): void
{
    $mapp = __DIR__ . '/../data/logg';
    if (!is_dir($mapp)) {
        @mkdir($mapp, 0770, true);
    }
    @file_put_contents($mapp . '/' . nu()->format('Y-m') . '.log', nu()->format('Y-m-d H:i:s') . ' ' . $text . "\n", FILE_APPEND);
}

// ================================================================== tipsets logga och temafärg
const STANDARD_FARG = '#12416b'; // Ånblå, Veckotipsets grafiska profil (2026-12-18)

/** Adress till tipsets logga, eller '' om den saknas. */
function logga_url(array $s): string
{
    return ($s['logga'] ?? '') !== '' ? url('/media/tips/' . rawurlencode($s['logga'])) : '';
}

/** Gör färgen så mörk att vit text på den går att läsa (kontrast minst 4,5:1). */
function lasbar_farg(string $hex): string
{
    [$r, $g, $b] = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    $lum = function (float $r, float $g, float $b): float {
        $f = fn($c) => ($c /= 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
    };
    for ($i = 0; $i < 40 && 1.05 / ($lum($r, $g, $b) + 0.05) < 4.5; $i++) {
        [$r, $g, $b] = [$r * 0.92, $g * 0.92, $b * 0.92];
    }
    return sprintf('#%02x%02x%02x', (int)round($r), (int)round($g), (int)round($b));
}

/** Tipsets färg för appen (manifest och theme-color), samma blå som sidhuvudet. */
function app_farg(array $s): string
{
    $f = $s['farg'] ?? '';
    return preg_match('/^#[0-9a-f]{6}$/', $f) ? $f : STANDARD_FARG;
}

/** CSS som byter Veckotipsets blå mot tipsets färg. */
function tema_css(array $s): string
{
    $f = $s['farg'] ?? '';
    if (!preg_match('/^#[0-9a-f]{6}$/', $f) || $f === STANDARD_FARG) {
        return '';
    }
    [$r, $g, $b] = array_map('hexdec', str_split(ltrim($f, '#'), 2));
    $ljus = sprintf('#%02x%02x%02x', (int)round(255 - (255 - $r) * 0.12), (int)round(255 - (255 - $g) * 0.12), (int)round(255 - (255 - $b) * 0.12));
    return '<style>:root{--bla:' . $f . ';--bla-ljus:' . $ljus . '}</style>';
}

/** Sparar en uppladdad logga (PNG, JPG eller WebP), förminskad till högst 400 px. Returnerar felmeddelande eller null. */
function spara_logga(array $s, array $fil): ?string
{
    if (($fil['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return 'Ingen fil kom fram.';
    }
    if ($fil['size'] > 10 * 1048576) {
        return 'Filen är för stor (högst 10 MB).';
    }
    $info = @getimagesize($fil['tmp_name']);
    $typ = $info[2] ?? 0;
    if (!in_array($typ, [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
        return 'Loggan måste vara en PNG-, JPG- eller WebP-bild.';
    }
    $mapp = __DIR__ . '/../media/tips';
    if (!is_dir($mapp)) {
        mkdir($mapp, 0775, true);
    }
    $namn = 'logga-' . (int)$s['id'] . '-' . bin2hex(random_bytes(6));
    if (function_exists('imagecreatefromstring')) {
        $bild = @imagecreatefromstring((string)file_get_contents($fil['tmp_name']));
        if (!$bild) {
            return 'Bilden gick inte att läsa.';
        }
        [$b, $h] = [imagesx($bild), imagesy($bild)];
        $skala = min(1, 400 / max($b, $h));
        $ny = imagecreatetruecolor(max(1, (int)round($b * $skala)), max(1, (int)round($h * $skala)));
        imagealphablending($ny, false);
        imagesavealpha($ny, true);
        imagefill($ny, 0, 0, imagecolorallocatealpha($ny, 0, 0, 0, 127));
        imagecopyresampled($ny, $bild, 0, 0, 0, 0, imagesx($ny), imagesy($ny), $b, $h);
        $namn .= '.png';
        imagepng($ny, $mapp . '/' . $namn, 9); // PNG behåller genomskinlighet; ny fil = inga dolda data från originalet
    } else {
        if ($fil['size'] > 1048576) {
            return 'Webbhotellet kan inte förminska bilder – ladda upp en logga på högst 1 MB.';
        }
        $namn .= [IMAGETYPE_PNG => '.png', IMAGETYPE_JPEG => '.jpg', IMAGETYPE_WEBP => '.webp'][$typ];
        move_uploaded_file($fil['tmp_name'], $mapp . '/' . $namn);
    }
    ta_bort_logga($s);
    q('UPDATE slingor SET logga = ? WHERE id = ?', [$namn, $s['id']]);
    return null;
}

function ta_bort_logga(array $s): void
{
    if (($s['logga'] ?? '') !== '' && preg_match('/^logga-\d+-[0-9a-f]+\.(png|jpg|webp)$/', $s['logga'])) {
        @unlink(__DIR__ . '/../media/tips/' . $s['logga']);
    }
    q("UPDATE slingor SET logga = '' WHERE id = ?", [$s['id']]);
}
