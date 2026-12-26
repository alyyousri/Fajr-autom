#!/usr/bin/env bash
# تثبيت خدمة قراءة الجواز أو تحديثها على سيرفر المركز (يُشغَّل بصلاحية root، ويمكن إعادته بأمان).
#   sudo bash install.sh            # من فرع main
#   sudo bash install.sh <فرع|وسم>  # من فرع أو وسم آخر
# يحتاج Python 3.12 لأن مكتبات القراءة لا تعمل على Python 3.8 الذي في Ubuntu 20.04؛ يُنزَّل بأداة uv داخل
# /opt/fajr-ocr فقط، ولا يُمس Python النظام. السر WEBHOOK_SECRET في /etc/fajr-ocr.env (مثل FAJR_WEBHOOK_SECRET في wp-config).
set -euo pipefail
REF="${1:-main}"
APP=/opt/fajr-ocr
ENV_FILE=/etc/fajr-ocr.env
PORT=8100

[ "$(id -u)" = 0 ] || { echo "Run as root (sudo)." >&2; exit 1; }
if [ ! -s "$ENV_FILE" ] || ! grep -q '^WEBHOOK_SECRET=.' "$ENV_FILE"; then
    echo "Missing $ENV_FILE: write WEBHOOK_SECRET=<FAJR_WEBHOOK_SECRET from wp-config.php> in it, chmod 600, then run again." >&2
    exit 1
fi
chmod 600 "$ENV_FILE"

id fajrocr >/dev/null 2>&1 || useradd --system --home-dir "$APP" --no-create-home --shell /usr/sbin/nologin fajrocr
mkdir -p "$APP"

if ! command -v uv >/dev/null 2>&1; then
    curl -LsSf https://astral.sh/uv/install.sh | env UV_INSTALL_DIR=/usr/local/bin UV_NO_MODIFY_PATH=1 sh
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
curl -fsSL "https://codeload.github.com/alyyousri/Fajr-autom/tar.gz/$REF" | tar -xz -C "$tmp" --strip-components=1
rm -rf "$APP/app.new"
mkdir -p "$APP/app.new"
cp "$tmp"/ocr/app.py "$tmp"/ocr/worker.py "$tmp"/ocr/mrz.py "$tmp"/ocr/requirements.txt "$APP/app.new/"

export UV_PYTHON_INSTALL_DIR="$APP/python" UV_CACHE_DIR="$APP/.uv-cache"
[ -x "$APP/venv/bin/python" ] || uv venv --python 3.12 --python-preference only-managed "$APP/venv"
uv pip install --python "$APP/venv/bin/python" -r "$APP/app.new/requirements.txt"
uv pip install --python "$APP/venv/bin/python" --no-deps rapidocr_onnxruntime==1.2.3
rm -rf "$APP/.uv-cache"

rm -rf "$APP/app.old"
[ -d "$APP/app" ] && mv "$APP/app" "$APP/app.old"
mv "$APP/app.new" "$APP/app"
chown -R root:root "$APP"
chmod -R a+rX "$APP"

install -m 644 "$tmp/ocr/deploy/fajr-ocr.service" /etc/systemd/system/fajr-ocr.service
systemctl daemon-reload
systemctl enable fajr-ocr >/dev/null
systemctl restart fajr-ocr

for _ in $(seq 1 30); do
    if curl -fsS "http://127.0.0.1:$PORT/health" >/dev/null 2>&1; then
        echo "fajr-ocr is running on 127.0.0.1:$PORT ($REF)."
        exit 0
    fi
    sleep 1
done
echo "fajr-ocr did not answer on 127.0.0.1:$PORT; see: journalctl -u fajr-ocr -n 50" >&2
exit 1
