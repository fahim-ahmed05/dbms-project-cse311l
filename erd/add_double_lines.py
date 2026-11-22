"""Add Chen-style total-participation double lines to the classical ERD SVG.

Graphviz draws a clean layout but has no native "double line" edge style.
Adding a parallel DOT edge distorts the layout, so instead we duplicate the
rendered <path> of each qualifying edge with a small perpendicular offset.

Usage:
    dot -Tsvg -o erd-chen-classical-clean.svg erd-chen-classical.dot
    python add_double_lines.py erd-chen-classical-clean.svg erd-chen-classical.svg
    python -c "import cairosvg; cairosvg.svg2png(url='erd-chen-classical.svg', write_to='erd-chen-classical.png', output_width=7830)"

The edges below are total participation (every entity instance must take part).
TRANSACTIONS--R_CONTAINS_T is total by business rule (a sale needs >= 1 line),
not by a CHECK constraint.
"""

import copy
import re
import sys
import xml.etree.ElementTree as ET

SVG_NS = "http://www.w3.org/2000/svg"
ET.register_namespace("", SVG_NS)
NS = "{" + SVG_NS + "}"

TARGETS = {
    "R_CLASSIFIES--PRODUCTS",
    "R_HANDLES--TRANSACTIONS",
    "R_PLACES--KIOSK_ORDERS",
    "R_CONTAINS_K--KIOSK_ORDER_ITEMS",
    "R_SELECTED--KIOSK_ORDER_ITEMS",
    "TRANSACTIONS--R_CONTAINS_T",
    "R_CONTAINS_T--TRANSACTION_ITEMS",
    "R_SOLD_AS--TRANSACTION_ITEMS",
}

OFFSET = 2.5  # separation between the two strokes, in SVG user units


def endpoints(path_d):
    nums = [float(n) for n in re.findall(r"-?\d+(?:\.\d+)?", path_d)]
    return (nums[0], nums[1]), (nums[-2], nums[-1])


def add_double_lines(src, dst, offset=OFFSET):
    tree = ET.parse(src)
    root = tree.getroot()
    done = set()

    for group in root.iter(NS + "g"):
        if group.get("class") != "edge":
            continue
        title = group.find(NS + "title")
        path = group.find(NS + "path")
        if title is None or path is None or title.text not in TARGETS:
            continue

        (x1, y1), (x2, y2) = endpoints(path.get("d"))
        dx, dy = x2 - x1, y2 - y1
        length = (dx * dx + dy * dy) ** 0.5 or 1.0
        ox, oy = -dy / length * offset, dx / length * offset

        duplicate = copy.deepcopy(path)
        duplicate.set("transform", "translate(%.3f,%.3f)" % (ox, oy))
        group.insert(list(group).index(path) + 1, duplicate)
        done.add(title.text)

    tree.write(dst, encoding="utf-8", xml_declaration=True)

    missing = TARGETS - done
    if missing:
        print("WARNING: edges not found:", ", ".join(sorted(missing)))
    print("double lines added: %d/%d" % (len(done), len(TARGETS)))


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    add_double_lines(sys.argv[1], sys.argv[2])
