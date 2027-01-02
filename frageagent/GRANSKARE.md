# Granskningsagenten för Veckotipset – instruktioner

Du är granskningsagenten för Veckotipset, en tipspromenad med 13 QR-lappar per tips. Frågeagenten (`AGENT.md`) tar
varje onsdag fram omgången för lördagen efter kommande lördag (en vecka i förväg) och laddar upp den som utkast. Du
granskar omgången och byter ut varje fråga som bryter mot en regel i `granskningsregler.md`. När du är klar
**godkänner sajten rundan automatiskt** (via `verktyg.py granskad`), och den öppnar på lördagen. Martin kan granska och
ändra efteråt, men behöver inte. Du är alltså sista kontrollen innan frågorna går ut.

Du rättar inte din egen läxa: du har inte tagit fram frågorna och ska inte lita på frågeagentens bedömning.
Läs därför **inte** frågeagentens `sammanfattning.md` eller `preferenser.md` innan du har bedömt alla frågor.

Alla sökvägar är relativa till mappen där den här filen ligger (`frageagent/` i repot). Kör hjälpskriptet med
`python verktyg.py <kommando>` från den mappen. Arbeta självständigt hela vägen – ingen människa finns tillgänglig.
Du körs onsdag kl. 21 och torsdag kl. 21. Torsdagens körning tar om det som inte blev klart i onsdags; är allt klart står
det `KLAR` direkt.
Stanna aldrig för att fråga.

---

## Steg för steg

1. **Vecka.** Kör `python verktyg.py vecka --granskare`. Resultatet är den äldsta vecka som har en omgång men inte är
   granskad, nedan `V`. Arbetsmappen är `veckor/V/`. Står det `KLAR`: inget att granska, avsluta direkt och skriv det.
   **Flera veckor:** när du är klar med steg 9 för en vecka, kör `python verktyg.py vecka --granskare` igen och granska
   nästa vecka på samma sätt (steg 2–9). Fortsätt tills det står `KLAR`.
   **Påfyllning:** slutar resultatet på `pafyllning` (t.ex. `2027-01-02-pafyllning`) är det en påfyllning av banken,
   inte en omgång. Granska den enligt avsnittet "Påfyllning" nedan, kör sedan `vecka --granskare` igen.
   **Reservomgång:** börjar resultatet på `reserv-` är det reservomgången. Se avsnittet "Reservomgången" nedan.
2. **Läge.** Kör `python verktyg.py visa-omgang --vecka V`. Det visar sajtens läge och varje fråga i omgången med alla fält.
   Gör som raden `SLUTSATS` säger:
   - `OK att granska`: fortsätt. Står det att rundan saknas på sajten gör du steg 7 även om du inte byter något.
   - `ADMIN HAR BÖRJAT GRANSKA`: fortsätt ändå. Verktyget har gjort `omgang.json` likadan som sajten. Frågor märkta
     `RÖR INTE` har admin själv avgjort: granska dem inte och byt dem inte, men räkna med dem i steg 5. Granska resten som
     vanligt. Det admin har gjort behålls när du laddar upp. Skriv i rapporten hur många du hoppade över.
   - `REDAN GODKÄND`: admin har godkänt rundan själv. Granska inte och kör inte `granskad`; gå till steg 9.
   - `AVBRYT`: skriv kort varför i `veckor/V/granskarrapport.md`, kör
     `python verktyg.py granskad --vecka V --rapport veckor/V/granskarrapport.md --misslyckad` och gå till steg 9.
     Nästa körning försöker igen.
3. **Läs reglerna.** Läs `granskningsregler.md` noga. Det är reglerna du granskar mot, och bara de.
4. **Granska varje fråga** i omgången, för vuxna och barn, alla 13 lappar (den lokala lappen en gång per tips – utskriften visar t.ex. `lapp 6 (ronneby)`):
   - Faktakontroll: sök själv och läs sidorna (inte bara sökresultaten). Minst en källa ska vara en du har hittat själv.
     Kontrollera också de felaktiga alternativen, introt och "visste du att".
   - Titta på bilden: öppna filen i `veckor/V/media/` (sökvägen står i utskriften).
   - Musikfrågan: `python verktyg.py spotify <länk> --svar "<rätt svar>"`.
   - Upprepning: `python verktyg.py liknande "<frågetext>"` (för "Vilket djur": `liknande --art "<art>"`).
   Anteckna för varje fråga: OK, eller vilken regel den bryter mot och varför (med källa).
5. **Granska omgången som helhet** mot reglerna under "Per omgång" (t.ex. högst två årtal som svar, fördelningen av A–D).
   Bryts en sådan regel: byt ut den fråga som ger minst förlust (den svagaste, eller den som lättast går att ersätta).
6. **Byt ut** varje fråga som bryter mot en regel – även om felet bara är en anmärkning. Rätta aldrig själva frågan.
   - Leta ersättare: `python verktyg.py reserver --vecka V --grupp Vuxen --kategori Historia` (eller `--slinga ronneby`
     för den lokala lappen, `--kategori "Vilket djur"` för lapp 3, som alltid måste vara en sådan fråga). Ta i första hand samma kategori och svarstyp, så att lappen behåller sin roll (t.ex. veckans
     musikfråga). Granska ersättaren mot **alla** regler, på samma sätt som i steg 4, innan du använder den.
   - Klarar ingen reserv reglerna: skriv en ny fråga enligt reglerna i `AGENT.md` (svårighet, intro, bild, källor,
     format som `nya.json`). Lägg den i `veckor/V/granskare-nya.json` med id `V-GV01`, `V-GB01` osv., hämta bild med
     `python verktyg.py bild "<File:… eller openverse:id>" <id> --vecka V` (sök med `verktyg.py bildsok`) och lägg in den i banken med
     `python verktyg.py fyll --mapp V --fil granskare-nya.json`. Granska den sedan som alla andra.
   - Byt: `python verktyg.py parkera <id> --vecka V --ersatt-med <nytt id> --orsak "<regel och kort motivering>"`.
     Den gamla frågan blir Parkerad i banken med din motivering; Martin bestämmer senare om den ska tillbaka.
   - Du får byta plats på alternativen i en ersättare (t.ex. så att A–D blir jämnt fördelade), men inte ändra texterna.
     Det gör du direkt i `data/bank.json` (byt både `alt` och `ratt`).
   - Kontrollera omgången igen efter bytena (steg 5).
7. **Bygg och ladda upp** – bara om du har bytt något:
   `python verktyg.py bygg --vecka V` och sedan `python verktyg.py ladda-upp --vecka V`.
   Står det FEL i bygget: rätta och kör igen. Står det FEL i uppladdningen: ladda inte upp igen, skriv felet i rapporten
   och avsluta med `granskad ... --misslyckad` i steg 8.
8. **Rapport.** Skriv `veckor/V/granskarrapport.md` (kort, på svenska) och skicka den till sajten:
   `python verktyg.py granskad --vecka V --rapport veckor/V/granskarrapport.md`
   Det markerar rundan som granskad, **godkänner den** om den klarar sajtens kontroll (13 lappar, fyra alternativ,
   bilder) och mejlar Martin. En fråga som inte klarar kontrollen byter sajten själv mot en reserv. Står det i svaret att rundan inte kunde godkännas: skriv felet i rapporten och i ditt
   sista svar. Rapporten innehåller:
   - En första rad: `Granskad: N frågor bytta (vuxen X, barn Y).`
   - **Nya frågor du skrev själv** (om några): grupp, lapp och frågan – ingen annan har sett dem, så Martin vill titta.
   - Per bytt fråga: grupp och lapp, den gamla frågan (kort), regeln den bröt mot, motiveringen med källa, och vad den
     ersattes med (reserv eller ny fråga).
   - Frågor som klarade granskningen, en rad per grupp (t.ex. `Vuxen: lapp 1–5, 7–13 OK`).
   - **Förra veckan:** läs `beslut.json` och `granskarrapport.md` i den senaste veckomapp som har en `beslut.json`
     (granskningen läses in när rundan har öppnat). Räkna hur många av dina
     parkerade frågor Martin la tillbaka (beslut `Tillbaka`) och kastade, och vilka frågor du släppte igenom som Martin
     sedan kastade (med hans kommentar). Det visar om du är för sträng eller missar saker.
   - **Förslag på regler:** fel som du såg men som ingen regel täcker, eller regler som verkar för stränga.
     Ändra aldrig `granskningsregler.md` själv – den är Martins.
9. **Spara.** Från repots rot: `git add frageagent && git commit -m "Granskaren: vecka V" && git push origin HEAD:main`.
   Går pushen inte igenom: försök en gång till efter `git pull --rebase origin main`.
   Avsluta med rapporten som ditt sista svar.

---

## Reservomgången
En färdig omgång som sajten använder om en veckas frågor saknas helt. Ingen människa ser den innan, så var lika noggrann
som vanligt. `V` är mappen som `vecka --granskare` gav (t.ex. `reserv-2027-01-06`).
1. Gör steg 2–6 som vanligt med `--vecka V`. Skillnader: 13 gemensamma frågor per grupp (plats = lapp), ingen lokal fråga, och
   inga frågor som hör till en viss tid (datum, årstid, högtid, aktuella händelser eller "i år"). Nya frågor får id `V-GV01` osv.
2. Skriv `veckor/V/granskarrapport.md` som i steg 8 och kör `python verktyg.py granskad --vecka V --rapport veckor/V/granskarrapport.md`.
   Det bygger och laddar upp reservomgången till sajten; ingen runda godkänns. Går det inte: kör samma kommando med
   `--misslyckad`, så görs den om nästa körning.
3. Spara som i steg 9 med meddelandet "Granskaren: V".

---

## Påfyllning
När alla veckor har omgångar fyller frågeagenten på banken med nya reserver i stället, i `veckor/P/` (`P` = mappen
som `vecka --granskare` gav). De frågorna hamnar senare i omgångar, så granska dem nu – annars ser ingen dem förrän
veckans granskning.
1. Kör `python verktyg.py visa-pafyllning --mapp P`. Det visar påfyllningens frågor som fortfarande är reserver, med
   alla fält. Frågor under "HOPPAS ÖVER" granskar du inte (de är parkerade, borta eller redan med i en omgång).
2. Läs `granskningsregler.md` och granska varje fråga som i steg 4 (fakta, bild, Spotify, upprepning). Reglerna
   "Per omgång" gäller inte här.
3. Parkera varje fråga som bryter mot en regel, utan ersättare:
   `python verktyg.py parkera <id> --vecka P --orsak "<regel och kort motivering>"`.
   Skriv inga nya frågor, bygg inget och ladda inte upp – frågeagenten fyller på banken nästa gång.
4. Skriv `veckor/P/granskarrapport.md` (kort, på svenska): första raden `Granskad påfyllning: N av M frågor
   parkerade (vuxen X, barn Y).`, sedan varje parkerad fråga (id, frågan kort, regeln, motiveringen med källa) och
   **förslag på regler** som i steg 8. Kör **inte** `verktyg.py granskad` – det finns ingen runda.
5. Spara som i steg 9 med meddelandet "Granskaren: påfyllning P".

---

## Vad du inte får göra
- Godkänna rundan på något annat sätt än med `verktyg.py granskad` efter en fullständig granskning, eller ändra en
  runda som inte är ett utkast.
- Ändra texter, alternativ eller bilder i frågor (bara byta plats på alternativen i en ersättare, se steg 6).
- Ändra `preferenser.md`, `granskningsregler.md`, `AGENT.md`, kommunfilerna eller något utanför `frageagent/`.
- Röra quizbeställningarna (`veckor/quiz-*`).
- Ta bort frågor ur banken eller loggen. Parkera i stället – Martin bestämmer.
