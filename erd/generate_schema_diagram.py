"""Generate the relational schema diagram (Graphviz DOT) for the POS project.

Run:  python generate_schema_diagram.py
Then: dot -Tsvg -o schema-diagram.svg schema-diagram.dot
      dot -Tpng -Gdpi=180 -o schema-diagram.png schema-diagram.dot
"""

TABLES = {
    "USERS": [
        ("id", "INT", "PK"), ("full_name", "VARCHAR(100)", ""),
        ("username", "VARCHAR(50)", "UQ"), ("password_hash", "VARCHAR(255)", ""),
        ("role", "ENUM", ""), ("email", "VARCHAR(120)", ""),
        ("phone", "VARCHAR(20)", ""), ("is_active", "TINYINT", ""),
        ("created_at", "DATETIME", ""), ("last_login_at", "DATETIME", ""),
    ],
    "CATEGORIES": [
        ("id", "INT", "PK"), ("name", "VARCHAR(100)", "UQ"),
        ("description", "VARCHAR(255)", ""), ("created_at", "DATETIME", ""),
    ],
    "SUPPLIERS": [
        ("id", "INT", "PK"), ("company_name", "VARCHAR(150)", ""),
        ("contact_person", "VARCHAR(100)", ""), ("phone", "VARCHAR(30)", ""),
        ("email", "VARCHAR(120)", ""), ("address", "VARCHAR(255)", ""),
        ("created_at", "DATETIME", ""),
    ],
    "PRODUCTS": [
        ("id", "INT", "PK"), ("sku", "VARCHAR(50)", "UQ"),
        ("barcode", "VARCHAR(50)", "UQ"), ("name", "VARCHAR(150)", ""),
        ("description", "VARCHAR(255)", ""), ("category_id", "INT", "FK"),
        ("supplier_id", "INT", "FK"), ("price", "DECIMAL(10,2)", ""),
        ("cost_price", "DECIMAL(10,2)", ""), ("stock_qty", "INT", ""),
        ("min_stock_alert", "INT", ""), ("is_active", "TINYINT", ""),
        ("created_at", "DATETIME", ""), ("updated_at", "DATETIME", ""),
    ],
    "KIOSK_SESSIONS": [
        ("id", "INT", "PK"), ("kiosk_code", "VARCHAR(20)", ""),
        ("session_token", "VARCHAR(64)", "UQ"), ("created_at", "DATETIME", ""),
        ("expires_at", "DATETIME", ""), ("status", "ENUM", ""),
    ],
    "KIOSK_ORDERS": [
        ("id", "INT", "PK"), ("session_id", "INT", "FK"),
        ("order_no", "VARCHAR(20)", "UQ"),
        ("customer_name", "VARCHAR(60)", ""), ("status", "ENUM", ""),
        ("created_at", "DATETIME", ""), ("submitted_at", "DATETIME", ""),
        ("confirmed_at", "DATETIME", ""), ("confirmed_by", "INT", "FK"),
        ("total_amount", "DECIMAL(10,2)", ""),
    ],
    "KIOSK_ORDER_ITEMS": [
        ("id", "INT", "PK"), ("order_id", "INT", "FK"),
        ("product_id", "INT", "FK"), ("quantity", "INT", ""),
        ("unit_price", "DECIMAL(10,2)", ""),
    ],
    "TRANSACTIONS": [
        ("id", "INT", "PK"), ("trans_no", "VARCHAR(30)", "UQ"),
        ("cashier_id", "INT", "FK"), ("kiosk_order_id", "INT", "FK"),
        ("subtotal", "DECIMAL(10,2)", ""), ("discount_amount", "DECIMAL(10,2)", ""),
        ("total_amount", "DECIMAL(10,2)", ""), ("payment_method", "ENUM", ""),
        ("trans_date", "DATETIME", ""), ("status", "ENUM", ""),
    ],
    "TRANSACTION_ITEMS": [
        ("id", "INT", "PK"), ("transaction_id", "INT", "FK"),
        ("product_id", "INT", "FK"), ("quantity", "INT", ""),
        ("unit_price", "DECIMAL(10,2)", ""),
        ("line_total", "DECIMAL(10,2)", "GEN"),
    ],
    "STOCK_AUDIT_LOGS": [
        ("id", "INT", "PK"), ("product_id", "INT", "LOG"),
        ("product_name_snapshot", "VARCHAR(150)", ""), ("change_type", "ENUM", ""),
        ("quantity_change", "INT", ""), ("stock_before", "INT", ""),
        ("stock_after", "INT", ""), ("reference_type", "VARCHAR(30)", ""),
        ("reference_id", "INT", ""), ("notes", "VARCHAR(255)", ""),
        ("created_at", "DATETIME", ""),
    ],
    "USER_LOGIN_LOGS": [
        ("id", "INT", "PK"), ("user_id", "INT", "LOG"),
        ("username", "VARCHAR(50)", ""), ("event_type", "ENUM", ""),
        ("ip_address", "VARCHAR(45)", ""), ("user_agent", "VARCHAR(255)", ""),
        ("event_at", "DATETIME", ""),
    ],
    "DAILY_SALES_ARCHIVAL": [
        ("id", "INT", "PK"), ("sales_date", "DATE", "UQ"),
        ("total_transactions", "INT", ""), ("total_items_sold", "INT", ""),
        ("gross_sales", "DECIMAL(12,2)", ""), ("total_discount", "DECIMAL(12,2)", ""),
        ("net_sales", "DECIMAL(12,2)", ""), ("total_profit", "DECIMAL(12,2)", ""),
        ("archived_at", "DATETIME", ""),
    ],
}

# (parent table, parent column, child table, child column, label)
FKS = [
    ("CATEGORIES", "id", "PRODUCTS", "category_id", "1:N"),
    ("SUPPLIERS", "id", "PRODUCTS", "supplier_id", "1:N"),
    ("USERS", "id", "KIOSK_ORDERS", "confirmed_by", "1:N"),
    ("KIOSK_SESSIONS", "id", "KIOSK_ORDERS", "session_id", "1:N"),
    ("KIOSK_ORDERS", "id", "KIOSK_ORDER_ITEMS", "order_id", "1:N"),
    ("PRODUCTS", "id", "KIOSK_ORDER_ITEMS", "product_id", "1:N"),
    ("USERS", "id", "TRANSACTIONS", "cashier_id", "1:N"),
    ("KIOSK_ORDERS", "id", "TRANSACTIONS", "kiosk_order_id", "1:0..1"),
    ("TRANSACTIONS", "id", "TRANSACTION_ITEMS", "transaction_id", "1:N"),
    ("PRODUCTS", "id", "TRANSACTION_ITEMS", "product_id", "1:N"),
]

LOG_LINKS = [
    ("PRODUCTS", "STOCK_AUDIT_LOGS", "logs stock (no FK)"),
    ("TRANSACTIONS", "STOCK_AUDIT_LOGS", "sale snapshot"),
    ("USERS", "USER_LOGIN_LOGS", "login events"),
    ("TRANSACTIONS", "DAILY_SALES_ARCHIVAL", "rollup"),
]

STORE = {"USERS", "CATEGORIES", "SUPPLIERS", "PRODUCTS", "KIOSK_SESSIONS",
         "KIOSK_ORDERS", "KIOSK_ORDER_ITEMS", "TRANSACTIONS", "TRANSACTION_ITEMS"}

MARKUP = {
    "PK": "<U>{}</U> <B>PK</B>",
    "UQ": "<U>{}</U> <I>UQ</I>",
    "FK": "{} <I>FK</I>",
    "LOG": "{} <I>no FK</I>",
    "GEN": "{} <I>generated</I>",
    "": "{}",
}


def table_node(name):
    header_bg = "#2F5597" if name in STORE else "#9C3B3B"
    rows = ['<TR><TD BGCOLOR="%s"><FONT COLOR="white"><B>%s</B></FONT></TD></TR>'
            % (header_bg, name)]
    for col, typ, key in TABLES[name]:
        label = MARKUP[key].format(col)
        rows.append('<TR><TD ALIGN="LEFT" BALIGN="LEFT">%s : %s</TD></TR>' % (label, typ))
    return '%s [shape=plain, label=<<TABLE BORDER="1" CELLBORDER="0" CELLSPACING="0" CELLPADDING="2">%s</TABLE>>];' % (
        name, "".join(rows))


def main():
    lines = [
        "/* Relational schema diagram - CSE311.6L Group 6",
        "   Blue = pos_store_db, red = pos_analytics_logs_db.",
        "   PK underlined, UQ = unique, FK = foreign key, GEN = generated column. */",
        "digraph Schema {",
        '  graph [rankdir=TB, fontname="Segoe UI", fontsize=10, nodesep=0.35, ranksep=0.6];',
        '  node  [fontname="Segoe UI", fontsize=9];',
        '  edge  [fontname="Segoe UI", fontsize=8, color="#555555", arrowsize=0.7];',
        "  subgraph cluster_store {",
        '    label="pos_store_db (operational)"; color="#2F5597";',
        '    style="filled,rounded"; fillcolor="#F2F6FC"; fontsize=13;',
    ]
    lines += ["    " + table_node(n) for n in TABLES if n in STORE]
    lines += [
        "  }",
        "  subgraph cluster_logs {",
        '    label="pos_analytics_logs_db (history / reports)"; color="#9C3B3B";',
        '    style="filled,rounded"; fillcolor="#FDF2F2"; fontsize=13;',
    ]
    lines += ["    " + table_node(n) for n in TABLES if n not in STORE]
    lines += ["  }"]

    for parent, pcol, child, ccol, label in FKS:
        lines.append('  %s -> %s [label="%s -> %s (%s)", arrowhead=normal, arrowtail=none];'
                     % (parent, child, pcol, ccol, label))
    for parent, child, label in LOG_LINKS:
        lines.append('  %s -> %s [label="%s", style=dashed, color="#999999"];'
                     % (parent, child, label))
    lines.append("}")
    with open("schema-diagram.dot", "w", encoding="utf-8") as fh:
        fh.write("\n".join(lines) + "\n")
    print("wrote schema-diagram.dot")


if __name__ == "__main__":
    main()
