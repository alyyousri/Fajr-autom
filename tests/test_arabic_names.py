"""
اختبارات كتابة الاسم العربي تلقائيًا (arabic_names.py): القاموس، "عبد" + اسم من أسماء الله، والنطق للباقي.

التشغيل من مجلد المشروع:
    python -m unittest discover -s tests -v
"""
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

import arabic_names as A  # noqa: E402


class ArabicNamesTests(unittest.TestCase):
    def test_common_names_use_their_correct_spelling(self):
        self.assertEqual(A.to_arabic("Muhammad", "Ahmed"), "محمد أحمد")
        self.assertEqual(A.to_arabic("MOHAMED  hassan"), "محمد حسن")
        self.assertEqual(A.to_arabic("Fatima", "Zahra"), "فاطمة زهراء")
        self.assertEqual(A.to_arabic("Ayesha Siddiqui"), "عائشة صديقي")
        self.assertEqual(A.to_arabic("Tahir", "Rashid"), "طاهر رشيد")

    def test_abd_names(self):
        self.assertEqual(A.to_arabic("Abdullah Omar"), "عبد الله عمر")
        self.assertEqual(A.to_arabic("Abdul Rahman", "Khan"), "عبد الرحمن خان")
        self.assertEqual(A.to_arabic("Abdelaziz"), "عبد العزيز")
        self.assertEqual(A.to_arabic("Abdul", "Allah"), "عبد الله")

    def test_other_names_by_sound(self):
        self.assertEqual(A.to_arabic("John", "Smith"), "جون سميث")
        self.assertEqual(A.to_arabic("Richie"), "ريتشي")
        self.assertEqual(A.to_arabic("Kevin Brown"), "كفين براون")
        self.assertEqual(A.to_arabic("Michelle"), "ميتشل")
        self.assertEqual(A.to_arabic("Hiroshi Tanaka"), "هيروشي تاناكا")

    def test_nothing_to_write(self):
        self.assertEqual(A.to_arabic("", None), "")
        self.assertEqual(A.to_arabic("123 -"), "")
