"""Hjälpverktyg för Facebook/Instagram-agenten till Veckotipset.

Kommandon (kör från valfri mapp):
  python verktyg.py hamta [--vecka V] [--test]  Hämtar veckans resultat och bilder från sajten till veckor/V/
                                                (--test: påhittade data, mappen blir veckor/test-V/)
  python verktyg.py kollage --mapp M            Bygger kollage_facebook.jpg och kollage_instagram.jpg av bilderna
  python verktyg.py kontroll --mapp M           Kontrollerar texterna (namn, barn, längd, hashtaggar, länk)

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
VECKOR = ROT / "veckor"
PROFIL = ROT / "profil"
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


def fel(text: str, kod: int = 1) -> None:
    print(text)
    sys.exit(kod)


def senast_stangda_lordag(idag: dt.date | None = None) -> dt.date:
    """Rundan öppnar lördag och stänger torsdag; resultatet kommer på fredag. Lördagen före i dag."""
    idag = idag or dt.date.today()
    dagar = (idag.weekday() - 5) % 7 or 7
    return idag - dt.timedelta(days=dagar)


def las_konfig() -> tuple[str, str]:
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
    if a.test:
        mapp = VECKOR / f"test-{vecka}"
        data = testdata(vecka)
    else:
        mapp = VECKOR / vecka
        if (mapp / "facebook.txt").exists():
            fel(f"KLAR REDAN: {mapp / 'facebook.txt'} finns. Ta bort veckans mapp om paketet ska göras om.", 3)
        bas, nyckel = las_konfig()
        url = f"{bas}/api/sammanstallning?nyckel={nyckel}&vecka={vecka}"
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
def las_profil() -> dict:
    p = dict(STANDARDPROFIL)
    f = PROFIL / "profil.json"
    if f.is_file():
        p.update(json.loads(f.read_text(encoding="utf-8")))
    return p


def typsnitt(sokvag: str, storlek: int) -> ImageFont.FreeTypeFont:
    try:
        return ImageFont.truetype(sokvag, storlek)
    except OSError:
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
    logga = PROFIL / "logga.png"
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
    profil = las_profil()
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
    alla_namn = {r["namn"] for r in data["topp10"] + data["tioveckor"]}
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
    if data.get("bildfiler") and not (mapp / "kollage_facebook.jpg").is_file():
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


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    s = p.add_subparsers(required=True)
    x = s.add_parser("hamta"); x.add_argument("--vecka"); x.add_argument("--test", action="store_true"); x.set_defaults(f=cmd_hamta)
    x = s.add_parser("kollage"); x.add_argument("--mapp", required=True); x.set_defaults(f=cmd_kollage)
    x = s.add_parser("meta"); x.add_argument("--mapp", required=True); x.add_argument("--kopiera-till"); x.set_defaults(f=cmd_meta)
    x = s.add_parser("kontroll"); x.add_argument("--mapp", required=True); x.set_defaults(f=cmd_kontroll)
    a = p.parse_args()
    a.f(a)


if __name__ == "__main__":
    main()
