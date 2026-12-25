"""PDFs with invented sentences for the tests of the page reader (web/tests/Fixtures/madad/pages): the texts of texts.json,
printed by LibreOffice in several fonts, a table of prices for each language, and a scan (a picture only).

    python3 samples.py <texts.json> <out> <pdftoppm>

Needs soffice, the fonts below and Pillow. The names are <program>-<language>-<font>.pdf; a table's program is "lotable"."""
import json, pathlib, subprocess, sys, tempfile
from xml.sax.saxutils import escape

texts = json.loads(pathlib.Path(sys.argv[1]).read_text(encoding="utf-8"))
out, pdftoppm = pathlib.Path(sys.argv[2]), sys.argv[3]
out.mkdir(parents=True, exist_ok=True)
FONTS = {
    "ar": ["Noto Naskh Arabic", "Amiri", "Scheherazade New", "DejaVu Sans"],
    "ur": ["Noto Nastaliq Urdu", "Noto Naskh Arabic", "Scheherazade New"],
    "en": ["Liberation Serif", "Liberation Sans"],
}
COUNTRY = {"ar": "SA", "ur": "PK", "en": "US"}
NAMES = " ".join(f'xmlns:{p}="urn:oasis:names:tc:opendocument:xmlns:{n}:1.0"' for p, n in
                 (("office", "office"), ("style", "style"), ("text", "text"), ("table", "table"), ("fo", "xsl-fo-compatible"), ("svg", "svg-compatible")))


def document(lang, font, body):
    way = "lr-tb" if lang == "en" else "rl-tb"
    lang_props = f'fo:language="{lang}" fo:country="{COUNTRY[lang]}"' if lang == "en" else f'style:language-complex="{lang}" style:country-complex="{COUNTRY[lang]}"'
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<office:document {NAMES} office:version="1.3" office:mimetype="application/vnd.oasis.opendocument.text">
<office:font-face-decls><style:font-face style:name="F" svg:font-family="'{font}'"/></office:font-face-decls>
<office:automatic-styles>
<style:style style:name="P" style:family="paragraph"><style:paragraph-properties fo:text-align="start" style:writing-mode="{way}" fo:margin-bottom="0.3cm"/>
<style:text-properties style:font-name="F" style:font-name-complex="F" fo:font-size="13pt" style:font-size-complex="13pt" {lang_props}/></style:style>
<style:style style:name="T" style:family="table"><style:table-properties style:writing-mode="{way}" table:border-model="collapsing"/></style:style>
<style:style style:name="C" style:family="table-cell"><style:table-cell-properties fo:border="0.5pt solid #000000" fo:padding="0.15cm"/></style:style>
</office:automatic-styles>
<office:body><office:text>{body}</office:text></office:body></office:document>"""


def paragraphs(lines):
    return "".join(f'<text:p text:style-name="P">{escape(line)}</text:p>' for line in lines)


def table(cells):
    """Rows of four; the last row is a name over three columns and the whole amount."""
    def cell(text, span=1):
        wide = f' table:number-columns-spanned="{span}"' if span > 1 else ""
        return f'<table:table-cell table:style-name="C"{wide}><text:p text:style-name="P">{escape(text)}</text:p></table:table-cell>' + "<table:covered-table-cell/>" * (span - 1)
    rows = ["".join(cell(c) for c in cells[i:i + 4]) for i in range(0, len(cells) - 2, 4)] + [cell(cells[-2], 3) + cell(cells[-1])]
    return '<table:table table:name="Prices" table:style-name="T"><table:table-column table:number-columns-repeated="4"/>' + "".join(f"<table:table-row>{r}</table:table-row>" for r in rows) + "</table:table>" + paragraphs([""])


with tempfile.TemporaryDirectory() as work:
    work = pathlib.Path(work)
    for lang, fonts in FONTS.items():
        for font in fonts:
            (work / f"lo-{lang}-{font.replace(' ', '')}.fodt").write_text(document(lang, font, paragraphs(texts[lang])), encoding="utf-8")
        (work / f"lotable-{lang}-{fonts[0].replace(' ', '')}.fodt").write_text(document(lang, fonts[0], table(texts[f"table-{lang}"])), encoding="utf-8")
    subprocess.run(["soffice", f"-env:UserInstallation=file://{work}/profile", "--headless", "--convert-to", "pdf", "--outdir", str(out),
                    *map(str, sorted(work.glob("*.fodt")))], check=True)

    # A scan: the Arabic page as one grey picture, no letter in the file.
    from PIL import Image
    subprocess.run([pdftoppm, "-r", "110", "-gray", "-png", "-singlefile", str(out / "lo-ar-NotoNaskhArabic.pdf"), str(work / "scan")], check=True)
    Image.open(work / "scan.png").convert("L").save(out / "scan-ar-picture.pdf", "PDF", resolution=110, quality=60)
print("\n".join(f"{p.name} {p.stat().st_size}" for p in sorted(out.glob("*.pdf"))))
