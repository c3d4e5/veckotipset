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

## Granskningsagenten (onsdag kl. 21, sedan 2026-12-19)

En egen agent, **"Veckotipset – granskningsagent"** i molnet, granskar frågeagentens omgång innan du gör det.
Den följer `GRANSKARE.md` och granskar mot reglerna i **`granskningsregler.md`**.

- **Reglerna är dina:** lägg till, ändra eller stryk en rad i `granskningsregler.md` (och `git push`). Ändringen gäller
  från nästa körning. Frågeagenten läser samma fil, så att den undviker det som granskaren byter ut.
- Granskaren faktakontrollerar varje fråga själv (minst en egen källa), tittar på bilderna och kontrollerar omgången som
  helhet (t.ex. högst två årtal som svar). Den läser inte frågeagentens sammanfattning förrän den har bedömt frågorna.
- **Varje fråga som bryter mot en regel byts ut** mot en reserv som klarar reglerna. Finns ingen sådan skriver granskaren
  en ny fråga. Den utbytta frågan blir **Parkerad** med granskarens motivering.
- Därefter laddar den upp det nya paketet, skickar sin rapport till sajten och mejlar dig (via Brevo). Först då går
  rundan att godkänna. Rapporten sparas också i `veckor/<datum>/granskarrapport.md`, och bytena i `granskare.json`.
- Har du redan börjat granska på sajten när granskaren startar rör den ingenting och meddelar att den hoppade över veckan.
- Granskaren godkänner aldrig rundan, ändrar aldrig texterna i en fråga och rör inte quizbeställningarna.
- Varje vecka jämför den med dina beslut förra veckan (hur många parkerade du la tillbaka eller kastade, och vilka frågor
  den släppte igenom som du kastade) och föreslår nya regler i rapporten.

## Varje vecka

1. Onsdag kväll: frågeagenten (kl. 18) har laddat upp veckans frågor som utkast och granskningsagenten (kl. 21) har
   granskat dem. Du får ett mejl när granskningen är klar. Läs granskarens rapport överst i granskningens översikt, och
   gärna frågeagentens sammanfattning (svaret i molnkörningen, eller `veckor/<lördagens datum>/sammanfattning.md` efter
   `git pull`). Gick uppladdningen inte står felet där – ladda då upp `veckopaket.zip` själv under Admin → Frågor.
2. Tryck **Granska frågorna en i taget**. Frågorna visas som deltagaren ser dem, vuxen lapp 1–13 och sedan barn.
   - Ändra texterna direkt i frågan. **Godkänn** sparar och går till nästa fråga.
   - **Ta bort** lägger undan frågan och visar nästa reserv av samma sort (geo ersätts med geo, musik med musik osv.).
   - **Byt bild** söker bilder med fri licens på Wikimedia Commons. Klicka på den du vill ha.
   - **Kommentar till frågeagenten** (frivilligt): skriv varför du tar bort eller ändrar en fråga, eller vad du gillar.
     Kommentaren sparas när du trycker Godkänn eller Ta bort, och agenten läser den nästa vecka.
3. **Parkerade av granskningsagenten** (i översikten): de frågor granskaren bytte ut, med motivering. Välj
   **Tillbaka till banken** (frågeagenten kan använda frågan en annan vecka) eller **Kasta**. Lämnar du dem orörda följer
   de med nästa vecka igen.
4. När alla 26 är godkända: **Godkänn rundan** i översikten. Knappen är spärrad tills granskningsagenten är klar.
   Blev den inte klar (t.ex. om frågeagenten var sen) kan du välja **Godkänn utan granskning**.
5. Nästa onsdag hämtar agenten din granskning från sajten (med agentnyckeln, visas under Admin →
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
| `GRANSKARE.md` | Granskningsagentens instruktioner |
| `granskningsregler.md` | Reglerna som granskningsagenten byter ut frågor efter – lägg till och stryk här |
| `preferenser.md` | Vad agenten lärt sig om din smak. Rader som börjar med "Martin:" rör agenten aldrig |
| `kommuner/<kommun>.md` | Godkända källor per kommun. Agenten föreslår nya längst ner – flytta upp eller stryk |
| `data/bank.json` | Frågebanken (reserver och sparade frågor) |
| `data/logg.jsonl` | Alla använda, kastade och utgångna frågor – används mot upprepning |
| `veckor/<datum>/` | Veckans utkast, granskning, paket och sammanfattning |
| `veckor/quiz-<nr>/` | En quizbeställning: beställningen, frågorna, bilderna och sammanfattningen |
| `verktyg.py` | Hjälpskript (bygga och ladda upp paket, hämta bilder, kolla Spotify, läsa granskning, quizbeställningar) |
