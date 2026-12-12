# redact_document.py
# Redacts PII from Philippine enrollment documents.
# For PSA Birth Certificates with green pre-printed text, uses
# color detection to find black filled-in content.
# Automatically falls back to fixed name-field zones when the
# document is a B&W photocopy (no green ink detected).
#
# Usage:
#   python redact_document.py redact <input> <output> <doc_type>
#
# doc_type: BirthCertificate | ReportCard | Form137 | GoodMoral
#
# Requires: pip install Pillow numpy (numpy optional but faster)

import sys
import os
import json

VENDOR = os.path.normpath(os.path.join(
    os.path.dirname(os.path.abspath(__file__)), '..', '..', 'vendor', 'py'
))
if os.path.isdir(VENDOR) and VENDOR not in sys.path:
    sys.path.insert(0, VENDOR)

try:
    from PIL import Image, ImageDraw
except ImportError:
    print(json.dumps({"success": False, "error": "Pillow not installed. Run: pip install Pillow"}))
    sys.exit(1)

try:
    import numpy as np
    NUMPY_OK = True
except ImportError:
    NUMPY_OK = False


# ---------------------------------------------------------------------------
# NAME-ONLY fixed zones for PSA Birth Certificate
# Covers only filled-in NAME fields — not addresses, dates, or counts.
# Format: (x_frac, y_frac, width_frac, height_frac)  relative to image size.
# ---------------------------------------------------------------------------
BC_NAME_ZONES = [
    # Item 1: Child name  (First, Middle, Last) — row ~18.5% down
    (0.06, 0.178, 0.30, 0.034),
    (0.37, 0.178, 0.26, 0.034),
    (0.64, 0.178, 0.30, 0.034),

    # Item 6: Mother maiden name  (First, Middle, Last) — row ~37%
    (0.06, 0.362, 0.30, 0.034),
    (0.37, 0.362, 0.26, 0.034),
    (0.64, 0.362, 0.30, 0.034),

    # Item 13: Father name  (First, Middle, Last) — row ~52.5%
    (0.06, 0.517, 0.30, 0.034),
    (0.37, 0.517, 0.26, 0.034),
    (0.64, 0.517, 0.30, 0.034),

    # Item 19b: Attendant — name in print ~71.5%
    (0.06, 0.700, 0.46, 0.028),   # signature line
    (0.06, 0.726, 0.46, 0.026),   # name in print

    # Item 20: Informant — ~76.5%
    (0.06, 0.755, 0.46, 0.028),   # signature line
    (0.06, 0.780, 0.46, 0.026),   # name in print

    # Item 21: Prepared By — ~82%
    (0.06, 0.808, 0.42, 0.028),   # signature
    (0.06, 0.833, 0.42, 0.026),   # name in print

    # Item 22: Received By — ~82% (right column)
    (0.44, 0.808, 0.50, 0.028),   # signature
    (0.44, 0.833, 0.50, 0.026),   # name in print
]

FALLBACK_ZONES = {
    "BirthCertificate": BC_NAME_ZONES,

    "ReportCard": [
        # Header: student name, LRN  (top ~18%)
        (0.18, 0.055, 0.43, 0.030),
        (0.68, 0.055, 0.28, 0.030),
        # DOB, age, sex
        (0.18, 0.092, 0.23, 0.028),
        (0.44, 0.092, 0.09, 0.028),
        (0.57, 0.092, 0.09, 0.028),
        # Parent names
        (0.18, 0.125, 0.37, 0.028),
        (0.61, 0.125, 0.37, 0.028),
        # Address
        (0.12, 0.158, 0.86, 0.028),
        # Footer: adviser, principal
        (0.12, 0.880, 0.31, 0.026),
        (0.63, 0.880, 0.34, 0.026),
        (0.12, 0.908, 0.23, 0.022),
    ],

    "Form137": [
        # Header: student name, LRN, DOB, address, parents
        (0.08, 0.040, 0.55, 0.030),
        (0.68, 0.040, 0.28, 0.030),
        (0.08, 0.072, 0.25, 0.028),
        (0.40, 0.072, 0.08, 0.028),
        (0.52, 0.072, 0.08, 0.028),
        (0.08, 0.102, 0.88, 0.028),
        (0.08, 0.130, 0.88, 0.028),
        (0.08, 0.158, 0.55, 0.028),
        (0.65, 0.158, 0.30, 0.028),
        (0.08, 0.186, 0.88, 0.025),
        # Footer: adviser, school head
        (0.06, 0.880, 0.42, 0.030),
        (0.52, 0.880, 0.42, 0.030),
        (0.06, 0.910, 0.30, 0.025),
        (0.52, 0.910, 0.30, 0.025),
    ],

    "GoodMoral": [
        (0.10, 0.295, 0.80, 0.040),
        (0.10, 0.355, 0.80, 0.040),
        (0.10, 0.415, 0.80, 0.038),
        (0.25, 0.778, 0.50, 0.032),
        (0.25, 0.812, 0.50, 0.028),
    ],
}


# ---------------------------------------------------------------------------
# Green-detection: check whether the document actually has green ink.
# Samples a grid of pixels and counts those that fall in the green HSV range.
# Returns True if >0.5% of sampled pixels are green.
# ---------------------------------------------------------------------------
def _has_green_ink(img):
    arr = img.convert("RGB")
    W, H = arr.size
    px = arr.load()

    step_x = max(1, W // 60)
    step_y = max(1, H // 80)
    green_count = 0
    total = 0

    for y in range(0, H, step_y):
        for x in range(0, W, step_x):
            r, g, b = px[x, y]
            # Green HSV range: hue 75-170, decent saturation & brightness
            mx = max(r, g, b)
            mn = min(r, g, b)
            df = mx - mn
            if mx == 0:
                continue
            sat = df / mx
            val = mx / 255.0
            if g == mx and df > 0:
                hue = (60.0 * ((b - r) / df) + 120.0) % 360.0
                if 75 <= hue <= 175 and sat >= 0.18 and val >= 0.20:
                    green_count += 1
            total += 1

    return total > 0 and (green_count / total) >= 0.005


# ---------------------------------------------------------------------------
# Color-based redaction (numpy path) for documents WITH green ink.
# Redacts dark non-green pixels = filled-in typewritten/handwritten content.
# ---------------------------------------------------------------------------
def _redact_color_numpy(img, output_path):
    arr = np.array(img.convert("RGB"), dtype=np.float32)
    H, W = arr.shape[:2]

    R, G, B = arr[:,:,0], arr[:,:,1], arr[:,:,2]

    lum = 0.299*R + 0.587*G + 0.114*B
    dark_mask = lum < 110

    mx  = np.maximum(np.maximum(R, G), B)
    df  = mx - np.minimum(np.minimum(R, G), B)
    eps = 1e-6
    df_s = np.where(df > 0, df, eps)

    hue_r = ((60.0*(G-B)/df_s) + 360.0) % 360.0
    hue_g = ((60.0*(B-R)/df_s) + 120.0) % 360.0
    hue_b = ((60.0*(R-G)/df_s) + 240.0) % 360.0
    hue   = np.where(mx==R, hue_r, np.where(mx==G, hue_g, hue_b))
    sat   = np.where(mx > 0, df/(mx+eps), 0.0)
    val   = mx / 255.0

    green_mask = (hue >= 75) & (hue <= 175) & (sat >= 0.18) & (val >= 0.20)
    pii_mask   = dark_mask & ~green_mask

    # Exclude outer margins
    mx_px, my_px = int(W*0.03), int(H*0.03)
    pii_mask[:my_px,:] = False
    pii_mask[H-my_px:,:] = False
    pii_mask[:,:mx_px] = False
    pii_mask[:,W-mx_px:] = False

    # Collect horizontal runs per row
    from collections import defaultdict
    band_sz = max(6, int(H*0.005))
    bands   = defaultdict(list)

    for y in range(my_px, H-my_px):
        row = pii_mask[y]
        in_run, rs = False, 0
        for x in range(mx_px, W-mx_px):
            if row[x] and not in_run:
                rs, in_run = x, True
            elif not row[x] and in_run:
                if x-rs >= 3:
                    bands[y//band_sz].append((rs, y, x, y+1))
                in_run = False
        if in_run and (W-mx_px)-rs >= 3:
            bands[y//band_sz].append((rs, y, W-mx_px, y+1))

    # Merge within bands then across nearby bands
    merged = []
    for bi in sorted(bands):
        bbs = sorted(bands[bi], key=lambda b: b[0])
        cur = list(bbs[0])
        for b in bbs[1:]:
            if b[0] <= cur[2]+35:
                cur[0]=min(cur[0],b[0]); cur[2]=max(cur[2],b[2])
                cur[1]=min(cur[1],b[1]); cur[3]=max(cur[3],b[3])
            else:
                if cur[2]-cur[0]>=4 and cur[2]-cur[0]<int(W*0.92):
                    merged.append(tuple(cur))
                cur = list(b)
        if cur[2]-cur[0]>=4 and cur[2]-cur[0]<int(W*0.92):
            merged.append(tuple(cur))

    merged.sort(key=lambda b:(b[1],b[0]))
    final = []
    if merged:
        cur = list(merged[0])
        for b in merged[1:]:
            if b[1] <= cur[3]+band_sz*2 and b[0]<=cur[2]+40 and b[2]>=cur[0]-40:
                cur[0]=min(cur[0],b[0]); cur[1]=min(cur[1],b[1])
                cur[2]=max(cur[2],b[2]); cur[3]=max(cur[3],b[3])
            else:
                bw,bh=cur[2]-cur[0],cur[3]-cur[1]
                if bw>=5 and bh>=2 and bw<int(W*0.92) and bh<int(H*0.12):
                    final.append(tuple(cur))
                cur = list(b)
        bw,bh=cur[2]-cur[0],cur[3]-cur[1]
        if bw>=5 and bh>=2 and bw<int(W*0.92) and bh<int(H*0.12):
            final.append(tuple(cur))

    if not final:
        return False, 0

    pad = max(4, int(H*0.004))
    arr_out = np.array(img.convert("RGB"), dtype=np.uint8)
    for (x0,y0,x1,y1) in final:
        arr_out[max(0,y0-pad):min(H,y1+pad+1), max(0,x0-pad):min(W,x1+pad+1)] = 0

    out = Image.fromarray(arr_out)
    os.makedirs(os.path.dirname(os.path.abspath(output_path)), exist_ok=True)
    out.save(output_path, quality=92)
    return True, len(final)


# ---------------------------------------------------------------------------
# Fixed-zone redaction: draws black rectangles over predefined PII fields.
# Always works regardless of document color / quality.
# ---------------------------------------------------------------------------
def _redact_fixed_zones(img, output_path, doc_type):
    zones = FALLBACK_ZONES.get(doc_type)
    if not zones:
        return False, 0

    W, H = img.size
    out  = img.convert("RGB").copy()
    draw = ImageDraw.Draw(out)

    for (xp, yp, wp, hp) in zones:
        x0 = max(0, int(xp * W))
        y0 = max(0, int(yp * H))
        x1 = min(W-1, int((xp+wp) * W))
        y1 = min(H-1, int((yp+hp) * H))
        draw.rectangle([x0, y0, x1, y1], fill=(0, 0, 0))

    os.makedirs(os.path.dirname(os.path.abspath(output_path)), exist_ok=True)
    out.save(output_path, quality=92)
    return True, len(zones)


# ---------------------------------------------------------------------------
# Entry point
# ---------------------------------------------------------------------------
def redact_image(input_path, output_path, doc_type):
    if not os.path.exists(input_path):
        return {"success": False, "error": "Input not found: " + input_path}

    ext = os.path.splitext(input_path)[1].lower()
    if ext == ".pdf":
        return {"success": False, "error": "PDF not supported - upload JPG or PNG."}
    if ext not in (".jpg", ".jpeg", ".png", ".gif", ".webp"):
        return {"success": False, "error": "Unsupported file type: " + ext}

    try:
        img = Image.open(input_path)
    except Exception as e:
        return {"success": False, "error": "Cannot open image: " + str(e)}

    # For Birth Certificates and GoodMoral: try color detection first,
    # but ONLY if the document actually has green ink.
    # B&W photocopies / printouts must use fixed zones instead.
    if doc_type in ("BirthCertificate", "GoodMoral") and NUMPY_OK:
        try:
            if _has_green_ink(img):
                # Run color detection to redact all filled-in content
                ok, n = _redact_color_numpy(img, output_path)
                if ok:
                    # Also stamp the name-only fixed zones on top to guarantee
                    # names are covered even if color detection missed them
                    img2 = Image.open(output_path)
                    _redact_fixed_zones(img2, output_path, doc_type)
                    return {
                        "success": True,
                        "redacted_path": output_path,
                        "method": "color_numpy+fixed_names",
                        "boxes_redacted": n,
                    }
        except Exception:
            pass  # fall through to fixed zones

    # Fixed zones for all doc types (and B&W documents)
    try:
        ok, n = _redact_fixed_zones(img, output_path, doc_type)
        if ok:
            return {
                "success": True,
                "redacted_path": output_path,
                "method": "fixed_zones",
                "boxes_redacted": n,
            }
        return {"success": False, "error": "No zones defined for doc_type: " + doc_type}
    except Exception as e:
        return {"success": False, "error": str(e)}


if __name__ == "__main__":
    args = sys.argv[1:]
    if args and args[0].lower() == "redact":
        args = args[1:]
    if len(args) < 3:
        print(json.dumps({
            "success": False,
            "error": "Usage: redact_document.py redact <input> <output> <doc_type>"
        }))
        sys.exit(1)
    result = redact_image(args[0], args[1], args[2])
    print(json.dumps(result))
    sys.exit(0 if result.get("success") else 1)
