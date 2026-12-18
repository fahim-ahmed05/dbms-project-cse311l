# Entity Relationship Diagram

**Project:** Inventory & POS System with Self-Service Kiosk — CSE311.6L Group 6

This folder contains the two final figures for the report. The written schema is
in [`../SCHEMA.md`](../SCHEMA.md), and the executable schema is in `../sql/`.

---

## 1. Textbook (Chen) ER diagram — use this as the ERD figure

| File | Use |
| --- | --- |
| [`erd-chen-classical.svg`](erd-chen-classical.svg) | **Primary figure.** Vector, never blurry. |
| [`erd-chen-classical.png`](erd-chen-classical.png) | Raster fallback if your report tool will not accept SVG |
| [`erd-chen-classical.dot`](erd-chen-classical.dot) | Editable Graphviz source |
| [`erd-chen-classical-clean.svg`](erd-chen-classical-clean.svg) | Intermediate SVG before the double lines are added |
| [`add_double_lines.py`](add_double_lines.py) | Adds the double strokes to the SVG |

### Legend

| Symbol | Meaning |
| --- | --- |
| Rectangle | Entity set (table) |
| Diamond | Relationship set |
| Oval | Attribute; **underlined** = key attribute |
| `1`, `N`, `0..1` | Cardinality |
| **Double line** | **Total participation** — every entity instance must take part in the relationship |

Double lines appear on the entity side of eight relationships:
`PRODUCTS–CLASSIFIES`, `TRANSACTIONS–HANDLES`, `KIOSK_ORDERS–PLACES`,
`KIOSK_ORDER_ITEMS–CONTAINS`, `KIOSK_ORDER_ITEMS–SELECTED IN`,
`TRANSACTIONS–CONTAINS` (business rule), `TRANSACTION_ITEMS–CONTAINS` and
`TRANSACTION_ITEMS–SOLD AS`.

### Caption to use in the report

> The four relationships reaching the analytics entities (`RECORDS`, `SNAPSHOT`,
> `LOGS IN`, `ROLLED UP`) are logical links: `pos_analytics_logs_db` deliberately
> has no cross-database foreign keys, so audit history is append-only and
> survives changes in the operational database.

---

## 2. Relational schema diagram

| File | Use |
| --- | --- |
| [`schema-diagram.svg`](schema-diagram.svg) | **Vector — use this in the report** |
| [`schema-diagram.png`](schema-diagram.png) | Raster fallback |
| [`schema-diagram.dot`](schema-diagram.dot) | Generated Graphviz source |
| [`generate_schema_diagram.py`](generate_schema_diagram.py) | Generates the `.dot` from the table definitions |

Each table box lists its columns with PK underlined, `UQ` for unique, `FK` for
foreign key. Tables are grouped
into clusters for the two databases. The same information in text form is in
[`../SCHEMA.md`](../SCHEMA.md).

---

## Regenerate the figures

Run from this folder. Requires Graphviz (`dot`), Python, and the Python packages
`svglib`, `reportlab` and `pypdfium2`.

```powershell
# Chen ERD: DOT -> clean SVG -> double lines -> PNG
dot -Tsvg -o erd-chen-classical-clean.svg erd-chen-classical.dot
python add_double_lines.py erd-chen-classical-clean.svg erd-chen-classical.svg
python -c "from svglib.svglib import svg2rlg; from reportlab.pdfgen import canvas; import pypdfium2 as p; d=svg2rlg('erd-chen-classical.svg'); c=canvas.Canvas('_tmp.pdf',pagesize=(d.width,d.height)); d.drawOn(c,0,0); c.save(); p.PdfDocument('_tmp.pdf')[0].render(scale=7830/d.width).to_pil().save('erd-chen-classical.png')"
Remove-Item _tmp.pdf

# Relational schema diagram
python generate_schema_diagram.py
dot -Tsvg -o schema-diagram.svg schema-diagram.dot
dot -Tpng -Gdpi=180 -o schema-diagram.png schema-diagram.dot
```

`add_double_lines.py` expects exactly eight matching edges and prints a warning
if a relationship name changes.

---

## Database boundaries

| Database | Entities | Foreign keys |
| --- | --- | --- |
| `pos_store_db` | USERS, CATEGORIES, SUPPLIERS, PRODUCTS, KIOSK_SESSIONS, KIOSK_ORDERS, KIOSK_ORDER_ITEMS, TRANSACTIONS, TRANSACTION_ITEMS | Enforced inside this database |
| `pos_analytics_logs_db` | STOCK_AUDIT_LOGS, USER_LOGIN_LOGS, DAILY_SALES_ARCHIVAL | **None** — deliberately decoupled; the audit tables store a copy of the id/name plus `reference_type` / `reference_id` |

## Relationship notes

- **CATEGORIES / SUPPLIERS → PRODUCTS** — one category or supplier has many products; a product belongs to exactly one category and at most one supplier.
- **KIOSK_SESSIONS → KIOSK_ORDERS** — a kiosk session may create several orders over time (e.g. after a cancelled order).
- **KIOSK_ORDERS → KIOSK_ORDER_ITEMS → PRODUCTS** — the cart. These rows carry **no stock effect**.
- **KIOSK_ORDERS → TRANSACTIONS** — optional (0..1). A direct cashier sale has no kiosk order; a confirmed kiosk order has exactly one transaction.
- **TRANSACTIONS → TRANSACTION_ITEMS → PRODUCTS** — the actual sale. When a sale is saved, the PHP page inserts the `TRANSACTION_ITEMS` rows, updates `PRODUCTS.stock_qty` and writes the audit rows.
- **USERS → TRANSACTIONS** — every sale records the cashier who handled it. **USERS → KIOSK_ORDERS** — the cashier who confirmed a kiosk order (nullable until confirmed).
- `line_total` is not stored in the table; reports calculate `quantity * unit_price` in the `SELECT`. Table definitions are in `sql/pos_store_db.sql` and `SCHEMA.md`.
- Audit tables are **append-only** and have no FK constraints, so old audit history is never broken by changes in the operational database.
