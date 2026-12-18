#!/usr/bin/env python
"""
Convert a BGT vendor spreadsheet (.xlsx) to the CSV the app imports.

    python tools/xlsx_to_vendors_csv.py "vendors.xlsx" samples/real/vendors-real.csv

Reads Sheet1 and Sheet2, merges by vendor name, keeps the first email found
and the first category found. The spreadsheet has no vendor codes, so a
system key (V-0001...) is generated: the vendor NAME is the real identity.
The category headings (column C) are carried into the `category` column.
"""
import csv
import re
import sys

import openpyxl

# Column-C headings that are titles, not categories.
NOT_CATEGORIES = {"CATEGORY"}
REGIONS = {"WARRI", "LAGOS", "PORTHARCOURT", "PORT HARCOURT"}


def main() -> int:
    if len(sys.argv) < 3:
        print(__doc__)
        return 1

    src, dst = sys.argv[1], sys.argv[2]
    wb = openpyxl.load_workbook(src, data_only=True)

    vendors: dict[str, dict] = {}
    order: list[str] = []

    for sheet in ("Sheet1", "Sheet2"):
        if sheet not in wb.sheetnames:
            continue
        category = ""
        for row in wb[sheet].iter_rows(values_only=True):
            cells = ["" if c is None else str(c).strip() for c in row]
            if len(cells) < 5:
                continue

            name, email = cells[1], cells[4]
            has_contact = any(cells[2:6])

            # A category heading: text in column C, no vendor name.
            if not name and cells[2]:
                heading = re.sub(r"\s+", " ", cells[2]).strip()
                if heading.upper() not in NOT_CATEGORIES and "VENDORS LIST" not in heading.upper() and re.search(r"[A-Za-z]", heading):
                    category = heading
                continue

            key = re.sub(r"[^A-Z0-9]+", " ", name.upper()).strip()
            if len(key) <= 3 or key == "VENDORS LIST" or key in REGIONS or key.startswith("F16"):
                continue

            # A vendor needs contact details, or at least a category to
            # belong to (some subcontractors have only a name).
            if not has_contact and not category:
                continue
            # Skip rows where column C is prose, not a vendor (e.g. CRITICAL:).
            if not name or (cells[2] and not cells[3] and not cells[4]):
                continue

            if key not in vendors:
                vendors[key] = {"name": name, "email": "", "category": category}
                order.append(key)
            if "@" in email and not vendors[key]["email"]:
                vendors[key]["email"] = email
            if category:
                cats = [c for c in vendors[key]["category"].split(";") if c]
                if category not in cats:
                    cats.append(category)
                    vendors[key]["category"] = ";".join(cats)

    with open(dst, "w", newline="", encoding="utf-8") as fh:
        writer = csv.writer(fh)
        writer.writerow(["code", "name", "email", "category"])
        for i, key in enumerate(order, 1):
            v = vendors[key]
            writer.writerow([f"V-{i:04d}", v["name"], v["email"], v["category"]])

    with_email = sum(1 for v in vendors.values() if v["email"])
    categories = sorted({v["category"] for v in vendors.values() if v["category"]})
    print(f"{len(order)} vendors written to {dst} ({with_email} with an email, {len(categories)} categories)")
    for c in categories:
        n = sum(1 for v in vendors.values() if v["category"] == c)
        print(f"  {n:3d}  {c}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
