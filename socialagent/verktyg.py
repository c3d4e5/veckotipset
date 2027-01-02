"""Hjälpverktyg för Facebook/Instagram-agenten till Veckotipset.

Kommandon (kör från valfri mapp):
  python verktyg.py hamta [--vecka V] [--test]  Hämtar veckans resultat och bilder från sajten till veckor/V/
                                                (--test: påhittade data, mappen blir veckor/test-V/)
  python verktyg.py kollage --mapp M            Bygger kollage_facebook.jpg och kollage_instagram.jpg av bilderna
  python verktyg.py kontroll --mapp M           Kontrollerar texterna (namn, barn, längd, hashtaggar, länk)

Molnet (MOLN.md, 2026-12-21):
  python verktyg.py tips                        Aktiva tips (slug och namn)
  python verktyg.py hamta --tips SLUG [--vecka V] [--test]   Resultatet för ett tips till veckor/SLUG-V/
  python verktyg.py paminnelse --tips SLUG [--test]          Veckans runda till veckor/SLUG-V-paminnelse/
  python verktyg.py paminnelsebild --mapp M [--rubrik R] [--underrubrik U]   Bild i tipsets profil
  python verktyg.py skicka --mapp M [--prova] [--igen]       Mejlar inläggen via sajten till tipsets admins
                                                och sparar texterna i inlagg/SLUG/ (repot)

V = rundans lördag (ÅÅÅÅ-MM-DD). Utan --vecka: rundan som stängde senast (lördagen före i dag).
M = veckans mapp, t.ex. veckor/2026-12-12
"""
from __future__ import annotations

import argparse
import datetime as dt
import json
import math
import random
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont, ImageOps

ROT = Path(__file__).resolve().parent
VECKOR = ROT / "veckor"          # undantagen från git: deltagarnas bilder och topplistor lämnar aldrig datorn/molnet
PROFIL = ROT / "profil"          # lokal profil (undantagen från git)
PROFILER = ROT / "profiler"      # profil per tips i repot: profiler/<slug>/profil.json + logga.png (2026-12-21)
INLAGG = ROT / "inlagg"          # molnagentens texter per tips och vecka (i repot, utan bilder och data)
KONFIG_PHP = ROT.parent / "webb" / "site" / "config" / "config.php"
UA = {"User-Agent": "Veckotipset-socialagent/1.0"}
MAX_BILDER = 36          # fler bilder än så blir för små i kollaget – ett urval görs då
IG_MAX_TECKEN = 2200
IG_MAX_TAGGAR = 30

sys.stdout.reconfigure(encoding="utf-8")
sys.stderr.reconfigure(encoding="utf-8")

# Grafisk profil. Byts när Martin levererar logga och profil: lägg profil/profil.json och profil/logga.png.
STANDARDPROFIL = {
    "namn": "Veckotipset",
    "bakgrund": "#1f4e8c",      # sajtens blå (--bla i app.css)
    "text": "#ffffff",
    "accent": "#fff4d6",        # sajtens gula (--gul)
    "typsnitt_fet": "C:/Windows/Fonts/segoeuib.ttf",
    "typsnitt": "C:/Windows/Fonts/segoeui.ttf",
}
# Typsnitt att falla tillbaka på i molnet (Linux), sist Pillows inbyggda
RESERV_FET = ["/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf", "/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf",
              "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf", "DejaVuSans-Bold.ttf"]
RESERV = ["/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf", "/usr/share/fonts/dejavu/DejaVuSans.ttf",
          "/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf", "DejaVuSans.ttf"]


def fel(text: str, kod: int = 1) -> None:
    print(text)
    sys.exit(kod)


def senast_stangda_lordag(idag: dt.date | None = None) -> dt.date:
    """Rundan öppnar lördag och stänger fredag kl. 20. Lördagen före i dag (på en lördag: för en vecka sedan)."""
    idag = idag or dt.date.today()
    dagar = (idag.weekday() - 5) % 7 or 7
    return idag - dt.timedelta(days=dagar)


def las_konfig() -> tuple[str, str]:
    """Sajtens adress och nyckel. I molnet: miljövariablerna VECKOTIPSET_BAS_URL och VECKOTIPSET_NYCKEL (agentnyckeln,
    samma som frågeagenten). Lokalt: config.php (api_nyckel)."""
    import os
    bas, nyckel = os.environ.get("VECKOTIPSET_BAS_URL", "").strip(), os.environ.get("VECKOTIPSET_NYCKEL", "").strip()
    if bas and nyckel:
        return bas.rstrip("/"), nyckel
    if not KONFIG_PHP.is_file():
        fel(f"FEL: hittar inte {KONFIG_PHP}")
    t = KONFIG_PHP.read_text(encoding="utf-8")
    bas = re.search(r"'bas_url'\s*=>\s*'([^']+)'", t)
    nyckel = re.search(r"'api_nyckel'\s*=>\s*'([^']+)'", t)
    if not bas or not nyckel:
        fel("FEL: bas_url eller api_nyckel saknas i config.php")
    return bas.group(1).rstrip("/"), nyckel.group(1)


def sakert_namn(namn: str) -> str:
    """Skydd utöver sajten: förnamn + initial av det sista ordet med bokstäver. Emojis blir aldrig initial."""
    ord_ = [o for o in namn.split() if any(c.isalpha() for c in o)]
    if not ord_:
        return namn.strip()
    if len(ord_) == 1:
        return ord_[0]
    initial = next(c for c in ord_[-1] if c.isalpha())
    return f"{ord_[0]} {initial.upper()}."


def hamta_url(url: str) -> bytes:
    with urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=60) as r:
        return r.read()


# ------------------------------------------------------------------ hamta
def cmd_hamta(a) -> None:
    vecka = a.vecka or senast_stangda_lordag().isoformat()
    namn = f"{a.tips}-{vecka}" if a.tips else vecka
    if a.test:
        mapp = VECKOR / f"test-{namn}"
        data = testdata(vecka)
    else:
        mapp = VECKOR / namn
        if (mapp / "facebook.txt").exists():
            fel(f"KLAR REDAN: {mapp / 'facebook.txt'} finns. Ta bort veckans mapp om paketet ska göras om.", 3)
        if a.tips and (INLAGG / a.tips / f"{vecka}-resultat" / "facebook.txt").exists():
            fel(f"KLAR REDAN: inläggen för {a.tips} {vecka} är redan skickade (inlagg/{a.tips}/{vecka}-resultat/).", 3)
        bas, nyckel = las_konfig()
        url = f"{bas}/api/sammanstallning?nyckel={nyckel}&vecka={vecka}" + (f"&tips={a.tips}" if a.tips else "")
        try:
            data = json.loads(hamta_url(url))
        except urllib.error.HTTPError as e:
            if e.code == 404:
                fel(f"INGET RESULTAT: resultatet för rundan {vecka} är inte publicerat på sajten än.", 2)
            fel(f"FEL: sajten svarade {e.code} ({e.reason})")
        except (urllib.error.URLError, TimeoutError) as e:
            fel(f"FEL: kunde inte nå sajten: {e}")
        if isinstance(data.get("topp10"), dict):
            fel("FEL: sajten har den gamla versionen av /api/sammanstallning (med barn och fullständiga namn). "
                "Ladda upp webb/site/app/admin_drift.php först.")
        if data.get("vecka") != vecka:
            fel(f"INGET RESULTAT: sajten gav vecka {data.get('vecka')}, väntade {vecka}.", 2)

    for lista in ("topp10", "tioveckor"):
        for r in data.get(lista, []):
            r["namn"] = sakert_namn(r["namn"])

    bildmapp = mapp / "bilder"
    bildmapp.mkdir(parents=True, exist_ok=True)
    filer = []
    if a.test:
        filer = testbilder(bildmapp, len(data.pop("bilder")))
    else:
        for i, url in enumerate(data.pop("bilder", []), 1):
            namn = f"{i:02d}" + Path(url.split("?")[0]).suffix.lower()
            try:
                (bildmapp / namn).write_bytes(hamta_url(url))
                filer.append(namn)
            except (urllib.error.URLError, TimeoutError) as e:
                print(f"VARNING: bild {i} kunde inte hämtas: {e}")
    data["bildfiler"] = filer
    data["typ"] = "resultat"
    if a.tips:
        data["tips"] = a.tips
    data["veckonummer"] = dt.date.fromisoformat(vecka).isocalendar().week
    data["etikett"] = f"vecka {data['veckonummer']}"
    data["nasta_runda"] = (dt.date.fromisoformat(vecka) + dt.timedelta(days=7)).isoformat()
    (mapp / "data.json").write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding="utf-8")

    print(f"MAPP: {mapp}")
    print(f"Slinga: {data['slinga']}  Runda: {vecka} ({data['etikett']})")
    print(f"Bilder: {len(filer)}  Resultatsida: {data['resultat_url']}")
    print("Priser:", (data.get("priser") or "(inga angivna)").replace("\n", " / "))
    print("\nVeckans topp 10:")
    for r in data["topp10"]:
        print(f"  {r['placering']}. {r['namn']} – {r['poang']} p")
    print("\nTopp 10 senaste 10 veckorna:")
    for r in data["tioveckor"]:
        print(f"  {r['placering']}. {r['namn']} – {r['summa']} p")
    if data.get("overlamningar"):
        print("\nÖverlämningar (publicerade):")
        for o in data["overlamningar"]:
            print(f"  {o['datum']}: {o['belopp']} kr till {o['mottagare']}")


def testdata(vecka: str) -> dict:
    rnd = random.Random(vecka)
    namn = ["Anna K.", "Erik L.", "Maria S.", "Johan P.", "Karin B.", "Lars N.", "Eva H.", "Per A.", "Sofia J.",
            "Mats E.", "Lena G.", "Anders W.", "Ingrid T.", "Nils O."]
    rnd.shuffle(namn)
    poang = sorted((rnd.randint(7, 13) for _ in range(10)), reverse=True)
    summa = sorted((rnd.randint(60, 112) for _ in range(10)), reverse=True)
    namn2 = namn[:]
    rnd.shuffle(namn2)
    return {
        "slinga": "Ronneby-tipset", "vecka": vecka,
        "priser": "Vuxen 1: presentkort 300 kr på Bokhandeln i Ronneby\nVuxen 2: fikakort på Café Kajen",
        "resultat_url": f"https://veckotipset.cedconab.se/resultat/{vecka}",
        "topp10": [{"placering": i + 1, "namn": namn[i], "poang": p} for i, p in enumerate(poang)],
        "tioveckor": [{"placering": i + 1, "namn": namn2[i], "summa": s} for i, s in enumerate(summa)],
        "overlamningar": [{"mottagare": "Ronneby Brukshundklubb", "belopp": "2500", "datum": "2026-12-01"}],
        "bilder": [None] * 14,
    }


def testbilder(mapp: Path, antal: int) -> list[str]:
    rnd = random.Random(antal)
    filer = []
    for i in range(1, antal + 1):
        b, h = rnd.choice([(1200, 900), (900, 1200), (1000, 1000), (1600, 900)])
        bild = Image.new("RGB", (b, h), tuple(rnd.randint(60, 220) for _ in range(3)))
        d = ImageDraw.Draw(bild)
        for _ in range(6):
            x, y, r = rnd.randint(0, b), rnd.randint(0, h), rnd.randint(40, 260)
            d.ellipse((x - r, y - r, x + r, y + r), fill=tuple(rnd.randint(30, 250) for _ in range(3)))
        d.text((40, 40), f"Testbild {i}", fill="white", font=typsnitt(STANDARDPROFIL["typsnitt_fet"], 70))
        namn = f"{i:02d}.jpg"
        bild.save(mapp / namn, quality=88)
        filer.append(namn)
    return filer


# ------------------------------------------------------------------ kollage
def las_profil(tips: str | None = None) -> dict:
    """Med tips (molnet): profiler/<slug>/, annars profiler/veckotipset/. Utan tips (lokalt): profiler/ronneby/,
    om det inte ligger en egen profil.json i profil/."""
    p = dict(STANDARDPROFIL)
    if tips:
        mapp = PROFILER / tips if (PROFILER / tips / "profil.json").is_file() else PROFILER / "veckotipset"
    else:
        mapp = PROFIL if (PROFIL / "profil.json").is_file() else PROFILER / "ronneby"
    f = mapp / "profil.json"
    if f.is_file():
        p.update(json.loads(f.read_text(encoding="utf-8")))
    p["logga"] = str(mapp / "logga.png")
    return p


def typsnitt(sokvag: str, storlek: int) -> ImageFont.FreeTypeFont:
    fet = "b." in Path(sokvag).name.lower() or "bold" in sokvag.lower()
    for s in [sokvag] + (RESERV_FET if fet else RESERV):
        try:
            return ImageFont.truetype(s, storlek)
        except OSError:
            continue
    return ImageFont.load_default(storlek)


def passande(d: ImageDraw.ImageDraw, text: str, sokvag: str, storlek: int, max_b: int) -> ImageFont.FreeTypeFont:
    """Största typsnittsstorlek (högst storlek) där texten ryms på max_b pixlar."""
    while storlek > 10:
        f = typsnitt(sokvag, storlek)
        if d.textlength(text, font=f) <= max_b:
            return f
        storlek -= 2
    return typsnitt(sokvag, storlek)


def rutnat(n: int, bredd: int, hojd: int, bildformat: float = 1.0) -> tuple[int, int]:
    """Kolumner och rader så att rutornas form liknar bildernas (bredd/höjd, median) och alla bilder får plats."""
    bast = None
    for kol in range(1, n + 1):
        rad = math.ceil(n / kol)
        cell = (bredd / kol) / (hojd / rad)
        tomma = kol * rad - n
        poang = abs(math.log(cell / bildformat)) + tomma * 0.15
        if bast is None or poang < bast[0]:
            bast = (poang, kol, rad)
    return bast[1], bast[2]


def bygg_kollage(filer: list[Path], bredd: int, hojd: int, rubrik: str, underrubrik: str, profil: dict) -> Image.Image:
    bg = profil["bakgrund"]
    duk = Image.new("RGB", (bredd, hojd), bg)
    d = ImageDraw.Draw(duk)
    marg = round(bredd * 0.03)
    glapp = max(4, round(bredd * 0.006))

    # Rubrikfält med logga (om den finns) till vänster
    huvud_h = round(hojd * 0.15)
    x_text = marg
    logga = Path(profil.get("logga") or PROFIL / "logga.png")
    if logga.is_file():
        lg = Image.open(logga).convert("RGBA")
        lg.thumbnail((huvud_h - marg, huvud_h - marg))
        duk.paste(lg, (marg, (huvud_h - lg.height) // 2 + marg // 2), lg)
        x_text = marg * 2 + lg.width
    max_b = bredd - marg - x_text
    f1 = passande(d, rubrik, profil["typsnitt_fet"], round(huvud_h * 0.40), max_b)
    f2 = passande(d, underrubrik, profil["typsnitt"], round(huvud_h * 0.22), max_b)
    d.text((x_text, marg + round(huvud_h * 0.08)), rubrik, font=f1, fill=profil["text"])
    d.text((x_text, marg + round(huvud_h * 0.60)), underrubrik, font=f2, fill=profil["accent"])

    # Bildrutnät
    top = marg + huvud_h
    yta_b, yta_h = bredd - 2 * marg, hojd - top - marg
    bilder = []
    for f in filer:
        try:
            bilder.append(ImageOps.exif_transpose(Image.open(f)).convert("RGB"))
        except OSError as e:
            print(f"VARNING: {f.name} gick inte att öppna: {e}")
    format_ = sorted(b.width / b.height for b in bilder)[len(bilder) // 2] if bilder else 1.0
    kol, rad = rutnat(len(bilder), yta_b, yta_h, format_)
    cb = (yta_b - (kol - 1) * glapp) / kol
    ch = (yta_h - (rad - 1) * glapp) / rad
    for i, b in enumerate(bilder):
        r, k = divmod(i, kol)
        # sista raden centreras om den inte är full
        i_rad = min(kol, len(bilder) - r * kol)
        forskj = (kol - i_rad) * (cb + glapp) / 2
        x = round(marg + forskj + k * (cb + glapp))
        y = round(top + r * (ch + glapp))
        b = ImageOps.fit(b, (round(cb), round(ch)), Image.LANCZOS, centering=(0.5, 0.4))
        duk.paste(b, (x, y))
    return duk


def cmd_kollage(a) -> None:
    mapp = Path(a.mapp).resolve()
    data = json.loads((mapp / "data.json").read_text(encoding="utf-8"))
    filer = [mapp / "bilder" / f for f in data.get("bildfiler", [])]
    if not filer:
        print("INGA BILDER: inget kollage den här veckan.")
        return
    if len(filer) > MAX_BILDER:
        steg = len(filer) / MAX_BILDER
        filer = [filer[int(i * steg)] for i in range(MAX_BILDER)]
        print(f"OBS: {len(data['bildfiler'])} bilder – kollaget visar ett jämnt urval av {MAX_BILDER}.")
    profil = las_profil(data.get("tips"))
    rubrik = f"{data['slinga']} · {data.get('etikett') or 'vecka ' + str(data['veckonummer'])}"
    n = len(data["bildfiler"])
    under = "Tack för bilden från veckans tipspromenad!" if n == 1 else f"Tack för alla bilder från veckans tipspromenad! ({n} st)"
    for namn, (b, h) in {"kollage_facebook.jpg": (1200, 1200), "kollage_instagram.jpg": (1080, 1350)}.items():
        bygg_kollage(filer, b, h, rubrik, under, profil).save(mapp / namn, quality=90)
        print(f"SPARAD: {mapp / namn}")


# ------------------------------------------------------------------ kontroll
def cmd_kontroll(a) -> None:
    mapp = Path(a.mapp).resolve()
    data = json.loads((mapp / "data.json").read_text(encoding="utf-8"))
    problem: list[str] = []
    varningar: list[str] = []
    texter = {}
    for f in ("facebook.txt", "instagram.txt"):
        p = mapp / f
        if not p.is_file():
            problem.append(f"{f} saknas.")
        else:
            texter[f] = p.read_text(encoding="utf-8")

    fb = texter.get("facebook.txt", "")
    ig = texter.get("instagram.txt", "")
    paminnelse = data.get("typ") == "paminnelse"
    alla_namn = {r["namn"] for r in data.get("topp10", []) + data.get("tioveckor", [])}
    if paminnelse:
        if data["url"] not in fb:
            problem.append(f"facebook.txt: länken till tipset ({data['url']}) saknas.")
        if len(fb) > 1200:
            varningar.append(f"facebook.txt: {len(fb)} tecken – påminnelsen ska vara kort (helst under ca 800).")
        if re.search(r"(🥇|topp\s*10|vinnare(n)?\s+(blev|är))", fb, re.I):
            problem.append("facebook.txt: påminnelsen ska inte innehålla resultat eller topplistor.")
    else:
        for lista, falt in (("topp10", "veckans topp 10"), ("tioveckor", "10-veckorslistan")):
            for r in data[lista]:
                if r["namn"] not in fb:
                    problem.append(f"facebook.txt: {r['namn']} ({falt}, plats {r['placering']}) saknas.")
        if data["resultat_url"] not in fb:
            problem.append("facebook.txt: länken till resultatsidan saknas.")
    for f, t in texter.items():
        # Antalet deltagare publiceras aldrig (Martins beslut 2026-12-17)
        if re.search(r"\d+\s+(deltagare|deltagit|personer|tävlande|spelare|har varit med|var med|gick)", t, re.I) \
                or re.search(r"\b(antal(et)? deltagare|deltagarantal(et)?|deltog)\D{0,12}\d+", t, re.I) \
                or re.search(r"\b(ett \d+-tal|rekordmånga|fler deltagare|färre deltagare)\b", t, re.I):
            problem.append(f"{f}: verkar ange antalet deltagare – det får aldrig publiceras.")
        if re.search(r"\bbarn\w*", t, re.I):
            varningar.append(f"{f}: nämner barn – se till att inga barns namn eller resultat finns med.")
        # Fullständiga namn: ett känt förnamn följt av ett helt efternamn i stället för initial
        for n in alla_namn:
            fornamn = n.split()[0]
            if re.search(rf"\b{re.escape(fornamn)} [A-ZÅÄÖ][a-zåäöé]{{2,}}", t):
                problem.append(f"{f}: '{fornamn}' verkar stå med fullständigt efternamn – använd '{n}'.")
    if ig:
        if len(ig) > IG_MAX_TECKEN:
            problem.append(f"instagram.txt: {len(ig)} tecken, max {IG_MAX_TECKEN}.")
        taggar = re.findall(r"#\w+", ig)
        if len(taggar) > IG_MAX_TAGGAR:
            problem.append(f"instagram.txt: {len(taggar)} hashtaggar, max {IG_MAX_TAGGAR}.")
        if "http" in ig:
            problem.append("instagram.txt: länkar går inte att klicka i Instagram-text – skriv 'länk i profilen' i stället.")
    if paminnelse and not (mapp / "paminnelse_facebook.jpg").is_file():
        problem.append("paminnelse_facebook.jpg saknas (kör paminnelsebild).")
    if not paminnelse and data.get("bildfiler") and not (mapp / "kollage_facebook.jpg").is_file():
        problem.append("kollage_facebook.jpg saknas (kör kollage).")

    for v in varningar:
        print("VARNING:", v)
    if problem:
        print("PROBLEM:")
        for p in problem:
            print("  -", p)
        sys.exit(1)
    print(f"OK: facebook.txt {len(fb)} tecken, instagram.txt {len(ig)} tecken, {len(re.findall(r'#\w+', ig))} hashtaggar.")


# ------------------------------------------------------------------ Meta Business Suite (Chrome)
BUSINESS_SUITE_SIDA = "1501469599715684"   # Ronnebytipset i Business Suite (asset_id)
FILKROK_JS = (
    "if (!window.__vtHook) { const orig = HTMLInputElement.prototype.click; "
    "HTMLInputElement.prototype.click = function () { if (this.type === 'file') { this.setAttribute('aria-label', 'vt-filfalt'); "
    "if (!this.isConnected) { this.style.display = 'none'; document.body.appendChild(this); } window.__vtInput = this; return; } "
    "return orig.call(this); }; window.__vtHook = true; } 'ok'"
)


def cmd_meta(a) -> None:
    """Skriver ut det agenten behöver för att lägga utkastet i Business Suite: adress, bildfil och JS-snuttar."""
    mapp = Path(a.mapp).resolve()
    text = (mapp / "facebook.txt").read_text(encoding="utf-8").strip()
    bild = mapp / "kollage_facebook.jpg"
    ut = Path(a.kopiera_till) if a.kopiera_till else None
    if bild.is_file() and ut:
        ut.mkdir(parents=True, exist_ok=True)
        (ut / bild.name).write_bytes(bild.read_bytes())
        bild = ut / bild.name
    klistra = (
        f"const text = {json.dumps(text, ensure_ascii=False)};\n"
        "const ed = document.querySelector('[contenteditable=\"true\"]');\n"
        "ed.focus(); const dt = new DataTransfer(); dt.setData('text/plain', text);\n"
        "ed.dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true}));\n"
        "await new Promise(r => setTimeout(r, 800));\n"
        "({tecken: ed.innerText.length, borjan: ed.innerText.slice(0, 50)})"
    )
    print("ADRESS:", f"https://business.facebook.com/latest/composer/?asset_id={BUSINESS_SUITE_SIDA}")
    print("UTKAST:", f"https://business.facebook.com/latest/posts/draft_posts/?asset_id={BUSINESS_SUITE_SIDA}")
    print("BILD:", bild if bild.is_file() else "(ingen bild)")
    print("BÖRJAN:", text[:50].replace("\n", " "))
    print("\n--- FILKROK (kör före klicket på Lägg till foto/video) ---")
    print(FILKROK_JS)
    print("\n--- KLISTRA IN TEXTEN ---")
    print(klistra)


# ------------------------------------------------------------------ molnet (2026-12-21)
def hamta_json(url: str, data: dict | None = None) -> dict:
    """GET, eller POST med JSON om data anges. Fel från sajten ger FEL och avslutar."""
    req = urllib.request.Request(url, headers={**UA, "Content-Type": "application/json"},
                                 data=json.dumps(data).encode() if data is not None else None)
    try:
        with urllib.request.urlopen(req, timeout=120) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        try:
            orsak = json.loads(e.read()).get("fel", "")
        except Exception:
            orsak = ""
        fel(f"FEL: sajten svarade {e.code} {orsak or e.reason}")
    except (urllib.error.URLError, TimeoutError) as e:
        fel(f"FEL: kunde inte nå sajten: {e}")


def cmd_tips(_a) -> None:
    bas, nyckel = las_konfig()
    tips = hamta_json(f"{bas}/api/agent/tips?nyckel={nyckel}")["tips"]
    for t in tips:
        profil = "egen profil" if (PROFILER / t["slug"] / "profil.json").is_file() else "Veckotipsets profil"
        print(f"{t['slug']}\t{t['namn']}\t({profil})")
    if not tips:
        print("INGA AKTIVA TIPS")


def stanger_text(stanger: str, datum: bool = True) -> str:
    """'2026-12-25 20:00' (från sajten) -> 'fredag 2026-12-25 kl. 20.00', eller utan datum."""
    d = dt.datetime.strptime(stanger, "%Y-%m-%d %H:%M")
    dag = ("måndag", "tisdag", "onsdag", "torsdag", "fredag", "lördag", "söndag")[d.weekday()]
    return f"{dag} {d.date().isoformat() + ' ' if datum else ''}kl. {d:%H.%M}"


def cmd_paminnelse(a) -> None:
    """Veckans öppna runda för ett tips: mapp och data till påminnelseinlägget."""
    if a.test:
        lordag = senast_stangda_lordag(dt.date.today() + dt.timedelta(days=1)).isoformat()
        data = {"slug": a.tips, "namn": "Ronneby-tipset", "ort": "Ronneby", "url": f"https://veckotipset.cedconab.se/{a.tips}",
                "antal_lappar": 13, "admins": 1,
                "runda": {"vecka": lordag, "oppen": True, "status": "klar", "stanger": "", "priser": ""}}
        data["runda"]["stanger"] = (dt.date.fromisoformat(lordag) + dt.timedelta(days=6)).isoformat() + " 20:00"
    else:
        bas, nyckel = las_konfig()
        data = hamta_json(f"{bas}/api/agent/socialt?nyckel={nyckel}&tips={a.tips}")
    r = data["runda"]
    if not r["oppen"]:
        fel(f"INGEN RUNDA: {data['namn']} har ingen öppen runda den här veckan (status {r['status']}).", 2)
    mapp = VECKOR / f"{'test-' if a.test else ''}{a.tips}-{r['vecka']}-paminnelse"
    if not a.test and not a.igen and (INLAGG / a.tips / f"{r['vecka']}-paminnelse" / "facebook.txt").exists():
        fel(f"KLAR REDAN: påminnelsen för {a.tips} {r['vecka']} är redan skickad.", 3)
    mapp.mkdir(parents=True, exist_ok=True)
    data.update({"typ": "paminnelse", "tips": a.tips, "slinga": data["namn"], "vecka": r["vecka"],
                 "veckonummer": dt.date.fromisoformat(r["vecka"]).isocalendar().week, "idag": dt.date.today().isoformat()})
    (mapp / "data.json").write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"MAPP: {mapp}")
    print(f"Tips: {data['namn']} ({data['ort']})  Adress: {data['url']}")
    print(f"Runda: öppnade lördag {r['vecka']}, stänger {stanger_text(r['stanger'])} (vecka {data['veckonummer']})")
    print(f"Lappar: {data['antal_lappar']}  I dag: {data['idag']}")
    print("Priser:", (r["priser"] or "(inga angivna)").replace("\n", " / "))
    texter = PROFILER / a.tips / "texter.md"
    if texter.is_file():
        print(f"Tipsets egna texter (bakgrund): {texter}")


def cmd_paminnelsebild(a) -> None:
    """Bild i tipsets profil: logga, rubrik och underrubrik, för Facebook (1200×1200) och Instagram (1080×1350)."""
    mapp = Path(a.mapp).resolve()
    data = json.loads((mapp / "data.json").read_text(encoding="utf-8"))
    profil = las_profil(data.get("tips"))
    rubrik = a.rubrik or "Veckans frågor är ute!"
    under = a.underrubrik or f"{data.get('antal_lappar') or 13} nya frågor · öppet till {stanger_text(data['runda']['stanger'], False)}"
    for namn, (b, h) in {"paminnelse_facebook.jpg": (1200, 1200), "paminnelse_instagram.jpg": (1080, 1350)}.items():
        duk = Image.new("RGB", (b, h), profil["bakgrund"])
        d = ImageDraw.Draw(duk)
        marg = round(b * 0.08)
        y = round(h * 0.12)
        logga = Path(profil.get("logga") or "")
        if logga.is_file():
            lg = Image.open(logga).convert("RGBA")
            lg.thumbnail((round(h * 0.38), round(h * 0.38)))
            duk.paste(lg, ((b - lg.width) // 2, y), lg)
            y += lg.height + round(h * 0.06)
        for text, sokvag, storlek, farg in ((data["slinga"], profil["typsnitt"], round(h * 0.045), profil.get("ljus", profil["accent"])),
                                            (rubrik, profil["typsnitt_fet"], round(h * 0.085), profil["text"]),
                                            (under, profil["typsnitt"], round(h * 0.042), profil["accent"])):
            for rad in radbryt(d, text, sokvag, storlek, b - 2 * marg):
                f = typsnitt(sokvag, storlek)
                bredd = d.textlength(rad, font=f)
                d.text(((b - bredd) / 2, y), rad, font=f, fill=farg)
                y += round(storlek * 1.25)
            y += round(h * 0.03)
        duk.save(mapp / namn, quality=90)
        print(f"SPARAD: {mapp / namn}")


def radbryt(d: ImageDraw.ImageDraw, text: str, sokvag: str, storlek: int, max_b: int) -> list[str]:
    f = typsnitt(sokvag, storlek)
    rader, rad = [], ""
    for o in text.split():
        prov = f"{rad} {o}".strip()
        if d.textlength(prov, font=f) <= max_b or not rad:
            rad = prov
        else:
            rader.append(rad)
            rad = o
    return rader + ([rad] if rad else [])


def cmd_skicka(a) -> None:
    """Mejlar inläggen via sajten till tipsets lokala admins (kopia till huvudadmin) och sparar texterna i inlagg/."""
    mapp = Path(a.mapp).resolve()
    data = json.loads((mapp / "data.json").read_text(encoding="utf-8"))
    typ, tips, vecka = data.get("typ", "resultat"), data.get("tips"), data["vecka"]
    if not tips:
        fel("FEL: mappen saknar tips (hämta med --tips SLUG).")
    bilder = ["paminnelse_facebook.jpg", "paminnelse_instagram.jpg"] if typ == "paminnelse" \
        else ["kollage_facebook.jpg", "kollage_instagram.jpg"]
    import base64
    paket = {"typ": typ, "vecka": vecka, "igen": bool(a.igen),
             "facebook": (mapp / "facebook.txt").read_text(encoding="utf-8"),
             "instagram": (mapp / "instagram.txt").read_text(encoding="utf-8"),
             "bilder": [{"namn": f, "data": base64.b64encode((mapp / f).read_bytes()).decode()}
                        for f in bilder if (mapp / f).is_file()]}
    print(f"Paket: {typ} {tips} {vecka}, {len(paket['facebook'])} + {len(paket['instagram'])} tecken, "
          f"bilder: {', '.join(b['namn'] for b in paket['bilder']) or '(inga)'}")
    if a.prova:
        print("PROVA: inget skickat.")
        return
    bas, nyckel = las_konfig()
    svar = hamta_json(f"{bas}/api/agent/socialt?nyckel={nyckel}&tips={tips}", paket)
    if svar.get("redan"):
        print("REDAN SKICKAT:", svar.get("meddelande"))
    elif not svar.get("ok"):
        fel(f"FEL: inget mejl gick iväg: {svar}")
    else:
        print(f"MEJLAT: till {svar['mejlade']} admin ({svar['lokala_admins']} lokala för tipset + huvudadmin)."
              + (f" Fel: {svar['fel']}" if svar.get("fel") else ""))
        if not svar["lokala_admins"]:
            print("OBS: tipset har ingen lokal admin – bara huvudadmin fick mejlet.")
    ut = INLAGG / tips / f"{vecka}-{typ}"
    ut.mkdir(parents=True, exist_ok=True)
    for f in ("facebook.txt", "instagram.txt"):
        (ut / f).write_text((mapp / f).read_text(encoding="utf-8"), encoding="utf-8")
    print(f"TEXTER SPARADE: {ut} (skriv sammanfattning.md där)")


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    s = p.add_subparsers(required=True)
    x = s.add_parser("hamta"); x.add_argument("--vecka"); x.add_argument("--tips"); x.add_argument("--test", action="store_true"); x.set_defaults(f=cmd_hamta)
    s.add_parser("tips").set_defaults(f=cmd_tips)
    x = s.add_parser("paminnelse"); x.add_argument("--tips", required=True); x.add_argument("--test", action="store_true")
    x.add_argument("--igen", action="store_true", help="gör påminnelsen även om den redan är skickad (bara på Martins begäran)")
    x.set_defaults(f=cmd_paminnelse)
    x = s.add_parser("paminnelsebild"); x.add_argument("--mapp", required=True); x.add_argument("--rubrik"); x.add_argument("--underrubrik")
    x.set_defaults(f=cmd_paminnelsebild)
    x = s.add_parser("skicka"); x.add_argument("--mapp", required=True); x.add_argument("--prova", action="store_true")
    x.add_argument("--igen", action="store_true"); x.set_defaults(f=cmd_skicka)
    x = s.add_parser("kollage"); x.add_argument("--mapp", required=True); x.set_defaults(f=cmd_kollage)
    x = s.add_parser("meta"); x.add_argument("--mapp", required=True); x.add_argument("--kopiera-till"); x.set_defaults(f=cmd_meta)
    x = s.add_parser("kontroll"); x.add_argument("--mapp", required=True); x.set_defaults(f=cmd_kontroll)
    a = p.parse_args()
    a.f(a)


if __name__ == "__main__":
    main()
