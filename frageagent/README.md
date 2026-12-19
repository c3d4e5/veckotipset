# Frågeagenten – så använder du den

Agenten körs automatiskt **onsdagar kl. 18.00** som en schemalagd uppgift **i molnet** (claude.ai → Code →
Scheduled, "Veckotipset – frågeagent", sedan 2026-12-19). Datorn behöver inte vara igång. Du kan starta den själv med
**Run now** på uppgiftens sida.

## Molnet och GitHub (2026-12-19)

- Koden ligger i det privata repot **c3d4e5/veckotipset** på GitHub (`frageagent/`, `socialagent/`, `webb/`).
  Molnagenten hämtar repot, gör veckans arbete, laddar upp veckopaketet till sajten och pushar sitt arbete
  (veckomappen, banken, loggen) till `main`.
- Molnuppgifterna kör i molnmiljön **Veckotipset**. Där finns miljövariablerna `VECKOTIPSET_BAS_URL` och
  `VECKOTIPSET_NYCKEL` (agentnyckeln från Admin → Inställningar) och en nätverksspärr som bara släpper igenom
  `veckotipset.cedconab.se`, `*.wikimedia.org` och `open.spotify.com` (plus pakethanterare).
  **Byter sajten domän** måste både `VECKOTIPSET_BAS_URL` och domänen i spärren ändras. **Byts agentnyckeln** på sajten
  måste `VECKOTIPSET_NYCKEL` ändras (det kräver en ny inloggning på claude.ai).
- Lokalt läser `verktyg.py` fortfarande `data/sajt.json`. Den filen och sajtens `config.php` ligger aldrig i repot.
- **Innan du ändrar något på datorn:** kör `git pull` i `P:\Annat\Tippsrunda`, så att du har agenternas senaste
  arbete. Spara ändringar med `git commit` och `git push`, annars ser molnagenten dem inte.
- De gamla lokala uppgifterna i Claude-appen (frågeagent och quizbeställningar) är avstängda. Facebook-agenten kör
  fortfarande lokalt, eftersom den använder Chrome och deltagarnas bilder på datorn.

## Varje vecka

1. Onsdag kväll: agenten har redan laddat upp veckans frågor som utkast i alla tips. Läs sammanfattningen
   (svaret i molnkörningen, eller `veckor/<lördagens datum>/sammanfattning.md` efter `git pull`). Gick uppladdningen
   inte (t.ex. om rundan redan var godkänd) står felet där – ladda då upp `veckopaket.zip` själv under Admin → Frågor.
2. Tryck **Granska frågorna en i taget**. Frågorna visas som deltagaren ser dem, vuxen lapp 1–13 och sedan barn.
   - Ändra texterna direkt i frågan. **Godkänn** sparar och går till nästa fråga.
   - **Ta bort** lägger undan frågan och visar nästa reserv av samma sort (geo ersätts med geo, musik med musik osv.).
   - **Byt bild** söker bilder med fri licens på Wikimedia Commons. Klicka på den du vill ha.
   - **Kommentar till frågeagenten** (frivilligt): skriv varför du tar bort eller ändrar en fråga, eller vad du gillar.
     Kommentaren sparas när du trycker Godkänn eller Ta bort, och agenten läser den nästa vecka.
3. När alla 26 är godkända: **Godkänn rundan** i översikten.
4. Nästa onsdag hämtar agenten din granskning från sajten (med agentnyckeln, visas under Admin →
   Inställningar) och lär sig av vad du tog bort och ändrade. `granskning.xlsx` behövs inte längre.

## Quizbeställningar (varje dag)

Tipsens admins kan beställa frågor till sina quiz på sajten. Uppgiften **"Veckotipset – quizbeställningar"** körs
i molnet varje dag kl. 07.00, tar fram frågorna enligt `QUIZ.md` och skickar dem direkt till sajten (till quizet och till den
gemensamma quizbanken). Finns ingen beställning avslutas den direkt.

- **Du behöver inte göra något.** Frågorna granskas inte innan de går ut, så agenten faktakontrollerar dem själv.
  Admin kan ändra eller ta bort frågorna i sitt quiz, och du som huvudadmin kan ta bort dåliga frågor ur banken
  (Admin → Quiz → ett quiz → Hämta frågor ur quizbanken → **Ta bort ur banken**).
- **Efter en körning:** läs svaret i molnkörningen, eller `veckor/quiz-<nr>/sammanfattning.md` efter `git pull`. Där står vilka frågor som skickades, med rätt svar,
  och vad som hoppades över. Samma mapp har beställningen, frågorna (`nya.json`) och bilderna.
- **Om en körning avbröts:** kör uppgiften igen med "Run now". Agenten fortsätter där den slutade, och frågor som redan
  skickats skickas inte igen.
- **Kommandon** (körs från den här mappen):

  | Kommando | Vad |
  | --- | --- |
  | `python verktyg.py quizbestallningar` | Hämtar öppna beställningar |
  | `python verktyg.py quizliknande <nr> "<fråga>"` | Söker liknande frågor i loggen, banken och sajtens quizbank |
  | `python verktyg.py quizskicka <nr>` | Kontrollerar och skickar frågorna till sajten |
  | `python verktyg.py quizklar <nr> --meddelande "..."` | Avslutar beställningen (`--misslyckad` om inget gick) |

- Skickade quizfrågor loggas i `data/logg.jsonl` med status "quiz", så att veckoagenten inte tar samma fråga till tipset.

## Filer

| Fil | Vad |
| --- | --- |
| `AGENT.md` | Agentens instruktioner och regler – ändra här om något ska göras annorlunda |
| `QUIZ.md` | Instruktionerna för quizbeställningarna (gäller utöver AGENT.md) |
| `preferenser.md` | Vad agenten lärt sig om din smak. Rader som börjar med "Martin:" rör agenten aldrig |
| `kommuner/<kommun>.md` | Godkända källor per kommun. Agenten föreslår nya längst ner – flytta upp eller stryk |
| `data/bank.json` | Frågebanken (reserver och sparade frågor) |
| `data/logg.jsonl` | Alla använda, kastade och utgångna frågor – används mot upprepning |
| `veckor/<datum>/` | Veckans utkast, granskning, paket och sammanfattning |
| `veckor/quiz-<nr>/` | En quizbeställning: beställningen, frågorna, bilderna och sammanfattningen |
| `verktyg.py` | Hjälpskript (bygga och ladda upp paket, hämta bilder, kolla Spotify, läsa granskning, quizbeställningar) |
