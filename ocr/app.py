"""
خدمة قراءة جواز السفر (مجانية، على خطة Render المجانية). منفصلة عن الخدمة الأساسية لأن القراءة محتاجة ~400 ميجا
ذاكرة، والخدمة الأساسية على 512 ميجا (قرار صاحب المشروع 2026-12-22: الطريقة المجانية).

POST /read   (هيدر X-Webhook-Token = نفس WEBHOOK_SECRET بتاع الخدمة الأساسية، ووردبريس بس اللي بيكلمها)
    {"data": base64, "name": "passport.jpg"}  -> {"status": "ok", number, birth_date, expiry_date, sex,
                                                    nationality, surname, given_names}
                                               أو {"status": "unreadable"} / {"status": "error", "message"}
GET /health  للتنبيه: الخطة المجانية بتنام بعد 15 دقيقة، وصفحة الفورم بتصحيها أول ما تفتح.

صورة الجواز مابتتحفظش ولا بتتسجل في اللوج: بتتقرا في الذاكرة وبس.
"""
import base64
import binascii
import hmac
import io
import logging
import os
import threading

from flask import Flask, jsonify, request

import mrz

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s: %(message)s")
logger = logging.getLogger("fajr_ocr")

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 14 * 1024 * 1024
WEBHOOK_SECRET = (os.getenv("WEBHOOK_SECRET") or "").strip()
MAX_SIDE = 1600

_engine = None
_engine_lock = threading.Lock()
_ocr_slot = threading.Semaphore(1)  # قراءة واحدة في نفس الوقت (الذاكرة)


def engine():
    """محرك RapidOCR، بيتحمل أول مرة بس، وبإعدادات ذاكرة قليلة"""
    global _engine
    with _engine_lock:
        if _engine is None:
            import onnxruntime as ort
            original = ort.InferenceSession

            class _Lean(original):
                def __init__(self, path, sess_options=None, *args, **kwargs):
                    options = sess_options or ort.SessionOptions()
                    options.enable_cpu_mem_arena = False
                    options.enable_mem_pattern = False
                    options.intra_op_num_threads = 1
                    options.inter_op_num_threads = 1
                    super().__init__(path, options, *args, **kwargs)

            ort.InferenceSession = _Lean
            from rapidocr_onnxruntime import RapidOCR
            _engine = RapidOCR(params={"Global.use_cls": False})
        return _engine


def _images(raw, name):
    """الملف -> صور PIL (أول صفحتين من PDF)"""
    from PIL import Image, ImageOps
    if name.lower().endswith(".pdf") or raw[:5] == b"%PDF-":
        import pypdfium2
        pdf = pypdfium2.PdfDocument(raw)
        pages = [pdf[i].render(scale=2).to_pil() for i in range(min(len(pdf), 2))]
    else:
        pages = [ImageOps.exif_transpose(Image.open(io.BytesIO(raw)))]
    out = []
    for page in pages:
        page = page.convert("RGB")
        if max(page.size) > MAX_SIDE:
            page.thumbnail((MAX_SIDE, MAX_SIDE))
        out.append(page)
    return out


def _lines(image):
    import numpy
    result, _ = engine()(numpy.array(image))
    return [item[1] for item in (result or [])]


def read_passport(raw, name):
    """
    بيجرب النص التحتاني من الصفحة الأول (السطرين هناك والقراءة أدق)، وبعدين الصورة كلها، وبعدين مقلوبة
    (صورة متصورة بالعكس). أول قراءة أرقام تحققها صح بترجع.
    """
    for image in _images(raw, name):
        width, height = image.size
        tries = [image.crop((0, int(height * 0.5), width, height)), image, image.rotate(180)]
        for attempt in tries:
            found = mrz.parse(_lines(attempt))
            if found:
                return found
    return None


@app.route("/health")
def health():
    return jsonify({"status": "ok"})


@app.route("/read", methods=["POST"])
def read():
    supplied = request.headers.get("X-Webhook-Token") or ""
    if not WEBHOOK_SECRET or not hmac.compare_digest(supplied.encode(), WEBHOOK_SECRET.encode()):
        return jsonify({"status": "forbidden"}), 403
    body = request.get_json(silent=True) or {}
    name = str(body.get("name") or "")[:120]
    try:
        raw = base64.b64decode(str(body.get("data") or ""), validate=True)
    except (ValueError, binascii.Error):
        return jsonify({"status": "error", "message": "bad_data"}), 400
    if not raw:
        return jsonify({"status": "error", "message": "empty"}), 400
    if not _ocr_slot.acquire(timeout=45):
        return jsonify({"status": "busy"}), 503
    try:
        found = read_passport(raw, name)
    except Exception as exc:  # صورة بايظة أو نوع مش مدعوم
        logger.warning("Read failed (%s)", type(exc).__name__)
        return jsonify({"status": "unreadable"})
    finally:
        _ocr_slot.release()
    if not found:
        logger.info("Read: no valid machine readable zone")
        return jsonify({"status": "unreadable"})
    logger.info("Read: passport read (check digits valid)")
    return jsonify(dict(found, status="ok"))
