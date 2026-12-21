# gunicorn بيقرا الملف ده لوحده من مجلد المشروع، حتى لو أمر التشغيل في لوحة Render مختلف عن render.yaml.
# الخيارات اللي في أمر التشغيل نفسه (زي --workers و --timeout) بتغلب على اللي هنا.
#
# gthread + 8 threads: كل worker بيخدم لحد 8 طلبات في نفس الوقت. قبل كده كل worker بيخدم طلب واحد،
# وطلب البوابة (/portal/me) بيكلم Odoo و Moodle كذا مرة ورا بعض، فلو طلبين بطيئين شغلوا الاتنين
# Render مايلاقيش حد يرد على /health خلال 5 ثواني ويبعت "Server failure detected".
worker_class = "gthread"
threads = 8
