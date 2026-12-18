# CSE311.6L Group 06 - Project Report

**Deliverable:** `CSE311L_Group06_Project_Report.pdf` (53 pages, A4, print-ready).

| File | Purpose |
| --- | --- |
| `CSE311L_Group06_Project_Report.pdf` | Final report PDF with page numbers and a table of contents with page numbers |
| `CSE311L_Group06_Project_Report.html` | Editable report source (HTML + print CSS) |
| `style.css` | Report stylesheet (A4 portrait/landscape, cover, tables, figures, code) |
| `assets/architecture.svg` / `.png` / `.dot` | System architecture diagram (Figure 4.1) and Graphviz source |
| `assets/erd-chen-classical.svg` / `.png` | Classical Chen ER diagram (Figure 3.1) from `erd/` |
| `assets/schema-diagram.svg` / `.png` | Relational schema diagram (Figure 3.2) from `erd/` |
| `assets/screenshots/` | 39 screenshots from the running app and phpMyAdmin (Figures 4.2-4.40) |

## Report contents

1. **Goals and Objectives** - problem statement, goals, acceptance criteria and contribution to goals.
2. **Tools and Technologies** - stack and reasons for the choices.
3. **ER Diagram and Relational Schema** - Chen ERD, relational schema diagram, textbook notation and design rules.
4. **Technical Documentation** - architecture, connection layer, authentication and roles, kiosk, counter queue/confirmation, POS, inventory/restocking, reports/archive/audit, triggers, testing and security. Every figure has a written explanation.
5. **Team Contributions, Conclusion and Future Work** - plus declaration and references.

Appendices cover the database import, project files and the demo run data (15 seeded products across 5 categories and 3 suppliers).

## Regenerating the PDF

Open `CSE311L_Group06_Project_Report.html` in Chrome and print to PDF with A4, background graphics enabled and margins around 11/15/13/13 mm. The PDF uses a footer with page numbers (`Page X of 53`). If text edits change the page count, update the right-aligned page numbers in the table of contents.

The screenshots were captured during one demo run on a freshly imported `sql/seed_data.sql` using the seeded staff accounts (`admin`/Imrul Kader, `cashier1`/Rakib Hossain, `manager1`/Bashar Islam, test password `admin123`). The sequence is summarised in Appendix C.
