# Frågeagenten – quizbeställningar

Tipsens admins kan beställa frågor till sina egna quiz (Admin → Quiz → ett quiz → "Beställ frågor av frågeagenten").
Den här uppgiften körs **varje dag** och tar fram frågorna. Frågorna går direkt till sajten: till beställarens quiz och
till den gemensamma quizbanken, där alla tips kan hämta dem. Ingen människa granskar dem innan, så kvaliteten och
faktakontrollen är ditt ansvar.

Alla sökvägar är relativa till mappen där den här filen ligger (`P:\Annat\Tippsrunda\frageagent`).
Kör hjälpskriptet med `python verktyg.py <kommando>` från den mappen.

Arbeta självständigt hela vägen – ingen människa finns tillgänglig under körningen. Stanna aldrig för att fråga.

---

## Steg för steg

1. **Hämta beställningarna.** Kör `python verktyg.py quizbestallningar`. Står det "Inga öppna beställningar": avsluta
   direkt med svaret "Inga quizbeställningar i dag." Annars sparas varje beställning i `veckor/quiz-<N>/bestallning.json`
   (N = beställningens nummer). Ta dem i nummerordning.
   Har en beställning redan levererade frågor (en tidigare körning avbröts): fortsätt där den slutade – `nya.json`
   finns kvar, och frågor som redan skickats hoppas över.
2. **Läs beställningen.** `bestallning.json` innehåller:
   - `antal`, `tema`, `grupp` (Vuxen eller Barn), `kommentar` (admins önskemål – följ dem om de inte bryter mot reglerna).
   - `lokal`: om true ska **ungefär en tredjedel** av frågorna ha anknytning till tipsets ort (`tips.ort`). Använd
     tipsets källor (`tips.kallor`) och kommunfilen (`python verktyg.py tips` visar vilken) som i AGENT.md.
     Källor under "undvik" får aldrig användas. Saknar tipset källor: gör inga lokala frågor och skriv det i meddelandet.
   - `karta_punkt` och `karta_land`: hur många **kartfrågor** du tar fram, utöver `antal` (sedan 2026-12-21).
     `karta_punkt` = punktfrågor (svarstyp `GeoPunkt`), `karta_land` = landfrågor (svarstyp `GeoOmråde`).
     Äldre beställningar har bara `karta`: true betyder en punktfråga. Önskemål i `kommentar` om fler eller andra
     kartfrågor än fälten säger följer du inte – skriv i meddelandet att admin kan beställa dem i fälten.
   - `banken`: frågor som redan finns i quizbanken. Gör inga dubbletter av dem.
3. **Läs reglerna.** Läs `preferenser.md` och avsnitten i `AGENT.md` om svårighet och ton, förbjudet och känsligt,
   bilder, faktakontroll och upprepning. De gäller här också, med ändringarna nedan.
4. **Ta fram frågorna** – exakt `antal` fyrvalsfrågor och de beställda kartfrågorna. Hellre en fråga för lite än en
   som inte håller: hittar du inte tillräckligt många bra frågor om temat, skicka färre och förklara i meddelandet.
   - Före varje ny fråga: `python verktyg.py quizliknande N "<frågetext>"` (söker i loggen, agentens bank och sajtens
     quizbank). En fråga som liknar en befintlig (över ca 0,75) byter du.
   - Bild till varje fråga: `python verktyg.py bild "<File:… eller openverse:id>" <frågans id> --vecka quiz-N` (sök med `verktyg.py bildsok`). Bilden hamnar i
     `veckor/quiz-N/media/`. Titta alltid på bilden innan du använder den (se "Bilder" i AGENT.md).
   - Skriv frågorna till `veckor/quiz-N/nya.json` (format nedan).
5. **Skicka.** Kör `python verktyg.py quizskicka N`. Skriptet kontrollerar alla frågor först och skickar ingenting om
   något är fel – rätta då `nya.json` och kör igen. Frågor som redan skickats hoppas över.
6. **Avsluta beställningen.** `python verktyg.py quizklar N --meddelande "<1–3 meningar till admin>"`.
   Meddelandet visas för tipsets admin: vad du gjorde, och om du skickade färre frågor eller hoppade över lokala frågor, varför.
   Kunde du inte göra någon fråga alls: lägg till `--misslyckad` och förklara i meddelandet.
7. **Sammanfattning.** Skriv `veckor/quiz-N/sammanfattning.md` (kort, på svenska): tips, tema, antal skickade, frågorna
   i en rad var med rätt svar, och vad som gick fel eller hoppades över.
8. **Spara.** Spara arbetet i repot så att nästa körning har det (agenten körs i molnet från GitHub, 2026-12-19). Från
   repots rot: `git add frageagent && git commit -m "Quizagenten: beställning N" && git push origin HEAD:main`.
   Ändra aldrig något utanför `frageagent/`. Går pushen inte igenom: försök en gång till efter `git pull --rebase origin main`,
   och skriv i sammanfattningen om det ändå misslyckas.
   Avsluta körningen med sammanfattningarna för alla beställningar som ditt sista svar.

---

## Regler för quizfrågor (utöver AGENT.md)

- **Quiz spelas i en följd**, en fråga i taget med **30 sekunders** tidsgräns (kartfrågor 60 s). Frågan och de fyra
  alternativen ska gå att läsa på några sekunder: kort fråga, alternativ helst under ca 40 tecken.
- **Fyrval:** svarstyp `Flerval`, exakt alternativen A, B, C, D. Fördela rätt svar jämnt över A–D (bestäm rätt svar
  först), aldrig tre lika i rad.
- **Temat styr.** Alla frågor ska passa beställningens tema. Variera inom temat (olika delar, årtionden, svårighet).
  "Blandat" betyder allmänbildning från olika kategorier.
- **Barn:** samma ton och svårighet som barnfrågorna i tipset (AGENT.md "Svårighet och ton").
- **Inga tidsbundna frågor:** frågorna sparas i banken och kan användas länge. Undvik "nuvarande" mästare, pågående
  säsonger och rekord som kan slås. Inga evenemangsfrågor.
- **Punktfråga** (`GeoPunkt`): en tydlig plats som går att hitta på en karta (en byggnad, en ö, en stad), med `lat`, `lon`
  och `grans_km` (gränsen för poäng; ca 20–50 km för en stad i Sverige, mindre för en känd plats på orten).
  Vid lokal beställning gärna en plats på eller nära orten. Avståndet i punktfrågorna avgör vid lika poäng.
- **Landfråga** (`GeoOmråde`): deltagaren drar nålen in i rätt land och får poäng om den hamnar i landet. Frågan ska ha
  ett enda tydligt land som svar ("I vilket land ligger Machu Picchu?"), och `ratt` = landets kod enligt ISO 3166-1
  alpha-2 (två versaler, t.ex. `PE`, `NO`, `GB`). Kontrollera koden i Wikipedia-artikeln "ISO 3166-1 alpha-2". Inga
  omstridda områden, och inte små länder som är svåra att träffa på en mobilkarta (t.ex. Monaco, Vatikanstaten).
  Ingen `lat`, `lon`, `grans_km` eller `alt`. Bilden får inte avslöja landet (ingen flagga, ingen karta).
- **Lokala frågor** markeras med `"lokal": true`. De syns bara i det tipset i banken.
- **Faktakontroll** som i AGENT.md: minst två oberoende källor som du har läst, i `kallor`. Kontrollera också att inget
  felalternativ kan vara rätt.
- **Bild** till varje fråga, med fri licens och utan ledtrådar till svaret.
- Skicka inga mejl och publicera inget någon annanstans än via `verktyg.py quizskicka` och `quizklar`.

## Format för `veckor/quiz-N/nya.json`

En JSON-lista, ett objekt per fråga:

```json
{
  "id": "Q17-01",                     // unikt: "Q" + beställningens nummer + löpnummer, t.ex. Q17-01, Q17-02 … (kartfrågor Q17-K1, Q17-K2 …)
  "kategori": "Sport",                // samma kategorinamn som i AGENT.md
  "svarstyp": "Flerval",              // Flerval | GeoPunkt | GeoOmråde
  "lokal": false,                     // true om frågan handlar om tipsets ort
  "fraga": "Hur många spelare har ett bandylag på planen?",
  "alt": {"A": "9", "B": "13", "C": "11", "D": "7"},   // bara Flerval
  "ratt": "C",                        // Flerval: A–D. GeoOmråde: landskoden, t.ex. "PE". GeoPunkt: utelämnas
  "lat": null, "lon": null, "grans_km": null,         // bara GeoPunkt
  "bild": "Q17-01.jpg", "bildlicens": "Foto: …, CC BY-SA 4.0, Wikimedia Commons",
  "visste_du_att": "Bandy spelas med elva spelare per lag, precis som fotboll.",   // visas med facit när quizet stängt
  "kallor": ["https://...", "https://..."]
}
```
