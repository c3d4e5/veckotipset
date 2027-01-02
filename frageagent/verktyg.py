"""Hjälpverktyg för frågeagenten till Veckotipset.

Sajtens adress och nyckel: miljövariablerna VECKOTIPSET_BAS_URL och VECKOTIPSET_NYCKEL (molnet), annars data/sajt.json.

Kommandon (kör från valfri mapp):
  python verktyg.py vecka [--granskare]        Nästa vecka att göra (eller granska), äldst först, eller KLAR.
                                               Agenterna ligger en vecka före rundan som öppnar närmast
  python verktyg.py tips                       Visar sajtens aktiva tips (orter som ska ha en lokal fråga) och kommunfilerna
  python verktyg.py granskning                 Läser in obehandlade granskningar -> uppdaterar bank och logg
                                               (hämtas från sajten om nyckeln finns, annars granskning.xlsx)
  python verktyg.py status [--vecka V]         Rensar utgångna frågor och visar vad banken innehåller
  python verktyg.py bildsok "<sökord>" [--kategori "Category:X"] [--kalla alla|commons|openverse]
                                               Söker bilder med fri licens på Wikimedia Commons och Openverse
  python verktyg.py bild <Commons-fil | openverse:ID> <ut-namn> --vecka V
                                               Hämtar fri bild (Commons eller Openverse), förminskar, skriver licens
  python verktyg.py spotify <spotify-länk> [--svar TEXT ...]
                                               Visar vad spelaren avslöjar och varnar om svaret syns
  python verktyg.py lappar --vecka V           Vilken fråga som ska ligga på vilken lapp (lapp 3, lokal, sport, geografi, musik)
  python verktyg.py liknande "<frågetext>"     Söker liknande frågor i logg och bank (--art "<art>": har djuret varit med?)
  python verktyg.py bygg --vecka V             Slår ihop nya.json + omgang.json med banken, kontrollerar
                                               reglerna och bygger fragor.xlsx, granskning.xlsx och veckopaket.zip
  python verktyg.py ladda-upp --vecka V        Laddar upp veckopaket.zip till sajten som utkast i alla tips
  python verktyg.py fyll --mapp M [--fil F] [--prova]
                                               Lägger veckor/M/nya.json (eller F) i banken som reserver

Granskningsagenten (GRANSKARE.md, onsdag kväll):
  python verktyg.py visa-omgang --vecka V      Sajtens läge och varje fråga i omgången med alla fält
  python verktyg.py reserver --vecka V --grupp G [--kategori K] [--slinga S]
                                               Reserver i banken som kan ersätta en fråga
  python verktyg.py parkera ID --vecka V --orsak "..." [--ersatt-med NYTT_ID]
                                               Parkerar frågan (väntar på Martins beslut) och byter den i omgang.json
  python verktyg.py granskad --vecka V --rapport FIL [--misslyckad]
                                               Skickar rapporten och markerar rundan som granskad på sajten

Quizbeställningar (QUIZ.md, körs varje dag):
  python verktyg.py quizbestallningar          Hämtar öppna beställningar från sajten -> veckor/quiz-<N>/bestallning.json
  python verktyg.py quizliknande N "<fråga>"   Söker liknande frågor i logg, bank och sajtens quizbank
  python verktyg.py quizskicka N               Kontrollerar veckor/quiz-<N>/nya.json och skickar frågorna med bilder till sajten
  python verktyg.py quizklar N --meddelande "..." [--misslyckad]
                                               Avslutar beställningen på sajten
"""
from __future__ import annotations

import argparse
import datetime as dt
import difflib
import html
import io
import json
import random
import re
import sys
import time
import zipfile
from collections import Counter
from pathlib import Path

ROT = Path(__file__).resolve().parent
DATA = ROT / "data"
VECKOR = ROT / "veckor"
BANK = DATA / "bank.json"
SAJT = DATA / "sajt.json"   # {"bas_url": "...", "nyckel": "..."} – nyckeln visas under Inställningar i admin
LOGG = DATA / "logg.jsonl"
UA = {"User-Agent": "Veckotipset-frageagent/1.0 (tipspromenad; python-requests)"}

GRUPPER = ("Vuxen", "Barn")
SVARSTYPER = {"Flerval", "Bildval", "Musik", "GeoPunkt", "GeoOmråde"}
GAMLA_TYPER = {"1X2", "JaNej"}          # användes före 2026-12-15 – sådana frågor måste skrivas om till fyra alternativ
ALT4 = ("A", "B", "C", "D")             # alla vanliga frågor har exakt fyra alternativ
VECKANS = ("Sport", "Geografi", "Musik", "Lokal")
GEMENSAMMA = 12           # tolv lappar är gemensamma för alla tips; en lapp är tipsets lokala fråga (2026-12-17)
LAPPAR = 13
# Från och med den här veckan (Martin 2026-12-31): lapp 3 är alltid en "Vilket djur"-fråga, och sport-, geografi-, musik-
# och lokalfrågan ligger på nya lappar varje vecka. Lokalfrågans lapp bestäms av sajten (lokal_lapp() i veckopaket.php).
NYA_LAPPAR_FRAN = "2027-01-16"
DJURLAPP = 3
DJURKAT = "Vilket djur"
FLYTTAR = ("Sport", "Geografi", "Musik")
VECKOR_ISAR = 2           # samma sorts fråga får inte ligga på samma lapp som någon av de två veckorna före
BANK_MAL = 100            # frågor redo i banken per grupp (Martin 2026-12-17)
MIN_PER_KATEGORI = 5      # minst så många per kategori nedan (lokala: per slinga)
NYA_PER_KORNING = 40      # högst så många nya per grupp och körning medan banken byggs upp
# Kategorier som alltid ska ha minst MIN_PER_KATEGORI frågor redo. Årstid och Evenemang är tidsbundna och räknas inte.
KATEGORIER = {
    "Vuxen": ["Sport", "Geografi", "Musik", "Lokal", DJURKAT, "Historia", "Natur", "Djur", "Vetenskap", "Film", "Mat",
              "Teknik", "Litteratur", "Språk"],
    "Barn": ["Sport", "Geografi", "Musik", "Lokal", DJURKAT, "Historia", "Natur", "Djur", "Film", "Mat", "Kroppen",
             "Rymden", "Språk"],
}
MAX_BILD = 500 * 1024
PARKERAD = "Parkerad"     # utbytt av granskningsagenten, väntar på Martins beslut (2026-12-19)

sys.stdout.reconfigure(encoding="utf-8")
sys.stderr.reconfigure(encoding="utf-8")


# ---------------------------------------------------------------- hjälp
FORSPRANG = 1   # agenterna ligger alltid så många veckor före rundan som öppnar närmast (Martin 2026-12-19)


def kommande_lordag(idag: dt.date | None = None) -> dt.date:
    """Närmaste lördag som inte har öppnat än (rundan öppnar lördag 00.00 – på en lördag är det nästa vecka)."""
    idag = idag or dt.date.today()
    return idag + dt.timedelta(days=(5 - idag.weekday()) % 7 or 7)


def agentveckor() -> list[str]:
    """Veckorna agenterna arbetar med: närmaste lördag som inte har öppnat och FORSPRANG veckor till."""
    forsta = kommande_lordag()
    return [(forsta + dt.timedelta(days=7 * i)).isoformat() for i in range(FORSPRANG + 1)]


def ar_reserv(mapp: str) -> bool:
    """Mappen gäller en reservomgång (reserv-ÅÅÅÅ-MM-DD), inte en vecka."""
    return mapp.startswith("reserv-")


def reservmappar() -> list[Path]:
    """Reservomgångar som inte har använts på sajten än, äldst först (normalt högst en)."""
    return sorted(m for m in VECKOR.glob("reserv-*") if (m / "omgang.json").exists() and not (m / "anvand.txt").exists())


def granskad_klart(mapp: Path) -> bool:
    """Granskaren är klar med mappen. Ett misslyckat försök görs om nästa dag (misslyckad.txt har försökets datum)."""
    miss = mapp / "misslyckad.txt"
    if miss.exists():
        return miss.read_text(encoding="utf-8").strip() == dt.date.today().isoformat()
    return (mapp / "granskarrapport.md").exists()


def lasta_ids(utom: str | None = None) -> set[str]:
    """Frågor i omgångar som är byggda men inte har öppnat (och därmed inte lästs in som använda), och i reservomgången.
    De får inte användas i en annan veckas omgång eller skickas med som reserver."""
    ids = set()
    for v in agentveckor() + [m.name for m in reservmappar()]:
        fil = VECKOR / v / "omgang.json"
        if v != utom and fil.exists():
            ids |= {qid for _, _, qid in omgangens_lappar(json.loads(fil.read_text(encoding="utf-8")), v if ar_reserv(v) else "")}
    return ids


def las_bank() -> list[dict]:
    if not BANK.exists():
        return []
    return json.loads(BANK.read_text(encoding="utf-8"))


def spara_bank(bank: list[dict]) -> None:
    DATA.mkdir(parents=True, exist_ok=True)
    BANK.write_text(json.dumps(bank, ensure_ascii=False, indent=2), encoding="utf-8")


def las_logg() -> list[dict]:
    if not LOGG.exists():
        return []
    return [json.loads(r) for r in LOGG.read_text(encoding="utf-8").splitlines() if r.strip()]


def logga(post: dict) -> None:
    DATA.mkdir(parents=True, exist_ok=True)
    with LOGG.open("a", encoding="utf-8") as f:
        f.write(json.dumps(post, ensure_ascii=False) + "\n")


def norm(t: str) -> str:
    return re.sub(r"[^a-z0-9åäöéü ]", "", (t or "").lower()).strip()


def alt_text(q: dict, nyckel: str) -> str:
    alt = q.get("alt") or {}
    return str(alt.get(nyckel, "")) if isinstance(alt, dict) else ""


def ratt_text(q: dict) -> str:
    return alt_text(q, str(q.get("ratt", ""))) or str(q.get("ratt", ""))


def redo(q: dict) -> bool:
    """Frågan räknas som redo i banken (parkerade frågor väntar på Martins beslut)."""
    return q.get("status") != PARKERAD


# ---------------------------------------------------------------- vecka
def cmd_vecka(a) -> None:
    """Nästa vecka att arbeta med, äldst först, eller KLAR. Frågeagenten: veckor utan omgång. Granskaren (--granskare):
    veckor med omgång som inte är granskade (ett misslyckat försök görs om nästa dag). Bara veckor som inte har öppnat,
    högst FORSPRANG veckor framåt. Därefter reservomgången (reserv-<datum>)."""
    if not a.granskare:
        synka_reserv()
    for v in agentveckor():
        mapp = VECKOR / v
        if a.granskare:
            if (mapp / "omgang.json").exists() and not granskad_klart(mapp):
                print(v)
                return
        elif not (mapp / "omgang.json").exists():
            print(v)
            return
    if not a.granskare and not reservmappar():
        print(f"reserv-{dt.date.today().isoformat()}")
        return
    for mapp in reservmappar() if a.granskare else []:
        if not granskad_klart(mapp):
            print(mapp.name)
            return
    if a.granskare:   # alla veckor granskade: granska påfyllningar av banken som ingen har granskat
        for mapp in pafyllningsmappar():
            if not (mapp / "granskarrapport.md").exists():
                print(mapp.name)
                return
    print(f"KLAR (alla veckor till och med {agentveckor()[-1]} är "
          + ("granskade, liksom alla påfyllningar" if a.granskare else "gjorda") + ")")


def synka_reserv() -> None:
    """Har sajten använt reservomgången? Då är frågorna förbrukade: bort ur banken, och en ny behöver göras."""
    if not reservmappar() or sajt_tips() is None or not _RESERV.get("anvand"):
        return
    mapp = VECKOR / str(_RESERV.get("namn"))
    if mapp not in reservmappar():
        return
    bank = {q["id"]: q for q in las_bank()}
    for _, _, qid in omgangens_lappar(las_omgang(mapp.name), mapp.name):
        q = bank.pop(qid, None)
        if q:
            logga({"id": qid, "vecka": _RESERV["anvand"], "grupp": q["grupp"], "kategori": q.get("kategori"), "svarstyp": q.get("svarstyp"),
                   "fraga": q.get("fraga"), "ratt": ratt_text(q), "status": "använd", "datum": dt.date.today().isoformat()})
    spara_bank(list(bank.values()))
    (mapp / "anvand.txt").write_text(str(_RESERV["anvand"]), encoding="utf-8")
    print(f"OBS: reservomgången {mapp.name} användes till rundan {_RESERV['anvand']}. Frågorna är borttagna ur banken.")


def pafyllningsmappar() -> list[Path]:
    """Frågeagentens påfyllningar av banken (veckor/<V>-pafyllning[-N]/ med nya.json), äldst först."""
    return sorted((m for m in VECKOR.glob("*pafyllning*") if m.is_dir() and (m / "nya.json").exists()),
                  key=lambda m: ((m / "nya.json").stat().st_mtime, m.name))


def cmd_visa_pafyllning(a) -> None:
    """Frågorna i en påfyllning som fortfarande är reserver i banken, med alla fält (för granskaren)."""
    mapp = VECKOR / a.mapp
    fil = mapp / "nya.json"
    if not fil.exists():
        sys.exit(f"FEL: {fil} saknas")
    bank = {q["id"]: q for q in las_bank()}
    lasta = lasta_ids()
    hoppa = []
    for g in GRUPPER:
        print(f"\n===== {g} =====")
        for n in json.loads(fil.read_text(encoding="utf-8")):
            if n.get("grupp") != g:
                continue
            q = bank.get(n["id"])
            if not q or not redo(q) or n["id"] in lasta:
                hoppa.append(f"{n['id']} ({'finns inte längre i banken' if not q else 'parkerad' if not redo(q) else 'ingår i en omgång som redan granskas'})")
                continue
            print(f"\n--- {n['id']} ({q.get('kategori')}{', ' + q['slinga'] if q.get('slinga') else ''}) ---")
            print(fraga_text(q, mapp))
    if hoppa:
        print("\nHOPPAS ÖVER (granska inte): " + "; ".join(hoppa))


# ---------------------------------------------------------------- sajten
def sajt_konfig() -> dict | None:
    """Sajtens adress och agentnyckel: miljövariablerna VECKOTIPSET_BAS_URL och VECKOTIPSET_NYCKEL (molnet),
    annars data/sajt.json (lokalt). None om inget av dem finns."""
    import os
    bas, nyckel = os.environ.get("VECKOTIPSET_BAS_URL", "").strip(), os.environ.get("VECKOTIPSET_NYCKEL", "").strip()
    if bas and nyckel:
        return {"bas_url": bas, "nyckel": nyckel}
    if SAJT.exists():
        return json.loads(SAJT.read_text(encoding="utf-8"))
    return None


# ---------------------------------------------------------------- granskning
def hamta_sajtgranskning(vecka: str) -> dict | None:
    """Martins granskning på sajten (/admin/granska) för en vecka, eller None om sajten inte är inställd/nåbar."""
    k = sajt_konfig()
    if k is None:
        return None
    import requests
    try:
        r = requests.get(k["bas_url"].rstrip("/") + "/api/agent/granskning", headers=UA, timeout=30,
                         params={"vecka": vecka, "nyckel": k["nyckel"]})
    except requests.RequestException as e:
        print(f"VARNING: kunde inte nå sajten för vecka {vecka}: {e}")
        return None
    if r.status_code != 200:
        print(f"VARNING: sajten svarade {r.status_code} för vecka {vecka}: {r.text[:200]}")
        return None
    j = r.json()
    return j if j.get("finns") and j.get("fragor") else None


def nya_alternativ(alt: dict, sajt: dict) -> dict | None:
    """Alternativen med ändringarna som gjorts på sajten, i bankens ordning. Granskaren kan ha bytt ordning på alternativen
    efter att reserven laddades upp, så att samma text ligger på olika bokstäver – ordningen får då inte skrivas över,
    för rätt svar (bokstaven) följer inte med från sajten. None = går inte att avgöra vad som hör ihop."""
    b, s = {k: str(v) for k, v in alt.items()}, {k: str(v) for k, v in sajt.items() if k in alt}
    borta = [k for k, v in b.items() if v not in s.values()]
    nya = [k for k, v in s.items() if v not in b.values()]
    if not nya:
        return b
    if all(b[k] == s.get(k) for k in b if k not in borta):       # samma ordning: byt bokstav för bokstav
        return {**b, **s}
    return {**b, borta[0]: s[nya[0]]} if len(nya) == len(borta) == 1 else None


def sajt_beslut(mapp: Path, j: dict, bank: dict) -> list[dict]:
    """Granskningen från sajten: kastade frågor kastas, valda frågor är använda, övriga blir reserver.
    Ändrade texter och bytta bilder sparas i banken (bilden hämtas till veckans media/)."""
    import requests
    beslut_lista = []
    for s in j["fragor"]:
        q = bank.get(s.get("id"))
        if not q:
            continue
        andrat = []
        # Orörda frågor på sajten kan vara äldre än banken – läs bara in texter och bilder som admin har ändrat (2026-12-31)
        andrad = bool(s.get("andrad"))
        for falt, namn in () if not andrad else (("intro", "Intro"), ("fraga", "Fråga"), ("visste_du_att", "Visste du att")):
            if (s.get(falt) or "") != (q.get(falt) or ""):
                q[falt] = s.get(falt) or ""; andrat.append(namn)
        if andrad and isinstance(q.get("alt"), dict) and isinstance(s.get("alt"), dict) and q.get("svarstyp") in ("Flerval", "Musik"):
            nya = nya_alternativ(q["alt"], s["alt"])
            if nya is None:
                print(f"VARNING: {q['id']}: alternativen är ändrade på sajten men har också bytt ordning – kontrollera och rätta "
                      f"i data/bank.json. Sajten: {s['alt']}. Banken: {q['alt']}, rätt {q.get('ratt')}")
            else:
                for k, v in nya.items():
                    if v != str(q["alt"][k]):
                        q["alt"][k] = v; andrat.append(f"Alt {k}")
        if andrad and (s.get("bild") or "") != (q.get("bild") or ""):
            if not s.get("bild"):
                q["bild"], q["bildlicens"] = "", ""
                andrat.append("Bild borttagen")
            else:
                media = mapp / "media"; media.mkdir(parents=True, exist_ok=True)
                svar = requests.get(s["bild_url"], headers=UA, timeout=60)
                if svar.status_code == 200 and svar.headers.get("content-type", "").startswith("image/"):
                    (media / s["bild"]).write_bytes(svar.content)
                    q["bild"], q["bildlicens"] = s["bild"], s.get("bildlicens", "")
                    andrat.append("Bild bytt")
                else:
                    print(f"VARNING: kunde inte hämta den nya bilden till {q['id']} ({svar.status_code})")
        var_parkerad = q.get("status") == PARKERAD
        if s.get("granskning") == "kastad":
            beslut = "Kasta"
        elif s.get("granskning") == "parkerad":
            beslut = PARKERAD           # utbytt av granskningsagenten, Martin har inte bestämt sig än
        elif s.get("vald"):
            beslut = "Använd"
        else:
            beslut = "Tillbaka" if var_parkerad else "Reserv"   # Tillbaka: Martin la tillbaka en parkerad fråga
        kommentar = (s.get("kommentar") or "").strip()   # Martins kommentar vid granskningen på sajten
        post = {"id": q["id"], "vecka": mapp.name, "grupp": q["grupp"], "kategori": q.get("kategori"),
                "svarstyp": q.get("svarstyp"), "fraga": q.get("fraga"), "ratt": ratt_text(q),
                "foreslagen": q.get("status") == "Förslag", "beslut": beslut, "kommentar": kommentar, "redigerat": andrat}
        if q.get("granskare"):
            post["granskare"] = q["granskare"]
        if beslut == PARKERAD:
            q["status"] = PARKERAD
            if s.get("granskare"):
                q["granskare"] = s["granskare"]
            post["granskare"] = q.get("granskare", "")
        elif beslut == "Använd":
            logga({**post, "status": "använd", "datum": dt.date.today().isoformat()})
            del bank[q["id"]]
        elif beslut == "Kasta":
            logga({**post, "status": "kastad", "datum": dt.date.today().isoformat()})
            del bank[q["id"]]
        else:
            q["status"] = "Reserv"
            if kommentar:
                q.setdefault("kommentarer", []).append(kommentar)
        beslut_lista.append(post)
    return beslut_lista


def cmd_granskning(_a) -> None:
    from openpyxl import load_workbook

    bank = {q["id"]: q for q in las_bank()}
    aktuell = kommande_lordag().isoformat()
    resultat = []
    for mapp in sorted(VECKOR.glob("*")):
        fil = mapp / "granskning.xlsx"
        if (mapp.name >= aktuell or not mapp.is_dir() or (mapp / ".behandlad").exists()
                or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", mapp.name)):   # bara veckomappar, inte påfyllning/quiz
            continue
        # Granskningen görs på sajten sedan 2026-12-17; granskning.xlsx används bara om sajten inte har veckan
        j = hamta_sajtgranskning(mapp.name)
        if j:
            beslut_lista = sajt_beslut(mapp, j, bank)
            (mapp / "beslut.json").write_text(json.dumps(beslut_lista, ensure_ascii=False, indent=2), encoding="utf-8")
            (mapp / ".behandlad").write_text(dt.datetime.now().isoformat() + " (sajten)", encoding="utf-8")
            resultat.append({"vecka": mapp.name, "beslut": beslut_lista})
            continue
        if not fil.exists():
            continue
        ws = load_workbook(fil).active
        rubriker = [c.value for c in ws[1]]
        beslut_lista = []
        for rad in ws.iter_rows(min_row=2, values_only=True):
            r = dict(zip(rubriker, rad))
            qid = r.get("Id")
            if not qid or qid not in bank:
                continue
            q = bank[qid]
            # redigeringar i arket
            andrat = []
            for kol, falt in (("Fråga", "fraga"), ("Intro", "intro"), ("Rätt svar", "ratt"), ("Visste du att", "visste_du_att")):
                if r.get(kol) is not None and str(r[kol]) != str(q.get(falt, "")):
                    q[falt] = str(r[kol]); andrat.append(kol)
            for k in ("1", "X", "2", "A", "B", "C", "D", "E", "F"):
                kol = f"Alt {k}"
                if kol in r and r[kol] is not None and isinstance(q.get("alt"), dict) and str(r[kol]) != alt_text(q, k):
                    q["alt"][k] = str(r[kol]); andrat.append(kol)
            beslut = (r.get("Beslut") or "").strip()
            kommentar = (r.get("Kommentar") or "").strip()
            post = {"id": qid, "vecka": mapp.name, "grupp": q["grupp"], "kategori": q.get("kategori"),
                    "svarstyp": q.get("svarstyp"), "fraga": q.get("fraga"), "ratt": ratt_text(q),
                    "foreslagen": q.get("status") == "Förslag", "beslut": beslut or "(inget)",
                    "kommentar": kommentar, "redigerat": andrat}
            if beslut == "Använd":
                logga({**post, "status": "använd", "datum": dt.date.today().isoformat()})
                del bank[qid]
            elif beslut == "Kasta":
                logga({**post, "status": "kastad", "datum": dt.date.today().isoformat()})
                del bank[qid]
            else:
                q["status"] = "Sparad" if beslut == "Spara" else "Reserv"
                if kommentar:
                    q.setdefault("kommentarer", []).append(kommentar)
            beslut_lista.append(post)
        (mapp / "beslut.json").write_text(json.dumps(beslut_lista, ensure_ascii=False, indent=2), encoding="utf-8")
        (mapp / ".behandlad").write_text(dt.datetime.now().isoformat(), encoding="utf-8")
        resultat.append({"vecka": mapp.name, "beslut": beslut_lista})
    spara_bank(list(bank.values()))
    if not resultat:
        print("Inga obehandlade granskningar.")
        return
    for v in resultat:
        c = Counter(b["beslut"] for b in v["beslut"])
        print(f"== Vecka {v['vecka']}: " + ", ".join(f"{k}: {n}" for k, n in c.items()))
        for b in v["beslut"]:
            if b["beslut"] in ("Kasta", "Spara", PARKERAD, "Tillbaka") or b["kommentar"] or b["redigerat"] or (b["foreslagen"] and b["beslut"] != "Använd"):
                print(json.dumps(b, ensure_ascii=False))


# ---------------------------------------------------------------- lappordningen (Martin 2026-12-31)
_LOKALA_LAPPAR: dict[str, int] = {}
_RESERV: dict = {}         # sajtens reservomgång: {namn, tid, anvand}


def lokal_lapp(vecka: str) -> int:
    """Lappen med tipsens lokala fråga den veckan. Sajten bestämmer (samma lapp i alla tips)."""
    if ar_reserv(vecka):
        return 0              # reservomgången har 13 gemensamma frågor, så att den passar alla tips och veckor
    if vecka < NYA_LAPPAR_FRAN:
        return LAPPAR
    sajt_tips()
    if vecka not in _LOKALA_LAPPAR:
        sys.exit(f"FEL: sajten anger ingen lokal lapp för {vecka}. Antingen går sajten inte att nå eller så är den inte "
                 "uppdaterad (webb/site/app/veckopaket.php från 2026-12-31). Utan den hamnar frågorna på fel lappar – försök igen, "
                 "och skriv i sammanfattningen om det inte går.")
    return _LOKALA_LAPPAR[vecka]


def gemensamma_lappar(vecka: str) -> list[int]:
    """Lappnumren för de tolv gemensamma frågorna, i samma ordning som i omgang.json."""
    lokal = lokal_lapp(vecka)
    return [n for n in range(1, LAPPAR + 1) if n != lokal]


def tidigare_lappar(vecka: str, grupp: str) -> dict[str, dict[int, str]]:
    """{kategori: {lapp: vecka}} för veckans sport-, geografi- och musikfråga de VECKOR_ISAR veckorna före."""
    ut: dict[str, dict[int, str]] = {k: {} for k in FLYTTAR}
    alla = {q["id"]: q for q in las_bank()}
    for fil in VECKOR.glob("*/*nya*.json"):          # använda frågor finns inte kvar i banken
        for q in json.loads(fil.read_text(encoding="utf-8-sig")):
            if q.get("id"):
                alla.setdefault(q["id"], q)
    for i in range(1, VECKOR_ISAR + 1):
        v = (dt.date.fromisoformat(vecka) - dt.timedelta(days=7 * i)).isoformat()
        fil = VECKOR / v / "omgang.json"
        if not fil.exists():
            continue
        ids = json.loads(fil.read_text(encoding="utf-8")).get(grupp, [])[:GEMENSAMMA]
        for lapp, qid in zip(gemensamma_lappar(v), ids):
            q = alla.get(qid) or {}
            if q.get("veckans") and q.get("kategori") in ut:
                ut[q["kategori"]][lapp] = v
    return ut


def lappforslag(vecka: str, grupp: str) -> dict[str, int]:
    """Förslag på lapp för veckans sport-, geografi- och musikfråga. Samma förslag varje gång för samma vecka."""
    slump = random.Random(f"{vecka}/{grupp}")
    tidigare, ut = tidigare_lappar(vecka, grupp), {}
    for kat in FLYTTAR:
        lediga = [n for n in gemensamma_lappar(vecka) if n != DJURLAPP and n not in tidigare[kat] and n not in ut.values()]
        # helst inte alldeles intill en annan av de tre
        glesa = [n for n in lediga if all(abs(n - m) > 1 for m in ut.values())]
        ut[kat] = slump.choice(glesa or lediga)
    return ut


def cmd_lappar(a) -> None:
    """Vilken fråga som ska ligga på vilken lapp den veckan."""
    if ar_reserv(a.vecka):
        print(f"Reservomgång: 13 id per grupp i omgang.json, plats = lapp. Plats {DJURLAPP} är '{DJURKAT}'. Övriga i valfri ordning.")
        return
    if a.vecka < NYA_LAPPAR_FRAN:
        print(f"Före {NYA_LAPPAR_FRAN} gäller den gamla ordningen: lapp 1–12 gemensamma i valfri ordning, lapp 13 lokal.")
        return
    lokal = lokal_lapp(a.vecka)
    print(f"Vecka {a.vecka}\nLapp {lokal}: tipsens lokala fråga (läggs under 'lokala' i omgang.json, inte i listorna)")
    print(f"Lapp {DJURLAPP}: '{DJURKAT}' (alltid, både Vuxen och Barn)")
    print("Listorna i omgang.json har 12 id. Plats i listan -> lapp: "
          + ", ".join(f"{i}->{n}" for i, n in enumerate(gemensamma_lappar(a.vecka), 1)))
    for g in GRUPPER:
        f, t = lappforslag(a.vecka, g), tidigare_lappar(a.vecka, g)
        print(f"\n{g}: " + ", ".join(f"{k} på lapp {n} (plats {gemensamma_lappar(a.vecka).index(n) + 1} i listan)" for k, n in f.items()))
        print("  får inte användas igen: " + ", ".join(f"{k} lapp {'/'.join(map(str, sorted(d))) or '–'}" for k, d in t.items()))


# ---------------------------------------------------------------- status
_TIPS_CACHE: list[dict] | None = None


def sajt_tips() -> list[dict] | None:
    """Sajtens aktiva tips [{slug, namn, ort, lat, lng}], eller None om sajten inte går att nå."""
    global _TIPS_CACHE
    if _TIPS_CACHE is not None:
        return _TIPS_CACHE
    k = sajt_konfig()
    if k is None:
        return None
    import requests
    try:
        r = requests.get(k["bas_url"].rstrip("/") + "/api/agent/tips", headers=UA, timeout=30, params={"nyckel": k["nyckel"]})
        if r.status_code != 200:
            print(f"VARNING: sajten svarade {r.status_code} på /api/agent/tips")
            return None
        _TIPS_CACHE = r.json().get("tips") or []
        _LOKALA_LAPPAR.update(r.json().get("lokal_lappar") or {})
        _RESERV.update(r.json().get("reserv") or {})
        return _TIPS_CACHE
    except Exception as e:
        print(f"VARNING: kunde inte hämta tipsen från sajten: {e}")
        return None


def kommunfil_for(slug: str) -> Path | None:
    """Kommunfilen som listar tipset under "## Slingor i kommunen"."""
    for fil in sorted((ROT / "kommuner").glob("*.md")):
        del_ = re.search(r"## Slingor i kommunen\s*\n((?:\s*-\s*\S+\s*\n?)+)", fil.read_text(encoding="utf-8"))
        if del_ and slug in re.findall(r"-\s*(\S+)", del_.group(1)):
            return fil
    return None


def cmd_tips(_a) -> None:
    tips = sajt_tips()
    if tips is None:
        print("Kunde inte nå sajten – använder kommunfilerna: " + ", ".join(slingor()))
        return
    sorter = {"klubb": "Klubbens nyheter", "nyheter": "Nyheter", "evenemang": "Evenemang", "fakta": "Fakta om orten", "undvik": "UNDVIK"}
    for t in tips:
        fil = kommunfil_for(t["slug"])
        kallor = t.get("kallor") or []
        print(f"\n{t['slug']}: {t['namn']} ({t.get('ort') or 'ort saknas'})"
              + (f" – kommunfil {fil.name}" if fil else " – ingen kommunfil"))
        for k in kallor:
            print(f"  [{sorter.get(k['sort'], k['sort'])}] {k['namn']}" + (f" – {k['adress']}" if k.get("adress") else "")
                  + (f" ({k['kommentar']})" if k.get("kommentar") else ""))
        if not fil and not any(k["sort"] != "undvik" for k in kallor):
            print("  INGA KÄLLOR: inga lokala frågor den här veckan (sajten lägger en gemensam reserv på den lokala lappen)")


def slingor() -> list[str]:
    """Tipsen (slingorna) som ska ha lokala frågor: sajtens aktiva tips, annars kommunfilerna."""
    tips = sajt_tips()
    if tips:
        return [t["slug"] for t in tips]
    namn = []
    for fil in sorted((ROT / "kommuner").glob("*.md")):
        del_ = re.search(r"## Slingor i kommunen\s*\n((?:\s*-\s*\S+\s*\n?)+)", fil.read_text(encoding="utf-8"))
        if del_:
            namn += re.findall(r"-\s*(\S+)", del_.group(1))
    return namn or ["ronneby"]


def kategorier_under_minimum(qs: list[dict], grupp: str) -> list[tuple[str, int]]:
    """Kategorier med färre än MIN_PER_KATEGORI frågor. Lokala räknas per slinga."""
    under = []
    for kat in KATEGORIER[grupp]:
        if kat == "Lokal":
            for s in slingor():
                n = sum(1 for q in qs if q.get("kategori") == "Lokal" and (q.get("slinga") or "") == s)
                if n < MIN_PER_KATEGORI:
                    under.append((f"Lokal/{s}", n))
        else:
            n = sum(1 for q in qs if q.get("kategori") == kat)
            if n < MIN_PER_KATEGORI:
                under.append((kat, n))
    return under


def cmd_status(a) -> None:
    vecka = a.vecka or kommande_lordag().isoformat()
    bank = las_bank()
    kvar, utgangna, utslag = [], [], []
    for q in bank:
        if q.get("svarstyp") == "Tal":
            utslag.append(q)  # utslagsfrågor används inte längre (2026-12-15)
        elif q.get("giltig_till") and q["giltig_till"] < vecka:
            utgangna.append(q)
        else:
            kvar.append(q)
    for q in utslag:
        logga({"id": q["id"], "status": "borttagen", "fraga": q.get("fraga"), "orsak": "utslagsfrågor används inte längre",
               "datum": dt.date.today().isoformat()})
    for q in utgangna:
        logga({"id": q["id"], "status": "utgången", "fraga": q.get("fraga"), "datum": dt.date.today().isoformat()})
    spara_bank(kvar)
    print(f"Vecka (lördag): {vecka}")
    if utgangna:
        print(f"Tog bort {len(utgangna)} utgångna frågor: " + ", ".join(q["id"] for q in utgangna))
    if utslag:
        print(f"Tog bort {len(utslag)} utslagsfrågor (används inte längre): " + ", ".join(q["id"] for q in utslag))
    parkerade = [q for q in kvar if not redo(q)]
    if parkerade:
        print(f"Parkerade av granskningsagenten (räknas inte, väntar på Martin): {len(parkerade)} st – "
              + ", ".join(q["id"] for q in parkerade))
    for g in GRUPPER:
        qs = [q for q in kvar if q["grupp"] == g and redo(q)]
        saknas = max(0, BANK_MAL - len(qs))
        print(f"\n{g}: {len(qs)} frågor i banken (mål {BANK_MAL}, saknas {saknas})"
              + (f" -> ta fram {min(saknas, NYA_PER_KORNING)} nya den här körningen" if saknas else ""))
        print("  per status:   " + ", ".join(f"{k} {n}" for k, n in Counter(q.get('status') for q in qs).items()))
        print("  per kategori: " + ", ".join(f"{k} {n}" for k, n in sorted(Counter(q.get('kategori') for q in qs).items())))
        under = kategorier_under_minimum(qs, g)
        if under:
            print(f"  UNDER MINIMUM ({MIN_PER_KATEGORI} per kategori) – ta fram dessa först: "
                  + ", ".join(f"{k} {n}/{MIN_PER_KATEGORI} (+{MIN_PER_KATEGORI - n})" for k, n in under))
        gamla = [q for q in qs if q.get("svarstyp") in GAMLA_TYPER]
        if gamla:
            print(f"  MÅSTE SKRIVAS OM till fyra alternativ A–D (gammalt format): {len(gamla)} st – " + ", ".join(q["id"] for q in gamla))
        utan_bild = [q for q in qs if not q.get("bild")]
        if utan_bild:
            print(f"  SAKNAR BILD (varje fråga ska ha en bild): {len(utan_bild)} st – " + ", ".join(q["id"] for q in utan_bild))
        for q in qs:
            print(f"  - {q['id']} [{q.get('status')}/{q.get('kategori')}{'/' + q['slinga'] if q.get('slinga') else ''}] {q.get('fraga','')[:90]}"
                  + (f"  (giltig till {q['giltig_till']})" if q.get("giltig_till") else ""))


# ---------------------------------------------------------------- bild
def strip_html(t: str) -> str:
    return html.unescape(re.sub(r"<[^>]+>", "", t or "")).strip()


def extern_ua() -> dict:
    """User-Agent mot Wikimedia och Openverse. Wikimedia kräver en kontaktadress av automatiska klienter och stryper
    anonyma hårdare (fel 429) – vi anger sajtens adress (från sajt_konfig, aldrig hårdkodad), inga personuppgifter."""
    k = sajt_konfig()
    kontakt = k["bas_url"].rstrip("/") + "/" if k else "tipspromenad"
    return {"User-Agent": f"Veckotipset-frageagent/1.1 (+{kontakt}) python-requests"}


BILDBREDD = 960   # en av Wikimedias standardstorlekar för förhandsbilder – ovanliga storlekar stryps oftare
FRIA_OV = {"cc0", "pdm", "by", "by-sa"}   # Openverse-licenser vi får publicera (inte NC/ND)


def hamta(url: str, params: dict | None = None, timeout: int = 30, forsok: int = 5):
    """GET med extern User-Agent. Vid 429/503: vänta enligt Retry-After (högst 60 s) och försök igen."""
    import requests
    svar = None
    for i in range(forsok):
        svar = requests.get(url, params=params, headers=extern_ua(), timeout=timeout)
        if svar.status_code not in (429, 503):
            return svar
        time.sleep(min(int(svar.headers.get("retry-after", "0") or 0) or 5 * (i + 1), 60) + 1)
    return svar


def commons_api(params: dict) -> dict:
    r = hamta("https://commons.wikimedia.org/w/api.php", {"format": "json", "formatversion": "2", **params})
    if r.status_code != 200:
        raise RuntimeError(f"Commons svarade {r.status_code}")
    j = r.json()
    if "error" in j:
        raise RuntimeError(f"Commons: {j['error'].get('info', j['error'])}")
    return j


def commons_licens(meta: dict) -> tuple[str, str, bool]:
    licens = strip_html(meta.get("LicenseShortName", {}).get("value", ""))
    fri = bool(re.search(r"(CC0|CC BY|Public domain|PD|CC-BY)", licens, re.I)) and not re.search(r"NC|ND", licens)
    fotograf = strip_html(meta.get("Artist", {}).get("value", "")) or "Okänd"
    # Fältet kan innehålla hela licenstexten: behåll första raden, högst 80 tecken
    fotograf = re.sub(r"\s+", " ", fotograf.strip().splitlines()[0]).strip() if fotograf.strip() else "Okänd"
    fotograf = re.sub(r"^(Photograph|Photo|Foto) by\s+", "", fotograf, flags=re.I)[:80] or "Okänd"
    return licens, fotograf, fri


def cmd_bildsok(a) -> None:
    """Söker bilder med fri licens: Wikimedia Commons (kategori eller sökning) och Openverse. Skriver en rad per träff
    med det id som ska ges till `verktyg.py bild`."""
    traffar = []
    kallor = ["commons", "openverse"] if a.kalla == "alla" else [a.kalla]
    if "commons" in kallor:
        try:
            if a.kategori:
                kat = a.kategori if a.kategori.startswith("Category:") else "Category:" + a.kategori
                j = commons_api({"action": "query", "generator": "categorymembers", "gcmtitle": kat, "gcmtype": "file",
                                 "gcmlimit": a.antal, "prop": "imageinfo", "iiprop": "size|extmetadata"})
                under = commons_api({"action": "query", "list": "categorymembers", "cmtitle": kat, "cmtype": "subcat",
                                     "cmlimit": 30}).get("query", {}).get("categorymembers", [])
                if under:
                    print("Underkategorier: " + " | ".join(u["title"] for u in under))
            else:
                j = commons_api({"action": "query", "generator": "search", "gsrsearch": a.sokord, "gsrnamespace": 6,
                                 "gsrlimit": a.antal, "prop": "imageinfo", "iiprop": "size|extmetadata"})
            for sida in j.get("query", {}).get("pages", []):
                info = (sida.get("imageinfo") or [{}])[0]
                licens, fotograf, fri = commons_licens(info.get("extmetadata", {}))
                if fri and re.search(r"\.(jpe?g|png|tiff?|webp)$", sida["title"], re.I):
                    traffar.append(("commons", sida["title"], licens, fotograf, info.get("width"), info.get("height")))
        except Exception as e:  # noqa: BLE001 – sökningen får misslyckas, Openverse kan ändå svara
            print(f"VARNING: Commons: {e}. Prova --kategori (kategorisidor fungerar även när sökningen är upptagen).")
    if "openverse" in kallor and a.sokord:
        try:
            r = hamta("https://api.openverse.org/v1/images/", {"q": a.sokord, "page_size": a.antal,
                      "license": ",".join(sorted(FRIA_OV)), "mature": "false"})
            if r.status_code != 200:
                raise RuntimeError(f"svarade {r.status_code}")
            for t in r.json().get("results", []):
                licens = f"{'Public domain' if t['license'] == 'pdm' else 'CC ' + t['license'].upper()} {t.get('license_version') or ''}".strip()
                traffar.append((f"openverse:{t['id']}", t.get("title") or "", licens, t.get("creator") or "Okänd",
                                t.get("width"), t.get("height"), t.get("source") or ""))
        except Exception as e:  # noqa: BLE001
            print(f"VARNING: Openverse: {e}")
    if not traffar:
        sys.exit("Inga bilder med fri licens hittades – prova andra sökord eller en Commons-kategori.")
    for t in traffar:
        storlek = f"{t[4]}x{t[5]}" if t[4] else "?"
        kalla = f" [{t[6]}]" if len(t) > 6 else ""
        print(f"{t[0] if t[0] != 'commons' else t[1]}  | {t[2]} | {t[3][:40]} | {storlek}{kalla}"
              + (f" | {t[1][:60]}" if t[0] != "commons" else ""))
    print("\nHämta med: python verktyg.py bild \"<id eller File:…>\" <frågans id> --vecka V – och titta alltid på bilden.")


def cmd_bild(a) -> None:
    from PIL import Image

    if a.commons.startswith("openverse:"):
        ovid = a.commons.split(":", 1)[1].strip()
        r = hamta(f"https://api.openverse.org/v1/images/{ovid}/")
        if r.status_code != 200:
            sys.exit(f"FEL: hittade inte bilden {ovid} på Openverse ({r.status_code})")
        t = r.json()
        if t.get("license") not in FRIA_OV:
            sys.exit(f"FEL: licensen '{t.get('license')}' tillåter inte publicering – välj en annan bild")
        licens = f"{'Public domain' if t['license'] == 'pdm' else 'CC ' + t['license'].upper()} {t.get('license_version') or ''}".strip()
        fotograf = re.sub(r"\s+", " ", (t.get("creator") or "Okänd")).strip()[:80]
        kalla_namn = {"flickr": "Flickr", "wikimedia": "Wikimedia Commons"}.get(t.get("source", ""), t.get("source") or "Openverse")
        bild_url, beskrivning = t["url"], t.get("foreign_landing_url")
    else:
        titel = a.commons if a.commons.startswith("File:") else "File:" + a.commons.split("File:")[-1]
        try:
            j = commons_api({"action": "query", "titles": titel, "prop": "imageinfo",
                             "iiprop": "url|extmetadata", "iiurlwidth": BILDBREDD})
        except Exception as e:  # noqa: BLE001
            sys.exit(f"FEL: {e} – försök igen om en stund")
        sida = j["query"]["pages"][0]
        if "imageinfo" not in sida:
            sys.exit(f"FEL: hittade inte {titel} på Wikimedia Commons")
        info = sida["imageinfo"][0]
        licens, fotograf, fri = commons_licens(info.get("extmetadata", {}))
        if not fri:
            sys.exit(f"FEL: licensen '{licens}' tillåter inte publicering – välj en annan bild")
        kalla_namn = "Wikimedia Commons"
        bild_url, beskrivning = info.get("thumburl") or info["url"], info.get("descriptionurl")
    svar = hamta(bild_url, timeout=60)
    if svar.status_code != 200 or not svar.headers.get("content-type", "").startswith("image/"):
        sys.exit(f"FEL: kunde inte hämta bilden ({svar.status_code}) – försök igen om en stund"
                 + (" eller lägg till bildens webbplats i molnmiljöns nätverksinställningar" if svar.status_code == 403 else ""))
    bild = Image.open(io.BytesIO(svar.content)).convert("RGB")
    bild.thumbnail((1000, 1000))  # visas ca 250 px hög i mobilen – 1000 px räcker och håller veckopaketet litet
    mapp = VECKOR / a.vecka / "media"
    mapp.mkdir(parents=True, exist_ok=True)
    namn = Path(a.ut).stem + ".jpg"
    for kvalitet in (80, 72, 65, 55, 45):
        buf = io.BytesIO(); bild.save(buf, "JPEG", quality=kvalitet, optimize=True)
        if buf.tell() <= MAX_BILD:
            break
        if kvalitet == 55:
            bild.thumbnail((900, 900))
    (mapp / namn).write_bytes(buf.getvalue())
    print(json.dumps({"bild": namn, "bildlicens": f"Foto: {fotograf}, {licens}, {kalla_namn}",
                      "kalla": beskrivning, "kb": round(buf.tell() / 1024)}, ensure_ascii=False))


# ---------------------------------------------------------------- spotify
def cmd_spotify(a) -> None:
    import requests

    m = re.search(r"open\.spotify\.com/(?:intl-\w+/)?track/([A-Za-z0-9]+)", a.lank)
    if not m:
        sys.exit("FEL: ange en länk till ett spår, t.ex. https://open.spotify.com/track/...")
    url = f"https://open.spotify.com/track/{m.group(1)}"
    oe = requests.get("https://open.spotify.com/oembed", params={"url": url}, headers=UA, timeout=30)
    if oe.status_code != 200:
        sys.exit(f"FEL: Spotify känner inte igen länken ({oe.status_code})")
    titel = oe.json().get("title", "")
    sida = requests.get(url, headers={**UA, "Accept-Language": "sv-SE,sv;q=0.9"}, timeout=30).text
    def og(p):
        mm = re.search(rf'<meta[^>]+property="{p}"[^>]+content="([^"]*)"', sida)
        return html.unescape(mm.group(1)) if mm else ""
    # og:description ser ut som "Artist · Album · Song · År". Spelaren visar titel, artist och omslag/album – inte året.
    delar = [d.strip() for d in og("og:description").split("·")]
    synligt = {"titel": titel or og("og:title"), "artist": delar[0] if delar else "",
               "album": delar[1] if len(delar) > 2 else ""}
    ar = delar[-1] if delar and delar[-1].isdigit() else ""
    print(json.dumps({"lank": url, **synligt, "utgivningsar (syns inte i spelaren)": ar}, ensure_ascii=False))
    text = norm(" ".join(synligt.values()))
    varningar = [s for s in (a.svar or []) if norm(s) and norm(s) in text]
    if varningar:
        print("VARNING: svaret syns i spelaren: " + ", ".join(varningar))
    else:
        print("OK: inget av de angivna svaren syns i titel, artist eller album.")


# ---------------------------------------------------------------- liknande
def liknande(text: str, troskel: float = 0.75, undanta: str | None = None) -> list[tuple[float, str, str]]:
    t = norm(text)
    traffar = []
    for k in las_logg() + las_bank():
        if k.get("id") == undanta or not k.get("fraga") or k.get("kategori") == DJURKAT:
            continue   # "Vilket djur"-frågor har nästan samma text varje gång – de jämförs på arten (samma_art)
        r = difflib.SequenceMatcher(None, t, norm(k["fraga"])).ratio()
        if r >= troskel:
            traffar.append((round(r, 2), k.get("status", "bank"), k["fraga"]))
    return sorted(traffar, reverse=True)


def samma_art(art: str, grupp: str | None = None, undanta: str | None = None) -> list[str]:
    """"Vilket djur"-frågor som redan har arten som rätt svar (använda, kastade, i banken)."""
    return [f"{k.get('grupp')} {k.get('id')} ({k.get('status', 'bank')})" for k in las_logg() + las_bank()
            if k.get("kategori") == DJURKAT and k.get("id") != undanta and (not grupp or k.get("grupp") == grupp)
            and norm(ratt_text(k)) == norm(art)]


def upprepningar(q: dict) -> tuple[list[str], list[str]]:
    """(fel, varningar) om frågan upprepar en tidigare fråga."""
    if q.get("kategori") == DJURKAT:
        return [f"{q.get('id')}: arten {ratt_text(q)} har redan varit med i samma grupp: {t}"
                for t in samma_art(ratt_text(q), q.get("grupp"), q.get("id"))], []
    return [], [f"{q.get('id')}: liknar tidigare fråga ({s}, {r}): {f[:80]}" for r, s, f in liknande(q.get("fraga", ""), 0.8, q.get("id"))[:3]]


def cmd_liknande(a) -> None:
    if a.art:
        print("\n".join("Redan använd: " + t for t in samma_art(a.text)) or "Arten har inte varit med.")
        return
    tr = liknande(a.text, 0.6)
    print("\n".join(f"{r}  [{s}]  {f}" for r, s, f in tr) or "Inga liknande frågor.")


# ---------------------------------------------------------------- bygg
def hamta_bild(fil: str, mapp: Path) -> bool:
    """Kopierar en bild till veckans media/ från den senaste vecka som har den (för återanvända bankfrågor)."""
    mal = mapp / "media" / fil
    if mal.exists():
        return True
    for kalla in sorted(VECKOR.glob(f"*/media/{fil}"), reverse=True):
        if kalla.parent != mal.parent:
            mal.parent.mkdir(parents=True, exist_ok=True)
            mal.write_bytes(kalla.read_bytes())
            return True
    return False


def kontrollera_fraga(q: dict, mapp: Path) -> list[str]:
    fel = []
    st = q.get("svarstyp")
    for f in ("id", "grupp", "svarstyp", "kategori", "fraga", "ratt", "visste_du_att"):
        if not q.get(f):
            fel.append(f"saknar '{f}'")
    if q.get("grupp") not in GRUPPER:
        fel.append("grupp måste vara Vuxen eller Barn")
    if st == "Tal":
        fel.append("utslagsfrågor (Tal) används inte längre – lika poäng lottas. Ta bort frågan")
    elif st in GAMLA_TYPER:
        fel.append(f"svarstypen {st} används inte längre – skriv om till Flerval (eller Musik) med fyra alternativ A–D")
    elif st not in SVARSTYPER:
        fel.append(f"okänd svarstyp {st}")
    if len(q.get("kallor") or []) < 2:
        fel.append("minst två källor krävs")
    alt = q.get("alt") or {}
    if st in ("Flerval", "Bildval", "Musik"):
        if tuple(sorted(alt)) != ALT4 or q.get("ratt") not in ALT4:
            fel.append(f"{st} kräver exakt fyra alternativ A, B, C, D och ratt = A, B, C eller D")
        elif any(not str(v).strip() for v in alt.values()):
            fel.append("tomt alternativ")
        elif len({norm(str(v)) for v in alt.values()}) < 4:
            fel.append("två alternativ är likadana")
    if st == "Musik" and "open.spotify.com/track/" not in (q.get("spotify") or ""):
        fel.append("musikfråga kräver Spotify-länk till ett spår")
    if st == "GeoPunkt":
        try:
            lat, lon = float(q["lat"]), float(q["lon"])
            assert -90 <= lat <= 90 and -180 <= lon <= 180 and float(q["grans_km"]) > 0
        except Exception:
            fel.append("GeoPunkt kräver lat, lon och grans_km")
    if st == "GeoOmråde" and not (re.fullmatch(r"[A-Z]{2}", str(q.get("ratt"))) or (q.get("lat") and q.get("grans_km"))):
        fel.append("GeoOmråde kräver landskod (t.ex. SE) i ratt, eller lat/lon + grans_km")
    if q.get("kategori") == DJURKAT:
        if st != "Flerval":
            fel.append(f"'{DJURKAT}' ska ha svarstyp Flerval (fyra arter)")
        if q.get("slinga"):
            fel.append(f"'{DJURKAT}' är en gemensam fråga och får inte ha slinga")
        if not q.get("bild"):
            fel.append(f"'{DJURKAT}' kräver en bild på djuret")
        if not (q.get("intro") or "").strip():
            fel.append(f"'{DJURKAT}' kräver en kort, intressant text om djuret i intro")
        elif norm(ratt_text(q)) and norm(ratt_text(q)) in norm(q["intro"] + " " + (q.get("fraga") or "")):
            fel.append("svaret står i introt eller frågan")
    if q.get("bild"):
        p = mapp / "media" / q["bild"]
        if not p.exists():
            fel.append(f"bildfilen {q['bild']} saknas i media/")
        elif p.stat().st_size > MAX_BILD:
            fel.append(f"bildfilen {q['bild']} är större än 500 kB")
        if not q.get("bildlicens"):
            fel.append("bild utan bildlicens")
        elif len(q["bildlicens"]) > 200:
            fel.append("bildlicens är längre än 200 tecken – korta den till 'Foto: <namn>, <licens>, Wikimedia Commons'")
    if q.get("giltig_till"):
        try:
            dt.date.fromisoformat(q["giltig_till"])
        except ValueError:
            fel.append("giltig_till måste vara ÅÅÅÅ-MM-DD")
    return fel


def cmd_fyll(a) -> None:
    """Lägger nya frågor från veckor/<mapp>/nya.json i banken som reserver, utan att bygga någon omgång.
    Används för att fylla på banken mellan veckokörningarna. --prova kontrollerar bara."""
    mapp = VECKOR / a.mapp
    fil = mapp / (a.fil or "nya.json")
    if not fil.exists():
        sys.exit(f"FEL: {fil} saknas")
    nya = json.loads(fil.read_text(encoding="utf-8-sig"))
    bank = {q["id"]: q for q in las_bank()}
    fel, varn = [], []
    sedda = set()
    for q in nya:
        qid = q.get("id")
        if qid in bank:
            fel.append(f"{qid}: id finns redan i banken")
        if qid in sedda:
            fel.append(f"{qid}: id finns två gånger i nya.json")
        sedda.add(qid)
        if not q.get("bild"):
            fel.append(f"{qid}: saknar bild (varje fråga ska ha en bild)")
        if not (q.get("intro") or "").strip():
            fel.append(f"{qid}: saknar intro")
        if q.get("kategori") in ("Årstid", "Evenemang") and not q.get("giltig_till"):
            varn.append(f"{qid}: {q['kategori']}-fråga utan giltig_till")
        fel += [f"{qid}: {f}" for f in kontrollera_fraga(q, mapp)]
        f, v = upprepningar(q)
        fel += f
        varn += v
    # Samma ämne två gånger i banken
    amnen = Counter((q.get("grupp"), norm(q.get("amne", ""))) for q in list(bank.values()) + nya if q.get("amne"))
    for (g, amne), n in amnen.items():
        if n > 1 and any(q.get("grupp") == g and norm(q.get("amne", "")) == amne for q in nya):
            varn.append(f"{g}: ämnet '{amne}' finns {n} gånger i banken")
    print("\n".join("VARNING: " + v for v in varn))
    if fel:
        print("\n".join("FEL: " + f for f in fel))
        sys.exit("Inget lades i banken – rätta felen och kör igen.")
    if a.prova:
        print(f"OK: {len(nya)} frågor klarar kontrollen (--prova: inget sparat).")
        return
    idag = dt.date.today().isoformat()
    for q in nya:
        q.setdefault("skapad", idag)
        q["status"] = "Reserv"
        bank[q["id"]] = q
    spara_bank(list(bank.values()))
    for g in GRUPPER:
        qs = [q for q in bank.values() if q["grupp"] == g and redo(q)]
        under = kategorier_under_minimum(qs, g)
        print(f"{g}: {len(qs)} i banken (mål {BANK_MAL})"
              + (" – under minimum: " + ", ".join(f"{k} {n}" for k, n in under) if under else " – alla kategorier har minst " + str(MIN_PER_KATEGORI)))
    print(f"KLART: {len(nya)} frågor lagda i banken som reserver.")


def kontrollera_lappar(qs: list[dict], grupp: str, vecka: str) -> list[str]:
    """Lapp 3 är "Vilket djur", och sport, geografi och musik byter lapp varje vecka (Martin 2026-12-31)."""
    lappar = gemensamma_lappar(vecka)
    if vecka < NYA_LAPPAR_FRAN or len(qs) != len(lappar):
        return []
    fel = []
    djur = [n for n, q in zip(lappar, qs) if q.get("kategori") == DJURKAT]
    if djur != [DJURLAPP]:
        fel.append(f"{grupp}: exakt en '{DJURKAT}'-fråga ska ingå, på lapp {DJURLAPP} (plats {lappar.index(DJURLAPP) + 1} i listan) – ligger nu på lapp {djur or '–'}")
    if ar_reserv(vecka):
        return fel
    tidigare = tidigare_lappar(vecka, grupp)
    for n, q in zip(lappar, qs):
        v = tidigare.get(q.get("kategori"), {}).get(n) if q.get("veckans") else None
        if v:
            fel.append(f"{grupp}: veckans {q['kategori'].lower()}fråga ligger på lapp {n}, samma som veckan {v} – flytta den (se verktyg.py lappar)")
    return fel


def kontrollera_reserv(qs: list[dict], grupp: str) -> list[str]:
    """Reservomgången ska gå att använda vilken vecka som helst."""
    bundna = [q["id"] for q in qs if q.get("giltig_till") or q.get("kategori") == "Årstid"]
    return [f"{grupp}: reservomgången får inte ha frågor som hör till en viss tid: {bundna}"] if bundna else []


def kontrollera_omgang(qs: list[dict], grupp: str, antal: int = GEMENSAMMA) -> list[str]:
    """De tolv gemensamma frågorna (tretton i reservomgången). Lokala frågor kontrolleras i kontrollera_lokala."""
    fel = []
    vanliga = qs
    if len(vanliga) != antal:
        fel.append(f"{grupp}: omgången har {len(vanliga)} gemensamma frågor, ska vara {antal}"
                   + (" (den trettonde är tipsens lokala fråga)" if antal == GEMENSAMMA else ""))
    lokala_har = [q["id"] for q in vanliga if q.get("slinga")]
    if lokala_har:
        fel.append(f"{grupp}: gemensamma frågor får inte ha slinga satt (lägg dem under 'lokala'): {lokala_har}")
    for kat in ("Sport", "Geografi", "Musik"):
        n = sum(1 for q in vanliga if q.get("veckans") and q.get("kategori") == kat)
        if n != 1:
            fel.append(f"{grupp}: ska ha exakt en 'veckans {kat.lower()}fråga' (har {n})")
    if not any(q.get("svarstyp") == "Musik" for q in vanliga):
        fel.append(f"{grupp}: musikfrågan ska ha svarstyp Musik")
    if not any(q.get("svarstyp", "").startswith("Geo") for q in vanliga):
        fel.append(f"{grupp}: geografifrågan ska ha svarstyp GeoPunkt eller GeoOmråde")
    # Vuxna: lika poäng avgörs av avståndet i veckans geografifråga – den måste ha en exakt punkt (Martin 2026-12-20)
    if grupp == "Vuxen" and not any(q.get("veckans") and q.get("kategori") == "Geografi" and q.get("svarstyp") == "GeoPunkt"
                                    for q in vanliga):
        fel.append("Vuxen: veckans geografifråga ska ha svarstyp GeoPunkt (en exakt punkt) – avståndet avgör lika poäng. "
                   "Land och område (GeoOmråde) får finnas som vanlig fråga på en annan lapp")
    if any(q.get("kategori") in ("Lokal", "Evenemang") for q in vanliga):
        fel.append(f"{grupp}: lokala frågor och evenemangsfrågor hör till ett tips och ska ligga under 'lokala'")
    # Rätt svar A–D ska vara jämnt fördelade (ca 3 av varje på 12 frågor) och aldrig tre lika i rad
    fyra = [q["ratt"] for q in vanliga if q.get("svarstyp") in ("Flerval", "Bildval", "Musik")]
    c = Counter(fyra)
    if len(fyra) >= 8 and (max(c.values()) - min(c.get(k, 0) for k in ALT4)) > 2:
        fel.append(f"{grupp}: ojämn fördelning av rätt svar A–D: {dict(sorted(c.items()))} – byt plats på alternativen")
    if re.search(r"(.)\1\1", "".join(fyra)):
        fel.append(f"{grupp}: tre lika rätt svar i rad (i lappordning) – byt plats på alternativen")
    amnen = Counter(norm(q.get("amne", "")) for q in vanliga if q.get("amne"))
    dubbel = [a for a, n in amnen.items() if n > 1]
    if dubbel:
        fel.append(f"{grupp}: samma ämne flera gånger: {dubbel}")
    return fel


def kontrollera_lokala(omg: dict, alla: dict) -> tuple[list[str], list[str], list[str]]:
    """Lokala frågor per tips: omg["lokala"] = {"ronneby": {"Vuxen": id, "Barn": id}, ...}. Returnerar (fel, varningar, id)."""
    fel, varn, ids = [], [], []
    lokala = omg.get("lokala") or {}
    for t in slingor():
        for g in GRUPPER:
            qid = (lokala.get(t) or {}).get(g)
            if not qid:
                varn.append(f"{t}/{g}: ingen lokal fråga – sajten lägger en gemensam reserv på den lokala lappen")
                continue
            q = alla.get(qid)
            if not q:
                fel.append(f"{t}/{g}: okänt id {qid} under 'lokala'")
                continue
            if q["grupp"] != g or (q.get("slinga") or "") != t:
                fel.append(f"{t}/{g}: {qid} ska ha grupp {g} och slinga '{t}'")
            if q.get("kategori") not in ("Lokal", "Evenemang"):
                fel.append(f"{t}/{g}: {qid} ska ha kategori Lokal eller Evenemang")
            if not q.get("bild"):
                fel.append(f"{t}/{g}: {qid} saknar bild")
            ids.append(qid)
    for t in lokala:
        if t not in slingor():
            varn.append(f"'{t}' under 'lokala' är inget aktivt tips på sajten")
    return fel, varn, ids


KOLUMNER = ["Nr", "Grupp", "Svarstyp", "Fråga", "Bild", "Spotify",
            "Alt A", "Alt B", "Alt C", "Alt D", "Rätt svar", "Lat", "Lon", "Gräns (km)",
            "Kartstart", "Kommentar", "Status", "Kategori", "Veckans", "Slinga", "Intro", "Länk på fredag",
            "Giltig till", "Källor", "Bildlicens", "Id", "Granskaren"]


def rad_for(q: dict, nr: str = "") -> list:
    alt = q.get("alt") or {}
    ratt = q.get("ratt")
    return [nr, q["grupp"], q["svarstyp"], q["fraga"], q.get("bild", ""), q.get("spotify", ""),
            *[alt.get(k, "") for k in ALT4], ratt, q.get("lat", ""), q.get("lon", ""), q.get("grans_km", ""),
            q.get("kartstart", ""), q.get("visste_du_att", ""), q.get("status", ""), q.get("kategori", ""),
            "Ja" if q.get("veckans") else "", q.get("slinga", ""), q.get("intro", ""), q.get("lank_fredag", ""),
            q.get("giltig_till", ""), "; ".join(q.get("kallor") or []), q.get("bildlicens", ""), q["id"],
            q.get("granskare", "") if q.get("status") == PARKERAD else ""]


def cmd_bygg(a) -> None:
    from openpyxl import Workbook
    from openpyxl.styles import Alignment, Font, PatternFill
    from openpyxl.worksheet.datavalidation import DataValidation

    mapp = VECKOR / a.vecka
    nya_fil, omg_fil = mapp / "nya.json", mapp / "omgang.json"
    if not omg_fil.exists():
        sys.exit(f"FEL: {omg_fil} saknas")
    nya = json.loads(nya_fil.read_text(encoding="utf-8")) if nya_fil.exists() else []
    omg = json.loads(omg_fil.read_text(encoding="utf-8"))
    bank = {q["id"]: q for q in las_bank()}

    reserv = ar_reserv(a.vecka)
    fel, varn = [], []
    # Körs bygget igen samma vecka (t.ex. av granskningsagenten) ligger veckans nya frågor redan i banken – banken gäller
    nya = [q for q in nya if not (q.get("id") in bank and str(q.get("id", "")).startswith(a.vecka))]
    for q in nya:
        if q.get("id") in bank:
            fel.append(f"{q.get('id')}: id finns redan i banken")
        q.setdefault("skapad", dt.date.today().isoformat())
        f, v = upprepningar(q)
        fel += f
        varn += v
    alla = {**bank, **{q["id"]: q for q in nya}}

    # Bilder till återanvända frågor ur banken ligger i en tidigare veckas media/ – kopiera hit
    for q in alla.values():
        if q.get("bild"):
            hamta_bild(q["bild"], mapp)

    for q in alla.values():
        fel += [f"{q.get('id')}: {f}" for f in kontrollera_fraga(q, mapp)]
        if not (q.get("intro") or "").strip():
            varn.append(f"{q.get('id')}: saknar intro (1–2 målande meningar före frågan)")

    # Frågor i en annan veckas omgång som inte har öppnat än (agenterna ligger en vecka i förväg)
    lasta = lasta_ids(a.vecka)
    upptagna = [qid for _, _, qid in omgangens_lappar(omg) if qid in lasta]
    if upptagna:
        fel.append(f"frågorna ingår redan i en annan veckas omgång som inte har öppnat: {upptagna}")
    valda = {}
    for g in GRUPPER:
        ids = list(omg.get(g, []))
        if len(ids) != len(set(ids)):
            fel.append(f"{g}: samma id finns flera gånger i omgang.json")
        saknas = [i for i in ids if i not in alla]
        if saknas:
            fel.append(f"{g}: okända id i omgang.json: {saknas}")
        qs = [alla[i] for i in ids if i in alla]
        if any(q["grupp"] != g for q in qs):
            fel.append(f"{g}: omgången innehåller frågor från fel grupp")
        parkerade = [q["id"] for q in qs if not redo(q)]
        if parkerade:
            fel.append(f"{g}: parkerade frågor får inte ingå i omgången (de väntar på Martins beslut): {parkerade}")
        regelfel = kontrollera_omgang(qs, g, LAPPAR if reserv else GEMENSAMMA) + kontrollera_lappar(qs, g, a.vecka)
        if omg.get("rorda"):   # Martin har valt själv på sajten: hans val stoppar inte bygget
            varn += regelfel
        else:
            fel += regelfel
        if reserv:
            fel += kontrollera_reserv(qs, g)
        # Varje fråga ska ha en bild (Martin 2026-12-15), och samma bild får inte användas två gånger i omgången
        utan_bild = [q["id"] for q in qs if not q.get("bild")]
        if utan_bild:
            fel.append(f"{g}: frågor i omgången saknar bild (varje fråga ska ha en bild): {utan_bild}")
        dubbla = [b for b, n in Counter(q["bild"] for q in qs if q.get("bild")).items() if n > 1]
        if dubbla:
            fel.append(f"{g}: samma bild används flera gånger i omgången: {dubbla}")
        valda[g] = ids
        n = sum(1 for q in alla.values() if q["grupp"] == g and redo(q))
        if n < BANK_MAL:
            varn.append(f"{g}: {n} frågor i banken (mål {BANK_MAL}) – fyll på nästa körning")
        under = kategorier_under_minimum([q for q in alla.values() if q["grupp"] == g and redo(q)], g)
        if under:
            varn.append(f"{g}: kategorier under minimum {MIN_PER_KATEGORI}: " + ", ".join(f"{k} {m}" for k, m in under))
        reserver_utan_bild = [q["id"] for q in alla.values() if q["grupp"] == g and not q.get("bild") and q["id"] not in ids]
        if reserver_utan_bild:
            varn.append(f"{g}: {len(reserver_utan_bild)} reserver saknar bild – skaffa bild innan de används: {reserver_utan_bild}")

    lfel, lvarn, lokala_ids = ([], [], []) if reserv else kontrollera_lokala(omg, alla)
    parkerade = [i for i in lokala_ids if not redo(alla[i])]
    if parkerade:
        fel.append(f"lokala: parkerade frågor får inte ingå i omgången (de väntar på Martins beslut): {parkerade}")
    fel += lfel
    varn += lvarn
    for t in (omg.get("lokala") or {}):       # tre lika i rad när den lokala frågan ligger mitt i omgången
        for g in GRUPPER:
            rad = "".join(alla[i]["ratt"] if alla[i].get("svarstyp") in ("Flerval", "Bildval", "Musik") else ""
                          for gg, l, i in omgangens_lappar({**omg, "lokala": {t: omg["lokala"][t]}}, a.vecka) if gg == g and i in alla)
            if a.vecka >= NYA_LAPPAR_FRAN and re.search(r"(.)\1\1", rad):
                varn.append(f"{t}/{g}: tre lika rätt svar i rad när den lokala frågan räknas med ({rad}) – byt plats på alternativen")
    print("\n".join("VARNING: " + v for v in varn))
    if fel:
        print("\n".join("FEL: " + f for f in fel))
        sys.exit("Bygget stoppat – rätta felen och kör igen. Banken är oförändrad.")

    valda_ids = {i for ids in valda.values() for i in ids} | set(lokala_ids)
    for q in alla.values():
        if q["id"] in valda_ids or q["id"] in lasta:
            q["status"] = "Förslag"
        elif q.get("status") not in ("Sparad", PARKERAD):
            q["status"] = "Reserv"
    spara_bank(list(alla.values()))

    ordning = []
    for g in GRUPPER:
        ordning += [alla[i] for i in valda[g]]
        if reserv:
            continue           # bara de tretton frågorna, inga reserver
        ordning += [alla[i] for i in lokala_ids if alla[i]["grupp"] == g]
        ordning += sorted((q for q in alla.values() if q["grupp"] == g and q["id"] not in valda_ids and q["id"] not in lasta),
                          key=lambda q: (q.get("status") != "Sparad", q.get("kategori", "")))

    rubrik = Font(bold=True)
    forslag_fyll = PatternFill("solid", fgColor="E5F4E4")

    wb = Workbook(); ws = wb.active; ws.title = "Frågor"
    ws.append(KOLUMNER)
    for q in ordning:
        ws.append(rad_for(q, str(valda[q["grupp"]].index(q["id"]) + 1) if reserv else ""))
    for c in ws[1]:
        c.font = rubrik
    wb.save(mapp / "fragor.xlsx")

    # granskningsark
    gk = ["Beslut", "Kommentar", "Status", "Grupp", "Kategori", "Veckans", "Svarstyp", "Intro", "Fråga",
          "Alt A", "Alt B", "Alt C", "Alt D", "Rätt svar",
          "Visste du att", "Bild", "Spotify", "Slinga", "Giltig till", "Källor", "Id"]
    wb = Workbook(); ws = wb.active; ws.title = "Granskning"
    ws.append(gk)
    for q in ordning:
        alt = q.get("alt") or {}
        ws.append(["Använd" if q["status"] == "Förslag" else "", "", q["status"], q["grupp"], q.get("kategori"),
                   "Ja" if q.get("veckans") else "", q["svarstyp"], q.get("intro", ""), q["fraga"],
                   *[alt.get(k, "") for k in ALT4], q["ratt"],
                   q.get("visste_du_att", ""), q.get("bild", ""), q.get("spotify", ""), q.get("slinga", ""),
                   q.get("giltig_till", ""), "\n".join(q.get("kallor") or []), q["id"]])
    dv = DataValidation(type="list", formula1='"Använd,Spara,Kasta"', allow_blank=True)
    ws.add_data_validation(dv); dv.add(f"A2:A{ws.max_row}")
    bredd = {"A": 11, "B": 40, "C": 10, "D": 7, "E": 11, "F": 8, "G": 10, "H": 30, "I": 60,
             "J": 22, "K": 22, "L": 22, "M": 22, "N": 9, "O": 50, "T": 40, "U": 22}
    for kol, b in bredd.items():
        ws.column_dimensions[kol].width = b
    for c in ws[1]:
        c.font = rubrik
    for rad in ws.iter_rows(min_row=2):
        for c in rad:
            c.alignment = Alignment(wrap_text=True, vertical="top")
        if rad[2].value == "Förslag":
            for c in rad:
                c.fill = forslag_fyll
    ws.freeze_panes = "C2"
    wb.save(mapp / "granskning.xlsx")

    with zipfile.ZipFile(mapp / "veckopaket.zip", "w", zipfile.ZIP_DEFLATED) as z:
        z.write(mapp / "fragor.xlsx", "fragor.xlsx")
        anvanda = {q.get("bild") for q in ordning}
        for b in sorted((mapp / "media").glob("*")) if (mapp / "media").exists() else []:
            if reserv and b.name not in anvanda:
                continue
            z.write(b, f"media/{b.name}")

    for g in GRUPPER:
        print(f"{g}: {len(valda[g])} gemensamma + {sum(1 for i in lokala_ids if alla[i]['grupp'] == g)} lokala i omgången, "
              f"{sum(1 for q in alla.values() if q['grupp'] == g)} i banken")
    print(f"KLART: {mapp / 'granskning.xlsx'}")


# ---------------------------------------------------------------- quizbeställningar
def sajt() -> dict:
    k = sajt_konfig()
    if k is None:
        sys.exit("FEL: sajtens adress och nyckel saknas – sätt VECKOTIPSET_BAS_URL och VECKOTIPSET_NYCKEL, "
                 "eller skriv data/sajt.json (bas_url och nyckel, visas under Inställningar i admin)")
    return k


# ---------------------------------------------------------------- ladda upp veckopaketet
def cmd_ladda_upp(a) -> None:
    """Laddar upp veckans paket till sajten som utkast i alla tips (POST /api/agent/veckopaket). Reservomgången sparas
    på sajten och används bara om en veckas frågor saknas; den laddas upp av granskad, aldrig ogranskad."""
    import requests
    if ar_reserv(a.vecka) and not getattr(a, "granskad", False):
        sys.exit("FEL: reservomgången laddas upp av granskningsagenten (verktyg.py granskad) när den är granskad.")
    paket = VECKOR / a.vecka / "veckopaket.zip"
    if not paket.exists():
        sys.exit(f"FEL: {paket} finns inte – kör bygg först.")
    k = sajt()
    try:
        with paket.open("rb") as f:
            r = requests.post(k["bas_url"].rstrip("/") + "/api/agent/veckopaket", headers=UA, timeout=300,
                              params={"nyckel": k["nyckel"], **({"reserv": "1", "namn": a.vecka} if ar_reserv(a.vecka) else {"vecka": a.vecka})},
                              files={"paket": ("veckopaket.zip", f, "application/zip")})
    except requests.RequestException as e:
        sys.exit(f"FEL: kunde inte nå sajten: {e}")
    try:
        j = r.json()
    except ValueError:
        sys.exit(f"FEL: sajten svarade {r.status_code} utan JSON: {r.text[:300]}")
    if r.status_code != 200 or not j.get("ok"):
        sys.exit(f"FEL ({r.status_code}): {j.get('fel', j)}")
    print(f"UPPLADDAT: {j.get('meddelande', '')}")


# ---------------------------------------------------------------- granskningsagenten (GRANSKARE.md, 2026-12-19)
def las_omgang(vecka: str) -> dict:
    fil = VECKOR / vecka / "omgang.json"
    if not fil.exists():
        sys.exit(f"FEL: {fil} saknas – frågeagenten har inte satt ihop någon omgång för vecka {vecka}.")
    return json.loads(fil.read_text(encoding="utf-8"))


def omgangens_lappar(omg: dict, vecka: str = "") -> list[tuple[str, str, str]]:
    """[(grupp, lapp, id)] i lappordning. Lokala frågor har tipset inom parentes: "6 (ronneby)". Utan vecka duger ordningen
    bara till att räkna upp id:n (lokalfrågan sist)."""
    lappar, lokal = gemensamma_lappar(vecka), lokal_lapp(vecka)
    ut = []
    for g in GRUPPER:
        rader = [(lappar[i] if i < len(lappar) else i + 1, "", qid) for i, qid in enumerate(omg.get(g, []))]
        rader += [(lokal, f" ({t})", d[g]) for t, d in (omg.get("lokala") or {}).items() if (d or {}).get(g)]
        ut += [(g, f"{n}{t}", qid) for n, t, qid in sorted(rader, key=lambda r: r[0])]
    return ut


def ser_ut_som_artal(t: str) -> bool:
    """Ett svar som är ett årtal: 1066, 1980-talet, år 793, 500 f.Kr. (inte t.ex. 180 poäng)."""
    t = t.strip()
    if re.fullmatch(r"(år\s+\d{1,4}|\d{1,4}\s*(e|f)\.?\s*Kr\.?|\d{3,4}-talet)", t, re.I):
        return True
    return bool(re.fullmatch(r"\d{4}", t)) and 1000 <= int(t) <= 2100


def fraga_text(q: dict, mapp: Path) -> str:
    """Hela frågan som text, med sökväg till bilden."""
    rader = [f"  id: {q['id']}   status: {q.get('status')}   kategori: {q.get('kategori')}"
             + ("   VECKANS" if q.get("veckans") else "") + f"   svarstyp: {q.get('svarstyp')}   ämne: {q.get('amne', '')}"
             + (f"   slinga: {q['slinga']}" if q.get("slinga") else "")]
    if q.get("intro"):
        rader.append(f"  intro: {q['intro']}")
    rader.append(f"  fråga: {q.get('fraga')}")
    alt = q.get("alt") or {}
    if isinstance(alt, dict) and alt:
        for k in ALT4:
            if k in alt:
                rader.append(f"    {'*' if k == q.get('ratt') else ' '}{k}: {alt[k]}")
    rader.append(f"  rätt: {q.get('ratt')} = {ratt_text(q)}")
    if str(q.get("svarstyp", "")).startswith("Geo"):
        rader.append(f"  karta: lat {q.get('lat')}, lon {q.get('lon')}, gräns {q.get('grans_km')} km, start {q.get('kartstart')}")
    if q.get("spotify"):
        rader.append(f"  spotify: {q['spotify']}")
    if q.get("bild"):
        hamta_bild(q["bild"], mapp)
        rader.append(f"  bild: {mapp / 'media' / q['bild']}   ({q.get('bildlicens', '')})")
    else:
        rader.append("  bild: SAKNAS")
    rader.append(f"  visste du att: {q.get('visste_du_att', '')}")
    if q.get("lank_fredag") or q.get("giltig_till"):
        rader.append(f"  länk på fredag: {q.get('lank_fredag', '')}   giltig till: {q.get('giltig_till', '')}")
    rader.append("  källor: " + " ; ".join(q.get("kallor") or []))
    if q.get("granskare"):
        rader.append(f"  granskaren tidigare: {q['granskare']}")
    return "\n".join(rader)


def rord(f: dict) -> bool:
    """Martin (eller tipsets admin) har själv godkänt, kastat, ändrat eller kommenterat frågan på sajten."""
    return f.get("granskning") != "parkerad" and bool(f.get("granskning") in ("godkand", "kastad") or f.get("andrad") or f.get("kommentar"))


def synka_fran_sajten(vecka: str, j: dict) -> str:
    """Admin har börjat granska på sajten: gör omgang.json likadan som sajten, så att det admin har gjort behålls.
    Det admin har rört listas i "rorda" och ska inte granskas. Returnerar en feltext om det inte går."""
    omg, bank = las_omgang(vecka), {q["id"]: q for q in las_bank()}
    lokal, lappar = lokal_lapp(vecka), gemensamma_lappar(vecka)
    ny = {**omg, "lokala": {t: dict(d or {}) for t, d in (omg.get("lokala") or {}).items()}}
    for g in GRUPPER:
        valda = {f["nr"]: f["id"] for f in j["fragor"] if f["grupp"] == g and f["vald"] and not f["slinga"] and f["nr"] and f["nr"] != lokal}
        if sorted(valda) != lappar:
            return f"{g}: sajten har inte en gemensam fråga på varje lapp (har {sorted(valda)})"
        ny[g] = [valda[n] for n in lappar]
        for f in j["fragor"]:
            if f["grupp"] == g and f["vald"] and f["slinga"]:
                ny["lokala"].setdefault(f["slinga"], {})[g] = f["id"]
    saknas = [qid for _, _, qid in omgangens_lappar(ny, vecka) if qid not in bank]
    if saknas:
        return f"frågor på sajten finns inte i banken: {saknas}"
    for f in j["fragor"]:
        if f.get("granskning") == "kastad" and f["id"] in bank:   # får inte komma tillbaka som reserv
            bank[f["id"]].update(status=PARKERAD, granskare="Kastad av admin på sajten")
    ny["rorda"] = [f["id"] for f in j["fragor"] if rord(f)]
    spara_bank(list(bank.values()))
    (VECKOR / vecka / "omgang.json").write_text(json.dumps(ny, ensure_ascii=False, indent=2), encoding="utf-8")
    return ""


def cmd_visa_omgang(a) -> None:
    mapp = VECKOR / a.vecka
    omg = las_omgang(a.vecka)
    ladda_upp = False
    bank = {q["id"]: q for q in las_bank()}
    # Sajtens läge: finns rundan, är den ett utkast, har Martin börjat granska?
    avbryt = []
    k = sajt_konfig()
    if ar_reserv(a.vecka):
        print("RESERVOMGÅNG: används bara om en veckas frågor saknas på sajten. Ingen runda att kontrollera.")
    elif k is None:
        avbryt.append("sajtens adress och nyckel saknas")
    else:
        import requests
        r = None
        try:
            r = requests.get(k["bas_url"].rstrip("/") + "/api/agent/granskning", headers=UA, timeout=30,
                             params={"vecka": a.vecka, "nyckel": k["nyckel"]})
            j = r.json() if r.status_code == 200 else {}
        except (requests.RequestException, ValueError) as e:
            j = {}
            avbryt.append(f"kunde inte nå sajten: {e}")
        if r is not None and not j and not avbryt:
            avbryt.append(f"sajten svarade {r.status_code}")
        if j:
            borjat = [f["id"] for f in j.get("fragor", []) if rord(f)]
            print(f"SAJTEN: rundan finns: {'ja' if j.get('finns') else 'nej'}, status: {j.get('status', '-')}, "
                  f"granskningen påbörjad: {'ja (' + ', '.join(borjat[:5]) + ')' if borjat else 'nej'}")
            if not j.get("finns"):
                ladda_upp = True
            elif j.get("status") != "utkast":
                print(f"SLUTSATS: REDAN GODKÄND – rundan är inte ett utkast (status {j.get('status')}). Granska inte, se steg 2.")
                (mapp / "misslyckad.txt").unlink(missing_ok=True)   # inget att försöka igen med
                if not (mapp / "granskarrapport.md").exists():
                    (mapp / "granskarrapport.md").write_text("Rundan var redan godkänd när granskaren kördes.\n", encoding="utf-8")
                return
            elif borjat:
                fel = synka_fran_sajten(a.vecka, j)
                if fel:
                    avbryt.append(f"admin har börjat granska och omgången går inte att läsa in från sajten: {fel}")
                else:
                    omg, bank = las_omgang(a.vecka), {q["id"]: q for q in las_bank()}
    rorda = set(omg.get("rorda") or [])
    print("SLUTSATS: " + ("AVBRYT – " + "; ".join(avbryt) if avbryt else "OK att granska")
          + (" – rundan saknas på sajten: gör steg 7 (bygg och ladda upp) även om du inte byter något" if ladda_upp and not avbryt else ""))
    if rorda and not avbryt:
        print("ADMIN HAR BÖRJAT GRANSKA: omgang.json är nu som på sajten. Frågor märkta RÖR INTE är avgjorda av admin – hoppa över dem.")
    for g in GRUPPER:
        svar = []
        print(f"\n===== {g} =====")
        for gg, lapp, qid in omgangens_lappar(omg, a.vecka):
            if gg != g:
                continue
            q = bank.get(qid)
            print(f"\n--- {g} lapp {lapp} ---")
            if not q:
                print(f"  OKÄNT ID {qid} (finns inte i banken)")
                continue
            if qid in rorda:
                print("  RÖR INTE – godkänd eller ändrad av admin på sajten (texten där gäller)")
            print(fraga_text(q, mapp))
            if lapp.isdigit():
                svar.append((lapp, q))
        fyra = "".join(q["ratt"] for _, q in svar if q.get("svarstyp") in ("Flerval", "Bildval", "Musik"))
        artal = [l for l, q in svar if ser_ut_som_artal(ratt_text(q))]
        print(f"\n{g}: rätt svar i lappordning (gemensamma lappar): {fyra}  – {dict(sorted(Counter(fyra).items()))}")
        print(f"{g}: svar som ser ut som årtal (gemensamma lappar): {len(artal)}" + (f" (lapp {', '.join(artal)})" if artal else "")
              + " – kontrollera även den lokala lappen och svar som är årtal i text")


def cmd_reserver(a) -> None:
    omg = las_omgang(a.vecka)
    i_omg = {qid for _, _, qid in omgangens_lappar(omg)} | lasta_ids(a.vecka)
    reserv = ar_reserv(a.vecka)
    sista = "9999" if reserv else (dt.date.fromisoformat(a.vecka) + dt.timedelta(days=6)).isoformat()   # rundan pågår till fredag kl. 20
    lista = [q for q in las_bank() if q["grupp"] == a.grupp and redo(q) and q["id"] not in i_omg
             and (q.get("slinga") or "") == (a.slinga or "")
             and (not a.kategori or q.get("kategori") == a.kategori)
             and not (q.get("giltig_till") and q["giltig_till"] < sista) and not (reserv and q.get("kategori") == "Årstid")]
    lista.sort(key=lambda q: (q.get("status") != "Sparad", q.get("kategori", ""), q["id"]))
    if not lista:
        print("Inga reserver som passar." + (" Prova utan --kategori, eller skriv en ny fråga (GRANSKARE.md steg 6)." if a.kategori else ""))
        return
    print(f"{len(lista)} reserver ({a.grupp}" + (f", {a.kategori}" if a.kategori else "") + (f", {a.slinga}" if a.slinga else ", gemensamma") + "):")
    for q in lista:
        print("\n" + fraga_text(q, VECKOR / a.vecka))


def cmd_parkera(a) -> None:
    mapp = VECKOR / a.vecka
    omg = las_omgang(a.vecka) if a.ersatt_med else {}   # påfyllning: parkeras utan ersättare och utan omgång
    bank = {q["id"]: q for q in las_bank()}
    q = bank.get(a.id)
    if not q:
        sys.exit(f"FEL: {a.id} finns inte i banken")
    if a.id in (omg.get("rorda") or []):
        sys.exit(f"FEL: admin har själv godkänt eller ändrat {a.id} på sajten – den får inte bytas")
    if not a.orsak.strip():
        sys.exit("FEL: ange --orsak (regeln och en kort motivering)")
    ny = None
    if a.ersatt_med:
        ny = bank.get(a.ersatt_med)
        if not ny:
            sys.exit(f"FEL: {a.ersatt_med} finns inte i banken (nya frågor läggs in med fyll --mapp V --fil granskare-nya.json)")
        if not redo(ny):
            sys.exit(f"FEL: {a.ersatt_med} är själv parkerad")
        if ny["grupp"] != q["grupp"] or (ny.get("slinga") or "") != (q.get("slinga") or ""):
            sys.exit(f"FEL: {a.ersatt_med} har inte samma grupp och slinga som {a.id}")
        if a.ersatt_med in {qid for _, _, qid in omgangens_lappar(omg)}:
            sys.exit(f"FEL: {a.ersatt_med} ingår redan i omgången")
        bytt = False
        g = q["grupp"]
        if a.id in omg.get(g, []):
            omg[g][omg[g].index(a.id)] = a.ersatt_med
            bytt = True
        for d in (omg.get("lokala") or {}).values():
            if (d or {}).get(g) == a.id:
                d[g] = a.ersatt_med
                bytt = True
        if not bytt:
            sys.exit(f"FEL: {a.id} ingår inte i omgången – inget att byta")
        (mapp / "omgang.json").write_text(json.dumps(omg, ensure_ascii=False, indent=2), encoding="utf-8")
    q["status"] = PARKERAD
    q["granskare"] = f"{a.orsak.strip()} (granskaren {a.vecka})"
    spara_bank(list(bank.values()))
    logg_fil = mapp / "granskare.json"
    poster = json.loads(logg_fil.read_text(encoding="utf-8")) if logg_fil.exists() else []
    poster.append({"id": a.id, "grupp": q["grupp"], "fraga": q.get("fraga"), "ersatt_med": a.ersatt_med or "",
                   "orsak": a.orsak.strip(), "tid": dt.datetime.now().isoformat(timespec="seconds")})
    logg_fil.write_text(json.dumps(poster, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"PARKERAD: {a.id}" + (f" – ersatt med {a.ersatt_med} i omgang.json" if ny else "")
          + (". Kör bygg och ladda-upp när alla byten är gjorda." if ny else "."))


def cmd_granskad(a) -> None:
    import requests
    fil = Path(a.rapport)
    if not fil.is_absolute():
        fil = ROT / fil
    if not fil.exists():
        sys.exit(f"FEL: rapporten {fil} finns inte")
    rapport = fil.read_text(encoding="utf-8")
    # Markera som misslyckad tills sajten har svarat OK, så att nästa dags körning försöker igen om något går fel här
    miss = VECKOR / a.vecka / "misslyckad.txt"
    miss.write_text(dt.date.today().isoformat(), encoding="utf-8")
    if ar_reserv(a.vecka):
        if not a.misslyckad:
            cmd_bygg(a)
            a.granskad = True
            cmd_ladda_upp(a)
            miss.unlink()
        print("KLART: " + ("reservomgången är markerad som misslyckad och görs om nästa dag" if a.misslyckad else "reservomgången finns på sajten"))
        return
    k = sajt()
    try:
        r = requests.post(k["bas_url"].rstrip("/") + "/api/agent/granskad", params={"nyckel": k["nyckel"]}, headers=UA, timeout=60,
                          json={"vecka": a.vecka, "rapport": rapport, "misslyckad": a.misslyckad})
    except requests.RequestException as e:
        sys.exit(f"FEL: kunde inte nå sajten: {e}")
    try:
        j = r.json()
    except ValueError:
        sys.exit(f"FEL: sajten svarade {r.status_code} utan JSON: {r.text[:300]}")
    if r.status_code != 200 or not j.get("ok"):
        sys.exit(f"FEL ({r.status_code}): {j.get('fel', j)}")
    if not a.misslyckad:
        miss.unlink()
    print(f"KLART: {j.get('meddelande', '')}")


def quizmapp(n: int) -> Path:
    return VECKOR / f"quiz-{n}"


def cmd_quizbestallningar(_a) -> None:
    import requests
    k = sajt()
    r = requests.get(k["bas_url"].rstrip("/") + "/api/agent/quizbestallningar", headers=UA, timeout=60, params={"nyckel": k["nyckel"]})
    if r.status_code != 200:
        sys.exit(f"FEL: sajten svarade {r.status_code}: {r.text[:200]}")
    best = r.json().get("bestallningar") or []
    if not best:
        print("Inga öppna beställningar.")
        return
    for b in best:
        mapp = quizmapp(b["id"])
        mapp.mkdir(parents=True, exist_ok=True)
        (mapp / "bestallning.json").write_text(json.dumps(b, ensure_ascii=False, indent=2), encoding="utf-8")
        tidigare = len(json.loads((mapp / "nya.json").read_text(encoding="utf-8"))) if (mapp / "nya.json").exists() else 0
        print(f"\nBeställning {b['id']} ({b['status']}): {b['antal']} frågor, tema \"{b['tema']}\", {b['grupp']}"
              + (", lokal anknytning" if b["lokal"] else "") + karttext(b)
              + f" – {b['tips']['namn']} ({b['tips']['ort'] or 'ort saknas'}), quiz \"{b['quiz']}\"")
        if b.get("kommentar"):
            print(f"  Önskemål: {b['kommentar']}")
        if b["levererade"] or tidigare:
            print(f"  Redan levererade: {b['levererade']} – nya.json har {tidigare} frågor (fortsätt där du slutade)")
        print(f"  Mapp: {mapp}")


def kartantal(best: dict) -> tuple[int, int]:
    """(punktfrågor, landfrågor) som beställningen vill ha. Beställningar från före 2026-12-21 har bara "karta" (= 1 punktfråga)."""
    if "karta_punkt" in best or "karta_land" in best:
        return int(best.get("karta_punkt") or 0), int(best.get("karta_land") or 0)
    return (1 if best.get("karta") else 0), 0


def karttext(best: dict) -> str:
    p, l = kartantal(best)
    delar = ([f"{p} punktfråga" + ("" if p == 1 else "r")] if p else []) + ([f"{l} landfråga" + ("" if l == 1 else "r")] if l else [])
    return (", " + " och ".join(delar) + " på kartan") if delar else ""


def cmd_quizliknande(a) -> None:
    fil = quizmapp(a.n) / "bestallning.json"
    banken = json.loads(fil.read_text(encoding="utf-8")).get("banken", []) if fil.exists() else []
    t = norm(a.text)
    traffar = [(r, s, f) for r, s, f in liknande(a.text, 0.6)]
    for f in banken:
        r = round(difflib.SequenceMatcher(None, t, norm(f)).ratio(), 2)
        if r >= 0.6:
            traffar.append((r, "quizbanken", f))
    print("\n".join(f"{r}  [{s}]  {f}" for r, s, f in sorted(traffar, reverse=True)) or "Inga liknande frågor.")


def kontrollera_quizfraga(q: dict, mapp: Path, best: dict) -> list[str]:
    fel = []
    if not q.get("id") or not q.get("fraga"):
        fel.append("id och fraga krävs")
    typ = q.get("svarstyp", "Flerval")
    if typ == "Flerval":
        alt = q.get("alt") or {}
        if sorted(alt) != list(ALT4) or any(not str(v).strip() for v in alt.values()) or q.get("ratt") not in ALT4:
            fel.append("behöver exakt alternativen A–D och ett rätt svar A–D")
        elif max(len(str(v)) for v in alt.values()) > 60:
            fel.append("alternativen är för långa (högst ca 40 tecken, aldrig över 60)")
    elif typ == "GeoPunkt":
        if not kartantal(best)[0]:
            fel.append("beställningen ville inte ha någon punktfråga")
        if not isinstance(q.get("lat"), (int, float)) or not isinstance(q.get("lon"), (int, float)):
            fel.append("punktfrågan behöver lat och lon")
        if not isinstance(q.get("grans_km"), (int, float)) or q["grans_km"] <= 0:
            fel.append("punktfrågan behöver grans_km")
    elif typ == "GeoOmråde":
        if not kartantal(best)[1]:
            fel.append("beställningen ville inte ha någon landfråga")
        if not re.fullmatch(r"[A-Z]{2}", str(q.get("ratt") or "")):
            fel.append("landfrågan behöver landskoden i ratt (två versaler enligt ISO 3166-1, t.ex. NO)")
        if q.get("lat") is not None or q.get("alt"):
            fel.append("landfrågan ska inte ha lat/lon eller alternativ – bara landskoden i ratt")
    else:
        fel.append(f"svarstyp {typ} används inte i quiz (Flerval, GeoPunkt eller GeoOmråde)")
    if not q.get("bild") or not (mapp / "media" / q["bild"]).exists():
        fel.append(f"bilden {q.get('bild') or '(saknas)'} finns inte i {mapp / 'media'}")
    elif not q.get("bildlicens"):
        fel.append("bildlicens saknas")
    if len(q.get("kallor") or []) < 2:
        fel.append("minst två källor krävs")
    if q.get("lokal") and not best.get("lokal"):
        fel.append("beställningen ville inte ha lokala frågor")
    return fel


def cmd_quizskicka(a) -> None:
    import base64
    import requests
    k = sajt()
    mapp = quizmapp(a.n)
    best = json.loads((mapp / "bestallning.json").read_text(encoding="utf-8"))
    nya = json.loads((mapp / "nya.json").read_text(encoding="utf-8"))
    vanliga = [q for q in nya if q.get("svarstyp", "Flerval") == "Flerval"]
    alla_fel = {q.get("id", "?"): f for q in nya if (f := kontrollera_quizfraga(q, mapp, best))}
    if len(vanliga) > best["antal"]:
        alla_fel["(beställningen)"] = [f"{len(vanliga)} fyrval, men bara {best['antal']} beställdes"]
    for typ, namn, antal in (("GeoPunkt", "punktfrågor", kartantal(best)[0]), ("GeoOmråde", "landfrågor", kartantal(best)[1])):
        n = sum(1 for q in nya if q.get("svarstyp") == typ)
        if n > antal:
            alla_fel["(beställningen)"] = alla_fel.get("(beställningen)", []) + [f"{n} {namn}, men bara {antal} beställdes"]
    if len({q.get("id") for q in nya}) != len(nya):
        alla_fel["(beställningen)"] = alla_fel.get("(beställningen)", []) + ["två frågor har samma id"]
    if alla_fel:
        for i, f in alla_fel.items():
            print(f"FEL {i}: " + "; ".join(f))
        sys.exit("Inget skickades. Rätta nya.json och kör igen.")
    skickade = 0
    for q in nya:
        data = {key: q.get(key) for key in ("id", "kategori", "svarstyp", "fraga", "alt", "ratt", "lat", "lon", "grans_km",
                                             "visste_du_att", "bildlicens", "kallor", "lokal")}
        data["bestallning_id"] = best["id"]
        data["bild_base64"] = base64.b64encode((mapp / "media" / q["bild"]).read_bytes()).decode()
        r = requests.post(k["bas_url"].rstrip("/") + "/api/agent/quizfraga", params={"nyckel": k["nyckel"]}, json=data, headers=UA, timeout=120)
        svar = r.json() if r.headers.get("content-type", "").startswith("application/json") else {"fel": r.text[:200]}
        if r.status_code != 200:
            sys.exit(f"FEL vid {q['id']}: {r.status_code} {svar.get('fel')} – {skickade} skickade. Rätta och kör igen (skickade hoppas över).")
        if not svar.get("redan"):
            skickade += 1
            logga({"id": q["id"], "vecka": f"quiz-{best['id']}", "grupp": best["grupp"], "kategori": q.get("kategori", ""),
                   "svarstyp": q.get("svarstyp", "Flerval"), "fraga": q["fraga"], "ratt": ratt_text(q), "status": "quiz",
                   "datum": dt.date.today().isoformat()})
        print(f"{q['id']}: " + ("redan skickad tidigare" if svar.get("redan") else "skickad" + (" (i quizet)" if svar.get("i_quizet") else " (bara i banken – quizet var låst)")))
    print(f"KLART: {skickade} nya frågor skickade till beställning {best['id']}. Avsluta med quizklar {best['id']}.")


def cmd_quizklar(a) -> None:
    import requests
    k = sajt()
    r = requests.post(k["bas_url"].rstrip("/") + "/api/agent/quizklar", params={"nyckel": k["nyckel"]}, headers=UA, timeout=60,
                      json={"bestallning_id": a.n, "meddelande": a.meddelande or "", "misslyckad": a.misslyckad})
    print(r.status_code, r.text[:300])


# ---------------------------------------------------------------- main
def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    s = p.add_subparsers(dest="cmd", required=True)
    x = s.add_parser("vecka"); x.add_argument("--granskare", action="store_true"); x.set_defaults(f=cmd_vecka)
    s.add_parser("tips").set_defaults(f=cmd_tips)
    s.add_parser("granskning").set_defaults(f=cmd_granskning)
    x = s.add_parser("status"); x.add_argument("--vecka"); x.set_defaults(f=cmd_status)
    x = s.add_parser("bild"); x.add_argument("commons"); x.add_argument("ut"); x.add_argument("--vecka", required=True); x.set_defaults(f=cmd_bild)
    x = s.add_parser("bildsok"); x.add_argument("sokord", nargs="?", default=""); x.add_argument("--kategori")
    x.add_argument("--kalla", choices=["alla", "commons", "openverse"], default="alla")
    x.add_argument("--antal", type=int, default=12); x.set_defaults(f=cmd_bildsok)
    x = s.add_parser("spotify"); x.add_argument("lank"); x.add_argument("--svar", nargs="*"); x.set_defaults(f=cmd_spotify)
    x = s.add_parser("liknande"); x.add_argument("text"); x.add_argument("--art", action="store_true"); x.set_defaults(f=cmd_liknande)
    x = s.add_parser("lappar"); x.add_argument("--vecka", required=True); x.set_defaults(f=cmd_lappar)
    x = s.add_parser("bygg"); x.add_argument("--vecka", required=True); x.set_defaults(f=cmd_bygg)
    x = s.add_parser("ladda-upp"); x.add_argument("--vecka", required=True); x.set_defaults(f=cmd_ladda_upp)
    x = s.add_parser("fyll"); x.add_argument("--mapp", required=True); x.add_argument("--fil"); x.add_argument("--prova", action="store_true"); x.set_defaults(f=cmd_fyll)
    x = s.add_parser("visa-omgang"); x.add_argument("--vecka", required=True); x.set_defaults(f=cmd_visa_omgang)
    x = s.add_parser("visa-pafyllning"); x.add_argument("--mapp", required=True); x.set_defaults(f=cmd_visa_pafyllning)
    x = s.add_parser("reserver"); x.add_argument("--vecka", required=True); x.add_argument("--grupp", required=True, choices=GRUPPER)
    x.add_argument("--kategori"); x.add_argument("--slinga"); x.set_defaults(f=cmd_reserver)
    x = s.add_parser("parkera"); x.add_argument("id"); x.add_argument("--vecka", required=True); x.add_argument("--orsak", required=True)
    x.add_argument("--ersatt-med", dest="ersatt_med"); x.set_defaults(f=cmd_parkera)
    x = s.add_parser("granskad"); x.add_argument("--vecka", required=True); x.add_argument("--rapport", required=True)
    x.add_argument("--misslyckad", action="store_true"); x.set_defaults(f=cmd_granskad)
    s.add_parser("quizbestallningar").set_defaults(f=cmd_quizbestallningar)
    x = s.add_parser("quizliknande"); x.add_argument("n", type=int); x.add_argument("text"); x.set_defaults(f=cmd_quizliknande)
    x = s.add_parser("quizskicka"); x.add_argument("n", type=int); x.set_defaults(f=cmd_quizskicka)
    x = s.add_parser("quizklar"); x.add_argument("n", type=int); x.add_argument("--meddelande", default="")
    x.add_argument("--misslyckad", action="store_true"); x.set_defaults(f=cmd_quizklar)
    a = p.parse_args()
    a.f(a)


if __name__ == "__main__":
    main()
