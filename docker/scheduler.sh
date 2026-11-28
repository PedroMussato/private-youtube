#!/bin/sh
# Scheduler service: runs the one script (collect, then clean) every RUN_EVERY_MINUTES.
# Replaces the hosting's cron. Overlapping runs are impossible (the app has a run lock).
INTERVAL_MIN="${RUN_EVERY_MINUTES:-60}"
case "$INTERVAL_MIN" in ''|*[!0-9]*|0) INTERVAL_MIN=60 ;; esac
UPDATE_EVERY_H="${YTDLP_UPDATE_EVERY_HOURS:-24}"
last_update=0
# Self-updating copy of yt-dlp in the shared data volume (the app looks there first,
# so both the scheduler and "Run now" in the web service use the updated one).
BIN=/var/www/app/data/bin/yt-dlp
mkdir -p /var/www/app/data/bin
[ -x "$BIN" ] || cp /usr/local/bin/yt-dlp "$BIN"
chown -R www-data:www-data /var/www/app/data/bin

echo "[scheduler] running every ${INTERVAL_MIN} minute(s)"
while true; do
  now=$(date +%s)
  if [ "$UPDATE_EVERY_H" != "0" ] && [ $((now - last_update)) -ge $((UPDATE_EVERY_H * 3600)) ]; then
    echo "[scheduler] updating yt-dlp"
    "$BIN" -U 2>&1 | tail -2 || true
    last_update=$now
  fi
  echo "[scheduler] $(date -u +%FT%TZ) starting run"
  runuser -u www-data -- php /var/www/app/cron/run.php
  echo "[scheduler] $(date -u +%FT%TZ) run finished (exit $?)"
  sleep $((INTERVAL_MIN * 60))
done
