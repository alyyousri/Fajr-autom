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
import json
import logging
import os
import subprocess
import sys
import threading

from flask import Flask, jsonify, request


logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(name)s: %(message)s")
logger = logging.getLogger("fajr_ocr")

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 14 * 1024 * 1024
WEBHOOK_SECRET = (os.getenv("WEBHOOK_SECRET") or "").strip()

_ocr_slot = threading.Semaphore(1)  # قراءة واحدة في نفس الوقت (الذاكرة)
WORKER = os.path.join(os.path.dirname(os.path.abspath(__file__)), "worker.py")


def read_passport(raw, name):
    """
    القراءة في عملية منفصلة (worker.py) بتخلص وتسيب الذاكرة كلها: محرك القراءة محتاج ~360 ميجا، ولو فضل محمّل
    في الخدمة الذاكرة بتزيد مع كل صورة لحد ما Render يقفلها (الخطة المجانية 512 ميجا، اتجرب 2026-12-22).
    """
    result = subprocess.run([sys.executable, "-I", WORKER, name], input=raw, capture_output=True, timeout=100)
    if result.returncode != 0:
        raise RuntimeError("worker exit %s" % result.returncode)
    found = json.loads(result.stdout.decode() or "null")
    return found or None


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
    except Exception as exc:  # صورة بايظة، نوع مش مدعوم، أو القراءة طولت
        logger.warning("Read failed (%s)", type(exc).__name__)
        return jsonify({"status": "unreadable"})
    finally:
        _ocr_slot.release()
    if not found:
        logger.info("Read: no valid machine readable zone")
        return jsonify({"status": "unreadable"})
    logger.info("Read: passport read (check digits valid)")
    return jsonify(dict(found, status="ok"))
