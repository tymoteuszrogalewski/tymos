#!/bin/bash
# face_setup.sh — jednorazowa instalacja rozpoznawania twarzy na Pi.
# Idempotentny: mozna puscic ponownie, nic nie zepsuje.
#
#   bash /opt/tymos/utils/face_setup.sh [pip-freeze-cv.txt]
#
# Also used by restore.sh: venv-cv and the *.onnx models are NOT in the daily backup (~180 MB of
# re-downloadable files). With a pip-freeze-cv.txt argument the exact package versions are installed.
#
# DLACZEGO VENV, A NIE `apt install python3-opencv`:
# apt ciagnie **121 pakietow** — Qt5, Wayland, VTK, OpenMPI, UCX — na bezglowy serwer,
# ktory nie ma nawet ekranu. `opencv-python-headless` w venv to jeden plik wheel, ~99 MB
# razem z venv, bez ani jednej biblioteki GUI. Odinstalowanie = skasowanie katalogu.
# Venv robiony z `--system-site-packages`, zeby korzystal z systemowego numpy zamiast
# sciagac drugi.
#
# Modele leza na karcie SD, ale sa czytane raz przy starcie skryptu — zero zapisow w trakcie pracy.

set -e

VENV=/opt/tymos/venv-cv
FACES=/opt/tymos/faces
ZOO=https://github.com/opencv/opencv_zoo/raw/main/models

echo "=== 1/3 venv + opencv-python-headless ==="
if [ ! -x "$VENV/bin/python3" ]; then
    python3 -m venv --system-site-packages "$VENV"
fi
# --only-binary: gdyby zabraklo gotowego wheela, ma sie WYWALIC, a nie kompilowac godzinami
PINS=${1:-}
if [ -n "$PINS" ] && [ -s "$PINS" ]; then
    "$VENV/bin/pip" install --no-cache-dir --only-binary=:all: -r "$PINS"
else
    "$VENV/bin/pip" install --no-cache-dir --only-binary=:all: opencv-python-headless
fi

echo "=== 2/3 katalog $FACES ==="
mkdir -p "$FACES"
chmod 777 "$FACES"

echo "=== 3/3 modele ==="
# Official opencv_zoo files; sha256 = the copies running on the Pi (checked 2026-12-12).
# Mismatch = file removed and the script stops (never run an unverified model).
MODELS="
face_detection_yunet/face_detection_yunet_2023mar.onnx 8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4
face_recognition_sface/face_recognition_sface_2021dec.onnx 0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79
license_plate_detection_yunet/license_plate_detection_lpd_yunet_2023mar.onnx 6d4978a7b6d25514d5e24811b82bfb511d166bdd8ca3b03aa63c1623d4d039c7
text_detection_ppocr/text_detection_en_ppocrv3_2023may.onnx 03f550c6b406fda8bf54bd8327815f6c7e2edd98cea02348c93d879254366587
text_recognition_crnn/text_recognition_CRNN_EN_2021sep.onnx a84b1f6e11a65c2d733cb0cc1f014aae3f99051e3f11447dc282faa678eee544
"
echo "$MODELS" | while read -r path sum; do
    [ -n "$path" ] || continue
    f="$FACES/$(basename "$path")"
    [ -s "$f" ] || curl -fL -o "$f" "$ZOO/$path"
    if [ "$(sha256sum < "$f" | cut -c1-64)" != "$sum" ]; then
        echo "BLAD: zla suma SHA256 $f — usuwam"; rm -f "$f"; exit 1
    fi
done
# charset_36_EN.txt (plate OCR alphabet) is not in opencv_zoo at a stable path — it stays in the backup.
chmod 777 "$FACES"/*.onnx

echo
echo "Sprawdzenie:"
"$VENV/bin/python3" -c "import cv2; print('cv2', cv2.__version__, '| YuNet', hasattr(cv2,'FaceDetectorYN'), '| SFace', hasattr(cv2,'FaceRecognizerSF'))"
ls -la "$FACES"
echo
echo "Nastepnie:"
echo "  1. wrzuc zdjecia do $FACES/<Imie>/*.jpg"
echo "  2. /opt/tymos/utils/face_enroll.py"
echo "  3. /opt/tymos/utils/face_scan.py parking_hd --bench"
