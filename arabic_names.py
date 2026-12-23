"""
كتابة اسم الطالب بالعربي تلقائيًا من اسمه بالإنجليزي (قرار صاحب المشروع 2026-12-23): الطالب غير العربي ممكن مايكونش
عنده كيبورد عربي، فخانة الاسم العربي في الفورم اختيارية، ولو فاضية الخدمة بتكتبه هنا.

الأسماء الشائعة (محمد، أحمد، فاطمة، عائشة، عبد الله...) من قاموس بكتابتها الصحيحة، والباقي بالنطق (حرف بحرف مع
قواعد بسيطة). النتيجة اقتراح: الموظف يقدر يصححه في Odoo.
"""
import re

_NAMES = {
    # أسماء ذكور
    "محمد": "muhammad mohammed mohamed mohammad muhammed mohamad mohamud mohamad",
    "أحمد": "ahmad ahmed ahmet", "محمود": "mahmoud mahmud mahmood", "مصطفى": "mustafa mostafa moustafa mustapha",
    "علي": "ali aly", "عمر": "omar umar omer", "عثمان": "othman uthman osman usman", "حسن": "hassan hasan",
    "حسين": "hussein husain hussain hosein husein hussien", "إبراهيم": "ibrahim ebrahim ibraheem",
    "إسماعيل": "ismail ismael esmail", "يوسف": "yusuf yousef youssef yousif yusef youssif",
    "يونس": "yunus younes younis yunis", "موسى": "musa moussa mousa", "عيسى": "isa eisa issa",
    "خالد": "khalid khaled", "حمزة": "hamza hamzah", "بلال": "bilal", "إدريس": "idris idrees edris",
    "أيمن": "ayman aiman", "أمير": "amir ameer", "طارق": "tariq tarek tareq tarik", "صالح": "saleh salih",
    "سعيد": "said saeed saied", "كريم": "karim kareem", "رشيد": "rashid rasheed", "حميد": "hamid hameed",
    "زيد": "zaid zayd zeid", "زياد": "ziad ziyad", "ناصر": "nasser naser nasir", "فيصل": "faisal faysal",
    "أنس": "anas", "آدم": "adam", "نوح": "nuh noah", "هارون": "harun haroon haroun",
    "سليمان": "sulaiman suleiman sulayman soliman suleyman", "داود": "dawud dawood daoud", "يحيى": "yahya yehia",
    "زكريا": "zakaria zakariya zakariyya", "جمال": "jamal gamal", "كمال": "kamal", "وليد": "walid waleed",
    "منصور": "mansour mansur", "مروان": "marwan", "سمير": "samir sameer", "طاهر": "tahir taher",
    "عادل": "adel adil", "أسامة": "osama usama", "معاذ": "muadh moaz muaz", "سالم": "salem salim",
    "صلاح": "salah", "إلياس": "ilyas elias", "رضا": "reda rida", "هشام": "hisham hesham", "شريف": "sherif sharif",
    "عمار": "ammar", "بكر": "bakr bakar", "جعفر": "jafar jaafar", "مالك": "malik malek", "نبيل": "nabil nabeel",
    "سيف": "saif seif", "طه": "taha", "ياسين": "yasin yaseen yassin", "عماد": "emad imad",
    # أسماء إناث
    "فاطمة": "fatima fatma fatimah fatemeh", "عائشة": "aisha aysha ayesha aishah aicha",
    "خديجة": "khadija khadijah khadeeja", "مريم": "maryam mariam maryem meryem", "زينب": "zainab zaynab zeinab",
    "أمينة": "amina aminah ameena", "أسماء": "asma asmaa", "سارة": "sara sarah", "نور": "nour noor nur",
    "ليلى": "layla leila laila leyla", "سلمى": "salma", "هدى": "huda hoda", "سميرة": "samira sameera",
    "حفصة": "hafsa hafsah", "رقية": "ruqayya ruqaya ruqayyah", "سمية": "sumayya sumaya somaya",
    "صفية": "safiya safiyya safia", "ياسمين": "yasmin yasmine yasmeen jasmine", "أميرة": "amira ameera",
    "رانيا": "rania", "دينا": "dina", "منى": "mona muna", "ريم": "reem rim", "نادية": "nadia nadya",
    "هبة": "heba hiba", "إيمان": "iman eman", "نورة": "noura nora", "ملك": "malak", "جنى": "jana",
    "شيرين": "shirin shereen sherin shireen", "نجلاء": "najla najlaa", "آمنة": "amna aamina", "إسراء": "esraa israa isra",
    "سلوى": "salwa", "عبير": "abeer abir", "ميار": "mayar", "مها": "maha", "رحمة": "rahma rahmah",
    "زهراء": "zahra zahraa zehra", "صديقي": "siddiqui siddiqi sadiqi", "قريشي": "qureshi quraishi",
    # أسماء غير عربية شائعة
    "آنا": "anna ana", "ماريا": "maria", "جون": "john", "جيمس": "james", "ديفيد": "david", "مايكل": "michael",
    "دانيال": "daniel", "بيتر": "peter", "بول": "paul", "مارك": "mark", "توماس": "thomas", "إيما": "emma",
    "إليزابيث": "elizabeth", "روبرت": "robert", "ويليام": "william", "ريتشارد": "richard", "جوزيف": "joseph",
    "صوفيا": "sophia sofia", "أوليفيا": "olivia", "لوكاس": "lucas", "إيثان": "ethan", "سينغ": "singh", "خان": "khan",
    "باتيل": "patel", "شاه": "shah", "إريكسون": "eriksson erikson",
    # أجزاء
    "أبو": "abu abou", "بن": "bin ibn ben", "بنت": "bint",
}
DICTIONARY = {variant: arabic for arabic, variants in _NAMES.items() for variant in variants.split()}

# "عبد" + الاسم اللي بعده: Abdullah / Abdul Rahman / Abdelaziz
_ABD = {"abdullah": "عبد الله", "abdallah": "عبد الله", "abdulla": "عبد الله"}
_ABD_PREFIXES = ("abdul", "abdel", "abdal", "abdur", "abdou", "abd")
_ALLAH_NAMES = {"rahman": "الرحمن", "rahim": "الرحيم", "aziz": "العزيز", "karim": "الكريم", "kareem": "الكريم",
                "majid": "المجيد", "hamid": "الحميد", "latif": "اللطيف", "malik": "الملك", "qadir": "القادر",
                "salam": "السلام", "wahab": "الوهاب", "razzaq": "الرزاق", "ghani": "الغني", "fattah": "الفتاح",
                "halim": "الحليم", "jalil": "الجليل", "basit": "الباسط", "hakim": "الحكيم", "nasser": "الناصر"}

_DIGRAPHS = [("ow", "او"), ("sh", "ش"), ("kh", "خ"), ("gh", "غ"), ("th", "ث"), ("dh", "ذ"), ("ch", "تش"), ("ph", "ف"),
             ("ck", "ك"), ("qu", "كو"), ("oo", "و"), ("ou", "و"), ("ee", "ي"), ("ea", "ي"), ("ai", "اي"),
             ("ay", "اي"), ("ei", "اي"), ("ey", "اي"), ("ie", "ي"), ("aa", "ا")]
_CONSONANTS = {"b": "ب", "c": "ك", "d": "د", "f": "ف", "g": "ج", "h": "ه", "j": "ج", "k": "ك", "l": "ل", "m": "م",
               "n": "ن", "p": "ب", "q": "ق", "r": "ر", "s": "س", "t": "ت", "v": "ف", "w": "و", "x": "كس", "y": "ي",
               "z": "ز"}
_START_VOWELS = {"a": "أ", "e": "إ", "i": "إ", "o": "أو", "u": "أو"}
_MID_VOWELS = {"a": "ا", "i": "ي", "o": "و", "u": "و", "e": ""}


def _by_sound(word):
    """كلمة مش في القاموس: حرف بحرف بالنطق (الحروف المتكررة بحرف واحد، c قبل e/i = س)"""
    word = re.sub(r"(.)\1+", r"\1", word)
    out, i = [], 0
    while i < len(word):
        pair = word[i:i + 2]
        digraph = next((ar for latin, ar in _DIGRAPHS if pair == latin), None)
        if digraph is not None and not (i == 0 and pair[0] in "aeiou"):
            out.append(digraph)
            i += 2
            continue
        char = word[i]
        if char in "aeiou":
            if i == 0:
                out.append(_START_VOWELS[char])
            elif i == len(word) - 1:
                # e في الآخر ساكتة غالبًا في الأسماء الغربية (Michelle، Jane)
                out.append({"a": "ا", "e": "", "i": "ي", "o": "و", "u": "و"}[char])
            else:
                out.append(_MID_VOWELS[char])
        elif char == "c" and word[i + 1:i + 2] in ("e", "i", "y"):
            out.append("س")
        else:
            out.append(_CONSONANTS.get(char, ""))
        i += 1
    return "".join(out)


def _word(word):
    if word in DICTIONARY:
        return DICTIONARY[word]
    if word in _ABD:
        return _ABD[word]
    for prefix in _ABD_PREFIXES:  # Abdulrahman / Abdelaziz في كلمة واحدة
        rest = word[len(prefix):]
        if word.startswith(prefix) and len(rest) >= 3:
            return "عبد " + _ALLAH_NAMES.get(rest, "ال" + _by_sound(rest))
    return _by_sound(word)


def to_arabic(*parts):
    """
    الاسم بالإنجليزي -> بالعربي، مثلا to_arabic("Muhammad Abdul", "Rahman") = "محمد عبد الرحمن".
    "" لو مفيش حروف إنجليزية.
    """
    words = [w for w in re.split(r"[^a-z]+", " ".join(str(p or "") for p in parts).lower()) if w]
    out, i = [], 0
    while i < len(words):
        word = words[i]
        if word in _ABD_PREFIXES and i + 1 < len(words):  # Abdul Rahman (كلمتين)
            nxt = words[i + 1]
            out.append("عبد " + ("الله" if nxt in ("allah", "ullah", "illah") else _ALLAH_NAMES.get(nxt, "ال" + _word(nxt))))
            i += 2
            continue
        out.append(_word(word))
        i += 1
    return " ".join(w for w in out if w)
