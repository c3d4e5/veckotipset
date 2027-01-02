"""Ronneby-tipsets A4-plakat som PDF (Chrome headless). Kör: python webb/grafik/ronneby_plakat.py
Skapar två versioner i utskrift/: testperiod (gratis, inga priser än) och ordinarie. Behöver opencv-python och nät (typsnitt)."""
import subprocess, sys, tempfile
from pathlib import Path
import cv2

ROT = Path(__file__).resolve().parents[2]
QR_ADRESS = "https://veckotipset.cedconab.se/ronneby"   # byt när den riktiga domänen finns
QR_RESULTAT = QR_ADRESS + "/resultat"   # visar alltid det senast publicerade resultatet
CHROME = r"C:\Program Files\Google\Chrome\Application\chrome.exe"
marke = (ROT / "Städer/Ronneby-tipset/Logga/ronneby-tipset-marke-kram.svg").read_text(encoding="utf-8").replace('viewBox="0 0 120 120" width="1024" height="1024"', 'viewBox="10 22 100 83"')


def qr_svg(text):
    p = cv2.QRCodeEncoder_Params(); p.correction_level = cv2.QRCodeEncoder_CORRECT_LEVEL_Q
    m = cv2.QRCodeEncoder_create(p).encode(text)
    ys, xs = (m == 0).nonzero(); m = m[ys.min():ys.max() + 1, xs.min():xs.max() + 1]; n = len(m)
    d = "".join(f"M{x} {y}h1v1h-1z" for y in range(n) for x in range(n) if m[y][x] == 0)
    return f'<svg viewBox="-4 -4 {n+8} {n+8}" shape-rendering="crispEdges"><path d="{d}" fill="#15202B"/></svg>'


CSS = """
@page{size:A4;margin:0}*{box-sizing:border-box;margin:0;padding:0}
html{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{width:210mm;height:297mm;overflow:hidden;font-family:Inter,'Segoe UI',sans-serif;color:#15202B;background:#fff;display:flex;flex-direction:column}
h1,h2,.stor{font-family:'Bricolage Grotesque','Segoe UI',sans-serif;font-weight:800;letter-spacing:-.02em}
header{background:#124232;color:#fff;padding:11mm 15mm 8mm;display:grid;grid-template-columns:1fr 58mm;gap:8mm;align-items:center}
.logga{display:flex;align-items:center;gap:4mm;color:#E6D3B5;font-size:21pt;line-height:1}.logga svg{width:23mm}
h1{font-size:38pt;line-height:1;margin:8mm 0 5mm}
.ingress{font-size:14pt;line-height:1.42;color:#fff}
.qr{background:#fff;border-radius:5mm;padding:2mm 2mm 4mm;text-align:center;color:#124232}.qr svg{display:block;width:100%}
.qr .stor{font-size:15pt;line-height:1.1}.qr p{font-size:10.5pt;margin-top:1mm}
.test{background:#F2B632;color:#15202B;padding:3.6mm 15mm;font-size:13pt;line-height:1.35}
main{flex:1;min-height:0;padding:3mm 15mm 0;display:flex;flex-direction:column;justify-content:space-evenly}
h2{color:#124232;font-size:20pt;line-height:1.15;margin-bottom:3mm}
.steg{display:grid;grid-template-columns:repeat(3,1fr);gap:8mm}.steg>div{border-top:1mm solid #124232;padding-top:3mm}
.steg .stor{font-size:15pt;color:#124232;margin-bottom:1mm}.steg p{font-size:12pt;line-height:1.4}
dl{display:grid;grid-template-columns:36mm 1fr;font-size:12.5pt;line-height:1.38}
dt,dd{padding:1.7mm 0;border-bottom:.25mm solid #d9cfbd}dt{font-weight:700;color:#124232}dl>:nth-last-child(-n+2){border:0}
.res{display:flex;align-items:center;justify-content:space-between;gap:8mm;border:.5mm solid #124232;border-radius:5mm;padding:0 2mm 0 7mm}
.res h2{margin-bottom:1mm}.res p{font-size:14pt;line-height:1.35}.res svg{width:33mm;flex:none}
footer{background:#E6D3B5;color:#124232;padding:6mm 15mm 9mm;margin-top:3mm}
footer .stor{font-size:23pt;line-height:1.1;margin-bottom:2mm}footer p{font-size:12.5pt;line-height:1.42;color:#15202B}
"""


def sida(test):
    remsa = '<div class="test"><b>Just nu är det testperiod.</b> Alla går gratis, och vi delar inte ut några priser än.</div>' if test else ""
    avgift = "Gratis nu. Efter testperioden: vuxna 30 kr per runda, barn gratis." if test else "Vuxna 30 kr per runda. Barn går gratis."
    return f"""<!doctype html><html lang="sv"><meta charset="utf-8"><title>Ronneby-tipset – plakat</title>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:wght@800&family=Inter:wght@400;700&display=block" rel="stylesheet"><style>{CSS}</style>
<header><div><div class="logga stor">{marke}<span>Ronneby-<br>tipset</span></div>
<h1>Tipspromenad<br>i&nbsp;Brunnsskogen</h1>
<p class="ingress">13 frågor längs elljusspåret, ungefär 2,5 km. Nya frågor varje lördag, för både vuxna och barn.</p></div>
<div class="qr">{qr_svg(QR_ADRESS)}<div class="stor">Direkt till<br>Ronneby-tipset</div></div></header>{remsa}
<main><section><h2>Så går det till</h2><div class="steg">
<div><div class="stor">Hitta en lapp</div><p>Lapparna sitter längs elljusspåret. Börja vid vilken du vill.</p></div>
<div><div class="stor">Skanna och svara</div><p>Rikta mobilkameran mot QR-koden och svara på frågan.</p></div>
<div><div class="stor">Gå vidare</div><p>Fortsätt till nästa lapp tills du har svarat på alla 13.</p></div></div></section>
<section><h2>Regler</h2><dl>
<dt>Öppet</dt><dd>Lördag till fredag kl. 20.00. Du kan gå rundan en gång per vecka.</dd>
<dt>Avgift</dt><dd>{avgift}</dd>
<dt>Barn</dt><dd>Egna frågor och egen topplista. Barn kan svara på en vuxens mobil.</dd>
<dt>Vinnare</dt><dd>Flest poäng vinner. Har flera vuxna lika många vinner den som var närmast på veckans geografifråga.</dd>
</dl></section>
<section class="res"><div><h2>Resultat</h2><p>Förra veckans resultat och topplistan hittar du här.</p></div>{qr_svg(QR_RESULTAT)}</section></main>
<footer><div class="stor">Överskottet går till ungdomar i Ronneby</div>
<p>Priserna köps hos lokala handlare. Det som blir över går till välgörande ändamål för unga, till exempel en idrottsklubb eller en fritidsgård.</p></footer></html>"""


if __name__ == "__main__":
    for namn, test in (("ronneby-tipset-plakat-A4-testperiod", True), ("ronneby-tipset-plakat-A4", False)):
        with tempfile.TemporaryDirectory(ignore_cleanup_errors=True) as t:
            f = Path(t) / "p.html"; f.write_text(sida(test), encoding="utf-8"); pdf = Path(t) / "p.pdf"
            subprocess.run([CHROME, "--headless=new", "--disable-gpu", f"--user-data-dir={t}/prof", "--no-pdf-header-footer",
                            "--virtual-time-budget=8000", f"--print-to-pdf={pdf}", f.as_uri()], check=True, capture_output=True, timeout=90)
            ut = ROT / "utskrift" / f"{namn}.pdf"; ut.write_bytes(pdf.read_bytes()); print(ut)
            import time; time.sleep(1)
