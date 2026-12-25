"""Layer 3: real calls. A call has two sides, each with a sound of its own: A, who called and recorded, and B. One native writes down what was said,
a second one checks every line. This program hears the call the way the app does and prints the table of layers 1 and 2: every kind of talk alone,
the locked calls apart, and beside every number how many calls, people, lines and facts it stands on.

    python3 layer3.py take CALL-AE-01 --part open --people AR-AE-03,AR-AE-04 --sound a.wav b.wav     (or one file with two channels: left A, right B)
                           [--companies Soniox,Microsoft]     who may get the sound, as the permission says. Without it: nobody, only this computer
    python3 layer3.py sheet CALL-AE-01 --writer back.xlsx       the first native's sheet comes in, and the sheet for the second one is made
    python3 layer3.py sheet CALL-AE-01 --checker back.xlsx      the second native's sheet comes in
    python3 layer3.py sheet CALL-AE-01                          which lines are still open
    python3 layer3.py count --ear1 A --ear2 B [--others C,D] [--locked] [--one-native] [--out <folder>]
    python3 layer3.py due                                       what has to be deleted. Ends with 1 when something is due

Everything that is made from a call (answers of the engines, rows, sound in between) stays in its own folder on the encrypted disk. So on its delete
day one folder goes, and nothing is left. What is printed is codes, line numbers and counts: never a name, a path or a word, also when something
breaks. --invented --root <folder> is for sound that no person ever spoke."""
from __future__ import annotations

import argparse
import csv
import hashlib
import io
import itertools
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import traceback
import zipfile
import zlib
from collections import Counter, defaultdict
from contextlib import contextmanager
from dataclasses import dataclass, field, replace
from datetime import date, datetime, timedelta
from pathlib import Path
from xml.etree import ElementTree
from xml.parsers import expat
from xml.sax.saxutils import escape

import numpy as np

import bench
import bench_score
import ears
from common import RULES, key_facts
from counting import COUNT, count as lined_up, letters
from degrade import load, save
from path_full import Path as Way
from record import read_call, score_rows
from tape import RATE

VOLUME = Path("/Volumes/madad-people")
LAST_DAY = "2027-12-31"                  # the permission text promises that everything is gone after this day
TALKS = {"AE": ("Emirati", "ar"), "SA": ("Saudi", "ar"), "QA": ("Qatari", "ar"), "KW": ("Kuwaiti", "ar"), "OM": ("Omani", "ar"), "UR": ("Urdu", "ur"),
         "AR-EN": ("Gulf Arabic mixed with English", "ar"), "UR-EN": ("Urdu mixed with English", "ur")}
CALL = re.compile(rf"CALL-({'|'.join(TALKS)})-\d{{2,3}}")
PERSON = re.compile(r"(AR-(AE|SA|QA|KW|OM|BH)|UR|EN-PK|EN-GULF)-\d{2,3}")
COMPANY = re.compile(r"[^\W_][\w .&-]{0,38}[\w.]")
SIDES = {"me": "A", "them": "B"}
SOUND = {"me": "a.wav", "them": "b.wav"}


class Refused(Exception):
    """Its text is printed. So it never holds anything that came from a file, a folder or the command line, except a code that was checked."""


# ---------------------------------------------------------------- the sheet
COLUMNS = {"line": ("Line", "رقم السطر", "سطر نمبر"), "who": ("Who speaks", "من يتكلم", "کون بول رہا ہے"), "time": ("Time", "الوقت", "وقت"), "words": ("The words", "الكلام", "الفاظ"),
           "numbers": ("Numbers in digits", "الأرقام", "نمبر ہندسوں میں"), "cannot": ("I cannot tell", "لا أقدر أحدد", "سمجھ نہیں آیا"), "checked": ("Heard and checked", "سمعته وراجعته", "سن کر چیک کیا")}
WIDTH = {"line": 11, "who": 14, "time": 9, "words": 72, "numbers": 26, "cannot": 16, "checked": 19}
FILLED = ("who", "words", "numbers", "cannot", "checked")
TITLE = {"ar": ("كتابة الكلام", "مراجعة الكلام"), "ur": ("گفتگو لکھنا", "گفتگو چیک کرنا")}
NOT_READ = {"ar": "لم يراجع متحدث أصلي هذه الصياغة بعد", "ur": "یہ عبارت ابھی کسی اہلِ زبان نے چیک نہیں کی"}
HOW = {
    "ar": {"writer": ["اسمع كل سطر واكتب الكلام كما قيل بالضبط، باللهجة نفسها. لا تصحّح ولا تختصر."],
           "checker": ["شخص آخر كتب هذه السطور. اسمع كل سطر، وإذا وجدت خطأ فصحّحه في مكانه.",
                       "بعد كل سطر سمعته ضع x في الخانة الأخيرة، حتى لو لم تغيّر شيئاً. السطر الذي بدون x لا يُحسب."],
           "both": ["في خانة «الأرقام» اكتب كل رقم بالأرقام ومعه ما يُعدّ، وبينها فاصلة ومسافة: 15000 درهم، 30%، 3:30",
                    "إذا لم تفهم كلمة، حتى لو كلمة واحدة، ضع x في خانة «لا أقدر أحدد». لا تخمّن.",
                    "إذا لم يكن في السطر كلام (ضحك أو ضجيج فقط)، اكتب - في خانة «الكلام».",
                    "A هو من اتصل، وB هو الشخص الثاني. إذا سمعت في السطر صوتاً آخر أو الاثنين معاً، اكتب A+B في خانة «من يتكلم»."]},
    "ur": {"writer": ["ہر سطر سنیں اور الفاظ بالکل ویسے ہی لکھیں جیسے بولے گئے۔ نہ درست کریں، نہ مختصر کریں۔"],
           "checker": ["یہ سطریں کسی اور نے لکھی ہیں۔ ہر سطر سنیں، اور جہاں غلطی ہو وہیں درست کر دیں۔",
                       "ہر سطر سننے کے بعد آخری خانے میں x لکھیں، چاہے کچھ نہ بدلا ہو۔ جس سطر میں x نہیں، وہ گنی نہیں جاتی۔"],
           "both": ["«نمبر ہندسوں میں» کے خانے میں ہر نمبر ہندسوں میں لکھیں، ساتھ میں چیز کا نام، بیچ میں کوما اور جگہ: 15000 روپے، 30%، 3:30",
                    "اگر ایک لفظ بھی سمجھ نہ آئے تو «سمجھ نہیں آیا» کے خانے میں x لکھیں۔ اندازہ نہ لگائیں۔",
                    "اگر سطر میں کوئی بات نہیں (صرف ہنسی یا شور)، تو «الفاظ» کے خانے میں - لکھیں۔",
                    "A نے کال کی، B دوسرا شخص ہے۔ اگر سطر میں کوئی اور آواز ہو یا دونوں ایک ساتھ بولیں، تو «کون بول رہا ہے» میں A+B لکھیں۔"]}}
MISSED = {"ar": "اسمع المكالمة كاملة مرة أخرى. هل يتكلم أحد في مكان ليس له سطر؟ اكتب هنا الوقت ومن يتكلم والكلام. إذا لم تجد شيئاً، اكتب - في خانة «الكلام».",
          "ur": "پوری کال ایک بار پھر سنیں۔ کیا کہیں کوئی بولتا ہے اور اس کی کوئی سطر نہیں؟ یہاں وقت، کون بول رہا ہے اور الفاظ لکھیں۔ اگر ایسا کچھ نہیں، تو «الفاظ» کے خانے میں - لکھیں۔"}
MISSED_EN = "Listen to the whole call again. Somebody speaks and there is no line? Write the time, who speaks and the words here. If there is nothing, write - under “The words”."
FREE = 12                                # empty rows for that at the end of every sheet
ADDED = {"writer": "W", "checker": "C"}  # W1 was added by the first native, C1 by the second one
LEFT_FILE = "left-out.json"              # in the folder of the call: how many rows of each native's sheet were left out
NOTHING = ("-", "–", "—", "_", "ـ")
MAIN = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
REL = "http://schemas.openxmlformats.org/officeDocument/2006/relationships"
PACKAGE = "http://schemas.openxmlformats.org/package/2006"
HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n'
PART_LIMIT, SHEET_LIMIT = 20_000_000, 60_000_000     # bytes when unpacked: one part of a sheet, and all that is read of it. 1,200 lines make 600,000
HIDDEN = re.compile("[\u200b\u200e\u200f\u061c\u202a-\u202e\u2066-\u2069\ufeff\x00-\x08\x0b\x0c\x0e-\x1f]")


@dataclass
class Row:
    who: str = ""
    words: str = ""
    numbers: str = ""
    cannot: str = ""
    checked: str = ""
    time: str = ""                                      # only in the rows for talk that has no line: there the native writes it


@dataclass
class Sheet:
    rows: dict[int, Row] = field(default_factory=dict)
    double: set[int] = field(default_factory=set)       # the same line twice, with something else in it
    unknown: int = 0                                    # rows without a line number
    extra: dict[str, Row] = field(default_factory=dict) # somebody speaks and there is no line: only the rows that are filled in
    free: int = 0                                       # and how many of these rows are still empty


def clean(cell: str) -> str:
    return " ".join(HIDDEN.sub("", cell).split())


def even(text: str) -> str:
    return " ".join(letters(w) for w in clean(text).split())


def digits(text: str) -> str:
    return "".join(str(int(c)) if c.isdecimal() else c for c in text).translate(str.maketrans("٬٫،", ",.,"))


def write_sheet(place: Path, code: str, lang: str, lines: list[dict], role: str, filled: dict[int, Row] | None = None, extra: dict[str, Row] | None = None) -> None:
    """A table file from right to left. Every cell to fill is text: otherwise Excel turns 15/1 into a day and 30% into 0.3. The file is always
    written here, also when a filled one comes in: table programs write the name of their user into a file. At the end stand the rows for talk that
    has no line: the filled ones (extra), and new empty ones."""
    keys = [k for k in COLUMNS if role == "checker" or k != "checked"]
    top = [f"{TITLE[lang][role == 'checker']} · {code}", *HOW[lang][role], *HOW[lang]["both"], f"{NOT_READ[lang]} · The wording has not been checked by a native speaker yet"]
    head, last, texts = len(top) + 1, "ABCDEFG"[len(keys) - 1], {}
    cell = lambda col, row, value, style: f'<c r="{col}{row}" s="{style}" t="s"><v>{texts.setdefault(value, len(texts))}</v></c>' if value else f'<c r="{col}{row}" s="{style}"/>'
    rows = [f'<row r="{n}" ht="{26 if n == 1 else 19}" customHeight="1">{cell("A", n, t, 1 if n == 1 else 3 if n == len(top) else 2)}</row>' for n, t in enumerate(top, 1)]
    native = 1 if lang == "ar" else 2
    rows.append(f'<row r="{head}" ht="36" customHeight="1">' + "".join(cell("ABCDEFG"[i], head, f"{COLUMNS[k][native]}\n{COLUMNS[k][0]}", 4) for i, k in enumerate(keys)) + "</row>")
    for r, line in enumerate(lines, head + 1):
        x, shade = (filled or {}).get(line["n"], Row(who=SIDES[line["side"]])), 0 if line["side"] == "me" else 2
        value = {"line": str(line["n"]), "who": x.who or SIDES[line["side"]], "time": f"{line['start_ms'] // 60000:02}:{line['start_ms'] // 1000 % 60:02}", "words": x.words, "numbers": x.numbers,
                 "cannot": x.cannot, "checked": x.checked}
        rows.append(f'<row r="{r}">' + "".join(cell("ABCDEFG"[i], r, value[k], (6 if k in FILLED else 5) + shade) for i, k in enumerate(keys)) + "</row>")
    more, below = dict(extra or {}), head + len(lines) + 1
    more |= dict.fromkeys(itertools.islice((x for n in itertools.count(1) if (x := f"{ADDED[role]}{n}") not in more), FREE), Row())
    rows.append(f'<row r="{below}" ht="60" customHeight="1">{cell("A", below, f"{MISSED[lang]}\n{MISSED_EN}", 4)}</row>')
    for r, (label, x) in enumerate(more.items(), below + 1):
        rows.append(f'<row r="{r}">' + "".join(cell("ABCDEFG"[i], r, label if k == "line" else getattr(x, k), 5 if k == "line" else 6) for i, k in enumerate(keys)) + "</row>")
    side = '<alignment horizontal="right" vertical="center" wrapText="{}" readingOrder="2"/>'
    style = lambda font, fill, border, wrap, open_=False: (f'<xf numFmtId="49" fontId="{font}" fillId="{fill}" borderId="{border}" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" '
                                                           f'applyAlignment="1" applyProtection="1">{side.format(wrap)}<protection locked="{int(not open_)}"/></xf>')
    line = "".join(f'<{s} style="thin"><color rgb="FFBFBFBF"/></{s}>' for s in ("left", "right", "top", "bottom"))
    font = lambda size, more="": f'<font>{more}<sz val="{size}"/><name val="Arial"/><family val="2"/></font>'
    paint = lambda rgb: f'<fill><patternFill patternType="solid"><fgColor rgb="{rgb}"/><bgColor indexed="64"/></patternFill></fill>'
    parts = {
        "[Content_Types].xml": f'<Types xmlns="{PACKAGE}/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        + "".join(f'<Override PartName="/xl/{p}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.{t}+xml"/>' for p, t in (("workbook", "sheet.main"), ("worksheets/sheet1", "worksheet"), ("styles", "styles"), ("sharedStrings", "sharedStrings"))) + "</Types>",
        "_rels/.rels": f'<Relationships xmlns="{PACKAGE}/relationships"><Relationship Id="rId1" Type="{REL}/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        "xl/workbook.xml": f'<workbook xmlns="{MAIN}" xmlns:r="{REL}"><sheets><sheet name="{code}" sheetId="1" r:id="rId1"/></sheets></workbook>',
        "xl/_rels/workbook.xml.rels": f'<Relationships xmlns="{PACKAGE}/relationships">' + "".join(f'<Relationship Id="rId{i}" Type="{REL}/{t}" Target="{f}.xml"/>' for i, (t, f) in enumerate((("worksheet", "worksheets/sheet1"), ("styles", "styles"), ("sharedStrings", "sharedStrings")), 1)) + "</Relationships>",
        "xl/styles.xml": f'<styleSheet xmlns="{MAIN}"><fonts count="4">{font(12)}{font(15, "<b/>")}{font(10, "<i/>")}{font(12, "<b/>")}</fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>{paint("FFD9E2EC")}{paint("FFF3F6F9")}</fills>'
        f'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>{line}<diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        f'<cellXfs count="9"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>{style(1, 0, 0, 0)}{style(0, 0, 0, 0)}{style(2, 0, 0, 0)}{style(3, 2, 1, 1)}{style(0, 0, 1, 1)}{style(0, 0, 1, 1, True)}{style(0, 3, 1, 1)}{style(0, 3, 1, 1, True)}</cellXfs></styleSheet>',
        "xl/worksheets/sheet1.xml": f'<worksheet xmlns="{MAIN}"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane ySplit="{head}" topLeftCell="A{head + 1}" activePane="bottomLeft" state="frozen"/>'
        f'<selection pane="bottomLeft" activeCell="D{head + 1}" sqref="D{head + 1}"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="19"/><cols>' + "".join(f'<col min="{i}" max="{i}" width="{WIDTH[k]}" customWidth="1"/>' for i, k in enumerate(keys, 1))
        + f'</cols><sheetData>{"".join(rows)}</sheetData><sheetProtection sheet="1" formatCells="0" formatColumns="0" formatRows="0"/><mergeCells count="{len(top) + 1}">' + "".join(f'<mergeCell ref="A{n}:{last}{n}"/>' for n in (*range(1, len(top) + 1), below))
        + '</mergeCells><pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>'}
    parts["xl/sharedStrings.xml"] = f'<sst xmlns="{MAIN}" uniqueCount="{len(texts)}">' + "".join(f'<si><t xml:space="preserve">{escape(t)}</t></si>' for t in texts) + "</sst>"
    tmp = place.with_name(f".{place.name}.part")
    with zipfile.ZipFile(tmp, "w", zipfile.ZIP_DEFLATED) as z:
        for name, xml in parts.items():
            z.writestr(name, HEAD + xml)
    os.replace(tmp, place)


def as_typed(value: str, form: str, day_one: date) -> str:
    """A number as the person typed it, before the table program made 0.3, a day or a part of a day out of it."""
    x = float(value)
    form = re.sub(r'"[^"]*"|\[[^\]]*\]|\\.', "", form).lower()
    if "%" in form:
        return f"{round(x * 100, 4):g}%"
    if "d" in form or "y" in form:
        day = day_one + timedelta(days=int(x))
        return f"{day.day}/{day.month}"
    if "h" in form:
        return f"{round(x * 1440) // 60}:{round(x * 1440) % 60:02}"
    return str(int(x)) if x.is_integer() else str(round(x, 6))


def no_doctype(*_):
    raise ValueError


def tree(xml: bytes) -> ElementTree.Element:
    """No table program writes a DOCTYPE, and what one declares could blow up while it is read. The parser itself looks for it, because it knows every
    encoding, and it stops there, before anything is built."""
    look = expat.ParserCreate()
    look.StartDoctypeDeclHandler = no_doctype
    look.Parse(xml, True)
    return ElementTree.fromstring(xml)


def excel_tables(raw: bytes) -> list[list[list[str]]]:
    with zipfile.ZipFile(io.BytesIO(raw)) as z:
        names, tag, left = set(z.namelist()), lambda t: f"{{{MAIN}}}{t}", SHEET_LIMIT

        def part(name: str) -> ElementTree.Element:
            nonlocal left
            if name not in names:
                return ElementTree.Element("none")
            member = z.getinfo(name)
            if member.compress_type not in (zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED):      # the others unpack a whole block before read() can stop them
                raise ValueError
            size = member.file_size
            left -= size                                     # a part that many sheets name is read, and counted, every time
            if size > PART_LIMIT or left < 0:
                raise Refused("this sheet is far too big for one call")
            with z.open(name) as f:
                return tree(f.read(size))
        text = lambda e: "".join(t.text or "" for run in ([e] if e.find(tag("t")) is not None else e.findall(tag("r"))) for t in run.findall(tag("t")))
        shared, styles, book = [text(si) for si in part("xl/sharedStrings.xml")], part("xl/styles.xml"), part("xl/workbook.xml")
        built_in = {**dict.fromkeys((9, 10), "%"), **dict.fromkeys((14, 15, 16, 17, 22), "d/m/y"), **dict.fromkeys((18, 19, 20, 21, 45, 46, 47), "h:mm")}
        forms = {**built_in, **{int(f.get("numFmtId")): f.get("formatCode", "") for f in styles.iter(tag("numFmt"))}}
        cell_forms = [forms.get(int(x.get("numFmtId", 0)), "") for x in styles.findall(f"{tag('cellXfs')}/{tag('xf')}")]
        about = book.find(tag("workbookPr"))
        day_one = date(1904, 1, 1) if about is not None and about.get("date1904") in ("1", "true") else date(1899, 12, 30)
        files = {r.get("Id"): "xl/" + r.get("Target", "").removeprefix("/xl/").removeprefix("xl/") for r in part("xl/_rels/workbook.xml.rels")}
        out = []
        for s in book.iter(tag("sheet")):
            table = []
            for row in part(files.get(s.get(f"{{{REL}}}id"), "")).iter(tag("row")):
                cells: dict[int, str] = {}
                for c in row.findall(tag("c")):
                    col = 0
                    for letter in re.match("[A-Z]*", c.get("r", ""))[0]:
                        col = col * 26 + ord(letter) - 64
                    col, kind, v = col or len(cells) + 1, c.get("t", "n"), c.findtext(tag("v")) or ""
                    form = int(c.get("s", 0))
                    if col <= 100:
                        cells[col] = (text(c.find(tag("is"))) if kind == "inlineStr" else shared[int(v)] if kind == "s" and v else "" if kind == "e" or not v else ("", "x")[v == "1"] if kind == "b"
                                      else v if kind == "str" else as_typed(v, cell_forms[form] if form < len(cell_forms) else "", day_one))
                table.append([cells.get(i, "") for i in range(1, max(cells, default=0) + 1)])
            out.append(table)
        return out


def text_table(raw: bytes) -> list[list[str]]:
    if raw[:2] in (b"\xff\xfe", b"\xfe\xff"):
        text = raw.decode("utf-16")
    else:
        try:
            text = raw.decode("utf-8-sig")
        except UnicodeDecodeError:
            text = raw.decode("cp1256")                  # how Excel on an Arabic or Urdu Windows writes "CSV"
    if len(re.findall(r"\?{3,}", text)) > 3:
        raise Refused("the letters of this sheet were lost when it was saved. Please save it again as an Excel file (.xlsx)")
    first = next((x for x in text.splitlines() if sum(even(n[0]) in even(x) for n in COLUMNS.values()) > 1), text[:2000])
    return list(csv.reader(io.StringIO(text), delimiter=max("\t;,", key=first.count)))


def read_sheet(place: Path) -> Sheet:
    """The columns are found by their names, so they may stand in any order."""
    raw = place.read_bytes()
    if raw[:4] == b"PK\x03\x04":
        try:
            tables = excel_tables(raw)
        except (zipfile.BadZipFile, zlib.error, EOFError, RuntimeError, ElementTree.ParseError, expat.ExpatError, KeyError, ValueError, IndexError, AttributeError, TypeError, OverflowError):
            raise Refused("this sheet is broken. Please save it again as an Excel file (.xlsx)") from None
    elif b"\x00" in raw[:4000] and raw[:2] not in (b"\xff\xfe", b"\xfe\xff"):
        raise Refused("this is no table that can be read. Please save it as an Excel file (.xlsx)")
    else:
        try:
            tables = [text_table(raw)]
        except (UnicodeDecodeError, csv.Error):
            raise Refused("this is no table that can be read. Please save it as an Excel file (.xlsx)") from None
    for table in tables:
        for at, head in enumerate(table[:40]):
            where = {k: i for i, c in reversed(list(enumerate(head))) for k, names in COLUMNS.items() if any(even(n) in even(c) for n in names)}
            if len(where) >= 4:
                gone = [COLUMNS[k][0] for k in ("line", "words", "numbers", "cannot") if k not in where]
                if gone:
                    raise Refused(f"this sheet has lost a column: {', '.join(gone)}")
                return filled_rows(table[at + 1:], where)
    raise Refused("this sheet has no row with the names of the columns")


def filled_rows(table: list[list[str]], where: dict[str, int]) -> Sheet:
    out = Sheet()
    for cells in table:
        value = {k: clean(cells[i]) if i < len(cells) else "" for k, i in where.items()}
        if not any(value.values()):
            continue
        line, time_ = digits(value.pop("line")), value.pop("time", "")
        n, label = re.fullmatch(r"(\d{1,5})(\.0+)?", line), re.fullmatch(r"([WC])[ .:_-]*(\d{1,4})[ .:)]*", line.upper())
        if label:
            row, at = Row(**value, time=time_), int(label[2])
            if not (any((row.who, row.words, row.numbers, row.time)) or marked(row.cannot)):         # an x behind an empty row says nothing about the call
                out.free += 1
                continue
            while out.extra.get(f"{label[1]}{at}", row) != row:                                          # the same label twice: both stay
                at += 1
            out.extra[f"{label[1]}{at}"] = row
            continue
        if not n and not time_ and not any(value.values()):                                             # the text above these rows
            continue
        if not n:
            out.unknown += 1
            continue
        n, row = int(n[1]), Row(**value)
        if n in out.rows and out.rows[n] != row:
            out.double.add(n)
        out.rows.setdefault(n, row)
    return out


def without_a_line(*sheets: Sheet | None) -> list[str] | None:
    """Where somebody speaks and the cut made no line. None: nobody filled this in, so nobody knows. What one native heard counts, also when the
    other one took it away: the table must not look better than the call was."""
    rows = [x for s in sheets if s for x in s.extra.items()]
    speaks = lambda r: r.words not in NOTHING and (marked(r.cannot) or any(c and c not in NOTHING for c in (r.words, r.numbers, r.who, r.time)))
    return sorted({label for label, row in rows if speaks(row)}, key=lambda x: (x[0], int(x[1:]))) if rows else None


# ---------------------------------------------------------------- what was said in a line
NUMERAL = re.compile(r"\d+(?:[.,:/]\d+)*")
WHY = {"empty": "not written down yet", "unchecked": "not checked by the second native yet", "settle": "the two natives do not say the same", "cannot": "nobody could tell what was said",
       "voice": "another voice in it, or both at once", "swapped": "words and numbers stand in each other's place", "double": "stands twice in a sheet", "missing": "gone from a sheet", "silent": "the sound of its side is missing"}


def numbers_in(cell: str, lang: str) -> list:
    """The column with the numbers. Every number counts for itself: "15000, 30%" is no range."""
    t = digits(cell)
    found, out, at = list(NUMERAL.finditer(t)), [], 0
    if not found:                                        # somebody wrote the numbers as words
        return [f for f in key_facts.read(cell, lang) if f.kind in COUNT]
    for m, after in zip(found, [*found[1:], None]):
        piece, before = t[m.start(): after.start() if after else len(t)], t[at: m.start()].strip()
        at = m.end()
        day = re.fullmatch(r"(\d{1,2})/(\d{1,2})(?:/(\d{4}))?", m[0])
        got = [f for f in key_facts.read(piece, lang) if f.kind in COUNT]
        plain = key_facts.read_digits(m[0])
        if day:
            out.append(key_facts.Fact("date", f"{int(day[1])}-{int(day[2])}", day[3]))
        elif before[-1:] in ("%", "٪") and plain and not (got and got[0].kind == "percent"):
            out.append(key_facts.Fact("percent", plain[0]))
        elif got or plain:
            out.append(got[0] if got else key_facts.Fact("number", plain[0]))
    return out


def ways(f) -> set:
    """Everything a person may write in digits for this fact: 3:30 is also 3.5 and 3.30, half an hour is also 30."""
    v = f.value
    if f.kind == "date":
        return {("date", str(v)), *([("n", float(d))] if (d := str(v).split("-")[0]).isdigit() else [])}
    if f.kind == "time":
        return {("time", v % 720), ("n", v / 60), ("n", v // 60 + v % 60 / 100)}
    if f.kind == "code" or not isinstance(v, (int, float)):
        return {("code", str(v)), *([("n", float(v))] if str(v).isdigit() else [])}
    also = {("time", x % 720) if k == "time" else ("n", float(x)) for k, x, *_ in f.also if isinstance(x, (int, float))}
    return {("n", float(v)), *also, *([("n", float(v * 60))] if f.unit == "hour" else [])}


@dataclass
class Said:
    """What the sheets say about one line. why: empty when the line counts, else the reason why not."""
    why: str = ""
    text: str = ""
    facts: list = field(default_factory=list)
    words: list | None = None              # where each fact stands, only when the reader alone would not find it
    by_hand: int = 0                       # numbers that count as the person wrote them, because the reader reads the words differently or not at all
    not_in_digits: int = 0                 # numbers in the words that nobody wrote down in digits


def facts_of(text: str, cell: str, lang: str) -> Said:
    """What two people wrote down by hand wins over the reader. A slip of the reader must not take a hard number out of the count."""
    every, hand = key_facts.read(text, lang), numbers_in(cell, lang)
    read, open_ = [f for f in every if not f.soft], [f for f in every if f.kind in COUNT]
    left, extra = [], set()
    for h in hand:
        f = next((f for f in open_ if ways(f) & ways(h)), None)
        if f:
            open_.remove(f)
            if f.kind == "date":
                extra |= {("n", float(x)) for x in (*str(f.value).split("-")[1:], f.unit or "") if x.isdigit()}
        else:
            left.append(h)
    left, open_ = [h for h in left if not ways(h) & extra], [f for f in open_ if not f.soft]
    if not left:
        return Said("", text, [[f.kind, f.value, f.unit] for f in read], None, 0, len(open_) if hand or open_ else 0)
    new, alone = {id(f): h for f, h in zip(open_, left)}, left[len(open_):]
    facts, words, at, sure = [], [], 0, True
    for f in read:
        h = new.get(id(f))
        facts.append([f.kind, f.value, f.unit] if h is None else [f.kind, h.value, f.unit or h.unit] if h.kind in ("number", f.kind) else [h.kind, h.value, h.unit])
        words.append(f.text)
        sure = sure and text.find(f.text, at) == f.start         # "ما" also stands in "تمام": then the place is not sure
        at = f.end
    facts += [[h.kind, h.value, h.unit] for h in alone]
    return Said("", text, facts, words + [""] * len(alone) if sure else None, len(left), max(0, len(open_) - len(left)))


def marked(cell: str) -> bool:
    return even(cell) not in ("", "-", "0", "no", "n", "false", even("لا"), even("نہیں"))


def one_opinion(row: Row, side: str) -> tuple[str, str]:
    who = even(row.who).upper()
    if who and who not in {"me": ("A", "ا", "1"), "them": ("B", "ب", "2")}[side]:
        return "voice", ""
    if marked(row.cannot):
        return "cannot", ""
    if row.words in NOTHING:
        return "words", ""
    if not row.words:
        return "empty", ""
    if not any(c.isalpha() for c in row.words) and sum(c.isalpha() for c in row.numbers) > 6 and len(row.numbers.split()) > 2:
        return "swapped", ""
    return "words", row.words


def the_same(a: str, b: str, lang: str) -> bool:
    """Do two people say the same? Another spelling of a letter, 15 for fifteen, or invoice in Arabic letters is no difference."""
    if a == b:
        return True
    differ = lambda x, y: lined_up(x, y, [f for f in key_facts.read(x, lang) if not f.soft], [], lang).wrong_words
    return differ(a, b) == 0 or differ(b, a) == 0         # the count knows an English word in Arabic letters from one side only


def said(line: dict, writer: Sheet, checker: Sheet | None, lang: str) -> Said:
    """One line in both sheets. checker None: only one native, and somebody asked for it."""
    n, sheets = line["n"], [writer] + ([checker] if checker else [])
    if any(n in s.double for s in sheets):
        return Said("double")
    if any(n not in s.rows for s in sheets):
        return Said("missing")
    first, text = one_opinion(writer.rows[n], line["side"])
    if first == "empty" or not checker:
        return facts_of(text, writer.rows[n].numbers, lang) if first == "words" else Said(first)
    if not marked(checker.rows[n].checked):
        return Said("unchecked")
    second, final = one_opinion(checker.rows[n], line["side"])
    if first != second or first == "words" and not the_same(text, final, lang):
        return Said("settle")
    if first != "words":
        return Said(first)
    a, b = (numbers_in(s.rows[n].numbers, lang) for s in sheets)
    if a and b and (len(a) != len(b) or any(not ways(x) & ways(y) for x, y in zip(sorted(a, key=lambda f: sorted(map(str, ways(f)))), sorted(b, key=lambda f: sorted(map(str, ways(f))))))):
        return Said("settle")
    return facts_of(final, (checker if b else writer).rows[n].numbers, lang)


# ---------------------------------------------------------------- the sound
def speech(x: np.ndarray) -> list[tuple[int, int]]:
    """Where somebody speaks, in ms: louder than the middle between the quiet and the loud parts of this side, over a tenth of a second, so that
    street noise fills no pause. Pauses under half a second belong to a line, and no line is longer than 15 s. The natives and the engines get the
    same lines."""
    n = len(x) // (10 * RATE)
    if not n or not x.any():
        return []
    e = np.convolve((x[: n * 10 * RATE].reshape(n, -1) ** 2).mean(axis=1), np.ones(10) / 10, "full")[4: n + 4]
    loud, quiet = np.percentile(e, 97), np.percentile(e, 10)
    loud = loud or e.max()                               # one short word in a long silence
    on = e > min(max(loud * 1e-3, np.sqrt(loud * quiet)), loud * 0.3)
    edge = np.flatnonzero(np.diff(np.concatenate([[0], on.astype(int), [0]])))
    parts: list[list[int]] = []
    for a, b in zip(edge[::2], edge[1::2]):
        if parts and a - parts[-1][1] < 40:
            parts[-1][1] = b
        else:
            parts.append([a, b])
    out, todo = [], [p for p in parts if p[1] - p[0] >= 15][::-1]
    while todo:
        a, b = todo.pop()
        if b - a > 1500:                                 # nobody writes down half a minute at once: cut at the quietest place in the middle
            near = np.convolve(e[a:b], np.ones(20) / 20, "same")[(b - a) // 5: -(b - a) // 5]
            cut = a + (b - a) // 5 + int(near.argmin())
            todo += [[cut, b], [a, cut]]
        else:
            out.append((int(max(0, a - 4) * 10), int(min(n, b + 4) * 10)))
    return out


def ff(*args: str) -> str:
    """ffmpeg and ffprobe name the file in every message, so their messages go nowhere."""
    got = subprocess.run(args, stdin=subprocess.DEVNULL, capture_output=True, text=True)
    if got.returncode:
        raise Refused("this is no sound that can be read")
    return got.stdout


def two_sides(files: list[Path], folder: Path) -> tuple[np.ndarray, np.ndarray]:
    channels = [int(ff("ffprobe", "-v", "error", "-select_streams", "a:0", "-show_entries", "stream=channels", "-of", "csv=p=0", str(f)).strip().strip(",") or 0) for f in files]
    if len(files) == 1 and channels != [2]:
        raise Refused("in this file both people are on one track. A call needs two: record it with the app on a computer, or give two files")
    sides = []
    for i, name in enumerate(SOUND.values()):
        source, channel = (files[0], i) if len(files) == 1 else (files[i], None)
        ff("ffmpeg", "-y", "-v", "error", "-i", str(source), *(["-af", f"pan=mono|c0=c{channel}"] if channel is not None else ["-ac", "1"]), "-ar", "16000", "-c:a", "pcm_s16le", str(folder / name))
        sides.append(load(folder / name))
    if abs(len(sides[0]) - len(sides[1])) > 2000 * RATE:
        print("  look again: one side is more than 2 seconds longer than the other. If they did not start together, their times do not fit")
    longest = max(map(len, sides))
    sides = [np.pad(x, (0, longest - len(x))) for x in sides]
    for x, name in zip(sides, SOUND.values()):
        save(folder / name, x)
    return sides[0], sides[1]


# ---------------------------------------------------------------- the folders
def root_of(a) -> Path:
    if a.invented:
        if not a.root or Path(os.path.abspath(a.root)).is_relative_to(VOLUME):
            raise Refused("--invented needs --root with a folder of its own, never the disk with people's sound")
        return Path(a.root).absolute()
    if (a.root and Path(a.root) != VOLUME) or not os.path.ismount(VOLUME):
        raise Refused("people's sound stays on the encrypted disk, and that disk is not open. (For invented sound: --invented --root <folder>)")
    return VOLUME


def code_of(name: str, form: re.Pattern = CALL) -> str:
    if not form.fullmatch(name):
        raise Refused("that is no code. A call is CALL-AE-01, with AE, SA, QA, KW, OM, UR, AR-EN or UR-EN in the middle" if form is CALL else "--people needs two codes of the voices, like AR-AE-03,AR-AE-04. Never a name")
    return name


def day_of(value) -> date | None:
    text = digits(value.strip()) if isinstance(value, str) else ""
    try:
        return date.fromisoformat(text) if re.fullmatch(r"\d{4}-\d\d-\d\d", text) else None
    except ValueError:
        return None


@dataclass
class Call:
    code: str
    folder: Path
    about: dict
    locked: bool
    unsure: bool = False                   # its folder and its file do not say the same about open and locked: then it is locked

    @property
    def talk(self) -> str:
        return CALL.fullmatch(self.code)[1]

    @property
    def lang(self) -> str:
        return TALKS[self.talk][1]

    @property
    def may_go_to(self) -> set[str]:
        """The companies that may get the sound. An old file without the field, or a field that is not as "take" writes it: nobody."""
        got = self.about.get("may_go_to")
        return {clean(x).casefold() for x in got} - {""} if isinstance(got, list) and all(isinstance(x, str) for x in got) else set()

    def lines(self) -> list[dict]:
        return json.loads((self.folder / "lines.json").read_text(encoding="utf-8"))


def company_of(spec: dict) -> str | None:
    """Who gets the sound when this engine is asked. None: nobody, it runs on this computer. The list of engines says that already: only those have a
    nominal_ms (see ears.py), and "company" names the others. An engine that says neither may get no call at all: ""."""
    name = spec.get("company")
    return None if name is None and spec.get("nominal_ms") is not None else clean(name).casefold() if isinstance(name, str) else ""


def about(folder: Path) -> dict | None:
    try:
        got = json.loads((folder / "meta.json").read_text(encoding="utf-8-sig"))
    except (OSError, ValueError):
        return None
    return got if isinstance(got, dict) else None


def folders(root: Path) -> list[Path]:
    return sorted((f for part in ("open", "locked") if (root / part).is_dir() for f in (root / part).iterdir() if f.is_dir() and not f.name.startswith(".")), key=lambda f: (f.name, str(f)))


def call_in(folder: Path) -> Call:
    meta = about(folder) or {}
    locked, by_file = folder.parent.name == "locked", meta.get("locked")
    return Call(folder.name, folder, meta, locked or by_file is not False, by_file is not locked)


def find(root: Path, code: str) -> Call:
    found = [f for f in folders(root) if f.name == code]
    if len(found) != 1:
        raise Refused(f"{code} is not there" if not found else f"{code} is there twice, open and locked")
    return call_in(found[0])


@contextmanager
def kept_inside(folder: Path):
    """Sound in between, answers and logs of the engines would go to the bench's own folder or to the computer's: outside the encrypted disk."""
    before, usual, work, tmp = os.environ.get("TMPDIR"), tempfile.tempdir, ears.WORK, folder / ".between"
    tmp.mkdir(exist_ok=True)
    (folder / "logs").mkdir(exist_ok=True)
    os.environ["TMPDIR"], tempfile.tempdir, ears.WORK = str(tmp), str(tmp), folder
    try:
        yield
    finally:
        tempfile.tempdir, ears.WORK = usual, work
        os.environ.pop("TMPDIR") if before is None else os.environ.update(TMPDIR=before)
        shutil.rmtree(tmp, ignore_errors=True)


# ---------------------------------------------------------------- the commands
def take(a) -> int:
    root, code = root_of(a), code_of(a.code)
    people = [code_of(p, PERSON) for p in a.people.split(",")]
    if len(set(people)) != 2:
        raise Refused("a call has two people with two codes")
    day = day_of(a.delete_on)
    if day is None or day <= date.today() or day > day_of(LAST_DAY):
        raise Refused(f"--delete-on needs a day after today and not after {LAST_DAY}, written like {LAST_DAY}")
    companies = [] if a.companies is None else [clean(c) for c in a.companies.split(",")]
    if not all(COMPANY.fullmatch(c) for c in companies):
        raise Refused("--companies needs the names of the companies that the permission allows, like Soniox,Microsoft. Leave it out when the sound has to stay on this computer")
    if len(a.sound) > 2 or not all(Path(f).is_file() for f in a.sound):
        raise Refused("--sound needs the call: one file with two tracks, or two files")
    if any(f.name == code for f in folders(root)):
        raise Refused(f"{code} is there already")
    folder = root / a.part / code
    half = folder.with_name(f".{code}.part")
    shutil.rmtree(half, ignore_errors=True)
    half.mkdir(parents=True)
    try:
        files = [Path(f).absolute() for f in a.sound]
        sides = dict(zip(SIDES, two_sides(files, half)))
        spoken = sorted((start, end, side) for side, x in sides.items() for start, end in speech(x))
        lines = [{"n": n, "side": side, "start_ms": start, "end_ms": end} for n, (start, end, side) in enumerate(spoken, 1)]
        if not lines:
            raise Refused("nobody speaks in this sound")
        for i, f in enumerate(files, 1):
            shutil.copyfile(f, half / f"original-{i}{f.suffix.lower() if re.fullmatch('[.][A-Za-z0-9]{1,5}', f.suffix) else ''}")
        ff("ffmpeg", "-y", "-v", "error", "-i", str(half / "a.wav"), "-i", str(half / "b.wav"), "-filter_complex", "[0:a][1:a]amerge=inputs=2", "-ac", "2", "-c:a", "aac", "-b:a", "96k", "-map_metadata", "-1", str(half / "listen.m4a"))
        talk, seconds = CALL.fullmatch(code)[1], len(sides["me"]) / RATE / 1000
        (half / "lines.json").write_text(json.dumps(lines), encoding="utf-8")
        (half / "meta.json").write_text(json.dumps({"code": code, "talk": TALKS[talk][0], "language": TALKS[talk][1], "locked": a.part == "locked", "people": people, "may_go_to": companies, "received": date.today().isoformat(), "delete_on": day.isoformat(),
                                                    "seconds": round(seconds, 1), "sha256": [hashlib.sha256(f.read_bytes()).hexdigest() for f in files], "invented": a.invented}, indent=1), encoding="utf-8")
        write_sheet(half / "writer.xlsx", code, TALKS[talk][1], lines, "writer")
        os.replace(half, folder)
    except BaseException:
        shutil.rmtree(half, ignore_errors=True)
        raise
    each = Counter(line["side"] for line in lines)
    print(f"{code}: {a.part}, {seconds / 60:.1f} minutes, {each['me']} lines of A and {each['them']} lines of B, to be deleted on {day}")
    for side, name in SIDES.items():
        if not each[side]:
            print(f"  look again: {name} says nothing in the whole call")
    print("  the sound stays on this computer" if not companies else f"  the sound may go to {len(companies)} {'company' if len(companies) == 1 else 'companies'}, and to nobody else")
    print("  for the first native: writer.xlsx and listen.m4a in the folder of the call")
    return 0


def sheets_of(call: Call, one_native: bool = False) -> tuple[Sheet | None, Sheet | None]:
    have = lambda name: read_sheet(call.folder / name) if (call.folder / name).exists() else None
    writer, checker = have("words.xlsx"), None if one_native else have("words.checked.xlsx")
    return writer, checker


def left_out(call: Call) -> dict[str, tuple[int, int]]:
    """Rows a native filled in that have no place in this call: without a label, and with the number of a line that is not there. The sheet that is
    kept does not have them any more, so their number is written down when a sheet comes in, and again when the same native sends it again."""
    kept = json.loads((call.folder / LEFT_FILE).read_text(encoding="utf-8")) if (call.folder / LEFT_FILE).exists() else {}
    return {role: (int(n), int(m)) for role in ADDED for n, m in [kept.get(role, (0, 0))]}


def rows_were(n: int, whose: str) -> str:
    return f"{n} row{'s' * (n != 1)} of {whose} {'was' if n == 1 else 'were'} left out"


def numbers_of_lines(ns: list[int]) -> str:
    return ", ".join(map(str, sorted(ns)[:30])) + (f" and {len(ns) - 30} more" if len(ns) > 30 else "")


def sheet(a) -> int:
    call = find(root_of(a), code_of(a.code))
    lines = call.lines()
    for file, role, name in ((a.writer, "writer", "words.xlsx"), (a.checker, "checker", "words.checked.xlsx")):
        if not file:
            continue
        if role == "checker" and not (call.folder / "words.xlsx").exists():
            raise Refused("the first native's sheet comes first: --writer")
        if not Path(file).is_file():
            raise Refused("there is no such sheet")
        got = read_sheet(Path(file))
        left = got.unknown, len(set(got.rows) - {line["n"] for line in lines})
        if not set(got.rows) & {line["n"] for line in lines}:
            raise Refused("this sheet has no line of this call")
        if got.double:
            raise Refused(f"these lines stand twice in the sheet: {numbers_of_lines(list(got.double))}. Nothing was taken in")
        kept = [line for line in lines if line["n"] in got.rows]
        (call.folder / LEFT_FILE).write_text(json.dumps({**left_out(call), role: left}), encoding="utf-8")
        write_sheet(call.folder / name, call.code, call.lang, kept, role, got.rows, got.extra)
        if role == "writer":
            second = read_sheet(call.folder / "words.checked.xlsx").extra if (call.folder / "words.checked.xlsx").exists() else {}
            extra = {label: r for label, r in second.items() if label.startswith(ADDED["checker"])} | got.extra       # what the second native added before must not get lost
            write_sheet(call.folder / "checker.xlsx", call.code, call.lang, kept, "checker", {n: Row(r.who, r.words, r.numbers, r.cannot) for n, r in got.rows.items()}, {label: replace(r, checked="") for label, r in extra.items()})
        print(f"{call.code}: the {'first' if role == 'writer' else 'second'} native's sheet is in" + (f". {rows_were(sum(left), 'it')}, because {'it has' if sum(left) == 1 else 'they have'} no place in this call" if any(left) else ""))
        if got.extra and not got.free:
            print(f"  its rows for talk without a line are all full, so there may be more. New empty ones are in {name} in the folder of the call")
    writer, checker = sheets_of(call)
    if not writer:
        print(f"{call.code}: {len(lines)} lines, nothing is written down yet")
        return 1
    found = {line["n"]: said(line, writer, checker, call.lang) for line in lines}
    ready = [n for n, s in found.items() if not s.why]
    if not checker:
        print(f"{call.code}: {len(ready)} of {len(lines)} lines are written down. The second native's sheet (checker.xlsx) is not back yet")
    else:
        print(f"{call.code}: {len(ready)} of {len(lines)} lines count")
    for why, what in WHY.items():
        if ns := [n for n, s in found.items() if s.why == why]:
            print(f"  {what}: {numbers_of_lines(ns)}")
    places, left = without_a_line(writer, checker), left_out(call)
    if places is not None:
        print(f"  somebody speaks and there is no line: {', '.join(places) or 'nowhere'}")
    elif not any(n for n, _ in left.values()):
        print("  nobody has written down yet where somebody speaks and there is no line")
    for role, which in (("writer", "first"), ("checker", "second")):
        if n := left[role][0]:
            print(f"  {rows_were(n, f'the {which} native’s sheet')}, because no label stands before {'it' if n == 1 else 'them'}: somebody may speak there. Write {ADDED[role]}1, {ADDED[role]}2 … there and take the sheet in again")
    for what, ns in (("the digits do not fit the words, please look again", [n for n, s in found.items() if s.by_hand]), ("a number of the words is not written in digits, please look again", [n for n, s in found.items() if s.not_in_digits])):
        if ns:
            print(f"  {what}: {numbers_of_lines(ns)}")
    return 0 if checker and all(s.why in ("", "cannot", "voice") for s in found.values()) else 1


def hear(call: Call, names: list[str], specs: dict, purse, stop_at: float, one_native: bool) -> dict:
    """One call through the whole way, each side alone. Rows, red lines, minutes and what did not count."""
    writer, checker = sheets_of(call, one_native)
    if not writer or not checker and not one_native:
        raise Refused(WHY["empty"] if not writer else WHY["unchecked"])
    lines, tally, places = call.lines(), Counter(), without_a_line(writer, checker)
    left = [left_out(call)[role] for role in (("writer",) if one_native else ADDED)]
    sound = {side: load(call.folder / name) for side, name in SOUND.items() if (call.folder / name).exists()}
    truth, speaks = defaultdict(list), Counter()
    for line in lines:
        s = Said("silent") if line["side"] not in sound else said(line, writer, checker, call.lang)
        speaks[bool(s.why)] += line["end_ms"] - line["start_ms"]
        tally["lines"] += 1
        tally["by hand"] += s.by_hand
        tally["not in digits"] += s.not_in_digits
        if s.why:
            tally[s.why] += 1
            continue
        truth[line["side"]].append({"clip": f"{call.code}/{line['n']}", "set": "call", "lang": call.lang, "start_ms": line["start_ms"], "end_ms": line["end_ms"], "truth": s.text, "truth_facts": s.facts, "words": s.words})
        tally["at once"] += any(o["side"] != line["side"] and min(o["end_ms"], line["end_ms"]) - max(o["start_ms"], line["start_ms"]) >= 300 for o in lines)
    rows, reds = [], []
    if truth:
        with kept_inside(call.folder):
            row = [ears.Ear(n, spec=specs[n], keep=call.folder / "answers", purse=purse) for n in names]
            one_pass = lambda: [(side, Way(sound[side].astype("<i2"), items, row[0], row[1] if len(row) > 1 else None, row[2:], side=side).run()) for side, items in truth.items()]
            base = {"engine": "way: " + " + ".join(names), "condition": "call", "family": "call", "voice": call.talk}
            for side, messages in bench.complete(row, one_pass, stop_at):
                r, x = score_rows(read_call(messages), truth[side], base, side)
                rows, reds = rows + r, reds + x
        (call.folder / "rows.jsonl").write_text("".join(json.dumps(r, ensure_ascii=False) + "\n" for r in rows), encoding="utf-8")
    whole = max((len(x) for x in sound.values()), default=0) / RATE / 60000
    # red lines a minute: the share of the call that counted, because in the other lines no engine was asked
    return {"rows": rows, "reds": reds, "minutes": whole * speaks[False] / max(1, speaks[False] + speaks[True]), "whole": whole, "tally": tally, "without a line": None if places is None else len(places),
            "no label": sum(n for n, _ in left), "left out": sum(map(sum, left))}


def replies(rows: list[dict]) -> Counter:
    """Lines that begin with a yes, a no or a "yes, but": does the same answer stand on the screen?"""
    out = Counter()
    for r in rows:
        known = key_facts.book(r["lang"])["answer"]
        meant, shown = key_facts.answer(r["truth"], r["lang"]), key_facts.answer(r["heard"], r["lang"])
        begins = [known.at(t, 0) for text in (r["truth"], r["heard"]) if (t := key_facts.tokens(text, r["lang"]))]
        if not any(begins) or meant is None and shown is None:
            continue
        out["said"] += meant is not None
        out["right" if meant == shown else "marked" if r["marked"] else "lost" if shown is None else "wrong"] += 1
    return out


NO_LINE, NOT_LOOKED = "somebody speaks and there is no line: places the natives wrote down", "calls in which nobody filled that in"
LEFT_OUT = "rows of the natives’ sheets that were left out: nobody can say where they belong"


def talk_table(done: list[dict]) -> dict:
    """The table of one kind of talk: first what it stands on, then what is new here, then the rows of layers 1 and 2."""
    rows, reds, tally = [r for d in done for r in d["rows"]], [x for d in done for x in d["reds"]], sum((d["tally"] for d in done), Counter())
    out = {"calls": len(done), "people": len({p for d in done for p in d["people"]}), "minutes of sound": round(sum(d["whole"] for d in done), 1), "lines in the calls": tally["lines"], "lines that count": tally["lines"] - sum(tally[w] for w in WHY)}
    out |= {f"does not count: {what}": tally[why] for why, what in WHY.items() if tally[why]}
    places = [d["without a line"] for d in done if d["without a line"] is not None]
    blind = sum(d["without a line"] is None and not d["no label"] for d in done)              # a row without a label is an answer too: it is only not known where it belongs
    out |= {NO_LINE: sum(places) if places else "nobody filled this in" if blind == len(done) else "only in rows that were left out"} | ({NOT_LOOKED: blind} if blind else {})
    out |= {LEFT_OUT: n} if (n := sum(d["left out"] for d in done)) else {}
    out |= {"lines said while the other side spoke": tally["at once"]}
    out |= {"numbers that count as the natives wrote them, the reader reads them differently": tally["by hand"], "numbers that no native wrote in digits": tally["not in digits"]}
    if not rows:
        return out
    talk, engine = rows[0]["voice"], rows[0]["engine"]
    made = bench.way_table(rows, reds, {(talk, engine, "call"): max(1e-9, sum(d["minutes"] for d in done))}, "voice")[0]
    words, kinds = made["words right %"] or {"good": 0, "of": 0}, bench_score.by_kind(rows)
    out["words wrong"] = words["of"] - words["good"]
    for name, mine in (("prices, numbers, dates", [k for k in kinds if k != "“not”"]), ("“not”", ["“not”"])):
        n = sum((Counter(kinds.get(k)) for k in mine), Counter())
        out[f"{name}: right on the screen %"] = bench_score.share(n["on the screen"], n["said"])
        out[f"{name}: wrong or never said, nobody warned"] = n["wrong"]
        if len(mine) > 1:
            out |= {f"of these, {k}: right on the screen %": bench_score.share(kinds[k]["on the screen"], kinds[k]["said"]) for k in mine if kinds[k]["said"]}
    yes = replies(rows)
    out["yes, no, “yes, but”: right on the screen %"] = bench_score.share(yes["right"], yes["said"])
    out["yes, no, “yes, but”: another answer stands there, nobody warned"] = yes["wrong"]
    not_here = ("lang", "engine", "condition", "lines", "different sentences", *(() if " + " in engine else ("ear 2 alone: right, of all facts said %",)))      # one ear only: a 0 there would be no result
    return out | {k: v for k, v in made.items() if k not in not_here}


def cut_missed(tables: list[dict]) -> list[str]:
    """Talk that has no line is in no percentage: no engine was asked there. The page says how much of it there is, or that nobody knows."""
    told, blind, left, calls = [t[NO_LINE] for t in tables if isinstance(t[NO_LINE], int)], *(sum(t.get(k, 0) for t in tables) for k in (NOT_LOOKED, LEFT_OUT, "calls"))
    out, n = [], sum(told)
    if n or told and not left:
        out.append(f"The natives wrote down {n} place{'s' * (n != 1)} where somebody speaks and there is no line. No engine was asked there, so the percentages do not know about it, and the real result can be worse." if n else
                   "A native looked for talk that has no line and found none.")
    if left:
        out.append(f"**{rows_were(left, 'the natives’ sheets')}, because nobody can say where {'it belongs. It' if left == 1 else 'they belong. Each of them'} can be talk that these numbers do not know.**")
    if blind:
        out.append(f"**In {blind} of {calls} call{'s' * (calls != 1)} nobody filled in where somebody speaks and there is no line. Talk that the cut missed there is not in these numbers, and nobody has counted it.**")
    return out


def page(parts: dict[str, dict[str, dict]], names: list[str], invented: bool, one_native: bool, notes: list[str]) -> str:
    out = ["# Layer 3 · calls", "", "Invented sound: it shows that the counting works, and says nothing about people." if invented else "Real calls. A few voices say something about these people, not yet about everybody who talks like them.",
           f"The way of a line: {', then '.join(names)}. Times are assumed for engines on this computer. Rules: {'as the app ships them' if RULES else 'the Python reference'}.",
           "Behind every percentage: its 95% range, and the number of facts, words or red lines it rests on. One table for each kind of talk, never one average.",
           "Lines that do not count are often the hard ones, so the real result can be worse. Names are not counted.", *cut_missed([t for tables in parts.values() for t in tables.values()])]
    if one_native:
        out += ["**Only one native has written this down. Nobody has checked it: no number here is a result yet.**"]
    for part, title in (("open", "Open calls"), ("locked", "Locked calls, for a release decision only")):
        tables = parts.get(part) or {}
        if tables:
            out += ["", f"## {title}", "", "| |" + "".join(f" {TALKS[t][0]} |" for t in tables), "|---|" + "---|" * len(tables)]
            keys = list(dict.fromkeys(k for t in tables.values() for k in t))
            places = {k: max((list(t).index(k) for t in tables.values() if k in t)) for k in keys}
            out += [f"| {k} |" + "".join(f" {bench_score.text(t.get(k))} |" for t in tables.values()) for k in sorted(keys, key=places.get)]
    return "\n".join([*out, *([""] + [f"- {n}" for n in notes] if notes else [])]) + "\n"


def count(a) -> int:
    root, names = root_of(a), [n for n in (a.ear1, a.ear2, *a.others.split(",")) if n]
    known, purse = ears.known(), ears.Purse(a.usd)
    if any(n not in known for n in names) or len(set(names)) != len(names):
        raise Refused(f"every ear needs another engine out of these: {', '.join(sorted(known))}")
    wanted, stop_at = [code_of(c) for c in a.codes], time.monotonic() + a.minutes * 60 if a.minutes else float("inf")
    calls = [call_in(f) for f in folders(root) if CALL.fullmatch(f.name) and (not wanted or f.name in wanted)]
    for c in wanted:
        if c not in {x.code for x in calls}:
            raise Refused(f"{c} is not there")
    if not a.invented and (never := [n for n in names if known[n].get(ears.MADE_UP) or n in ears.made_up_only()]):
        raise Refused(f"{', '.join(never)} may hear made-up voices only, whatever a permission says. Nothing was sent")
    far = {n: company for n in names if (company := company_of(known[n])) is not None}
    if against := [(n, c.code) for c in calls if a.locked or not c.locked for n, company in far.items() if company not in c.may_go_to]:      # asked for every call before the first one is heard
        engines, codes = (", ".join(sorted(set(x))) for x in zip(*against))
        raise Refused(f"the sound would go to a company that the call's file does not allow. Engines: {engines}. Calls: {codes}. Nothing was sent. Take an engine on this computer, or name only the calls that may go there")
    notes, done, closed, bad = [], {"open": defaultdict(list), "locked": defaultdict(list)}, 0, False
    for c in calls:
        if c.unsure:
            notes.append(f"{c.code}: its folder and its file do not say the same about open and locked. It is taken as locked")
        if c.locked and not a.locked:
            closed += 1
            continue
        day, people = day_of(c.about.get("delete_on")), c.about.get("people")
        problem = "its file is gone or broken" if not c.about else "it has no day on which it is deleted" if day is None else "its delete day is over" if day < date.today() else \
            "invented sound does not belong here" if bool(c.about.get("invented")) != a.invented else "its file does not say who the two voices are" if not isinstance(people, list) or not all(isinstance(p, str) and PERSON.fullmatch(p) for p in people) else ""
        if not problem:
            try:
                done["locked" if c.locked else "open"][c.talk].append({**hear(c, names, known, purse, stop_at, a.one_native), "people": people})
                continue
            except Refused as e:
                problem = str(e)
            except (ears.TimeOver, ears.MoneyOver):
                raise
            except Exception as e:  # noqa: BLE001  one broken call must not hide the others, and its message may hold words
                problem = f"it broke ({where(e)})"
        bad = True
        notes.append(f"{c.code} does not count: {problem}")
    if closed:
        notes.append(f"Locked calls that stay closed: {closed}. --locked opens them, for a release decision only")
    voices = {part: {p for c in calls if c.locked == (part == "locked") for p in c.about.get("people") or [] if isinstance(p, str)} for part in done}
    if both := len(voices["open"] & voices["locked"]):
        notes.append(f"People who speak in open and in locked calls: {both}. The locked part is no proof as long as that is so")
    parts = {part: {t: talk_table(by[t]) for t in TALKS if t in by} for part, by in done.items()}
    text = page(parts, names, a.invented, a.one_native, notes)
    print(text)
    if a.out:
        out = Path(a.out)
        out.mkdir(parents=True, exist_ok=True)
        rows = {part: [{"lang": t, "engine": "way: " + " + ".join(names), "condition": "call", **x, "lines": x["lines that count"]} for t, x in tables.items() if "key facts said" in x] for part, tables in parts.items()}
        (out / "table.md").write_text(text, encoding="utf-8")
        (out / "table.json").write_text(json.dumps({"by_condition": rows["open"], "locked": rows["locked"], "when": datetime.now().isoformat(timespec="seconds"), "ears": names, "money_usd": round(purse.spent, 4),
                                                    "bench": bench.git("rev-parse", "HEAD"), "one native": a.one_native, "invented": a.invented}, ensure_ascii=False, indent=1), encoding="utf-8")
    return 1 if bad or not any(parts.values()) else 0


def due(a) -> int:
    root, today = root_of(a), day_of(a.on) if a.on else date.today()
    if today is None:
        raise Refused(f"--on needs a day, written like {LAST_DAY}")
    now, later, nameless, every = [], [], 0, folders(root)
    loose = sum(f not in every and f.name != ".DS_Store" for part in ("open", "locked") if (root / part).is_dir() for f in (root / part).iterdir())
    for f in every:
        meta, code = about(f), f.name if CALL.fullmatch(f.name) or PERSON.fullmatch(f.name) else ""
        day, nameless = day_of((meta or {}).get("delete_on")), nameless + (not code)
        code = code or "(a folder without a proper code)"
        given = (meta or {}).get("delete_on")
        if day is None:
            now.append((0, f"NO DAY         {code}: " + ("its file is gone or broken" if meta is None else "no delete day stands in its file" if given in (None, "") else "what stands there as its delete day is no day")))
        elif day < today:
            now.append((1, f"OVERDUE        {code}: since {day}, {(today - day).days} days"))
        elif day == today:
            now.append((2, f"DELETE TODAY   {code}"))
        elif day > day_of(LAST_DAY):
            now.append((3, f"TOO LATE A DAY {code}: {day}, and the permission ends on {LAST_DAY}"))
        else:
            later.append(day)
    print(f"{today}: {len(every)} calls and voices, {len(now)} need somebody now")
    print("".join(f"  {text}\n" for _, text in sorted(now)), end="")
    if later:
        print(f"  later: {len(later)}, the next on {min(later)}")
    if nameless:
        print(f"  {nameless} folders have no proper code: a code goes there, never a name")
    if loose:
        print(f"  {loose} things lie beside the calls and have no delete day: loose files, or what a broken-off \"take\" left. Look with ls -A")
    return 1 if now or nameless or loose else 0


# ---------------------------------------------------------------- nothing but codes and counts is printed
def where(e: BaseException) -> str:
    """What broke and where in the code. Never the message: it may hold a path or words of a call."""
    last = traceback.extract_tb(e.__traceback__)[-1]
    return f"{type(e).__name__}, {Path(last.filename).name} line {last.lineno}"


class Quiet(argparse.ArgumentParser):
    def error(self, message):                            # argparse repeats what was typed, and that can be a path with a name in it
        self.exit(2, "this command is not complete, or has something in it that does not belong there. See: python3 layer3.py --help\n")


def commands() -> Quiet:
    ap = Quiet(prog="layer3.py", description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter, allow_abbrev=False)
    sub = ap.add_subparsers(dest="command", required=True)

    def add(name: str, does, text: str):
        p = sub.add_parser(name, help=text, description=text, allow_abbrev=False)
        p.add_argument("--root", help="only with --invented: the folder in place of the encrypted disk")
        p.add_argument("--invented", action="store_true", help="sound that no person ever spoke")
        p.set_defaults(does=does)
        return p
    p = add("take", take, "takes the sound of a call in, cuts it into lines and makes the sheet for the first native")
    p.add_argument("code")
    p.add_argument("--part", required=True, choices=("open", "locked"), help="decided before anybody has listened")
    p.add_argument("--people", required=True, help="the codes of A and B: AR-AE-03,AR-AE-04")
    p.add_argument("--sound", required=True, nargs="+", help="one file with two channels (left A, right B), or two files")
    p.add_argument("--companies", help="the companies that may get the sound, as the permission says: Soniox,Microsoft. Without it the sound stays on this computer")
    p.add_argument("--delete-on", default=LAST_DAY, help=f"default {LAST_DAY}")
    p = add("sheet", sheet, "takes a filled sheet in, and says which lines are still open")
    p.add_argument("code")
    p.add_argument("--writer", help="the first native's sheet (.xlsx or .csv)")
    p.add_argument("--checker", help="the second native's sheet")
    p = add("count", count, "hears the calls and prints the table")
    p.add_argument("codes", nargs="*", help="only these calls")
    p.add_argument("--ear1", required=True)
    p.add_argument("--ear2", default="")
    p.add_argument("--others", default="", help="the next engines, in the order they are asked")
    p.add_argument("--locked", action="store_true", help="opens the locked calls too, for a release decision")
    p.add_argument("--one-native", action="store_true", help="a first look, before the second native has checked")
    p.add_argument("--minutes", type=float, default=0, help="stop after this time; the same command goes on later")
    p.add_argument("--usd", type=float, default=1.0, help="stop when paid engines have cost this much")
    p.add_argument("--out", help="folder for table.md and table.json: codes and counts only")
    p = add("due", due, "which calls and voices have to be deleted")
    p.add_argument("--on", help="another day than today")
    return ap


def main(argv: list[str] | None = None) -> int:
    a = commands().parse_args(argv)
    try:
        return a.does(a)
    except Refused as e:
        print(f"refused: {e}", file=sys.stderr)
        return 2
    except (ears.TimeOver, ears.MoneyOver) as e:
        print(f"not finished: {'the time' if isinstance(e, ears.TimeOver) else 'the money'} for this run is used up. The same command goes on", file=sys.stderr)
        return 3 if isinstance(e, ears.TimeOver) else 4
    except KeyboardInterrupt:
        print("stopped. The same command goes on", file=sys.stderr)
        return 130
    except Exception as e:  # noqa: BLE001
        print(f"broken off: {where(e)}", file=sys.stderr)
        return 5


if __name__ == "__main__":
    sys.exit(main())
