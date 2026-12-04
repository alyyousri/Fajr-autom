"""
بناء إضافة ووردبريس Fajr Student Portal كملف zip.

السنيبتات في wordpress/ هي المصدر الوحيد: البناء بينسخها جوه الإضافة:
    wordpress/wpcode-snippet.php   -> fajr-portal/includes/registration.php
    wordpress/portal-snippet.php   -> fajr-portal/includes/portal.php
    wordpress/payments-snippet.php -> fajr-portal/includes/payments.php

التشغيل من مجلد المشروع:
    python tools/build_plugin.py                 # dist/fajr-portal.zip
    python tools/build_plugin.py --print-version # رقم الإصدار من رأس الإضافة

إصدار جديد = غيّر "Version:" و FAJR_PORTAL_VERSION في wordpress/fajr-portal/fajr-portal.php،
و GitHub Actions بتبني وتنشر الإصدار بعد الدمج في main.
"""
import argparse
import os
import re
import sys
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PLUGIN_DIR = os.path.join(ROOT, "wordpress", "fajr-portal")
MAIN_FILE = os.path.join(PLUGIN_DIR, "fajr-portal.php")
ZIP_NAME = "fajr-portal.zip"
MODULES = {
    "includes/registration.php": "wordpress/wpcode-snippet.php",
    "includes/portal.php": "wordpress/portal-snippet.php",
    "includes/payments.php": "wordpress/payments-snippet.php",
}


def plugin_version(text=None):
    """رقم الإصدار من رأس الإضافة، وبيتأكد إنه نفس FAJR_PORTAL_VERSION"""
    if text is None:
        with open(MAIN_FILE, encoding="utf-8") as handle:
            text = handle.read()
    header = re.search(r"^\s*\*\s*Version:\s*([0-9][0-9.]*)\s*$", text, re.M)
    constant = re.search(r"define\('FAJR_PORTAL_VERSION',\s*'([^']+)'\)", text)
    if not header or not constant:
        raise ValueError("Version header or FAJR_PORTAL_VERSION is missing")
    if header.group(1) != constant.group(1):
        raise ValueError(f"Version header {header.group(1)} != FAJR_PORTAL_VERSION {constant.group(1)}")
    return header.group(1)


def plugin_files():
    """(المسار جوه الـ zip، المصدر) لكل ملف في الإضافة"""
    files = []
    for folder, _dirs, names in os.walk(PLUGIN_DIR):
        for name in sorted(names):
            source = os.path.join(folder, name)
            relative = os.path.relpath(source, PLUGIN_DIR).replace(os.sep, "/")
            if relative in MODULES:
                raise ValueError(f"{relative} is generated from {MODULES[relative]}; do not commit it")
            files.append((relative, source))
    files += [(target, os.path.join(ROOT, source)) for target, source in MODULES.items()]
    return sorted(files)


def build(out_dir):
    version = plugin_version()
    os.makedirs(out_dir, exist_ok=True)
    path = os.path.join(out_dir, ZIP_NAME)
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as archive:
        for relative, source in plugin_files():
            with open(source, encoding="utf-8") as handle:
                text = handle.read()
            if not text.lstrip().startswith("<?php"):
                raise ValueError(f"{relative} does not start with <?php")
            # كل ملف في مجلد fajr-portal/ عشان ووردبريس يثبّته ويحدّثه في نفس المكان
            info = zipfile.ZipInfo(f"fajr-portal/{relative}", (2026, 1, 1, 0, 0, 0))
            info.external_attr = 0o644 << 16
            archive.writestr(info, text, zipfile.ZIP_DEFLATED)
    return path, version


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--out", default=os.path.join(ROOT, "dist"))
    parser.add_argument("--print-version", action="store_true")
    args = parser.parse_args(argv)
    if args.print_version:
        print(plugin_version())
        return 0
    path, version = build(args.out)
    print(f"{path} (version {version})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
