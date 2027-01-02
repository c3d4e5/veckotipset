# Veckotipset – webbplatsen

Tipspromenad med QR-lappar enligt kravspecen *Ronneby-tipset – kravspecifikation*. PHP 8.1+ och MySQL/MariaDB,
inga externa PHP-bibliotek. Kartor (Leaflet/OpenStreetMap) och QR-koder (qrcodejs) laddas från CDN i webbläsaren.

**Testläge just nu:** sajten körs på `https://veckotipset.cedconab.se`, och Swish-betalningen är avstängd. Vuxna
släpps in utan betalning med status `test`. Båda delarna byts med inställningar i `config/config.php`, se nedan.

## Innehåll

| Mapp/fil | Vad |
| --- | --- |
| `site/` | Allt som laddas upp till webbhotellet (webbroten för underdomänen) |
| `site/index.php` | Alla adresser (deltagare, admin, API, jobb) |
| `site/app/` | Programkoden. Skyddad med `.htaccess` |
| `site/config/config.example.php` | Mall för `config.php` – domän, databas, testläge, Swish, nycklar |
| `site/sql/schema.sql` | Databasschemat (körs av `install.php`) |
| `site/install.php` | Skapar tabeller, slingan och första admin. **Ta bort efter installationen** |
| `site/data/` | Selfies, quizens vinnarbilder (`data/quizbilder/<quiz>/`), loggar och inloggningar (`data/sessioner`). Skyddad, ska vara skrivbar |
| `site/media/` | Frågornas bilder per runda, quizens bilder (`media/quiz/`) och quizbankens bilder (`media/quizbank/`). Skrivbar |

## Installera på one.com (testadressen)

1. **PHP:** välj PHP 8.1 eller senare för domänen i one.com:s kontrollpanel.
2. **Databas:** skapa en MySQL-databas i kontrollpanelen och notera värd, databasnamn, användare och lösenord.
3. **Konfig:** `site/config/config.php` finns redan, med slumpade nycklar (`jobb_nyckel`, `api_nyckel`,
   `install_nyckel`). Fyll i:
   - `db` – uppgifterna från steg 2.
   - `epost_fran` – avsändaradressen, `noreply@veckotipset.cedconab.se`. Domänen måste vara verifierad i Brevo.
   - `epost_tjanst` = `brevo` och `epost_api_nyckel` = API-nyckeln från Brevo (se *E-post via Brevo* nedan).
   - `organisation` – organisationens namn (visas i sidfoten och villkoren).
   - `bas_url` står redan på `https://veckotipset.cedconab.se`, och `testlage`/`betalning` står på test.
4. **Ladda upp** allt i `site/` till underdomänens mapp. Uppgifterna (från kontrollpanelen 2026-12-07):
   underdomänen `veckotipset.cedconab.se` pekar på `/webroots/a02f217e` (PHP 8.4), SFTP-värd
   `ssh.crbamknpu.service.one`, användare `crbamknpu_ssh`, port 22. Databasen är `crbamknpu_veckotipset` på `localhost`.
   Välj ett av sätten:
   - **SFTP:** `.\ladda-upp.ps1 -MedInstall` (uppgifterna ovan är förvalda). Du skriver SFTP-lösenordet när sftp frågar.
     Det skapas via **Skicka** under Hosting → SSH & SFTP. Senare uppdateringar: samma kommando utan `-MedInstall`.
   - **Filhanteraren:** `.\ladda-upp.ps1 -BaraZip -MedInstall` skapar `site-uppladdning.zip`. Ladda upp den i
     one.com:s filhanterare och packa upp den i underdomänens mapp. Filerna som börjar med punkt (`.htaccess`) måste komma med.
   - Mapparna `data/` och `media/` måste vara skrivbara för PHP (install.php kontrollerar det).
5. **Installera:** öppna `https://veckotipset.cedconab.se/install.php?nyckel=<install_nyckel>`. Sidan kontrollerar
   PHP-versionen och tilläggen, skapar tabellerna och slingan och låter dig skapa huvudadministratören.
6. **Ta bort `install.php`** från servern.
7. **Admin:** logga in på `/admin` (lösenord + engångskod via e-post). Gå till **Lappar** → *Skapa 13 lappar*.
   Positionerna sätts på plats med *Börja uppsättningen av lappar*, *Placera här* eller genom att dra prickarna på kartan.
8. **Frågor:** **Frågor** → ladda upp `veckopaket.zip` från frågeagenten (`frageagent/veckor/<lördag>/`).
   Frågorna med status "Förslag" blir valda. Justera vid behov urvalet och lappnumren och tryck *Godkänn rundan*.
9. **Schemalagda jobb:** jobben körs automatiskt efter vanliga sidvisningar (högst var 10:e minut). För att lördagsmejlet
   ska gå i tid även när ingen besöker sajten: lägg in ett anrop var 10:e minut till
   `https://veckotipset.cedconab.se/jobb?nyckel=<jobb_nyckel>` – med cron hos one.com om paketet har det, annars med en
   gratis tjänst som cron-job.org.

### Testa utan att vänta på lördag

En runda är öppen lördag 00:00–fredag 20:00 (`runda_slut()` i `app/karna.php`). I testläget kan du godkänna rundan för den pågående veckan (välj
veckan i admin) så öppnas den direkt. Skriv ut lapparna på vanligt papper (**Lappar → Skriv ut QR-lappar**) och
skanna dem med telefonen, eller öppna `/p/<kod>` direkt.

## Byta till den riktiga domänen senare

Domänen finns bara i konfig och databas, inte i koden.

1. Peka den nya adressen (t.ex. `ronneby.veckotipset.se`) till samma webbhotell och mapp.
2. Ändra `bas_url` i `config.php`. Med flera slingor på underdomäner: sätt `kak_doman` till `.veckotipset.se`,
   så att en inloggning gäller alla slingor.
3. Lägg till värdnamnet under **Inställningar → Adresser som visar den här slingan**.
4. **Skriv ut lapparna först nu.** Adressen står i QR-koden och kan inte ändras efter tryck. Koden efter `/p/`
   behålls vid domänbytet, men QR-koder som redan tryckts med testadressen slutar fungera om testadressen tas bort.
   Låt den gamla adressen vidarebefordra till den nya så länge sådana lappar sitter uppe.

5. Ändra `VECKOTIPSET_BAS_URL` och domänen i nätverksspärren i molnmiljön **Veckotipset** på claude.ai, annars når
   frågeagenten och quizagenten inte sajten (se `frageagent/README.md`).

Kakor som satts på testadressen följer inte med till den nya domänen. Deltagarna känns då igen via e-postinloggningen.

## Slå på Swish senare

Betalningen är samlad i `site/app/betalning.php` (plus adresserna `/betala`, `/betald` och `/swish/callback`).

1. Skaffa Swish Handel och organisationens certifikat från banken. Lägg certifikatet utanför webbroten om möjligt.
2. Fyll i `swish` i `config.php`, och testa först mot Swish testmiljö (MSS) genom att sätta `api_url` till MSS-adressen.
3. Sätt `'betalning' => 'swish'` och `'testlage' => false`.

Swish-koden är ett utkast som **inte är testat** mot Swish. Innan den används på riktigt behöver den testas i MSS:
betalbegäran, återhopp till webbläsaren, callback och kontrollen hos Swish. Återbetalning från admin är inte byggd än.

## Säkerhet

- Lappkoderna är slumpade och går inte att gissa.
- Frågorna skickas bara till inloggade och registrerade deltagare. Bildmapparna har ogissbara namn.
- Deltagarens nyckel ligger i en HttpOnly-kaka som gäller 12 månader från senaste besöket. Bara en hash av nyckeln sparas i databasen.
- Admin kräver lösenord och engångskod via e-post. Inloggningsförsök begränsas.
- Personuppgifter rensas automatiskt enligt integritetstexten (GPS efter 12 månader, inaktiva deltagare efter 24 månader).

## Appen (installerbar webbapp, 2026-12-18)

Deltagarna kan lägga **Veckotipset** på hemskärmen och använda det som en app, på både iPhone och Android, utan appbutik.
Det är samma sajt, så frågor, svar, regler (QR-lapp och GPS) och betalning fungerar precis som i webbläsaren.

Appen är gemensam för alla tips (ändrat 2026-12-18), inte en app per tips. Den startar på huvudadressen med
Veckotipsets egen design: knappen *Skanna QR-kod*, *Fortsätt i <senaste tipset>* och en karta där varje tips startplats
är en plutt i tipsets färg (startplatsen sätts under tipsets inställningar i admin). Tryck på plutten för knappen *Gå till tipset*.
*Visa var jag är* zoomar till de närmaste tipsen. Under kartan listas bara tips utan startplats; går kartan inte att ladda
(t.ex. utan täckning) visas alla tips i listan.
Först när man har skannat en lapp eller ett quiz, eller valt ett tips i listan, får sidorna tipsets egen design (färg och logga).
Lades appen till på iPhone från en tipssida går den ändå till huvudadressen när den startas (`app.js`). Det gäller bara
iPhone: på Android öppnas länkar och QR-koder till ett tips (t.ex. plakatets) i appen och går direkt till tipset.

| Fil | Vad |
| --- | --- |
| `site/sw.js` | Service worker i roten. Sidor hämtas alltid från servern först. Utan täckning visas sparad start-/resultatsida eller `assets/offline.html`. Admin, API, jobb och Swish går aldrig via den. Höj `VERSION` vid ändring |
| `/manifest.webmanifest` | Det gemensamma manifestet (`sida_manifest()` i `sidor.php`): namnet Veckotipset, standardfärgen, ikonerna och genvägen *Skanna QR-kod*. Alla sidor länkar hit. Den gamla adressen `/<tips>/manifest.webmanifest` ger samma manifest |
| `site/assets/ikon-*.png`, `apple-touch-icon.png` | Veckotipsets appikon och logga (bytt 2026-12-18). Alla adresser till ikonerna har `?v=<TILLGANGSVERSION>`, så **höj `TILLGANGSVERSION` i `app/vy.php` när en ikon byts** – annars visar webbläsaren och appen den sparade gamla. `sw.js` (`vt-5`) hämtar sina ikoner förbi webbläsarens cache. En installerad app på hemskärmen kan behålla den gamla ikonen tills telefonen uppdaterar den |
| `installera_kort()` + slutet av `app.js` | Rutan "Ha Veckotipset som en app" på huvudadressen, tipsets startsida och Mina sidor. Android/Chrome får en *Installera appen*-knapp, iPhone en instruktion (Dela → Lägg till på hemskärmen). "Inte nu" döljer den i 30 dagar |

Annat som kom till samtidigt:

- **Skanna en lapp** på startsidan när rundan är öppen. Den inbyggda skannern öppnar lappen i samma app, så att deltagaren känns igen.
  Skannern godtar nu även lappadresser med tipsets sökväg (`/ronneby/p/<kod>`) – tidigare godtogs bara `/p/<kod>`, så den
  avvisade lapparna som skrivits ut efter 2026-12-17.
- **Inloggning med kod.** Inloggningsmejlet har nu både länk och en sexsiffrig kod per person. På iPhone har appen på hemskärmen
  egna kakor och mejllänken öppnas i Safari, så där loggar man in genom att skriva koden i appen. Koden gäller 30 minuter,
  en gång, och bara ihop med rätt e-postadress (högst 6 försök per adress och halvtimme).
- **Telefonen känns inte igen (2026-12-21):** quizet och lappen kan öppnas i olika webbläsare (kameran och appen delar inte
  inloggning på iPhone). Registreringen i tipset och i quiz frågar därför först *Har du varit med förut?* (`sida_varit_med()`),
  med kod via e-post, eller *Jag är ny* (`?ny=1`). Fyller någon i uppgifter som redan finns skrivs koden in direkt på sidan
  (`sida_kanns_igen()`), och anmälan slutförs efteråt utan att formuläret visas igen (`vantande_anmalan()`, 30 minuter i
  sessionen, bara för rätt person). Mejladressen visas då bara delvis. I mejlet står koden före länken.
- Startsidan har en länk *Redan registrerad? Logga in* för den som inte känns igen. Utloggning tömmer appens sparade sidor.

### Push-notiser

Rutan **Notiser** (startsidan, Mina sidor och avslutningen) låter deltagaren slå på notiser och välja vilka:

| Notis | När |
| --- | --- |
| Nya frågor är ute | Första jobbkörningen efter kl. 8 när veckans runda är godkänd och öppen (normalt lördag morgon; godkänns rundan senare skickas den då) |
| Påminnelse | Torsdag från kl. 17, bara till inloggade som har frågor kvar ("Du har 4 frågor kvar") |
| Resultatet är klart | När resultatet har publicerats i admin |
| Eget meddelande | Admin → Översikt → *Notiser i appen* → *Skicka ett eget meddelande* (t.ex. "Lapp 7 har flyttats"), högst 5 per dygn |

- Koden ligger i `app/push.php`. Inga externa bibliotek: notisen skickas **utan innehåll** och signeras med VAPID (ES256, openssl),
  och telefonens service worker hämtar texten från `/api/push/meddelande`. Därför behövs ingen kryptering av innehållet.
- VAPID-nycklarna skapas automatiskt första gången och sparas i `installningar` (nyckeln `vapid`). **Ta inte bort dem** – då slutar
  alla påslagna notiser att fungera, och deltagarna måste slå på dem igen.
- Notiserna skickas av de schemalagda jobben (`jobb_push`), aldrig mellan kl. 21 och 8. Med cron var 10:e minut kommer
  lördagsnotisen strax efter kl. 8. Utan cron skickas den vid första sidvisningen efter kl. 8.
- Telefoner som avinstallerat appen eller stängt av notiserna tas bort automatiskt (svar 404/410 från push-tjänsten).
- **iPhone:** notiser fungerar bara när tipset ligger på hemskärmen (iOS 16.4 eller senare). Rutan säger det i Safari.
- En telefon får notiser för ett tips i taget – det senaste den slog på notiser i.
- *Skicka en testnotis* i rutan är det snabbaste sättet att se att allt fungerar efter uppladdningen.

### Små förbättringar i appen

- **Skanna QR-kod** (2026-12-18): knappen finns alltid på tipsets startsida och på huvudadressen, även när rundan är stängd. Skannern godtar både lappar (`/<tips>/p/<kod>`) och quiz-QR-koder (`/<tips>/q/<kod>`). När alla lappar är besvarade blir knappen sekundär, så att ett quiz fortfarande går att skanna.
- Startsidan visar vilka lappar som är kvar, och när alla är besvarade visas en knapp till avslutningen.
- **Siffra på appikonen** med antalet frågor kvar (installerad app på Android, iPhone och dator). Den nollställs när allt är klart.
- **Ficklampa** i skannern (Android/Chrome) och en kort vibration när lappen hittas.
- Skannerns QR-läsare för iPhone (jsQR) hämtas i förväg och sparas, så att skannern startar direkt.
- En ruta längst ner visar hur många svar som väntar på täckning. De skickas också när appen öppnas igen.
- **Utmana en vän** på avslutningssidan: telefonens delningsmeny (eller kopiera länken).
- Villkorstexten (standardtexten) nämner notiserna. Har tipset en egen villkorstext behöver den uppdateras för hand.

Bra att veta:

- Appen kräver https (det har sajten). Notiserna behöver tabellen `push_prenumerationer`; den skapas automatiskt (schemaversion 13).
- **iPhone:** kameran i telefonen öppnar QR-koder i Safari, inte i appen. Använd *Skanna en lapp* i appen. Första gången i appen
  loggar man in med koden från mejlet (eller registrerar sig direkt i appen).
- **Android:** Chrome installerar en riktig app (WebAPK). Då öppnas oftast även lappar som skannas med kameran direkt i appen.
- **Swish senare:** återhoppet från Swish-appen hamnar i webbläsaren, inte i hemskärmsappen på iPhone. Det behöver lösas
  (t.ex. att sidan `/betald` säger "gå tillbaka till appen" och appen kollar betalningen) när Swish slås på.
- Inte testat mot PHP: datorn har ingen PHP. Manifestet, service workern, installationsrutan, offlinesidan, skannergenvägen,
  notisrutan (med låtsad push-tjänst), kön och delningen är testade i webbläsaren mot en kopia av startsidan. Omvandlingen av
  signaturen till ES256 är kontrollerad i Python. Testa efter uppladdning:
  1. `https://veckotipset.cedconab.se/manifest.webmanifest` ska visa JSON med namnet Veckotipset.
  2. Logga in med koden från mejlet.
  3. Lägg appen på hemskärmen, slå på notiser och tryck *Skicka en testnotis*. Kommer ingen notis: titta i `data/logg/` efter
     rader som börjar med `push:`.

## Sidhuvud och QR-koder (2026-12-18)

- **Sidhuvudet** (`sida_start()` i `app/vy.php`) visar *[ikon] Veckotipset / [tipsets logga] Tipsets namn*. Veckotipset
  leder till huvudadressen med alla tips, tipsets namn till tipsets startsida (i admin till översikten, med "· admin").
  Huvudadressen visar bara Veckotipset. Under 520 px bredd döljs ordet Veckotipset och bara ikonen står kvar.
- **QR-koder utan webbadress:** QR-lapparna (`admin_skriv_ut_lappar()`), quizaffischen (`admin_quiz_affisch()`) och
  storbilden visar aldrig adressen i text. Lapparna säger "Skanna med mobilkameran eller appen", affischen
  "Skanna med mobilkameran eller appen och var med!".

## Lapparnas karta och rundans längd (2026-12-19)

- **Dra-kartan i admin** (Admin → Lappar, `admin_lappar()` + `assets/admin.js`): flygfoto eller stigkarta med alla lappar
  som har position, numrerade prickar, radiecirklar och en streckad linje 1 → 13. Dra en prick så sparas positionen
  när man släpper (samma anrop som "Placera här", `atgard=position`). Går sparandet fel hoppar pricken tillbaka.
  📍 visar telefonens egen position (följer med när man går). "Placera här" finns kvar.
- **Uppsättningen av lappar** (`/admin/lappar/uppsattning`, `admin_uppsattning()` + `assets/uppsattning.js`, schemaversion 26, 2027-01-02):
  knappen *Börja uppsättningen av lappar* under Lappar. Gå rundan med telefonen och tryck *Sätt ut lapp 1, 2, 3 …* vid varje lapp;
  vägen däremellan spåras med GPS. Allt ligger i telefonens localStorage tills man trycker *Spara rundan*, då ersätts platserna
  och vägen (`slinga_spar`, förenklad till 3 meter, utan klockslag och namn). Positioner sämre än ±25 m tas inte med i spåret.
  Webbläsaren ger ingen position med släckt skärm: sidan håller skärmen tänd (Wake Lock), annars blir luckan ett rakt streck.
  Linjen ritas på deltagarnas karta, kartan till nästa lapp och lappkartan i admin. Den flyttas inte när en lapp dras.
- **Kartsidan för deltagare** (`/<tips>/karta`, `sida_karta()` i `app/sidor.php`): stigkarta med flygfoto som val,
  numrerade lappar, 📍 för egen position och – för inloggad deltagare – gröna lappar som är besvarade den här veckan.
  Knappen *Karta över lapparna* på tipsets startsida visas bara när minst en lapp har position. Sidan kräver ingen inloggning.
- **Rundans längd:** fritextfältet *Rundans längd* i Admin → Inställningar (kolumnen `slingor.langd`, schemaversion 20),
  t.ex. "2,5 km". Visas på startsidan ("…13 lappar längs slingan, ca 2,5 km.") och på kartsidan. Tomt = visas inte.

## Familjetestet borttaget (2026-12-19)

Familjetestet (en egen runda, vecka 2000-01-01, via `/test` med knappen "Nästa fråga") är borttaget. Migration v21
raderade testrundorna i alla tips med frågor, registreringar, svar, avslutningsbilder och mediamappar; deltagarna finns
kvar. Gamla länkar till `/<tips>/test` och `/<tips>/test/<nr>` skickas till tipsets startsida. För att prova en runda:
godkänn veckans runda och skanna lapparna (se *Testa utan att vänta på lördag*).
Kontrollerat på testdomänen samma dag: testrundorna var borta i alla tips och `/test`-länkarna gick till startsidan.

## Admin: steglista, testinfo och bocka i alla (2026-12-19)

- **Steglista på Översikt** (`admin_steglista()` i `app/admin.php`): veckans och nästa rundas steg (veckopaket uppladdat,
  den lokala frågan granskad, frågorna granskade och rundan godkänd, priser ifyllda, flaggade svar granskade, resultatet
  publicerat, Facebook-inlägget) med ✓/○, länk till var steget görs och sista dag
  ("senast fredag · om 3 dagar"). Gul markering när det är högst en dag kvar, röd när steget är försenat. Förberedelser ska
  vara klara fredagen före rundan, resultatstegen fredagen efter och Facebook-steget lördagen efter. Lokal admin ser alla steg men har bara länkar till sina
  egna; huvudadminens steg står som "(görs av huvudadmin)". Facebook-steget är en bock som admin sätter själv
  (`rundor.facebook_tid`, schemaversion 19).
- **Testinfo:** så länge tipset inte tar betalt (ingen Swish, `testinfo()` i `app/betalning.php`) visas rutan
  "Vi kör några veckors testning, innan vi börjar samla in pengar och dela ut priser." på registreringen och
  tipsets startsida. Den försvinner av sig själv när Swish slås på.
- **Donationer** (`/<tips>/donationer`, `sida_donationer()`, 2027-01-02): alla överlämnanden som är publicerade under Admin → Ändamål,
  per år med totalsumma. Länk i sidfoten och under de fem senaste på resultatsidan. Under Ändamål går de också att ändra och ta bort.
- **Bocka i alla på Svar** (Admin → Svar, `admin_svar()` + `assets/admin.js`): knappen under rubriken *Granskad*
  bockar i alla flaggade svar som inte är granskade och byter till *Bocka ur alla*. Inget sparas förrän man trycker
  *Markera valda som granskade*, som finns både ovanför och under tabellen. Knappen syns bara när det finns rutor.

## Veckoflödet: vem gör vad (nya tider 2026-12-24)

Agenterna i molnet behöver inte datorn; bara Facebook-agenten gör det. Resultatet måste vara
publicerat innan Facebook-inlägget och lördagsmejlet görs. Gör ingen admin det publicerar sajten själv lördag kl. 04
(`jobb_autopublicera()` i `app/jobb.php`, 2027-01-02). *Vänta med publiceringen* på Resultat-sidan stoppar det för rundan,
och ett avpublicerat resultat publiceras inte igen av sig självt. Rundor utan deltagare publiceras inte automatiskt.

**Inget i veckoflödet kräver att en människa godkänner** (Martin 2027-01-02), utom inläggen på Facebook och Instagram.
Skyddsnätet (`app/skyddsnat.php`, `jobb_skyddsnat()`) tar fredag från kl. 18 alla aktiva tips vars nästa runda är ett utkast:
trasiga frågor byts mot reserver, tomma lappar fylls, och saknas frågorna används ett annat tips gemensamma frågor eller
reservomgången (`data/reservomgang.zip`, uppladdad av granskningsagenten, används en enda vecka). Sedan godkänns rundan och
huvudadmin får ett mejl. Gör admin om rundan till utkast *efter* det rör skyddsnätet den inte igen. Det som inte går att laga
(t.ex. färre än 13 lappar) mejlas en gång, och sajten försöker igen var 10:e minut till och med lördagen.
Agenternas uppladdning behåller frågor som admin har godkänt, ändrat, kommenterat eller kastat (`FRAGA_RORD`).

| När | Vem | Vad |
| --- | --- | --- |
| Varje dag 07.00 | Quizagenten (molnet) | Gör beställda quizfrågor, skickar dem till sajten och sparar i GitHub. Avslutar direkt om inget är beställt. |
| Tisdag 10.00 | Sociala medier-agenten (molnet) | Mejlar ett påminnelseinlägg till tipsens admins. |
| Onsdag 18.00 | Frågeagenten (molnet) | Hämtar granskningen, gör frågorna en vecka i förväg (lördagen efter kommande), laddar upp dem som utkast i alla tips och sparar i GitHub. |
| Onsdag 21.00 | Granskningsagenten (molnet) | Granskar omgången mot `granskningsregler.md`, byter ut frågor som bryter mot en regel, laddar upp på nytt. Sajten godkänner rundan och mejlar huvudadmin via Brevo. |
| Torsdag 21.00 | Granskningsagenten (molnet) | Nytt försök om onsdagens granskning inte blev klar. Avslutar annars direkt. |
| Fram till rundan öppnar | Huvudadmin (frivilligt) | Läser granskarens rapport, granskar och ändrar frågor, avgör de parkerade. |
| Fram till lördag 00.00 | Lokala admins | Granskar tipsets egna frågor på veckans lokala lapp. |
| Torsdag från 17.00 | Sajten | Skickar notis till dem som har frågor kvar. |
| Fredag 18.00 | Sajten, mejl via Brevo | Skyddsnätet: är morgondagens runda fortfarande ett utkast lagas och godkänns den. Annars händer inget. |
| Fredag 20.00 | Sajten | Rundan stänger. |
| Fredag 20.30 | Sajten, mejl via Brevo | Rättar om saknade svar och mejlar admins att resultatet är klart att granska och publiceras automatiskt lördag kl. 04. |
| Fredag 20.30–lördag 04.00 | Admins (frivilligt) | Granskar flaggade svar och publicerar själva, eller trycker *Vänta med publiceringen*. |
| Lördag 00.00 | Sajten | Den nya rundan öppnar. |
| Lördag 04.00 | Sajten | Publicerar resultatet om ingen admin har gjort det. |
| Lördag 05.00 | Facebook-agenten (datorn, Chrome) | Gör ett utkast om resultatet i Business Suite. |
| Lördag 05.00 | Sociala medier-agenten (molnet) | Mejlar resultatinlägget till tipsens admins. |
| Lördag före 10.00 | Huvudadmin | Granskar och publicerar Facebook-utkastet. |
| Lördag från 07.00 | Sajten, mejl via Brevo | Lördagsmejlet till deltagare som vill ha det, om förra rundan är publicerad. |
| Lördag efter 08.00 | Sajten | Notis om att nya frågor är ute. Resultatnotisen kommer minst 10 minuter senare om resultatet publicerades efter kl. 21. |
| När som helst | Sajten, mejl via Brevo | Inloggningskoder och -länkar, adminkoder och admininbjudningar (högst 300 mejl per dygn på gratisplanen). |

## E-post via Brevo (2026-12-19)

one.com:s `mail()` kunde inte skicka: cedconab.se:s e-post sköts av Microsoft 365, och SPF-posten
(`include:spf.protection.outlook.com -all`) tillåter bara Microsoft att skicka i domänens namn. Därför går alla mejl
(inloggningskoder och -länkar, adminkoder, admininbjudningar, veckomejlet, påminnelser) nu via Brevos API.

- Avsändare: `noreply@veckotipset.cedconab.se`, namn "Veckotipset" (mejl från ett tips visar tipsets namn).
  Underdomänen är verifierad i Brevo (*Senders, Domains & Dedicated IPs → Domains*, "authenticated", 2026-12-19).
  DNS-posterna ligger i one.com:s DNS för cedconab.se och påverkar inte Microsoft 365:

  | Typ | Namn (hos one.com) | Värde |
  | --- | --- | --- |
  | CNAME | `brevo1._domainkey.veckotipset` | `b1.veckotipset-cedconab-se.dkim.brevo.com` |
  | CNAME | `brevo2._domainkey.veckotipset` | `b2.veckotipset-cedconab-se.dkim.brevo.com` |
  | TXT | `_dmarc.veckotipset` | `v=DMARC1; p=none; rua=mailto:rua@dmarc.brevo.com` |
  | TXT | `veckotipset` | `brevo-code:…` (Brevos verifieringskod) |

  Underdomänen har också en null MX-post (tar inte emot e-post). Den får ligga kvar – mejlen kommer ändå fram till
  inkorgen (testat mot Gmail). "Branded subdomain" i Brevo behövs inte: mejlen är ren text utan spårningslänkar.
- `config.php`: `epost_tjanst` = `brevo` (eller `mail` för serverns mail()), `epost_api_nyckel` = nyckeln från
  *SMTP & API → API Keys*. Nyckeln är begränsad (*Restricted*) till **Transactional email: All**, allt annat *None*,
  och slutar gälla efter 90 dagar utan användning. Den ligger aldrig i repot.
- **Admin → Inställningar → E-post → Skicka testmejl** (bara huvudadmin) skickar ett mejl till din adress och visar
  Brevos felmeddelande om det inte går. Fel loggas i `data/logg/<år-månad>.log` med Brevos felkod.
- Gratisplanen tillåter 300 mejl per dygn. Mejl som inte kommer iväg loggas men skickas inte om. Före riktig lansering:
  uppgradera eller sprid ut veckomejlet om fler än cirka 250 deltagare vill ha det.
- Byts domän: verifiera den nya avsändardomänen i Brevo och ändra `epost_fran`.

## Frågeagenten i molnet och veckopaketet via API (2026-12-19)

- Frågeagenten och quizagenten körs som schemalagda uppgifter i molnet från GitHub-repot `c3d4e5/veckotipset`.
  Datorn behöver inte vara igång. Detaljer i `frageagent/README.md`.
- Nytt agent-API: `POST /api/agent/veckopaket?nyckel=…&vecka=YYYY-MM-DD` med zip-filen i fältet `paket`.
  Paketet läses in som utkast i alla aktiva tips, precis som uppladdningen under Admin → Frågor.
  Svarar 409 om vecka redan har börjat eller om någon runda den veckan är godkänd eller publicerad – en godkänd runda
  skrivs aldrig över. Admin kan göra om rundan till utkast och ladda upp paketet själv.
- `config/config.php` och `frageagent/data/sajt.json` ligger aldrig i repot (`.gitignore`).

## Granskningsagenten (2026-12-19)

En molnagent granskar frågeagentens omgång onsdag kl. 21, innan huvudadmin gör det. Instruktioner och regler:
`frageagent/GRANSKARE.md` och `frageagent/granskningsregler.md` (se `frageagent/README.md`). På sajten:

- Schemaversion 22: `fragor.granskare` (motivering till en parkerad fråga), `rundor.granskar_status`
  (`''`, `klar`, `misslyckad`), `granskar_tid` och `granskar_rapport`.
- **Parkerade frågor:** paketets kolumn Status = `Parkerad` (och kolumnen `Granskaren` med motiveringen) läses in med
  `granskning = 'parkerad'`. De används aldrig som reserv. Huvudadmin avgör dem under **Parkerade av
  granskningsagenten** i granskningens översikt: Tillbaka till banken eller Kasta (förs över till alla tips).
- Nytt agent-API: `POST /api/agent/granskad?nyckel=…` med JSON `{vecka, rapport, misslyckad}`. Markerar veckans
  utkast som granskade (eller misslyckade), sparar rapporten och mejlar huvudadmins med länk till granskningen.
- **Granskaren godkänner:** `/api/agent/granskad` kör `fyll_lokal_lapp` och `kontrollera_runda` på varje utkast och sätter
  status `klar` om kontrollen går igenom (inte för en runda som redan har öppnat). Problem står i svaret och i mejlet.
- Huvudadmin kan ändra en godkänd runda fram till att den öppnar. **Ta bort** behåller godkännandet; finns ingen reserv
  vägras borttagningen, så att lappen aldrig blir tom.
- **Spärr:** själv godkänna ett utkast kräver `granskar_status = klar`. Annars visas **Godkänn utan granskning** (med
  fråga, loggas). Ett nytt veckopaket nollställer granskningen.
- Agenterna ligger en vecka i förväg och tar igen missade veckor (se `frageagent/README.md`).
- `POST /api/agent/veckopaket` svarar 409 om granskningen redan har börjat (någon fråga godkänd, kastad, ändrad eller
  kommenterad), så att en sen agent aldrig skriver över huvudadmins arbete.
- Översiktens steglista har steget **Granskningsagenten klar**.

## Egna quiz

Varje tips kan göra egna quiz under **Admin → Quiz**: en QR-kod (`/<tips>/q/<kod>`), start- och sluttid, fyrvalsfrågor
och kartfrågor. Quizen fungerar även när tipset är vilande. Koden ligger i `app/quiz.php`.

- **Ta bort quiz (2026-12-21):** knappen *Ta bort* i quizlistan på Admin → Quiz eller *Ta bort quizet* längst ner på
  quizets sida (`quiz_radera()`). Frågor, svar, priser och bilder raderas; betalningarna finns kvar. Ett quiz som är
  öppet just nu kan inte tas bort.
- **Text på resultatsidan (2026-12-31):** quizets inställningar har en frivillig rubrik och text, t.ex. reklam för
  promenaden. Den visas i en gul ruta ovanför topplistan med en knapp till tipsets startsida. Sparas i `installningar`
  (`quiz_resultatrubrik_<id>`, `quiz_resultattext_<id>`), så ingen schemaändring. Tom text = ingen ruta.
  Rutan visas även överst på storbilden, om inte *Visa även på storbilden* har kryssats ur
  (`quiz_resultattext_storbild_<id>` = 0). Knappen visas där bara för den som öppnat storbilden från sin telefon.
- **Radera ett quizresultat (2026-12-31):** Admin → Quiz → Resultat har en Radera-knapp per deltagare, även för dem som inte
  är klara. Svar, poäng och vinnarbild raderas direkt, utan ångra. Är quizet öppet kan man göra om det. Betalda rader behålls
  utan svar så att betalningen fortsätter gälla, och den som håller på att betala kan inte raderas.
- **Länk till storbilden (2026-12-31):** den som svarat på alla frågor får en knapp på resultatsidan, och Mina sidor har
  rubriken "Quiz" med Resultat och Storbild. Storbildslänken visas bara när topplistan är "Synlig och live".
  Länken har `?deltagare=1`, som ger en tillbakalänk och topplistan först i telefonen. Projektorvyn är oförändrad.
- **Tiden går ut på en kartfråga (2026-12-31):** platsen där nålen står skickas som svar och rättas som vanligt, om
  kartan har flyttats. Har den inte rörts räknas det som inget svar. Kartan låses när svaret är givet.
- **Kartfrågor (2026-12-21, schemaversion 24):** hur många som helst, var som helst i ordningen. *Punktfråga*
  (`GeoPunkt`): poäng inom gränsen. *Landfråga* (`GeoOmråde`, landskod i `ratt`): poäng om nålen hamnar i rätt land,
  uppslaget via Nominatim som i tipset (`land_for_punkt`); svarade uppslaget inte rättas svaret om när resultatet visas.
  Admin väljer landet genom att klicka i det (`/admin/quiz/land`). Quizet behöver minst en punktfråga. Lika poäng avgörs
  av summan av avstånden i punktfrågorna (`quizdeltagare.geo_km`); den som saknar svar på någon (`geo_saknas`) hamnar
  efter dem som svarat på alla, sedan avgör kortast total tid. Nya frågor läggs sist och flyttas med pilarna.

- **Kostnad och priser:** ett pris per quiz (0 = gratis) som betalas med Swish vid Starta, och ett pris per placering
  med text och bild. Quizens Swish-intäkter räknas in på Ändamålssidan.
- **Storbild och resultat:** storbild för projektor med QR-kod, topplista och priser, och facit när quizet har stängt.
- **Flöde (2026-12-18):** mellansidan "Visa fråga" (där klockan startar) visas bara före första frågan och före
  kartfrågan. Efter "Nästa fråga" laddas bilden och en vanlig fyrvalsfråga visas direkt. Mellansidan visas ändå om
  bilden inte laddades eller om frågan redan har öppnats (efter omladdning). Logiken ligger i `nasta()`/`visa()` i quizdelen
  av `assets/app.js`.
- **Vinnarbilder (2026-12-18):** efter sista frågan visas rutan "Ta en vinnarbild!" överst på resultatsidan (kameran
  eller bildgalleriet, samtycke till visning på storbild och resultatsida). Bara vuxna, en bild per deltagare, som kan
  bytas eller tas bort. Bilden sparas som JPEG (högst 1600 px) i `data/quizbilder/<quiz>/` och visas via
  `/<tips>/q/<kod>/bild/<fil>`. Med minst 5 bilder visar resultatsidan och storbilden ett bildspel utan namn (ny bild var
  5:e sekund, listan hämtas från `/api/quiz/bilder` var 30:e sekund). Admin ser bilderna under quizets Resultat, med
  Ta bort och zip. Rensningsjobbet raderar dem 30 dagar efter att quizet stängt; de raderas direkt när quizet eller
  deltagaren tas bort. Koden ligger i `app/quizbilder.php`, tabellen `quizbilder` (schemaversion 18).

### Quizbanken (2026-12-18)

En gemensam bank med färdiga frågor, under **Hämta frågor ur quizbanken** på quizets sida (`/admin/quiz/bank?id=<quiz>`).
Koden ligger i `app/quizbank.php` och tabellerna `quizbank` och `quizbestallningar` (schemaversion 16–17).

| Källa | Hur den kommer in |
| --- | --- |
| Beställda | Frågeagentens frågor från beställningar (nedan) |
| Veckofrågor | Fyrval, punktfrågor och landfrågor (med landskod) från rundor vars resultat har publicerats |
| Delade | Egna quizfrågor med "Dela" ikryssat (av som standard), först när quizet har stängt |

- Banken fylls på automatiskt när banksidan eller agentens API används. Ingen cron behövs.
- Lokala frågor syns bara för sitt tips. En fråga kopieras med bild till quizet och kan ändras där.
- Huvudadmin kan **Ta bort ur banken**. Raden döljs (`borttagen = 1`) i stället för att raderas, så att den inte importeras igen.

### Beställningar till frågeagenten

På quizets sida kan admin beställa 1–20 frågor med tema, målgrupp, lokal anknytning, antal punkt- och landfrågor
på kartan (0–5 vardera, utöver antalet) och fritt önskemål.
Frågeagenten (`../frageagent`, instruktionerna i `QUIZ.md`) hämtar beställningarna varje dag kl. 07 och levererar via
API:t med agentnyckeln (samma som för granskningen):

| Adress | Vad |
| --- | --- |
| `GET /api/agent/quizbestallningar` | Öppna beställningar med tipsets ort och källor och bankens frågetexter. Markerar dem som påbörjade |
| `POST /api/agent/quizfraga` | En fråga som JSON, med bilden som base64 (högst 3 MB). Läggs i banken och i quizet om ingen har börjat det |
| `POST /api/agent/quizklar` | Avslutar beställningen som levererad eller misslyckad, med ett meddelande till admin |

## Inte byggt än

- Swish i drift och återbetalning (se ovan).
- Frågorna i förbättringsförslaget. Avslutningen har i stället "Tipsa om en lokal handlare" (där priserna köps, alltid till fullpris).
- Granskning av frågeagentens förslag direkt i admin, med kommentarer tillbaka till agenten. Agentens `granskning.xlsx` används som förut.
- En huvudsida på huvuddomänen med alla slingor på en karta.

## Lika poäng (2026-12-20)

- **Vuxna:** vid lika poäng vinner den vars nål låg närmast rätt punkt i veckans geografifråga (`GeoPunkt`, avståndet
  `svar.avstand_km`). Är även avståndet lika, eller saknas svaret, avgör lotten (`registreringar.lott`).
  Admin → Resultat visar avståndet i kolumnen Geografi.
- **Barn:** lotten avgör.
- Därför är vuxnas veckans geografifråga alltid en punktfråga; frågeagentens `bygg` stoppar annars, och regeln finns i
  `frageagent/granskningsregler.md`. Land- och områdesfrågor (`GeoOmråde`) får finnas på andra lappar.

## Lokalfrågan byter lapp varje vecka (2026-12-31)

- Från rundan 2027-01-16 ligger tipsets lokala fråga på en ny lapp varje vecka, samma lapp i alla tips. Ordningen finns bara i
  `lokal_lapp()` i `app/veckopaket.php` och upprepas efter tolv veckor. Äldre rundor har kvar lapp 13.
- `GET /api/agent/tips` svarar också med `lokal_lappar` (`{"2027-01-16": 6, …}`), som frågeagenten bygger omgången efter.
- Lapp 3 är alltid en "Vilket djur"-fråga och blir aldrig lokal lapp. Agentens verktyg kontrollerar det och att sport, geografi
  och musik byter lapp.

## Karta efter varje svar och överhoppade lappar (2026-12-31)

- Kvittot efter ett svar visar en karta med nästa lapp stor och gul (`nasta_lapp()`), besvarade lappar gröna och den egna
  positionen. Åt vilket håll man går avgörs av de tidigare svaren (`gangriktning()`), annars gäller stigande nummer. Kartan
  visas även på "Redan besvarad". Utan utsatta platser eller täckning visas bara texten.
- Hoppar man över en lapp finns tre val: *Jag missade nog lappen* (flaggan `missad_lapp`), *Ja, frågelappen var borta*
  (`saknad_lapp`) och *Nej, jag går tillbaka*. Bara `saknad_lapp` räknas i *Anmälda saknade lappar*. Poängen är densamma.

## Missade frågor efter rundan (2026-12-21)

- När varvets sista lapp är besvarad (lappen före den man började på, åt det håll man går, `varvets_sista_lapp()`) och
  1–5 frågor saknas frågar sajten om de ska besvaras nu. Knappen *Jag är klar med rundan* på startsidan, Mina sidor och
  "Redan besvarad" leder till samma fråga (`/ikapp`), även om just sista lappen missades.
- Gränsen är `MISSADE_MAX` (5) i `app/sidor.php` och kontrolleras av servern. Är fler kvar måste lapparna skannas.
- Frågorna kommer en i taget med vanlig tidsgräns och ger full poäng. Ingen position begärs. Svaren flaggas `missad_lapp`
  (före 2026-12-31 `saknad_lapp`) och räknas inte i listan *Anmälda saknade lappar*.
- Medföljande barns missade frågor kommer efter den vuxnes, från avslutningen.

## Ta bort ett resultat (2026-12-21, schemaversion 25)

- Admin → Resultat har knappen *Ta bort* på varje rad, med en valfri anledning som bara syns i admin
  (`registreringar.borttagen_tid` och `borttagen_anledning`). Svaren och betalningen finns kvar.
- Resultatet försvinner ur veckans lista, 10-veckorslistan (veckan räknas som 0), lördagsmejlet och flödet till
  Facebook-agenten, och de andras placeringar räknas om. Det gäller även en redan publicerad vecka.
- Under listan står *Borttagna resultat* med knapparna *Återställ* och *Radera helt*.
- *Radera helt* (`radera_resultat_helt()`) raderar svaren, frågevisningarna (timern per fråga) och veckans bilder, och
  nollställer klar-tid, utslagssvar, lott och borttagen-markeringen. Anmälan och betalningen finns kvar, så deltagaren
  kan gå rundan igen från lapp 1 utan att anmäla sig eller betala på nytt (om rundan fortfarande är öppen). Inget mejl skickas.
- Deltagaren ser sina poäng men ingen placering: "Ditt resultat är inte med i listan den här veckan." Facit visas som vanligt.
- Logiken ligger i `veckoresultat()`, `borttagna_resultat()` och `eget_veckoresultat()` i `app/poang.php`.

## En deltagares svar i admin (2026-12-21)

- Namnen på Admin → Resultat (även under *Borttagna resultat*) och knappen *Visa veckans svar* på Admin → Deltagare
  leder till `/admin/resultat/deltagare?vecka=…&deltagare=…`.
- Sidan visar poäng och placering (eller att resultatet är borttaget) och deltagarens facit med rätt/fel och kartbild,
  plus en detaljrad per fråga: när frågan visades och svaret kom, svarstid, avstånd till lappen, GPS-noggrannhet och flaggor
  (`facit(..., $admin = true)` och `admin_svarsdetaljer()` i `app/sidor.php`). Bara deltagare i det valda tipset visas.
