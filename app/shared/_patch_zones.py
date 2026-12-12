"""Add Form137 fallback zones to redact_document.py."""
PYFILE = r"c:\xampp\htdocs\sms\app\shared\redact_document.py"

with open(PYFILE, encoding="utf-8") as f:
    content = f.read()

FORM137_ZONE = '''    "Form137": [
        # Header: student name, LRN, DOB, sex, address, parents (top ~20%)
        (0.08,0.040,0.55,0.030),
        (0.68,0.040,0.28,0.030),
        (0.08,0.072,0.25,0.028),
        (0.40,0.072,0.08,0.028),
        (0.52,0.072,0.08,0.028),
        (0.08,0.102,0.88,0.028),
        (0.08,0.130,0.88,0.028),
        (0.08,0.158,0.55,0.028),
        (0.65,0.158,0.30,0.028),
        (0.08,0.186,0.88,0.025),
        # Footer: adviser, school head signatures (bottom ~12%)
        (0.06,0.880,0.42,0.030),
        (0.52,0.880,0.42,0.030),
        (0.06,0.910,0.30,0.025),
        (0.52,0.910,0.30,0.025),
    ],
'''

# Insert before "GoodMoral" key
marker = '"GoodMoral"'
idx = content.find(marker)
if idx == -1:
    print("ERROR: could not find GoodMoral marker")
    raise SystemExit(1)

# Check Form137 isn't already there
if '"Form137"' in content:
    print("Form137 zone already present, skipping insert")
else:
    content = content[:idx] + FORM137_ZONE + content[idx:]
    print("Inserted Form137 zone")

with open(PYFILE, "w", encoding="utf-8") as f:
    f.write(content)
print("Done")
