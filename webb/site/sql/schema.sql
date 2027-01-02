-- Veckotipset – databasschema (MySQL 5.7+/MariaDB 10.3+, utf8mb4)
-- Körs av install.php. Alla tider lagras i svensk tid (Europe/Stockholm) som DATETIME.

CREATE TABLE IF NOT EXISTS slingor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(40) NOT NULL UNIQUE,
  namn VARCHAR(100) NOT NULL,            -- t.ex. "Ronneby-tipset"
  ort VARCHAR(100) NOT NULL DEFAULT '',
  pris_vuxen INT NOT NULL DEFAULT 30,    -- kronor
  lat DECIMAL(9,6) NULL,                 -- startpunkt, för kartan över alla tips
  lng DECIMAL(9,6) NULL,
  presentation TEXT NULL,                -- egen presentationstext (tom = standardtexten)
  arrangor VARCHAR(150) NOT NULL DEFAULT '', -- visas i sidfoten, t.ex. "Karlskrona IK"
  langd VARCHAR(30) NOT NULL DEFAULT '',     -- rundans längd, t.ex. "2,5 km" (startsidan och kartan)
  swish_nummer VARCHAR(20) NOT NULL DEFAULT '', -- klubbens Swish Handel-nummer; certifikatet ligger i data/swish/<id>/
  betalning VARCHAR(10) NOT NULL DEFAULT 'test', -- 'test' (gratis) eller 'swish' (slås på av huvudadmin)
  logga VARCHAR(100) NOT NULL DEFAULT '',  -- filnamn i media/tips/
  farg VARCHAR(7) NOT NULL DEFAULT '',     -- temafärg #rrggbb, tom = Veckotipsets blå
  aktiv TINYINT(1) NOT NULL DEFAULT 1,
  skapad DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Vilka värdnamn som hör till vilken slinga (t.ex. veckotipset.cedconab.se nu, ronneby.veckotipset.se senare)
CREATE TABLE IF NOT EXISTS slinga_vardar (
  vard VARCHAR(190) NOT NULL PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS lappar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  nr TINYINT UNSIGNED NOT NULL,          -- 1–13
  kod VARCHAR(16) NOT NULL UNIQUE,       -- slumpad, står i QR-koden: /p/<kod>
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  radie_m INT NOT NULL DEFAULT 75,
  aktiv TINYINT(1) NOT NULL DEFAULT 1,   -- 0 = gammal kod som bytts ut
  skapad DATETIME NOT NULL,
  KEY (slinga_id, nr),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Vägen mellan lapparna, spårad av telefonen när de sattes upp (Admin → Lappar). Ingen uppgift om vem som gick eller klockslag.
CREATE TABLE IF NOT EXISTS slinga_spar (
  slinga_id INT UNSIGNED NOT NULL PRIMARY KEY,
  punkter MEDIUMTEXT NOT NULL,          -- JSON: [[lat, lon], …] i gångordning
  langd_m INT UNSIGNED NOT NULL,
  sparad DATE NOT NULL,
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS deltagare (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  namn VARCHAR(100) NOT NULL,
  telefon VARCHAR(20) NOT NULL,          -- normaliserat, t.ex. 46701234567 (förälderns för barn)
  epost VARCHAR(190) NOT NULL DEFAULT '',
  ar_barn TINYINT(1) NOT NULL DEFAULT 0,
  foralder_id INT UNSIGNED NULL,         -- barn som svarar på en vuxens telefon
  epost_utskick TINYINT(1) NOT NULL DEFAULT 0,
  avreg_token CHAR(32) NOT NULL,
  skapad DATETIME NOT NULL,
  senast_aktiv DATETIME NOT NULL,
  UNIQUE KEY identitet (namn, telefon),
  KEY (epost),
  CONSTRAINT deltagare_foralder FOREIGN KEY (foralder_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Inloggningsnycklar. 'enhet' = telefonens långlivade nyckel (kaka), 'engang' = länk i mejl / återhopp från Swish.
CREATE TABLE IF NOT EXISTS nycklar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deltagare_id INT UNSIGNED NOT NULL,
  hash CHAR(64) NOT NULL UNIQUE,         -- sha256 av nyckeln; själva nyckeln sparas aldrig
  typ ENUM('enhet','engang') NOT NULL,
  skapad DATETIME NOT NULL,
  senast_anvand DATETIME NOT NULL,
  giltig_till DATETIME NOT NULL,
  anvand TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS samtycken (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deltagare_id INT UNSIGNED NOT NULL,
  typ VARCHAR(30) NOT NULL,              -- villkor, gps, epost, bild
  varde TINYINT(1) NOT NULL,
  tid DATETIME NOT NULL,
  KEY (deltagare_id),
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- En runda = en slinga en vecka. 'vecka' är lördagen då rundan öppnar.
CREATE TABLE IF NOT EXISTS rundor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  vecka DATE NOT NULL,
  priser TEXT NULL,                      -- fylls i admin, visas med resultatet
  status ENUM('utkast','klar','publicerad') NOT NULL DEFAULT 'utkast',
  publicerad_tid DATETIME NULL,
  utskick_tid DATETIME NULL,
  facebook_tid DATETIME NULL,             -- när admin bockade av Facebook-inlägget (översiktens steglista)
  granskar_status VARCHAR(12) NOT NULL DEFAULT '',  -- granskningsagenten: '' = inte granskad, klar, misslyckad
  granskar_tid DATETIME NULL,
  granskar_rapport MEDIUMTEXT NULL,
  UNIQUE KEY (slinga_id, vecka),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Alla frågor i ett uppladdat veckopaket (förslag + reserver). vald=1 och nr satt = ingår i rundan.
CREATE TABLE IF NOT EXISTS fragor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  runda_id INT UNSIGNED NOT NULL,
  extern_id VARCHAR(40) NOT NULL DEFAULT '',   -- frågeagentens id
  grupp ENUM('Vuxen','Barn') NOT NULL,
  nr TINYINT UNSIGNED NULL,              -- lapp 1–13, 0 = utslagsfråga, NULL = ej vald
  vald TINYINT(1) NOT NULL DEFAULT 0,
  svarstyp VARCHAR(12) NOT NULL,
  lokal TINYINT(1) NOT NULL DEFAULT 0,   -- 1 = tipsets egen fråga (kolumnen Slinga i paketet), 0 = gemensam för alla tips
  kategori VARCHAR(30) NOT NULL DEFAULT '',
  veckans TINYINT(1) NOT NULL DEFAULT 0,
  intro TEXT NULL,
  fraga TEXT NOT NULL,
  bild VARCHAR(120) NOT NULL DEFAULT '',
  bildlicens VARCHAR(1000) NOT NULL DEFAULT '',  -- fotograf och licens; kan vara lång från Commons
  spotify VARCHAR(255) NOT NULL DEFAULT '',
  alt TEXT NULL,                         -- JSON {"1":"..","X":"..","2":".."} eller {"A":..}
  ratt VARCHAR(60) NOT NULL,
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  grans_km DECIMAL(8,2) NULL,
  kartstart VARCHAR(20) NOT NULL DEFAULT '',
  visste_du_att TEXT NULL,
  lank_fredag VARCHAR(255) NOT NULL DEFAULT '',
  giltig_till DATE NULL,
  kallor TEXT NULL,
  agent_status VARCHAR(20) NOT NULL DEFAULT '',
  granskning VARCHAR(10) NOT NULL DEFAULT '',   -- '' = ej granskad, godkand, kastad, parkerad (utbytt av granskningsagenten)
  andrad TINYINT(1) NOT NULL DEFAULT 0,          -- texten eller bilden ändrad vid granskningen
  bild_kalla VARCHAR(255) NOT NULL DEFAULT '',   -- Commons-sida för en bild som bytts vid granskningen
  kommentar TEXT NULL,                           -- Martins kommentar till frågeagenten vid granskningen
  granskare TEXT NULL,                           -- granskningsagentens motivering till en parkerad fråga
  KEY (runda_id, grupp, vald),
  FOREIGN KEY (runda_id) REFERENCES rundor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS registreringar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deltagare_id INT UNSIGNED NOT NULL,
  runda_id INT UNSIGNED NOT NULL,
  grupp ENUM('Vuxen','Barn') NOT NULL,
  betalstatus ENUM('vantar','betald','gratis','test','aterbetald') NOT NULL,
  skapad DATETIME NOT NULL,
  klar_tid DATETIME NULL,                -- när sista frågan (inkl. utslag) besvarades
  utslag_svar DECIMAL(14,3) NULL,
  lott INT NULL,                         -- slumptal för lottning vid lika (barn)
  borttagen_tid DATETIME NULL,           -- admin har tagit bort resultatet ur resultatlistorna (svaren finns kvar)
  borttagen_anledning VARCHAR(200) NULL, -- visas bara i admin
  UNIQUE KEY (deltagare_id, runda_id),
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE,
  FOREIGN KEY (runda_id) REFERENCES rundor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Betalningar (Swish Handel senare). I testläge skapas ingen rad.
CREATE TABLE IF NOT EXISTS betalningar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registrering_id INT UNSIGNED NULL,     -- NULL om deltagaren raderats; betalningen sparas ändå i 7 år
  runda_id INT UNSIGNED NULL,            -- tipsets runda; NULL för quizbetalningar
  slinga_id INT UNSIGNED NULL,
  quiz_id INT UNSIGNED NULL,             -- quizbetalning (sparas även om quizet tas bort)
  quizdeltagare_id INT UNSIGNED NULL,
  leverantor VARCHAR(20) NOT NULL,       -- 'swish'
  referens VARCHAR(64) NOT NULL UNIQUE,  -- vår unika referens
  extern_id VARCHAR(64) NOT NULL DEFAULT '',
  belopp INT NOT NULL,
  status VARCHAR(20) NOT NULL,           -- CREATED, PAID, DECLINED, ERROR, CANCELLED, REFUNDED
  skapad DATETIME NOT NULL,
  uppdaterad DATETIME NOT NULL,
  data TEXT NULL,
  KEY (runda_id),
  KEY (quiz_id),
  FOREIGN KEY (registrering_id) REFERENCES registreringar(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS svar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registrering_id INT UNSIGNED NOT NULL,
  fraga_id INT UNSIGNED NOT NULL,
  lapp_nr TINYINT UNSIGNED NOT NULL,
  svar VARCHAR(60) NOT NULL,             -- 1/X/2, A–F, Ja/Nej, "lat,lon" för geo
  ratt TINYINT(1) NULL,                  -- NULL = ej rättat än (t.ex. landsuppslag misslyckades)
  avstand_km DECIMAL(9,2) NULL,          -- geofrågor
  tid DATETIME NOT NULL,                 -- serverns tid
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  noggrannhet_m INT NULL,
  avstand_lapp_m INT NULL,
  flaggor VARCHAR(100) NOT NULL DEFAULT '', -- kommaseparerat: fel_plats,osaker,ingen_gps,for_snabbt,saknad_lapp,missad_lapp,tid_slut,sen_tackning
  granskad TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY (registrering_id, fraga_id),
  KEY (registrering_id, lapp_nr),
  FOREIGN KEY (registrering_id) REFERENCES registreringar(id) ON DELETE CASCADE,
  FOREIGN KEY (fraga_id) REFERENCES fragor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- När deltagaren tryckte "Visa frågan". Tidsgränsen räknas härifrån (NULL = ingen gräns, barn).
CREATE TABLE IF NOT EXISTS visningar (
  registrering_id INT UNSIGNED NOT NULL,
  fraga_id INT UNSIGNED NOT NULL,
  lapp_nr TINYINT UNSIGNED NOT NULL,     -- 0 = utslagsfrågan
  visad DATETIME NOT NULL,
  tidsgrans SMALLINT UNSIGNED NULL,      -- sekunder
  PRIMARY KEY (registrering_id, fraga_id),
  FOREIGN KEY (registrering_id) REFERENCES registreringar(id) ON DELETE CASCADE,
  FOREIGN KEY (fraga_id) REFERENCES fragor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS bilder (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registrering_id INT UNSIGNED NOT NULL,
  fil VARCHAR(80) NOT NULL,
  skapad DATETIME NOT NULL,
  FOREIGN KEY (registrering_id) REFERENCES registreringar(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Tipsets källor för lokala frågor (lokal admin fyller i, frågeagenten hämtar via /api/agent/tips)
CREATE TABLE IF NOT EXISTS tips_kallor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  sort VARCHAR(20) NOT NULL,             -- klubb, nyheter, evenemang, fakta, undvik
  namn VARCHAR(150) NOT NULL,
  adress VARCHAR(255) NOT NULL DEFAULT '',
  kommentar VARCHAR(500) NOT NULL DEFAULT '',
  skapad DATETIME NOT NULL,
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Tipsets lokala handlare, där priserna köps (visas på resultatsidan)
CREATE TABLE IF NOT EXISTS handlare (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  namn VARCHAR(150) NOT NULL,
  ort VARCHAR(100) NOT NULL DEFAULT '',
  lank VARCHAR(255) NOT NULL DEFAULT '',
  synlig TINYINT(1) NOT NULL DEFAULT 1,
  skapad DATETIME NOT NULL,
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS forslag (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  deltagare_id INT UNSIGNED NULL,
  runda_id INT UNSIGNED NULL,
  slinga_id INT UNSIGNED NULL,           -- vilket tips förslaget gäller
  typ VARCHAR(20) NOT NULL,              -- handlare, mottagare, forbattring
  text TEXT NOT NULL,
  skapad DATETIME NOT NULL,
  KEY (typ, skapad)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS overlamningar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NULL,
  mottagare VARCHAR(190) NOT NULL,
  belopp INT NOT NULL,
  datum DATE NOT NULL,
  publicerad TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS admins (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  epost VARCHAR(190) NOT NULL UNIQUE,
  namn VARCHAR(100) NOT NULL,
  losen_hash VARCHAR(255) NOT NULL,
  slinga_id INT UNSIGNED NULL,           -- NULL = huvudadmin (alla slingor)
  kod_hash CHAR(64) NULL,                -- engångskod via e-post
  kod_giltig DATETIME NULL,
  kod_forsok TINYINT NOT NULL DEFAULT 0,
  inbjudan_hash CHAR(64) NULL,           -- inbjudan via e-post: länk där man väljer lösenord (7 dagar)
  inbjudan_giltig DATETIME NULL,
  skapad DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS installningar (
  nyckel VARCHAR(60) NOT NULL PRIMARY KEY,
  varde MEDIUMTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS jobb (
  namn VARCHAR(60) NOT NULL PRIMARY KEY,
  senast DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Enkel spärr mot gissning av e-postlänkar och adminkoder
CREATE TABLE IF NOT EXISTS sparr (
  nyckel VARCHAR(120) NOT NULL PRIMARY KEY,
  antal INT NOT NULL,
  fran DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Push-notiser till appen: en rad per telefon (prenumeration) som slagit på notiser. Endpoint är push-tjänstens adress.
CREATE TABLE IF NOT EXISTS push_prenumerationer (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  deltagare_id INT UNSIGNED NULL,
  endpoint VARCHAR(1000) NOT NULL,
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  p256dh VARCHAR(200) NOT NULL DEFAULT '',
  auth VARCHAR(100) NOT NULL DEFAULT '',
  sorter VARCHAR(60) NOT NULL DEFAULT 'runda,paminnelse,resultat',
  senast_meddelande VARCHAR(40) NOT NULL DEFAULT '',
  senast_skickad DATETIME NULL,
  fel TINYINT UNSIGNED NOT NULL DEFAULT 0,
  skapad DATETIME NOT NULL,
  KEY (slinga_id),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE,
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Egna quiz (2026-12-18): en QR-kod, frågorna i följd, lokal admin skapar
CREATE TABLE IF NOT EXISTS quiz (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  kod VARCHAR(12) NOT NULL UNIQUE,         -- adressen /<tips>/q/<kod>, som QR-koden pekar på
  namn VARCHAR(120) NOT NULL,
  beskrivning TEXT NULL,
  malgrupp VARCHAR(10) NOT NULL DEFAULT 'Alla',  -- Alla, Vuxna eller Barn (bara information, en topplista)
  kostnad INT UNSIGNED NOT NULL DEFAULT 0,  -- kr, betalas med tipsets Swish när man startar; 0 = gratis
  start DATETIME NOT NULL,
  slut DATETIME NOT NULL,
  topplista VARCHAR(10) NOT NULL DEFAULT 'live', -- live = synlig och uppdateras direkt, efter = först när quizet stängt
  status VARCHAR(10) NOT NULL DEFAULT 'utkast',  -- utkast eller klar (publicerad)
  skapad DATETIME NOT NULL,
  KEY (slinga_id),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS quizfragor (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  nr INT UNSIGNED NOT NULL,                -- ordning; kartfrågan ligger alltid sist
  svarstyp VARCHAR(12) NOT NULL DEFAULT 'Flerval', -- Flerval eller GeoPunkt (kartfrågan som avgör vid lika poäng)
  fraga TEXT NOT NULL,
  alt TEXT NULL,                           -- JSON {"A": "...", "B": "...", "C": "...", "D": "..."}
  ratt VARCHAR(10) NOT NULL DEFAULT '',
  bild VARCHAR(100) NOT NULL DEFAULT '',
  bildlicens VARCHAR(255) NOT NULL DEFAULT '',
  visste_du_att TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  grans_km DECIMAL(8,2) NULL,
  tid_sek INT UNSIGNED NOT NULL DEFAULT 30,
  dela TINYINT(1) NOT NULL DEFAULT 0,      -- admin delar frågan till quizbanken (när quizet har stängt)
  bank_id INT UNSIGNED NULL,               -- hämtad ur quizbanken
  KEY (quiz_id, nr),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS quizdeltagare (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  deltagare_id INT UNSIGNED NOT NULL,
  startad DATETIME NOT NULL,
  klar DATETIME NULL,
  poang INT UNSIGNED NOT NULL DEFAULT 0,
  geo_km DECIMAL(10,2) NULL,               -- summan av avstånden i punktfrågorna, avgör vid lika poäng
  geo_saknas SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- punktfrågor utan svar (hamnar efter dem som svarat på alla)
  total_tid INT UNSIGNED NOT NULL DEFAULT 0, -- sekunder, avgör vid lika även på kartfrågan
  betalstatus VARCHAR(10) NOT NULL DEFAULT 'gratis', -- gratis, test (betalningen avstängd), vantar eller betald
  UNIQUE KEY (quiz_id, deltagare_id),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE,
  FOREIGN KEY (deltagare_id) REFERENCES deltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS quizsvar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quizdeltagare_id INT UNSIGNED NOT NULL,
  fraga_id INT UNSIGNED NOT NULL,
  visad DATETIME NOT NULL,
  tid_sek INT UNSIGNED NOT NULL,
  svar VARCHAR(60) NULL,                   -- NULL = inte besvarad (tiden kan fortfarande gå)
  ratt TINYINT(1) NULL,
  avstand_km DECIMAL(10,2) NULL,
  svarad DATETIME NULL,
  UNIQUE KEY (quizdeltagare_id, fraga_id),
  FOREIGN KEY (quizdeltagare_id) REFERENCES quizdeltagare(id) ON DELETE CASCADE,
  FOREIGN KEY (fraga_id) REFERENCES quizfragor(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

CREATE TABLE IF NOT EXISTS quizpriser (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  placering TINYINT UNSIGNED NOT NULL,     -- 1 = förstapris
  text VARCHAR(300) NOT NULL,
  bild VARCHAR(100) NOT NULL DEFAULT '',   -- fil i quizets bildmapp
  KEY (quiz_id, placering),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Gemensam quizbank (2026-12-18): agentens beställda frågor (kalla 'agent'), tipsets avslutade veckofrågor ('tips')
-- och frågor som admins delar från sina quiz ('admin'). slinga_id satt = lokal fråga, syns bara i det tipset.
-- bild är sökvägen under media/ (quizbank/<fil> eller veckorundans mapp).
CREATE TABLE IF NOT EXISTS quizbank (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kalla VARCHAR(10) NOT NULL,
  extern_id VARCHAR(60) NOT NULL,
  slinga_id INT UNSIGNED NULL,
  grupp VARCHAR(5) NOT NULL DEFAULT 'Vuxen',
  kategori VARCHAR(30) NOT NULL DEFAULT '',
  tema VARCHAR(200) NOT NULL DEFAULT '',
  svarstyp VARCHAR(12) NOT NULL DEFAULT 'Flerval',
  fraga TEXT NOT NULL,
  alt TEXT NULL,
  ratt VARCHAR(10) NOT NULL DEFAULT '',
  bild VARCHAR(160) NOT NULL DEFAULT '',
  bildlicens VARCHAR(1000) NOT NULL DEFAULT '',
  visste_du_att TEXT NULL,
  lat DECIMAL(9,6) NULL,
  lon DECIMAL(9,6) NULL,
  grans_km DECIMAL(8,2) NULL,
  kallor TEXT NULL,
  bestallning_id INT UNSIGNED NULL,
  borttagen TINYINT(1) NOT NULL DEFAULT 0, -- dold av huvudadmin (raden finns kvar så att frågan inte importeras igen)
  skapad DATETIME NOT NULL,
  UNIQUE KEY (kalla, extern_id),
  KEY (slinga_id),
  KEY (grupp, kategori)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Admins beställningar av quizfrågor. Frågeagenten hämtar dem varje dag och levererar till banken och quizet.
-- status: ny, pagar, levererad, misslyckad
CREATE TABLE IF NOT EXISTS quizbestallningar (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slinga_id INT UNSIGNED NOT NULL,
  quiz_id INT UNSIGNED NULL,
  admin_id INT UNSIGNED NULL,
  antal TINYINT UNSIGNED NOT NULL,
  tema VARCHAR(200) NOT NULL,
  grupp VARCHAR(5) NOT NULL DEFAULT 'Vuxen',
  lokal TINYINT(1) NOT NULL DEFAULT 0,
  karta TINYINT(1) NOT NULL DEFAULT 0,
  karta_punkt TINYINT UNSIGNED NOT NULL DEFAULT 0,
  karta_land TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kommentar TEXT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'ny',
  meddelande TEXT NULL,
  levererade INT UNSIGNED NOT NULL DEFAULT 0,
  skapad DATETIME NOT NULL,
  hamtad DATETIME NULL,
  levererad DATETIME NULL,
  KEY (status),
  FOREIGN KEY (slinga_id) REFERENCES slingor(id) ON DELETE CASCADE,
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;

-- Vinnarbilder i egna quiz: en per deltagare, visas i bildspel när minst 5 finns. Filerna i data/quizbilder/<quiz>/,
-- raderas 30 dagar efter att quizet stängde (jobb_rensning)
CREATE TABLE IF NOT EXISTS quizbilder (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quiz_id INT UNSIGNED NOT NULL,
  quizdeltagare_id INT UNSIGNED NOT NULL,
  fil VARCHAR(40) NOT NULL,
  skapad DATETIME NOT NULL,
  UNIQUE KEY (quizdeltagare_id),
  KEY (quiz_id),
  FOREIGN KEY (quiz_id) REFERENCES quiz(id) ON DELETE CASCADE,
  FOREIGN KEY (quizdeltagare_id) REFERENCES quizdeltagare(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_swedish_ci;
