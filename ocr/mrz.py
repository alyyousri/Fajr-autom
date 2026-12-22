"""
فك سطري الـ MRZ في جواز السفر (ICAO 9303، النوع TD3: سطرين × 44 حرف) من نص قراءة OCR.

الـ OCR بيغلط في حروف قليلة (O بدل 0، و < بدل K...)، فبنصلّح المواضع اللي لازم تكون أرقام بس (التواريخ وأرقام
التحقق)، وبنقبل القيمة بس لو رقم التحقق (check digit) بتاعها صح. رقم الجواز نفسه فيه حروف وأرقام، فمابنغيّرش فيه حاجة. رقم الجواز وتاريخ الميلاد وتاريخ
الانتهاء ليهم أرقام تحقق، فلما بنرجعهم بيكونوا صح. الاسم مالوش رقم تحقق، فبيرجع كاقتراح والطالب بيراجعه.
"""
import datetime
import re

_TO_DIGIT = str.maketrans({"O": "0", "Q": "0", "D": "0", "I": "1", "L": "1", "Z": "2", "S": "5", "B": "8", "G": "6",
                           "T": "7", "<": "0"})
_TO_LETTER = str.maketrans({"0": "O", "1": "I", "2": "Z", "5": "S", "8": "B", "6": "G"})

# السطر التاني: رقم الجواز (9) + تحقق، الجنسية (3)، الميلاد (6) + تحقق، الجنس، الانتهاء (6) + تحقق
_LINE2 = re.compile(r"([A-Z0-9<]{9})([0-9A-Z<])([A-Z0-9<]{3})([0-9A-Z]{6})([0-9A-Z])([MFX<])([0-9A-Z]{6})([0-9A-Z])")


def check_digit(value):
    """رقم التحقق: الأوزان 7 3 1، الأرقام بقيمتها، A-Z = 10..35، و < = 0"""
    total = 0
    for i, char in enumerate(value):
        if char.isdigit():
            n = int(char)
        elif "A" <= char <= "Z":
            n = ord(char) - 55
        elif char == "<":
            n = 0
        else:
            return None
        total += n * (7, 3, 1)[i % 3]
    return str(total % 10)


def clean_line(text):
    """سطر OCR -> حروف MRZ بس (كبيرة، من غير مسافات، « و ‹ و K المتكررة في الآخر بقت <)"""
    text = str(text or "").upper().replace("«", "<<").replace("‹", "<").replace("(", "<").replace("[", "<")
    return re.sub(r"[^A-Z0-9<]", "", text)


def _date(yymmdd, future):
    if not re.fullmatch(r"\d{6}", yymmdd):
        return None
    yy, mm, dd = int(yymmdd[:2]), int(yymmdd[2:4]), int(yymmdd[4:])
    this_year = datetime.date.today().year % 100
    if future:
        year = 2000 + yy if yy < 70 else 1900 + yy          # الانتهاء: القرن ده
    else:
        year = 2000 + yy if yy <= this_year else 1900 + yy  # الميلاد: في الماضي
    try:
        return datetime.date(year, mm, dd).isoformat()
    except ValueError:
        return None


def parse_line2(line):
    """السطر التاني -> {number, nationality, birth_date, expiry_date, sex} لو أرقام التحقق صح، وإلا None"""
    for match in _LINE2.finditer(line):
        number, number_check, nationality, birth, birth_check, sex, expiry, expiry_check = match.groups()
        birth, birth_check = birth.translate(_TO_DIGIT), birth_check.translate(_TO_DIGIT)
        expiry, expiry_check = expiry.translate(_TO_DIGIT), expiry_check.translate(_TO_DIGIT)
        number_check = number_check.translate(_TO_DIGIT)
        if check_digit(birth) != birth_check or check_digit(expiry) != expiry_check:
            continue
        # رقم الجواز بالظبط زي ما اتقرا: تجربة بدائل للحروف المتشابهة (O/0، B/8...) بتلاقي ساعات رقم تاني
        # رقم تحققه بالصدفة صح، فمابنجربش. لو اتقرا غلط مايرجعش، والطالب يكتبه
        if check_digit(number) != number_check or not number.replace("<", ""):
            continue
        found = number
        birth_date, expiry_date = _date(birth, future=False), _date(expiry, future=True)
        if not birth_date or not expiry_date:
            continue
        return {
            "number": found.replace("<", ""),
            "nationality": nationality.translate(_TO_LETTER).replace("<", ""),
            "birth_date": birth_date,
            "expiry_date": expiry_date,
            "sex": {"M": "Male", "F": "Female"}.get(sex, ""),
        }
    return None


def _name_line(line):
    """سطر شكله سطر الاسم: P (أو أي حرف) ثم < ثم 3 حروف الدولة ثم اسم فيه << (الـ < اللي في الآخر ساعات مابتتقراش)"""
    return len(line) >= 8 and line[1] == "<" and bool(re.fullmatch(r"[A-Z<]{3}", line[2:5])) and "<<" in line[5:]


def parse_name(line):
    """
    السطر الأول: P<XXXSURNAME<<GIVEN<NAMES<<<... -> (اسم العائلة، الأسماء) بالشكل العادي، أو ("", "").
    مالوش رقم تحقق: بيرجع كاقتراح.
    """
    if not _name_line(line):
        return "", ""
    names = line[5:].rstrip("<K")  # الـ < الكتير في الآخر ساعات بتتقرا K
    surname, _, given = names.partition("<<")
    tidy = lambda part: " ".join(word.capitalize() for word in part.split("<") if word and word.isalpha())
    return tidy(surname), tidy(given.split("<<")[0])


def find_name(lines):
    """
    الاسم من أي سطر شكله سطر الاسم، بأي ترتيب رجعت السطور (القراءة ساعات بترجع السطر التاني الأول، أو السطر الأول
    قصير من غير الـ < اللي في الآخر). بيرجع (اسم العائلة، الأسماء) أو ("", "").
    """
    for line in (clean_line(item) for item in lines):
        surname, given = parse_name(line)
        if surname or given:
            return surname, given
    return "", ""


def parse(lines):
    """
    سطور OCR (بأي ترتيب) -> بيانات الجواز أو None. السطر التاني لازم أرقام تحققه تبقى صح، والاسم من أي سطر شكله
    سطر الاسم (find_name).
    """
    cleaned = [clean_line(line) for line in lines]
    for line in cleaned:
        if len(line) < 28:
            continue
        found = parse_line2(line)
        if not found:
            continue
        surname, given = find_name([other for other in cleaned if other != line])
        found.update({"surname": surname, "given_names": given})
        return found
    return None
