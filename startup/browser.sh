#!/bin/bash

export DISPLAY=:0
export XDG_RUNTIME_DIR=/run/user/1000

TOUCH_DEVICE_ARGS=""
COMMON_ARGS=" \
    --window-size=7000,7000 \
    --start-fullscreen \
    --noerrdialogs \
    --incognito \
    --autoplay-policy=no-user-gesture-required \
    --test-type \
    --ignore-certificate-errors \
    --allow-running-insecure-content \
    --allow-insecure-localhost \
    --check-for-update-interval=1 \
    --simulate-critical-update \
    --no-memcheck \
    --disable-translate \
    --disable-features=TranslateUI \
    "
#LAST_ARGS="--kiosk http://localhost/screenload.php"
LAST_ARGS="--kiosk http://localhost/wordclock/index.html"

. /home/dakboard/dakos-lib.sh

# Start Chromium. This is called from run.sh

if [ "${IS_RPI4}" = "1" ]
then {
  echo "Opening Chromium with Pi4 flags";
  chromium-browser \
    $COMMON_ARGS \
    --enable-features=VaapiVideo-decoder \
    --ignore-gpu-blocklist \
    --enable-gpu-rasterization \
    $TOUCH_DEVICE_ARGS \
    $LAST_ARGS
}

elif [ "${IS_RPI0}" = "1" ] || [ "${IS_RPI3A}" = "1" ]
then {
  echo "Opening Chromium for 512MB Ram Pis";
  chromium-browser \
    --use-gl=desktop \
    --enable-features=VaapiVideo-decoder \
    --ignore-gpu-blocklist \
    --enable-gpu-rasterization \
    $COMMON_ARGS \
    $TOUCH_DEVICE_ARGS \
    $LAST_ARGS
}

elif [ "${IS_RPI}" = "1" ]
then {
  echo "Opening Chromium without pi4B flags";
  chromium-browser \
    --use-gl=desktop \
    $COMMON_ARGS \
    $TOUCH_DEVICE_ARGS \
    $LAST_ARGS
}

else {
  echo "Opening Chromium for non-RPi Hardware"
  chromium \
    $COMMON_ARGS \
    --enable-features=VaapiVideo-decoder \
    --ignore-gpu-blocklist \
    --enable-gpu-rasterization \
    $TOUCH_DEVICE_ARGS \
    $LAST_ARGS
}
fi
