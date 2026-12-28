"""
قراءة صورة جواز واحدة في عملية لوحدها: app.py بيبعت الملف على stdin واسمه في argv، والنتيجة JSON على stdout
(بيانات الجواز أو null). العملية بتخلص بعد كل صورة فالذاكرة (~360 ميجا) بترجع كلها.
"""
import io
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import mrz  # noqa: E402

MAX_SIDE = 1600


def engine():
    """RapidOCR بإعدادات ذاكرة قليلة (من غير memory arena، وthread واحد)"""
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
    return RapidOCR(params={"Global.use_cls": False})


def images(raw, name):
    """الملف -> صور PIL (أول صفحتين من PDF)"""
    from PIL import Image, ImageOps
    if name.lower().endswith(".pdf") or raw[:5] == b"%PDF-":
        import pypdfium2
        pdf = pypdfium2.PdfDocument(raw)
        pages = []
        for i in range(min(len(pdf), 2)):
            page = pdf[i]
            # مقياس يجعل الصفحة في حدود MAX_SIDE مباشرة، بدل رسمها مضاعفة ثم تصغيرها (2026-12-26: توفير الذاكرة)
            scale = min(2.0, MAX_SIDE / max(page.get_size()))
            pages.append(page.render(scale=scale).to_pil())
            page.close()
        pdf.close()
    else:
        image = Image.open(io.BytesIO(raw))
        image.draft("RGB", (MAX_SIDE, MAX_SIDE))  # صورة JPEG كبيرة تُفك بحجم مصغَّر من البداية
        pages = [ImageOps.exif_transpose(image)]
    out = []
    for page in pages:
        page = page.convert("RGB")
        if max(page.size) > MAX_SIDE:
            page.thumbnail((MAX_SIDE, MAX_SIDE))
        out.append(page)
    return out


def attempts(image):
    """النص التحتاني الأول (السطرين هناك والقراءة أدق)، وبعدين الصورة كلها، وبعدين مقلوبة"""
    width, height = image.size
    return [image.crop((0, int(height * 0.5), width, height)), image, image.rotate(180)]


def read(raw, name, lines_of=None):
    # الصفحات تُجهَّز وتُصغَّر أولاً ثم يُحمَّل نموذج القراءة، فلا تجتمع ذروتا الذاكرة: فك صورة كبيرة داخل PDF
    # (5200×3780 نحو 78 ميجا) فوق النموذج (~360 ميجا) أوقف الخدمة على حد 512 ميجا (2026-12-26).
    pages = images(raw, name)
    del raw
    if lines_of is None:
        import gc
        import numpy
        gc.collect()
        ocr = engine()
        lines_of = lambda image: [item[1] for item in (ocr(numpy.array(image))[0] or [])]
    for image in pages:
        tries = attempts(image)
        for index, attempt in enumerate(tries):
            found = mrz.parse(lines_of(attempt))
            if not found:
                continue
            if not found["surname"] and not found["given_names"] and index == 0:
                # السطر التاني اتقرا من النص التحتاني بس الاسم لأ: قراءة واحدة كمان للصورة كلها عشان الاسم بس
                surname, given = mrz.find_name(lines_of(tries[1]))
                found.update({"surname": surname, "given_names": given})
            return found
    return None


if __name__ == "__main__":
    print(json.dumps(read(sys.stdin.buffer.read(), sys.argv[1] if len(sys.argv) > 1 else "")))
