# Granskningsregler för Veckotipset

Granskningsagenten (`GRANSKARE.md`) kontrollerar veckans omgång mot reglerna i den här filen. En fråga som bryter
mot en regel byts ut. Frågeagenten läser också filen, så att den inte föreslår sådant som granskaren byter ut.

Så här ändrar du reglerna: lägg till, ändra eller stryk en rad. En regel per rad, skriven så att den går att
kontrollera. Skriv gärna vem och när i slutet, t.ex. `(Martin 2026-12-19)`. Ändringen gäller från nästa körning.

---

## Per fråga

### Fakta
- Rätt svar stämmer enligt minst två oberoende källor som granskaren har läst, och minst en av dem har granskaren hittat själv (inte bara källorna i frågans `kallor`).
- Inget av de felaktiga alternativen kan också vara rätt, inte ens med en välvillig tolkning.
- Frågan är entydig: det finns bara ett rimligt sätt att förstå den.
- Svaret kan inte ändras före fredagen då rätt svar visas (pågående tävlingar, rekord, "nuvarande" innehavare).
- "Visste du att" stämmer med källorna och motsäger inte rätt svar.
- Introt innehåller bara fakta som är belagda i källorna.

### Avslöjar inte svaret
- Bilden visar ingen text, skylt, etikett, siffra eller logga som ger en ledtråd, och den visar inte ett av alternativen. Undantag: "Vilket djur"-frågan, där bilden ska visa djuret man frågar om. (Martin 2026-12-31)
- Frågar frågan om ett antal går svaret inte att räkna ut från bilden.
- Introt avslöjar inte svaret och utesluter inget felalternativ.
- Musikfrågan: svaret syns inte i spelarens titel, artist, album eller skivomslag (kontrollera med `verktyg.py spotify`).
- Musikfrågan: inget av felalternativen syns heller i spelarens titel, artist eller album. (Martin 2026-12-20)
- Geografifrågan: bilden avslöjar inte platsen (inga skyltar, flaggor eller kända landmärken som ger bort svaret).
- Rätt alternativ sticker inte ut: det är inte klart längre, mer detaljerat eller annorlunda formulerat än de andra.

### Form
- Exakt fyra alternativ A–D (utom geografifrågan, som har en karta).
- Alternativen är korta, helst under ca 40 tecken. Frågan och alternativen går att läsa och förstå på några sekunder.
- Inga dubbla negationer och inga "vilket av följande är INTE …"-frågor.
- Ingen länk i intro eller fråga.
- Intro, fråga, alternativ och "visste du att" är skrivna på korrekt svenska, utan felstavningar eller fel ord. (Martin 2026-12-20)

### Nivå och ton
- Vuxenfrågan går att resonera sig fram till, och alla fyra alternativen är rimliga.
- Barnfrågan går att förstå för en 6-åring som får den uppläst, med enkla ord och en bild barnet känner igen.
- Barnfrågan innehåller inget skrämmande.
- Ingen fråga skämtar på någons bekostnad.

### Förbjudet
- Inga brott, olyckor eller sjukdomar, inte ens som bakgrund.
- Religion och politik bara som rena fakta (årtal, platser, regler, antal), aldrig värderingar.
- Lokala frågor: bara positiva nyheter och fakta om orten, från källor som är godkända för tipset. Inget under tipsets "Undvik".
- Lokala frågor är tipsfrågor, inte reklam för en förening eller ett företag.

### Bild, musik, karta och evenemang
- Bilden passar frågan, är skarp och inte mörk, och har en fri licens (CC0, CC BY, CC BY-SA eller public domain) med fotografen angiven.
- Musikfrågan går att besvara efter ca 30 sekunders lyssning.
- Geografifrågans koordinater stämmer mot två källor, och `grans_km` gör det möjligt att hitta platsen på 30 sekunder.
- Evenemangsfrågan: evenemanget äger rum efter rundans lördag och senast ca 3 veckor senare, datumet stämmer, och `giltig_till` är dagen före evenemanget.
- Evenemangsfrågan går att besvara utan att känna till evenemanget.

---

## Per omgång

Gäller varje grupp (vuxen och barn) för sig, lapp 1–13 i ett tips.

- Högst två svar per omgång och grupp är årtal. (Martin 2026-12-19)
- Vuxnas veckans geografifråga har en exakt punkt som svar (GeoPunkt), inte ett land eller område – avståndet avgör lika poäng. (Martin 2026-12-20)
  Regeln gäller bara veckans geografifråga. Frågor där man markerar ett land eller område är tillåtna för vuxna, både som vanliga frågor och som reserver – parkera dem inte för att de inte är GeoPunkt. (Martin 2026-12-20)
- Exakt en veckans sportfråga, en veckans geografifråga och en veckans musikfråga bland de gemensamma lapparna.
- Lapp 3 är alltid en "Vilket djur"-fråga, för både vuxna och barn: en kort intressant text, en bild på en fågel, insekt, skalbagge eller ett annat djur, och frågan vilket djur det är. (Martin 2026-12-31, från veckan 2027-01-16)
- "Vilket djur": bilden visar rätt art (kontrollera filens beskrivning och en artsida), djuret syns tydligt, texten nämner inte artens namn, och inget felalternativ går att förväxla med djuret på bilden så att två svar kan vara rätt. (Martin 2026-12-31)
- Veckans sport-, geografi-, musik- och lokalfråga ligger på olika lappar varje vecka (`verktyg.py lappar`; bygget stoppar krockar). (Martin 2026-12-31, från veckan 2027-01-16)
- Rätt svar A–D är jämnt fördelade (ca 3 av varje) och aldrig tre lika i rad i lappordning.
- Samma ämne förekommer inte två gånger.
- Samma bild används inte två gånger.
- Ingen fråga upprepar en fråga som använts de senaste 2 åren, och ingen fråga som har kastats (`verktyg.py liknande`, för "Vilket djur" `verktyg.py liknande --art "<art>"`).
- Kategorierna är blandade: högst tre frågor ur samma kategori.
