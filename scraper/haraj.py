"""Pull Al-Rakah Al-Shamaliyah (Dammam) rentals - studios, rooms, apartments - from Haraj."""
import json, re, sys, time, urllib.parse, urllib.request

UA = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36"
_AREAS = ["الراكة الشمالية", "الراكه الشماليه", "الراكة", "الراكه"]
_KINDS = ["", "شقة", "شقه", "شقق", "استوديو", "استديو", "غرفة", "غرفه", "ملحق", "سكن عزاب",
          "شقة للايجار", "شقة مفروشة", "غرفة للايجار", "شقة عوائل", "شقة عزاب"]
QUERIES = list(dict.fromkeys(f"{k} {a}".strip() for a in _AREAS for k in _KINDS)) + ["الراكة الدمام", "الراكه الدمام"]
MAX_PAGES = 1  # search pages load more via an internal API; we widen with many queries instead

def fetch(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept-Language": "ar,en"})
    with urllib.request.urlopen(req, timeout=30) as r:
        return r.read().decode("utf-8", "ignore")

def items(html):
    for block in re.findall(r'<script[^>]*application/ld\+json[^>]*>(.*?)</script>', html, re.S):
        try: d = json.loads(block)
        except Exception: continue
        if not isinstance(d, dict): continue
        lst = d.get("itemListElement") or (d.get("mainEntity") or {}).get("itemListElement") or []
        for el in lst:
            it = el.get("item") or {}
            if it.get("url") and it.get("@type") == "RealEstateListing": yield it

AR_NUM = str.maketrans("٠١٢٣٤٥٦٧٨٩", "0123456789")

def classify(text):
    t = text
    if re.search(r"استوديو|استديو|ستوديو|studio", t, re.I): return "استوديو"
    if re.search(r"\bغرف[هة]\b|غرفة للايجار|غرفه للايجار|سكن عزاب|ملحق", t) and not re.search(r"غرف[هة]? وصال|غرفتين|\d\s*غرف", t): return "غرفة / ملحق"
    if re.search(r"شق[هة]|شقق|دور|apartment", t, re.I): return "شقة"
    if re.search(r"فيلا|فله|فلة|تاون|دوبلكس", t): return "فيلا / دوبلكس"
    if re.search(r"ارض|أرض", t): return "أرض"
    return "أخرى"

def kind_of(title, text):
    k = classify(title)
    return k if k != "أخرى" else classify(text)

def deal(text):
    if re.search(r"للبيع|بيع|Sale", text) and not re.search(r"للايجار|للإيجار|ايجار|إيجار|Rent", text): return "بيع"
    if re.search(r"للايجار|للإيجار|ايجار|إيجار|Rent", text): return "إيجار"
    return "غير محدد"

def price(text):
    t = text.translate(AR_NUM)
    m = re.search(r"سعر الوحدة:\s*([\d,\.]+)", t)
    if not m: m = re.search(r"(?:الإيجار|الايجار|السعر|بسعر)[^\d]{0,15}([\d][\d,\.]{2,})", t)
    if not m: m = re.search(r"([\d][\d,\.]{3,})\s*(?:ريال|الف|ألف|rs|sar)", t, re.I)
    if not m: return None
    try: v = float(m.group(1).replace(",", ""))
    except ValueError: return None
    return v if 300 <= v <= 50_000_000 else None

def field(text, name):
    m = re.search(name + r":\s*([^\n]+)", text); return m.group(1).strip() if m else None

def main(out):
    seen = {}
    for q in QUERIES:
        base = "https://haraj.com.sa/search/" + urllib.parse.quote(q) + "/"
        for page in range(1, MAX_PAGES + 1):
            url = base if page == 1 else f"{base}page/{page}"
            try: html = fetch(url)
            except Exception as e:
                print("fail", q, page, e, file=sys.stderr); break
            got = list(items(html)); new = 0
            for it in got:
                lid = re.search(r"/(\d{8,})/", it["url"]).group(1)
                if lid in seen: continue
                new += 1
                desc = it.get("description") or ""; name = it.get("name") or ""
                txt = name + "\n" + desc
                if not re.search(r"راك[ةه]", txt): continue
                if re.search(r"الراك[ةه] الجنوبي", txt) and not re.search(r"الراك[ةه] الشمالي", txt): continue
                seen[lid] = {
                    "id": lid, "source": "حراج", "url": it["url"], "title": name,
                    "type": field(desc, "نوع العقار"), "kind": kind_of(name, txt),
                    "wanted": bool(re.match(r"\s*(مطلوب|ابي|ابغى|ابحث|ادور|محتاج|نبحث)", name)), "deal": deal(txt),
                    "price": price(txt), "area": field(desc, "مساحة العقار"), "rooms": field(desc, "عدد الغرف"),
                    "furnished": "مفروش" if re.search(r"مفروش", txt) and not re.search(r"غير مفروش", txt) else None,
                    "posted": it.get("datePosted"), "updated": it.get("dateModified"),
                    "image": (it.get("image") or [None])[0], "desc": desc[:1500],
                }
            print(q, page, "items", len(got), "new", new, file=sys.stderr)
            if not got or new == 0: break
            time.sleep(1.5)
        time.sleep(1.5)
    data = sorted(seen.values(), key=lambda x: x["updated"] or "", reverse=True)
    json.dump({"generated": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "listings": data},
              open(out, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print("total", len(data), file=sys.stderr)

if __name__ == "__main__":
    main(sys.argv[1] if len(sys.argv) > 1 else "listings.json")
