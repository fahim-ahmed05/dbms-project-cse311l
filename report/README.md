# CSE311.6L Group 06 - Project Report

**Deliverable:** `CSE311L_Group06_Project_Report.pdf` (63 pages, A4, plain student report).

| File | Purpose |
| --- | --- |
| `CSE311L_Group06_Project_Report.pdf` | Final report PDF with page numbers and a table of contents |
| `CSE311L_Group06_Project_Report.html` | Editable report source (HTML + print CSS) |
| `style.css` | Plain report stylesheet: A4 portrait/landscape, Times New Roman, simple tables, code blocks and figures |
| `assets/architecture.svg` / `.png` / `.dot` | System architecture diagram (Figure 4.1) and Graphviz source |
| `assets/erd-chen-classical.svg` / `.png` | Classical Chen ER diagram (Figure 3.1) from `erd/` |
| `assets/schema-diagram.svg` / `.png` | Relational schema diagram (Figure 3.2) from `erd/` |
| `assets/screenshots/` | 38 screenshots from the running app (27) and phpMyAdmin (11), used as Figures 4.2-4.39 |

## Report contents

1. **Introduction and Objectives** - problem statement, objectives, scope and how the work was divided.
2. **Tools and Technologies Used** - the stack, why it was chosen and the database features that were not used.
3. **ER Diagram and Relational Schema** - entities, Chen ERD, schema diagram, textbook notation, foreign keys and design decisions.
4. **Technical Documentation** - architecture, mysqli connection layer, login and roles, kiosk, counter queue and confirmation, POS, inventory/restocking, reports/archive, log viewers, SQL queries with phpMyAdmin results, testing and limitations. Every figure is explained in the text.
5. **Team Contributions, Conclusion and Future Work** - plus references.

Appendices cover the database import, the project file list and the demo run data (15 seeded products across 5 categories and 3 suppliers).

## Regenerating the PDF

Open `CSE311L_Group06_Project_Report.html` in Chrome and print to PDF with A4, background graphics enabled and margins around 11/15/13/13 mm. The PDF uses a footer with page numbers (`Page X of 63`). If text edits change the page count, update the right-aligned page numbers in the table of contents.

The screenshots were captured during one demo run on a freshly imported `sql/seed_data.sql` using the seeded staff accounts (`admin`/Imrul Kader, `cashier1`/Rakib Hossain, `manager1`/Bashar Islam, test password `admin123`). The sequence is summarised in Appendix C.
