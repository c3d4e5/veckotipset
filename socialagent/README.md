# Facebook/Instagram-agenten – så använder du den

Agenten körs automatiskt **lördagar kl. 05.00** (schemalagd uppgift i Claude-appen, "Veckotipset – Facebook-inlägg").
Appen måste vara igång. Är den stängd körs uppgiften nästa gång appen startar. Du kan också starta den själv med
"Kör nu" i appens lista över schemalagda uppgifter.

## Varje vecka

1. **Granska resultatet i admin på fredagskvällen om du vill** (rundan stänger kl. 20). Gör du inget publicerar sajten det själv
   lördag kl. 04. Har du tryckt *Vänta med publiceringen* avslutar agenten och säger till. Starta den med "Kör nu" när du har publicerat.
2. Öppna `veckor/<rundans lördag>/`. Där finns:
   - `facebook.txt`: inläggstexten med veckans topp 10 och topp 10 för de senaste 10 veckorna (bara vuxna, förnamn + initial)
   - `instagram.txt`: kortare text med hashtaggar
   - `kollage_facebook.jpg` (1200×1200) och `kollage_instagram.jpg` (1080×1350)
   - `sammanfattning.md`, `data.json` och `bilder/` (originalbilderna)
3. **Facebook:** agenten lägger inlägget som **utkast** i Meta Business Suite via Chrome (Chrome måste vara igång och
   inloggat på Facebook lördag kl. 05, och datorn får inte vara i viloläge). Öppna Business Suite → Innehåll → Inlägg och reels → **Utkast**, granska och tryck
   Publicera eller schemalägg. Har agenten inte kunnat lägga utkastet står det i `sammanfattning.md`. Gör då som förut:
   Skapa inlägg → klistra in `facebook.txt` → lägg till `kollage_facebook.jpg`.
4. **Instagram:** Nytt inlägg → `kollage_instagram.jpg` → klistra in `instagram.txt`.

Vill du att något görs annorlunda: skriv en rad som börjar med "Martin:" i `preferenser.md`.

## Molnagenten (sedan 2026-12-21)

En kopia av agenten körs i molnet (claude.ai, repot c3d4e5/veckotipset) och följer `MOLN.md`. Den lägger inga utkast i
Business Suite. I stället mejlar den inläggen till **varje aktivt tips lokala admins**, med kopia till huvudadmin:

| När | Körning | Mejlet innehåller |
| --- | --- | --- |
| Lördag kl. 05 | Resultat | Facebook- och Instagram-text med topplistorna, `kollage_facebook.jpg` och `kollage_instagram.jpg` som bilagor |
| Tisdag kl. 10 | Påminnelse | Kort text som lockar till veckans runda, och en bild i tipsets profil (`paminnelse_*.jpg`) |

- Mejlen går via sajten (`POST /api/agent/socialt`, Brevo-nyckeln stannar där), en gång per tips, vecka och typ.
- Texterna sparas i `inlagg/<tips>/<vecka>-<typ>/` och `inlagg/historik.md`. Bilder, kollage och topplistedata
  committas aldrig – `veckor/` är undantagen från git.
- Profil per tips: `profiler/<slug>/profil.json` och `logga.png` (kopior från `Städer\<namn>\`). Tips utan egen profil
  får `profiler/veckotipset/`. Nytt tips: kopiera märket på mörk botten som `logga.png` och färgerna till `profil.json`.
- Den lokala agenten här ovan fortsätter som förut. Varje lördag kommer alltså både ett utkast i Business Suite och ett
  mejl.
- Testa: `python verktyg.py hamta --tips ronneby --test`, `paminnelse --tips ronneby --test`, `paminnelsebild`,
  `kontroll` och `skicka --prova` (skickar inget).

## Testa

```powershell
cd P:\Annat\Tippsrunda\socialagent; python verktyg.py hamta --test
```

Det skapar `veckor/test-<datum>/` med påhittade resultat och testbilder. Kör sedan `kollage` och `kontroll` med
`--mapp veckor/test-<datum>`.

## Filer

| Fil | Vad |
| --- | --- |
| `AGENT.md` | Agentens instruktioner: steg, ton, upplägg och regler för personuppgifter |
| `preferenser.md` | Dina önskemål ("Martin:"-rader) och vilka inledningar som redan använts |
| `verktyg.py` | Hämtar data och bilder från sajten, bygger kollagen och kontrollerar texterna |
| `profil/` | Tom. Lägg `logga.png` och `profil.json` här bara om den lokala agenten ska ha en annan profil än Ronnebys |
| `veckor/<datum>/` | Veckans paket |

Agenten hämtar data från `/api/sammanstallning` på sajten med `api_nyckel` från `webb/site/config/config.php`.
API:t skickar bara vuxna, med förnamn + initial. Barnens resultat lämnar aldrig sajten den vägen.

## Grafisk profil

Den lokala agenten använder Ronneby-tipsets profil i `profiler/ronneby/`. Vill du ha en annan profil bara lokalt, lägg
den här, så går den före:

- `profil/logga.png`: helst PNG med genomskinlig bakgrund. Den placeras till vänster om rubriken.
- `profil/profil.json`, till exempel:
  ```json
  {"bakgrund": "#1f4e8c", "text": "#ffffff", "accent": "#fff4d6",
   "typsnitt": "C:/Windows/Fonts/segoeui.ttf", "typsnitt_fet": "C:/Windows/Fonts/segoeuib.ttf"}
  ```

## Steg 2: koppling till Meta (inte byggd än)

Målet är att agenten lägger inlägget som ett **schemalagt utkast** på sidan, så att du bara granskar det i Meta
Business Suite. Det här behöver du göra själv innan det kan byggas:

1. **Koppla Instagram till sidan:** Instagram-kontot ska vara ett företags- eller kreatörskonto och kopplat till
   Facebook-sidan (Meta Business Suite → Inställningar → Konton).
2. **Skapa en Meta-app** på developers.facebook.com (typ "Business"). Lägg till produkterna *Facebook Login for Business*
   och *Instagram Graph API*.
3. **Behörigheter:** `pages_manage_posts`, `pages_read_engagement`, `pages_show_list`, `instagram_basic` och
   `instagram_content_publish`. Så länge appen bara används av dig som administratör behövs ingen granskning från Meta.
4. **Långlivad sidtoken:** ta fram en användartoken i Graph API Explorer, byt den mot en långlivad och hämta sidans token
   via `/me/accounts`. En sidtoken från en långlivad användartoken går inte ut.
5. Spara sidans id (`61597492476078`) och token i en fil **utanför** projektmappen, t.ex.
   `%USERPROFILE%\.veckotipset\meta.json`. Klistra aldrig in token i chatten.

Vad som byggs sedan:
- **Facebook:** bilderna laddas upp opublicerade och inlägget skapas med `published=false` och
  `scheduled_publish_time` (minst 10 minuter och högst 30 dagar fram). Det syns då under Planerat innehåll och kan
  ändras eller tas bort.
- **Instagram:** API:t kan inte göra utkast, bara publicera direkt, och bilden måste ligga på en publik adress.
  Instagram blir därför kvar som manuell publicering, eller så publicerar agenten den först när du har godkänt.
