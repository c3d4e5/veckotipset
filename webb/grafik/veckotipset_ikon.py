"""Ritar Veckotipsets appikoner från märket i veckotipset-marke.svg (grafisk profil 2026-12-18:
å, prickad stig, två gula bockar och ett gult hjärta på Ånblå #12416B).
SVG:erna renderas med Chrome headless och skalas ner med Pillow.
Användning: python veckotipset_ikon.py <assets-mapp>"""
import os
import re
import subprocess
import sys
import tempfile
from PIL import Image

HAR = os.path.dirname(os.path.abspath(__file__))
CHROME = r'C:\Program Files\Google\Chrome\Application\chrome.exe'
BLA = '#12416B'
HJARTA = 'M96 44 C80 34 76 23 81 16.5 C86 10.5 93.5 12 96 18 C98.5 12 106 10.5 111 16.5 C116 23 112 34 96 44 Z'


def motiv() -> str:
    """Allt i märket utom den rundade blå bakgrunden."""
    s = open(os.path.join(HAR, 'veckotipset-marke.svg'), encoding='utf-8').read()
    inne = re.search(r'<svg[^>]*>([\s\S]*)</svg>', s).group(1)
    return re.sub(r'<rect [^>]*/>', '', inne, count=1)


def svg(innehall: str) -> str:
    return f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120" width="1024" height="1024">{innehall}</svg>'


def helyta(skala: float) -> str:
    """Hel blå yta (inga rundade hörn), motivet skalat runt mitten."""
    return svg(f'<rect width="120" height="120" fill="{BLA}"/>'
               f'<g transform="translate(60 60) scale({skala}) translate(-60 -60)">{motiv()}</g>')


def rendera(kod: str) -> Image.Image:
    with tempfile.TemporaryDirectory() as tmp:
        kalla, ut = os.path.join(tmp, 'ikon.svg'), os.path.join(tmp, 'ikon.png')
        open(kalla, 'w', encoding='utf-8').write(kod)
        subprocess.run([CHROME, '--headless=new', '--disable-gpu', '--hide-scrollbars',
                        '--default-background-color=00000000', '--window-size=1024,1024',
                        '--screenshot=' + ut, 'file:///' + kalla.replace('\\', '/')],
                       check=True, capture_output=True)
        return Image.open(ut).convert('RGBA')


def main(mapp: str):
    vanlig = rendera(open(os.path.join(HAR, 'veckotipset-marke.svg'), encoding='utf-8').read()
                     .replace('width="512" height="512"', 'width="1024" height="1024"'))
    vanlig.resize((512, 512), Image.LANCZOS).save(f'{mapp}/ikon-512.png')
    vanlig.resize((192, 192), Image.LANCZOS).save(f'{mapp}/ikon-192.png')
    # maskerbar: hela ytan fylld, motivet inom säkra zonen (cirkel med 80 % diameter)
    rendera(helyta(0.72)).resize((512, 512), Image.LANCZOS).save(f'{mapp}/ikon-maskable-512.png')
    # iPhone rundar själv hörnen och vill ha en ogenomskinlig bild
    rendera(helyta(0.9)).convert('RGB').resize((180, 180), Image.LANCZOS).save(f'{mapp}/apple-touch-icon.png')
    # notismärket på Android: bara formen räknas, vit på genomskinligt – hjärtat
    badge = svg(f'<g transform="translate(60 60) scale(2.7) translate(-96 -27)">'
                f'<path d="{HJARTA}" fill="#FFFFFF"/></g>')
    rendera(badge).resize((96, 96), Image.LANCZOS).save(f'{mapp}/notis-badge.png')


if __name__ == '__main__':
    main(sys.argv[1])
