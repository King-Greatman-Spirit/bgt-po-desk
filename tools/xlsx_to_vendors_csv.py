#!/usr/bin/env python
"""
Convert a BGT vendor spreadsheet (.xlsx) to the CSV the app imports.

    python tools/xlsx_to_vendors_csv.py "vendors.xlsx" samples/real/vendors-real.csv

Reads Sheet1 and Sheet2, merges by vendor name, keeps the first email found.
The spreadsheet has no vendor codes, so a system key (V-0001...) is generated:
the vendor NAME is the real identity.
"""
import csv
import re
import sys

import openpyxl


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
        for row in wb[sheet].iter_rows(values_only=True):
            cells = ["" if c is None else str(c).strip() for c in row]
            if len(cells) < 5:
                continue

            name, email = cells[1], cells[4]
            key = re.sub(r"[^A-Z0-9]+", " ", name.upper()).strip()
            if len(key) <= 3 or key == "VENDORS LIST":
                continue

            # Skip region / category headings: a bare name with nothing else.
            if not any(cells[2:6]):
                continue

            if key not in vendors:
                vendors[key] = {"name": name, "email": ""}
                order.append(key)
            if "@" in email and not vendors[key]["email"]:
                vendors[key]["email"] = email

    with open(dst, "w", newline="", encoding="utf-8") as fh:
        writer = csv.writer(fh)
        writer.writerow(["code", "name", "email"])
        for i, key in enumerate(order, 1):
            writer.writerow([f"V-{i:04d}", vendors[key]["name"], vendors[key]["email"]])

    with_email = sum(1 for v in vendors.values() if v["email"])
    print(f"{len(order)} vendors written to {dst} ({with_email} with an email)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
