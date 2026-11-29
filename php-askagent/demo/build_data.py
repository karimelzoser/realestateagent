# -*- coding: utf-8 -*-
"""Builds the ASK demo catalog CSVs (importer format) and optional demo leads SQL."""
import csv, os, re

BASE = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(BASE, "data")
TODAY = "2026-11-30"

DEVELOPERS = [
    ("Nile Urban Development", "Fictional demo developer. Mid-market residential; garden compounds; phased delivery."),
    ("Almanar Developments", "Fictional demo developer. Boutique residential in New Cairo; semi-finished product."),
    ("Delta Stone Developments", "Fictional demo developer. Commercial and mixed-use; offices clinics and retail."),
    ("Zahra Developments", "Fictional demo developer. West Cairo residential; finished apartments and penthouses."),
    ("Westline Developments", "Fictional demo developer. New Zayed villas townhouses and apartments."),
]

PROJECTS = [
    ("Nile Urban Development", "Nile Garden Residences", "New Cairo - Fifth Settlement (التجمع الخامس)",
     "Q4 2028",
     "Garden residences around a landscaped central court. Two buildings and three apartment layouts plus ground-floor retail."),
    ("Almanar Developments", "Almanar Residence", "New Cairo - Beit Al Watan (بيت الوطن)",
     "Q3 2027",
     "Five low-rise buildings on a quiet street. Apartments and duplexes delivered semi-finished."),
    ("Delta Stone Developments", "Delta Stone Business Park", "New Cairo - North Teseen (التسعين الشمالي)",
     "Q1 2028",
     "Commercial park with offices clinics and a retail promenade facing the main street."),
    ("Zahra Developments", "Zahra Park", "Sheikh Zayed City (الشيخ زايد)",
     "Q2 2029",
     "Gated compound with a clubhouse and a central park. Apartments duplexes and penthouses."),
    ("Zahra Developments", "Zahra One", "Sheikh Zayed City (الشيخ زايد)",
     "Ready to move (استلام فوري)",
     "Boutique ready building with a small residents garden and covered parking."),
    ("Westline Developments", "Westline Gardens", "New Zayed (زايد الجديدة)",
     "Q4 2029",
     "Villa community with townhouses twin houses and standalone villas plus two apartment buildings."),
]

# project -> prefix, list of (type, bedrooms, sizes, price per sqm)
MIX = {
    "Nile Garden Residences": ("NGR", [
        ("studio", 0, [48, 52], 90000),
        ("apartment", 1, [72, 78, 85], 91000),
        ("apartment", 2, [108, 118, 128], 93000),
        ("apartment", 3, [145, 158, 165], 94000),
        ("retail", 0, [45, 62, 70], 155000),
    ]),
    "Almanar Residence": ("ALR", [
        ("apartment", 2, [105, 112, 120], 80000),
        ("apartment", 3, [140, 150, 158], 82000),
        ("duplex", 4, [195, 208, 215], 83000),
    ]),
    "Delta Stone Business Park": ("DSB", [
        ("office", 0, [62, 78, 95, 115], 102000),
        ("clinic", 0, [55, 70, 85], 108000),
        ("retail", 0, [45, 65, 95], 160000),
    ]),
    "Zahra Park": ("ZHP", [
        ("apartment", 2, [112, 120, 130], 96000),
        ("apartment", 3, [150, 162, 172], 98000),
        ("duplex", 4, [205, 218, 230], 99000),
        ("penthouse", 3, [185, 198, 210], 100000),
    ]),
    "Zahra One": ("ZHO", [
        ("apartment", 1, [78, 84, 88], 116000),
        ("apartment", 2, [115, 124, 132], 118000),
        ("apartment", 3, [155, 163, 170], 120000),
    ]),
    "Westline Gardens": ("WLG", [
        ("apartment", 2, [105, 115, 125], 76000),
        ("apartment", 3, [140, 150, 160], 78000),
        ("townhouse", 3, [190, 202, 215], 100000),
        ("twinhouse", 4, [250, 262, 275], 110000),
        ("villa", 5, [310, 330, 350], 118000),
    ]),
}

PLANS = [
    ("Nile Garden Residences", "5% down - 8 years", 5, 8, "quarterly",
     "Equal quarterly installments. 10% due on handover. 8% maintenance on handover paid over 24 months."),
    ("Nile Garden Residences", "10% down - 7 years", 10, 7, "quarterly",
     "Equal quarterly installments. 10% due on handover. 8% maintenance on handover paid over 24 months."),
    ("Nile Garden Residences", "15% down - 6 years", 15, 6, "quarterly",
     "Equal quarterly installments. 10% due on handover. 8% maintenance on handover paid over 24 months."),
    ("Nile Garden Residences", "Cash - 30% discount", 100, 0, "cash",
     "Full payment at contract. Discount applied to the unit price. Maintenance on handover."),
    ("Almanar Residence", "10% down - 6 years", 10, 6, "quarterly",
     "Semi-finished delivery. 8% maintenance on handover. Parking included in the price."),
    ("Almanar Residence", "15% down - 5 years", 15, 5, "quarterly",
     "Semi-finished delivery. 8% maintenance on handover. Parking included in the price."),
    ("Almanar Residence", "Cash - 25% discount", 100, 0, "cash",
     "Full payment at contract. Discount applied to the unit price."),
    ("Delta Stone Business Park", "15% down - 6 years", 15, 6, "quarterly",
     "Commercial units. 10% due on handover. Maintenance fund on handover."),
    ("Delta Stone Business Park", "20% down - 5 years", 20, 5, "quarterly",
     "Commercial units. 10% due on handover. Maintenance fund on handover."),
    ("Delta Stone Business Park", "Cash - 25% discount", 100, 0, "cash",
     "Full payment at contract. Discount applied to the unit price."),
    ("Zahra Park", "10% down - 8 years", 10, 8, "quarterly",
     "Finished delivery. 10% due on handover. 8% maintenance on handover over 24 months. Club membership separate."),
    ("Zahra Park", "15% down - 7 years", 15, 7, "quarterly",
     "Finished delivery. 10% due on handover. 8% maintenance on handover over 24 months. Club membership separate."),
    ("Zahra Park", "20% down - 6 years", 20, 6, "quarterly",
     "Finished delivery. 10% due on handover. 8% maintenance on handover over 24 months. Club membership separate."),
    ("Zahra One", "25% down - 3 years", 25, 3, "quarterly",
     "Ready units. Balance over 3 years. 8% maintenance on contract. Immediate delivery."),
    ("Zahra One", "Cash - 20% discount", 100, 0, "cash",
     "Ready units. Full payment at contract with discount. Immediate delivery."),
    ("Westline Gardens", "10% down - 9 years", 10, 9, "quarterly",
     "Villas and townhouses. 10% due on handover. 8% maintenance on handover. Garage included."),
    ("Westline Gardens", "15% down - 8 years", 15, 8, "quarterly",
     "Villas and townhouses. 10% due on handover. 8% maintenance on handover. Garage included."),
    ("Westline Gardens", "Cash - 25% discount", 100, 0, "cash",
     "Full payment at contract. Discount applied to the unit price."),
]


def round_price(v):
    return int(round(v / 5000.0) * 5000)


def build_units():
    rows = []
    for project, (prefix, mix) in MIX.items():
        i = 0
        for utype, beds, sizes, ppm in mix:
            for size in sizes:
                for variant in range(2):  # same layout on two floors
                    i += 1
                    building = "A" if i % 2 else "B"
                    floor = 1 + (i % 5) + variant
                    code = "%s-%s-%d%02d" % (prefix, building, floor, i)
                    price = round_price(size * ppm * (1 + 0.015 * (floor - 1)))
                    if i % 7 == 3:
                        status = "reserved"
                    elif i % 11 == 5:
                        status = "sold"
                    else:
                        status = "available"
                    rows.append([project, code, utype, "" if beds == 0 else beds, size, price, TODAY, status])
    return rows


def main():
    os.makedirs(DATA, exist_ok=True)
    with open(os.path.join(DATA, "01_developers.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["name", "notes"])
        for r in DEVELOPERS:
            w.writerow(r)

    with open(os.path.join(DATA, "02_projects.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["developer", "name", "area", "delivery_date", "description"])
        for r in PROJECTS:
            w.writerow(r)

    units = build_units()
    with open(os.path.join(DATA, "03_units.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["project", "code", "type", "bedrooms", "size_sqm", "price_egp", "price_date", "status"])
        for r in units:
            w.writerow(r)

    with open(os.path.join(DATA, "04_plans.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["project", "name", "down_payment_pct", "years", "installment_freq", "notes", "price_date"])
        for r in PLANS:
            w.writerow([r[0], r[1], r[2], r[3], r[4], r[5], TODAY])

    # validation
    codes = [r[1] for r in units]
    assert len(codes) == len(set(codes)), "duplicate unit codes"
    assert all(isinstance(r[5], int) for r in units)
    proj_names = {p[1] for p in PROJECTS}
    assert all(r[0] in proj_names for r in units), "unit project mismatch"
    assert all(r[0] in proj_names for r in PLANS), "plan project mismatch"
    dev_names = {d[0] for d in DEVELOPERS}
    assert all(p[0] in dev_names for p in PROJECTS), "project developer mismatch"
    print("developers", len(DEVELOPERS), "projects", len(PROJECTS), "units", len(units), "plans", len(PLANS))
    from collections import Counter
    print("status", Counter(r[7] for r in units))
    print("types", Counter(r[2] for r in units))
    print("price range", min(r[5] for r in units), max(r[5] for r in units))


if __name__ == "__main__":
    main()
