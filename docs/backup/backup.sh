command -v sqlite3 >/dev/null && command -v curl >/dev/null || apk add --no-cache curl sqlite tzdata || { sleep 30; exit 1; }
mkdir -p /backup/daily /backup/weekly /backup/monthly
log() { echo "$(date '+%F %T') $*"; }
prune() { ls -1 "/backup/$1" | grep '\.sqlite$' | sort -r | tail -n +$(($2 + 1)) | while read -r f; do unlink "/backup/$1/$f"; done; }
backup() {
  tmp=/backup/incoming.tmp
  printf 'header = "X-Backup-Key: %s"\n' "$BACKUP_KEY" | curl -fsS -K - --max-time 120 -o "$tmp" "$BACKUP_URL" || return 1
  [ "$(sqlite3 "$tmp" 'PRAGMA integrity_check' 2>&1)" = ok ] || { log "The copy is damaged"; return 1; }
  [ "$(sqlite3 "$tmp" 'SELECT COUNT(*) FROM users' 2>/dev/null || echo 0)" -gt 0 ] || { log "The copy is empty"; return 1; }
  cp "$tmp" "/backup/daily/$(date +%F).sqlite" && cp "$tmp" "/backup/weekly/$(date +%G-W%V).sqlite" \
    && cp "$tmp" "/backup/monthly/$(date +%Y-%m).sqlite" && mv "$tmp" /backup/latest.sqlite || return 1
  prune daily "$KEEP_DAILY"; prune weekly "$KEEP_WEEKLY"; prune monthly "$KEEP_MONTHLY"
}
log "Started, backup every day at $BACKUP_HOUR:00"
while true; do
  now=$(date +%-H); today=$(date +%F); last=$(cat /backup/last-evening 2>/dev/null)
  if [ -z "$last" ] || { [ "$now" -ge "$BACKUP_HOUR" ] && [ "$last" != "$today" ]; }; then
    if backup; then
      if [ "$now" -ge "$BACKUP_HOUR" ]; then echo "$today"; else echo first; fi > /backup/last-evening
      log "Backup OK, $(wc -c < /backup/latest.sqlite) bytes"
    else
      log "Backup FAILED, trying again in $RETRY_EVERY s"
      sleep "$RETRY_EVERY"
    fi
  fi
  sleep "$CHECK_EVERY"
done
