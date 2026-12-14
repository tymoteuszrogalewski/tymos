#!/bin/bash
# Nagrywanie jednej kamery z go2rtc (lokalny restream, zero dodatkowych polaczen do kamery).
#   rec_camera.sh parking|basen|dzwonek
#
# Dwa procesy ffmpeg:
#  1) HD: segmenty 10 s .ts (obraz KOPIOWANY, bez przekodowania; klatka kluczowa kamer co 2 s,
#     wiec ciecie jest czyste). Nazwa = czas startu segmentu: hd/<kam>/YYYYmmdd-HHMMSS.ts
#     Dzwonek z dzwiekiem: AAC z go2rtc przy `-c copy` ginie (pusta sciezka, test 2026-12-14),
#     wiec audio jest przekodowane (16 kHz mono, CPU ~0).
#  2) Podglad 24/7: dekodowane SAME klatki kluczowe (-skip_frame nokey, 1 na 2 s), z nich
#     mala klatka co 10 s (640 px): prev/<kam>/s_YYYYmmdd-HHMMSS.jpg. Pelna klatke co 5 min
#     (f_*.jpg) robi rec_manager.php z go2rtc /api/frame.jpeg — druga galaz filtra w tym samym
#     ffmpeg (fps=1/300) konczyla sie bledem -22 i zatrzymywala caly podglad.
# iPhone (natywny HLS) odrzucal segmenty: "Media failed to decode". Dlatego: bez jednostek SEI (Tapo
# wysyla uszkodzone, ffmpeg: "SEI type 764 truncated") i SPS/PPS przed KAZDA klatka kluczowa
# (kazdy segment sam w sobie dekodowalny). Obraz dalej bez przekodowania.
# Ktore segmenty zostaja, decyduje utils/rec_manager.php (bufor przed zdarzeniem + okna zdarzen).
# mjpeg wymaga pelnego zakresu YUV (yuvj420p).
# Podglad ma -loglevel fatal: dekoder zalewal dziennik ostrzezeniami o SEI z kamer Tapo.
# Jeden padniety ffmpeg konczy skrypt -> systemd (Restart=always) stawia oba od nowa.

CAM="$1"
case "$CAM" in
    parking) SRC=parking_hd;  AUDIO=(-an) ;;
    basen)   SRC=basen_hd;    AUDIO=(-an) ;;
    dzwonek) SRC=doorbell_hd; AUDIO=(-map 0:a? -c:a aac -b:a 48k) ;;
    *) echo "nieznana kamera: $CAM" >&2; exit 2 ;;
esac

ROOT=/run/tymosrec
URL="rtsp://127.0.0.1:8554/$SRC"
mkdir -p "$ROOT/hd/$CAM" "$ROOT/prev/$CAM"

ffmpeg -nostdin -hide_banner -loglevel error -rtsp_transport tcp -i "$URL" \
    -map 0:v -c:v copy -bsf:v "filter_units=remove_types=6,dump_extra=freq=keyframe" "${AUDIO[@]}" \
    -f segment -segment_time 10 -segment_format mpegts -reset_timestamps 0 -strftime 1 \
    "$ROOT/hd/$CAM/%Y%m%d-%H%M%S.ts" &

ffmpeg -nostdin -hide_banner -loglevel fatal -skip_frame nokey -rtsp_transport tcp -i "$URL" -an \
    -vf "fps=1/10,scale=640:-2:out_range=full,format=yuvj420p" \
    -q:v 7 -f image2 -strftime 1 "$ROOT/prev/$CAM/s_%Y%m%d-%H%M%S.jpg" &

trap 'kill $(jobs -p) 2>/dev/null' EXIT TERM INT
wait -n
echo "ffmpeg ($CAM) zakonczyl sie, restart" >&2
exit 1
