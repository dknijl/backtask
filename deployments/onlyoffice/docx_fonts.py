# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Resolve missing Word fonts in the converter's temporary copy."""
import json
import os
import posixpath
from pathlib import Path
import re
import shutil
import sys
import unicodedata
from zipfile import BadZipFile, ZipFile

from lxml import etree

WORD = ("http://schemas.openxmlformats.org/wordprocessingml/2006/main",
        "http://purl.oclc.org/ooxml/wordprocessingml/main")
DRAWING = ("http://schemas.openxmlformats.org/drawingml/2006/main",
           "http://purl.oclc.org/ooxml/drawingml/main")
SERIF = re.compile(r"明朝|宋体|宋體|mincho|mingliu|simsun|(?<!sans )(?<!sans-)serif|times new roman|cambria")
SANS = "Noto Sans CJK JP"
MINCHO = "Noto Serif CJK JP"


def key(name):
    return unicodedata.normalize("NFKC", name).casefold().strip()


def converter_fonts(table):
    # allfontsgen records one JSON array per font family in this section.
    section = table.read_text().split('window["__fonts_infos"] = [', 1)[1].split("];", 1)[0]
    return {key(json.loads(line.rstrip(","))[0]) for line in section.splitlines() if line.startswith("[")}


def parse_xml(data):
    return etree.fromstring(data, etree.XMLParser(resolve_entities=False, load_dtd=False, no_network=True))


def font_table(archive, available):
    serif = set()
    for path in archive.namelist():
        if path.rsplit("/", 1)[-1] != "fontTable.xml":
            continue
        root = parse_xml(archive.read(path))
        for ns in WORD:
            prefix = "{" + ns + "}"
            for font in root.iter(prefix + "font"):
                name = key(font.get(prefix + "name", ""))
                if any(font.find(prefix + tag) is not None for tag in
                       ("embedRegular", "embedBold", "embedItalic", "embedBoldItalic")):
                    available.add(name)
                alias = font.find(prefix + "altName")
                if alias is not None and key(alias.get(prefix + "val", "")) in available:
                    available.add(name)
                family = font.find(prefix + "family")
                if family is not None and family.get(prefix + "val") == "roman":
                    serif.add(name)
    return serif


def japanese_theme_fallbacks(archive, available, serif):
    # Word uses the document theme language to resolve an empty East Asian
    # typeface via the supplemental Jpan entry. x2t may ignore that entry.
    if "word/settings.xml" not in archive.namelist() or "word/_rels/document.xml.rels" not in archive.namelist():
        return {}
    settings = parse_xml(archive.read("word/settings.xml"))
    japanese = any(node.get("{%s}eastAsia" % ns, "").lower().split("-")[0] == "ja"
                   for ns in WORD for node in settings.iter("{%s}themeFontLang" % ns))
    if not japanese:
        return {}
    rels = parse_xml(archive.read("word/_rels/document.xml.rels"))
    for rel in rels:
        if not rel.get("Type", "").endswith("/theme") or rel.get("TargetMode") == "External":
            continue
        path = posixpath.normpath(posixpath.join("word", rel.get("Target", ""))).lstrip("/")
        if path not in archive.namelist():
            continue
        theme = parse_xml(archive.read(path))
        fonts = {}
        for ns in DRAWING:
            for group in ("major", "minor"):
                prefix = "{%s}" % ns
                family = theme.find(".//" + prefix + group + "Font")
                if family is None:
                    continue
                east_asian = family.find(prefix + "ea")
                if east_asian is None or not east_asian.get("typeface"):
                    east_asian = family.find(prefix + 'font[@script="Jpan"]')
                if east_asian is not None:
                    fallback = missing_family(east_asian.get("typeface", ""), available, serif)
                    if fallback:
                        fonts[group + "EastAsia"] = fallback
        return fonts
    return {}


def missing_family(name, available, serif):
    name = key(name)
    if not name or name in available or name.startswith("+"):
        return None
    return MINCHO if name in serif or SERIF.search(name) else SANS


def replace_missing(element, attr, available, serif):
    fallback = missing_family(element.get(attr, ""), available, serif)
    if not fallback:
        return False
    element.set(attr, fallback)
    return True


def substituted_xml(data, available, serif, themes):
    root = parse_xml(data)
    changed = False
    for ns in WORD:
        prefix = "{" + ns + "}"
        for font in root.iter(prefix + "rFonts"):
            theme = font.get(prefix + "eastAsiaTheme")
            if theme in themes:
                del font.attrib[prefix + "eastAsiaTheme"]
                font.set(prefix + "eastAsia", themes[theme])
                changed = True
            for slot in ("eastAsia", "ascii", "hAnsi", "cs"):
                changed |= replace_missing(font, prefix + slot, available, serif)
    for ns in DRAWING:
        for tag in ("font", "ea", "latin", "cs"):
            for font in root.iter("{%s}%s" % (ns, tag)):
                changed |= replace_missing(font, "typeface", available, serif)
    return etree.tostring(root.getroottree(), encoding="UTF-8") if changed else None


def preview_copy(source, destination, table):
    available = converter_fonts(table)
    with ZipFile(source) as archive:
        serif = font_table(archive, available)
        themes = japanese_theme_fallbacks(archive, available, serif)
        changes = {}
        for entry in archive.infolist():
            if entry.filename.startswith("word/") and entry.filename.endswith(".xml"):
                replacement = substituted_xml(archive.read(entry), available, serif, themes)
                if replacement is not None:
                    changes[entry.filename] = replacement
        if not changes:
            return source
        with ZipFile(destination, "w") as result:
            for entry in archive.infolist():
                if entry.filename in changes:
                    result.writestr(entry, changes.pop(entry.filename))
                else:
                    with archive.open(entry) as original, result.open(entry, "w") as copy:
                        shutil.copyfileobj(original, copy)
    return destination


if __name__ == "__main__":
    converter, original, output = map(Path, sys.argv[1:])
    try:
        source = preview_copy(original, output.with_name("preview.docx"), converter.with_name("AllFonts.js"))
    except (OSError, ValueError, BadZipFile, etree.XMLSyntaxError):
        # Keep the native conversion path for packages whose XML cannot be normalized.
        source = original
    os.execv(converter, [str(converter), str(source), str(output)])
