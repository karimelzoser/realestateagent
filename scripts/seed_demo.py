"""Optional: load a tiny made-up brokerage so you can click around. Fake data, not real prices.
Usage: python scripts/seed_demo.py"""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))
from app import csvio, db  # noqa: E402

with db.conn(bypass=True) as c:
    cur = c.cursor()
    cur.execute("INSERT INTO tenants(name) VALUES ('Demo Brokerage (fake data)') ON CONFLICT (name) DO UPDATE SET name=EXCLUDED.name RETURNING id")
    tid = str(cur.fetchone()["id"])
csvio.load(tid, "developers", b"name,description\nDemo Developer,Fake developer\n")
csvio.load(tid, "projects", b"developer,name,area,city,delivery_date\nDemo Developer,Demo Heights,New Cairo,Cairo,2029-12-01\n")
csvio.load(tid, "units", b"developer,project,unit_code,type,bedrooms,bua_m2,floor,finishing,list_price_egp,status\n"
           b"Demo Developer,Demo Heights,D-101,apartment,3,180,4,fully finished,8000000,available\n"
           b"Demo Developer,Demo Heights,D-102,apartment,2,120,2,semi finished,5200000,available\n")
csvio.load(tid, "payment_plans", b"developer,project,name,down_payment_pct,years,installment_freq\nDemo Developer,Demo Heights,10% down 8 years,10,8,quarterly\n")
print("Seeded. Open the admin app and choose 'Demo Brokerage (fake data)'.")
