"""One-shot script to fix encoding corruption and add Form137 support."""
import sys

PYFILE = r"c:\xampp\htdocs\sms\app\shared\redact_document.py"

with open(PYFILE, "rb") as f:
    raw = f.read()

# Decode, tolerating bad bytes
content = raw.decode("utf-8", errors="replace")

# Replace every mojibake character that crept in from PowerShell Set-Content
# Box-drawing and em-dash variants
for bad, good in [
    ("\u00e2\u0094\u0080", "-"),
    ("\u00e2\u0080\u0094", "-"),
    ("\ufffd", ""),
]:
    content = content.replace(bad, good)

NEW_ENTRY = '''

def redact_image(input_path: str, output_path: str, doc_type: str) -> dict:
    if not os.path.exists(input_path):
        return {"success": False, "error": "Input not found: " + input_path}
    ext = os.path.splitext(input_path)[1].lower()
    if ext == ".pdf":
        return {"success": False, "error": "PDF not supported - upload JPG or PNG."}
    if ext not in (".jpg", ".jpeg", ".png", ".gif", ".webp"):
        return {"success": False, "error": "Unsupported file type: " + ext}

    # Method 1: Color-based (best for green-form docs: PSA BC, GoodMoral)
    if doc_type in ("BirthCertificate", "GoodMoral"):
        try:
            if NUMPY_OK:
                result = redact_by_color_numpy(input_path, output_path, doc_type)
            else:
                result = redact_by_color(input_path, output_path, doc_type)
            if result.get("success"):
                return result
        except Exception:
            pass

    # Method 2: OCR-based (ReportCard, Form137, or color-failed fallback)
    if TESSERACT_OK and doc_type in ("ReportCard", "Form137", "BirthCertificate", "GoodMoral"):
        try:
            result = redact_by_ocr(input_path, output_path, doc_type)
            if result.get("success"):
                return result
        except Exception:
            pass

    # Method 3: Fixed zones (always works, any host)
    try:
        return redact_fixed_zones(input_path, output_path, doc_type)
    except Exception as e:
        return {"success": False, "error": str(e)}


if __name__ == "__main__":
    args = sys.argv[1:]
    if args and args[0].lower() == "redact":
        args = args[1:]
    if len(args) < 3:
        import json
        print(json.dumps({"success": False,
                          "error": "Usage: redact_document.py redact <input> <output> <doc_type>"}))
        sys.exit(1)
    result = redact_image(args[0], args[1], args[2])
    import json
    print(json.dumps(result))
    sys.exit(0 if result.get("success") else 1)
'''

# Cut at the redact_image function definition and replace everything from there
cut_marker = "\ndef redact_image("
idx = content.find(cut_marker)
if idx == -1:
    print("ERROR: could not find redact_image function")
    sys.exit(1)

content = content[:idx] + NEW_ENTRY

with open(PYFILE, "w", encoding="utf-8") as f:
    f.write(content)

print("OK: file rewritten, {} chars".format(len(content)))
