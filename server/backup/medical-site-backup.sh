#!/bin/sh
# Ежедневная копия живых данных BestOncolog (настроена 24.11.2026, журнал оплат и 30 дней — с 07.12.2026).
# База (покупатели, заказы, тексты, отзывы, чаты), журнал оплат, загруженные в админке картинки.
# Видео не копируются — они лежат отдельно и не меняются.
# Ставится в /usr/local/sbin/medical-site-backup, запускается medical-site-backup.timer (04:17 UTC).
# Копия — папка /var/backups/medical-site/ГГГГММДДTЧЧММССZ; ручные копии перед деплоем (с суффиксом -коммит) не трогает.
set -eu
umask 077
state=/var/lib/medical-site
dest=/var/backups/medical-site
keep_days=30
stamp=$(date -u +%Y%m%dT%H%M%SZ)
work=$(mktemp -d "$dest/.pending.XXXXXX")
trap 'rm -rf -- "$work"' EXIT
# .backup — целостная копия даже во время записи (cp мог бы поймать базу посреди транзакции)
sqlite3 -readonly "$state/data/site.sqlite" '.timeout 10000' ".backup $work/site.sqlite"
test "$(sqlite3 -readonly "$work/site.sqlite" 'PRAGMA quick_check')" = ok
if [ -f "$state/data/payments.log" ]; then
    gzip -9c "$state/data/payments.log" >"$work/payments.log.gz"
fi
tar -czf "$work/uploads.tar.gz" -C "$state" uploads
tar -tzf "$work/uploads.tar.gz" >/dev/null
mv -T "$work" "$dest/$stamp"
trap - EXIT
find "$dest" -mindepth 1 -maxdepth 1 -type d -name '20[0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z' -mtime +"$keep_days" -exec rm -rf -- {} +
printf 'Backup verified: %s\n' "$stamp"
