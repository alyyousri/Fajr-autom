"""
نتائج الطلاب بالكود، من غير ما ووردبريس (PHP على هوستنجر) يشتغل وقت البحث.

ووردبريس بيبعت نسخة من جدول النتائج (wpDataTables، نفس الجدول اللي في صفحة النتائج الحالية) لـ /results/publish،
والخدمة بتحفظها في ملف على السيرفر وفي الذاكرة. صفحة البحث في ووردبريس ثابتة (الكاش بيخدمها)، والمتصفح بيسأل
/results/lookup هنا مباشرة. لو السيرفر اتعمله restart والملف راح، الخدمة بتطلب النسخة من ووردبريس مرة واحدة.

الـ workers (gunicorn) بيقروا نفس الملف: لما نسخة جديدة توصل لأي worker، الباقيين بيلاحظوا إن الملف اتغير ويقروه.
"""
import json
import logging
import os
import re
import threading
import time

import requests

logger = logging.getLogger(__name__)

RESULTS_FILE = os.getenv("RESULTS_FILE", "/tmp/fajr-results.json")
# ووردبريس بيرجّع النسخة هنا (بنفس WEBHOOK_SECRET) لو الملف مش موجود بعد restart
RESULTS_EXPORT_URL = os.getenv("RESULTS_EXPORT_URL", "https://fajr.com/wp-json/fajr/v1/results-export").strip()
RESULTS_MAX_ROWS = 50000
RESULTS_MAX_COLUMNS = 40
RESULTS_PER_STUDENT = 20  # أقصى عدد صفوف بترجع لكود واحد

_ARABIC_DIGITS = str.maketrans("٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹", "01234567890123456789")

# كذا جدول (set): "results" (صفحة النتائج، جدول 33) و "classes" (أماكن المجموعات، جدول 36)، كل واحد في ملف لوحده
SET_RE = re.compile(r"^[a-z0-9_]{1,20}$")
DEFAULT_SET = "results"

_lock = threading.Lock()
_states = {}


def _st(name):
    """حالة الجدول في الذاكرة (بتتعمل أول مرة)"""
    return _states.setdefault(name, {"mtime": None, "data": None, "index": {}, "serials": {}, "pulled_at": 0.0})


def valid_set(name):
    return isinstance(name, str) and bool(SET_RE.match(name))


def _file(name):
    """results في RESULTS_FILE زي الأول، وأي جدول تاني جنبه: fajr-classes.json"""
    if name == DEFAULT_SET:
        return RESULTS_FILE
    return os.path.join(os.path.dirname(RESULTS_FILE) or ".", f"fajr-{name}.json")


class ResultsInputError(ValueError):
    pass


def normalize_code(raw):
    """الكود زي ما الطالب بيكتبه: من غير مسافات، أرقام عربي -> إنجليزي، حروف كبيرة"""
    return re.sub(r"\s+", "", str(raw or "")).translate(_ARABIC_DIGITS).upper()


def _serial(code):
    """المسلسل في آخر الكود (037699 -> 37699)، أو None"""
    tail = re.search(r"(\d+)$", code)
    return int(tail.group(1)) if tail else None


def _cell(value):
    if value is None:
        return ""
    if isinstance(value, float) and value.is_integer():
        value = int(value)
    return str(value).strip()[:300]


def parse_snapshot(payload):
    """نسخة الجدول من ووردبريس -> dict نظيف، أو ResultsInputError"""
    if not isinstance(payload, dict):
        raise ResultsInputError("bad_payload")
    columns = payload.get("columns")
    rows = payload.get("rows")
    codes = payload.get("code_columns")
    if not isinstance(columns, list) or not columns or len(columns) > RESULTS_MAX_COLUMNS:
        raise ResultsInputError("bad_columns")
    columns = [_cell(c)[:80] for c in columns]
    if not isinstance(codes, list) or not codes:
        raise ResultsInputError("bad_code_columns")
    code_idx = [i for i, c in enumerate(columns) if c in {_cell(x) for x in codes}]
    if not code_idx:
        raise ResultsInputError("code_column_not_found")
    if not isinstance(rows, list) or len(rows) > RESULTS_MAX_ROWS:
        raise ResultsInputError("bad_rows")
    clean = []
    for row in rows:
        if not isinstance(row, list) or len(row) != len(columns):
            raise ResultsInputError("bad_row")
        clean.append([_cell(v) for v in row])
    return {"title": _cell(payload.get("title"))[:120], "columns": columns, "code_index": code_idx, "rows": clean,
            "published_at": int(time.time())}


def _build_index(data):
    """كود كامل -> أرقام الصفوف، ومسلسل -> مجموعة الأكواد الكاملة اللي بتنتهي بيه"""
    index, serials = {}, {}
    for n, row in enumerate(data["rows"]):
        for i in data["code_index"]:
            code = normalize_code(row[i])
            if not code:
                continue
            if code.isdigit():  # خانة رقم الطالب بس: 033078 و 33078 واحد
                code = str(int(code))
            index.setdefault(code, []).append(n)
            serial = _serial(code)
            if serial is not None and not code.isdigit():
                serials.setdefault(serial, set()).add(code)
    for code in index:
        index[code] = sorted(set(index[code]))
    return index, serials


def save_snapshot(data, name=DEFAULT_SET):
    path = _file(name)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as handle:
        json.dump(data, handle, ensure_ascii=False)
    os.replace(tmp, path)  # الـ workers التانيين مايشوفوش ملف نصه مكتوب
    with _lock:
        _st(name)["mtime"] = None  # يتقري تاني في load()
    return load(name=name)


def _pull_from_wordpress(secret, name):
    """بعد restart: نطلب النسخة من ووردبريس (مرة كل 5 دقايق بالكتير لكل جدول)"""
    if not RESULTS_EXPORT_URL or not secret:
        return False
    with _lock:
        state = _st(name)
        if time.time() - state["pulled_at"] < 300:
            return False
        state["pulled_at"] = time.time()
    try:
        response = requests.get(RESULTS_EXPORT_URL, params={"set": name}, headers={"X-Webhook-Token": secret}, timeout=30)
        if response.status_code != 200:
            logger.warning("Results: WordPress export of %s answered HTTP %s", name, response.status_code)
            return False
        save_snapshot(parse_snapshot(response.json()), name)
        logger.info("Results: %s snapshot pulled from WordPress", name)
        return True
    except (requests.RequestException, ValueError) as exc:
        logger.warning("Results: could not pull the %s snapshot from WordPress (%s)", name, type(exc).__name__)
        return False


def load(secret="", name=DEFAULT_SET):
    """النسخة الحالية (من الذاكرة، وبتتقري تاني لو الملف اتغير). None لو مفيش نسخة خالص"""
    path = _file(name)
    try:
        mtime = os.path.getmtime(path)
    except OSError:
        mtime = None
    if mtime is None:
        if secret and _pull_from_wordpress(secret, name):
            return load(name=name)
        with _lock:
            return _st(name)["data"]
    with _lock:
        state = _st(name)
        if state["mtime"] == mtime and state["data"] is not None:
            return state["data"]
    try:
        with open(path, encoding="utf-8") as handle:
            data = json.load(handle)
        index, serials = _build_index(data)
    except (OSError, ValueError, KeyError, TypeError) as exc:
        logger.error("Results: %s snapshot file unreadable (%s)", name, type(exc).__name__)
        with _lock:
            return _st(name)["data"]
    with _lock:
        _st(name).update(mtime=mtime, data=data, index=index, serials=serials)
    return data


def lookup(typed, secret="", name=DEFAULT_SET):
    """
    {"status": "ok", "title", "columns", "rows"} أو not_found / several (المسلسل لأكتر من طالب) / unavailable.
    الكود الكامل، أو المسلسل بس لو طالب واحد بس بالرقم ده.
    """
    if not valid_set(name):
        return {"status": "not_found"}
    data = load(secret, name)
    if data is None:
        return {"status": "unavailable"}
    code = normalize_code(typed)[:60]
    if len(code) < 3:
        return {"status": "not_found"}
    with _lock:
        index, serials = _st(name)["index"], _st(name)["serials"]
    if not code.isdigit() and code not in index and _serial(code) is not None:
        # الكود الكامل مكتوب في الجدول بشكل مختلف عن Odoo (زي MA-2026-[BRO4] ONL-037871): بندوّر بالرقم اللي في آخره
        code = str(_serial(code))
    if code.isdigit():
        full = serials.get(int(code), set())
        if len(full) > 1:
            return {"status": "several"}  # نفس الرقم لأكتر من طالب: لازم الكود كامل
        rows = sorted(set(index.get(str(int(code)), [])) | set(index.get(next(iter(full)), []) if full else []))
    else:
        rows = index.get(code)
    if not rows:
        return {"status": "not_found"}
    return {"status": "ok", "title": data.get("title", ""), "columns": data["columns"],
            "rows": [data["rows"][n] for n in rows[:RESULTS_PER_STUDENT]]}


def summary(name=DEFAULT_SET):
    data = load(name=name)
    if data is None:
        return {"status": "empty"}
    with _lock:
        students = len(_st(name)["index"])
    return {"status": "ok", "rows": len(data["rows"]), "codes": students, "published_at": data.get("published_at")}
