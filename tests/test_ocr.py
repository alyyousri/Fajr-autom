"""
اختبارات خدمة قراءة الجواز (ocr/): فك سطري الـ MRZ وأرقام التحقق، والـ endpoint بمحرك وهمي، وقراءة حقيقية لصورة
تجريبية (العينة الرسمية في مواصفة ICAO 9303، مش جواز حقيقي) لو rapidocr متثبت.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import base64
import importlib.util
import os
import sys
import unittest
from unittest import mock

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "ocr"))

import mrz  # noqa: E402

L1 = "P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<"
L2 = "L898902C36UTO7408122F1204159ZE184226B<<<<<10"
SAMPLE = os.path.join(ROOT, "tests", "fixtures", "passport-sample-phone.jpg")


class MrzTests(unittest.TestCase):
    def test_check_digits_of_the_icao_sample(self):
        self.assertEqual(mrz.check_digit("L898902C3"), "6")
        self.assertEqual(mrz.check_digit("740812"), "2")
        self.assertEqual(mrz.check_digit("120415"), "9")

    def test_the_icao_sample(self):
        found = mrz.parse([L1, L2])
        self.assertEqual(found, {"number": "L898902C3", "nationality": "UTO", "birth_date": "1974-08-12",
                                 "expiry_date": "2012-04-15", "sex": "Female", "surname": "Eriksson",
                                 "given_names": "Anna Maria"})

    def test_common_ocr_slips_are_fixed_by_the_check_digits(self):
        # O بدل 0 في الجنسية والتواريخ، ومسافات، و« بدل <<، و K في آخر سطر الاسم
        found = mrz.parse(["P<UTOERIKSSON«ANNA<MARIA<<<<<KKK", "L898902C36UT07408122F12O4159ZE184226B<<<<<10"])
        self.assertEqual((found["number"], found["birth_date"], found["expiry_date"], found["nationality"]),
                         ("L898902C3", "1974-08-12", "2012-04-15", "UTO"))
        self.assertEqual((found["surname"], found["given_names"]), ("Eriksson", "Anna Maria"))
        # O بدل 0 جوه رقم الجواز نفسه: مابنخمّنش (التخمين لقى قبل كده رقم تاني رقم تحققه صح بالصدفة)
        self.assertIsNone(mrz.parse(["L8989O2C36UTO7408122F1204159ZE184226B<<<<<10"]))

    def test_a_wrong_check_digit_returns_nothing(self):
        self.assertIsNone(mrz.parse([L1, "L898902C37UTO7408122F1204159ZE184226B<<<<<10"]))   # الرقم
        self.assertIsNone(mrz.parse([L1, "L898902C36UTO7408123F1204159ZE184226B<<<<<10"]))   # الميلاد
        self.assertIsNone(mrz.parse(["some text", "PASSPORT", ""]))

    def test_name_is_found_when_short_misread_or_out_of_order(self):
        for l1 in ("P<UTOERIKSSON<<ANNA<MARIA", "P(UTOERIKSSON<<ANNA<MARIA<<<", "P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<"):
            with self.subTest(l1=l1):
                found = mrz.parse([l1, L2])
                self.assertEqual((found["surname"], found["given_names"]), ("Eriksson", "Anna Maria"))
        found = mrz.parse([L2, "some other text", L1])  # السطر التاني رجع الأول
        self.assertEqual((found["surname"], found["given_names"]), ("Eriksson", "Anna Maria"))
        self.assertEqual(mrz.find_name(["PASSPORT", "REPUBLIC<<OF"]), ("", ""))
        self.assertEqual(mrz.find_name(["P<D<<MUSTERMANN<<ERIKA<<<<"]), ("Mustermann", "Erika"))  # ألمانيا: D<<

    def test_name_is_only_a_suggestion_and_can_be_missing(self):
        found = mrz.parse([L2])
        self.assertEqual((found["surname"], found["given_names"]), ("", ""))


class OcrAppTests(unittest.TestCase):
    def setUp(self):
        spec = importlib.util.spec_from_file_location("ocr_app", os.path.join(ROOT, "ocr", "app.py"))
        self.ocr = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.ocr)
        self.ocr.WEBHOOK_SECRET = "s3cret"
        self.client = self.ocr.app.test_client()

    def post(self, data=b"img", token="s3cret"):
        return self.client.post("/read", json={"data": base64.b64encode(data).decode(), "name": "Passport copy.jpg"},
                                headers={"X-Webhook-Token": token})

    def test_needs_the_secret(self):
        self.assertEqual(self.post(token="nope").status_code, 403)
        self.ocr.WEBHOOK_SECRET = ""
        self.assertEqual(self.post().status_code, 403)

    def test_reads_and_returns_only_checked_values(self):
        with mock.patch.object(self.ocr, "read_passport", return_value=mrz.parse([L1, L2])):
            body = self.post().get_json()
        self.assertEqual(body["status"], "ok")
        self.assertEqual(body["number"], "L898902C3")
        with mock.patch.object(self.ocr, "read_passport", return_value=None):
            self.assertEqual(self.post().get_json(), {"status": "unreadable"})
        with mock.patch.object(self.ocr, "read_passport", side_effect=OSError("cannot identify image")):
            self.assertEqual(self.post().get_json(), {"status": "unreadable"})

    def test_bad_data(self):
        response = self.client.post("/read", json={"data": "@@not base64@@"}, headers={"X-Webhook-Token": "s3cret"})
        self.assertEqual(response.status_code, 400)

    @unittest.skipUnless(importlib.util.find_spec("PIL"), "Pillow is not installed")
    def test_crop_then_full_then_upside_down(self):
        import io
        import worker
        from PIL import Image
        buffer = io.BytesIO()
        Image.new("RGB", (100, 200)).save(buffer, "PNG")
        seen = []
        self.assertIsNone(worker.read(buffer.getvalue(), "p.png", lines_of=lambda image: seen.append(image.size) or []))
        self.assertEqual(seen, [(100, 100), (100, 200), (100, 200)])

    @unittest.skipUnless(importlib.util.find_spec("PIL"), "Pillow is not installed")
    def test_name_missing_from_the_bottom_strip_is_read_from_the_whole_image(self):
        import io
        import worker
        from PIL import Image
        buffer = io.BytesIO()
        Image.new("RGB", (100, 200)).save(buffer, "PNG")
        answers = iter([[L2], ["PASSPORT", L1, L2]])  # الشريط التحتاني: السطر التاني بس، الصورة كلها: الاسم كمان
        found = worker.read(buffer.getvalue(), "p.png", lines_of=lambda image: next(answers))
        self.assertEqual((found["number"], found["surname"], found["given_names"]), ("L898902C3", "Eriksson", "Anna Maria"))

    @unittest.skipUnless(importlib.util.find_spec("rapidocr_onnxruntime"), "rapidocr is not installed")
    def test_real_read_of_a_phone_photo_of_the_icao_sample_in_its_own_process(self):
        with open(SAMPLE, "rb") as handle:
            found = self.ocr.read_passport(handle.read(), "passport.jpg")
        self.assertEqual((found["number"], found["birth_date"], found["expiry_date"], found["sex"]),
                         ("L898902C3", "1974-08-12", "2012-04-15", "Female"))
        with self.assertRaises(RuntimeError):  # ملف بايظ: العملية بتفشل، والـ endpoint بيرجع unreadable
            self.ocr.read_passport(b"not an image", "x.jpg")


if __name__ == "__main__":
    unittest.main()
