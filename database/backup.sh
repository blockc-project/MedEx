#!/usr/bin/env bash
# MedEx Olongapo — database backup (Rubric: "backup strategy")
#
# Makes a consistent, compressed dump of medex_olongapo and keeps the last 14 days.
#   --single-transaction : consistent snapshot of InnoDB tables without locking the app
#   --routines --triggers --events : include stored code and views
#
# Usage:   MYSQL_PWD=secret ./database/backup.sh            (defaults: root@127.0.0.1)
# Cron:    0 2 * * * cd /path/to/medex && ./database/backup.sh   (every night at 2 AM)
# Restore: gunzip < database/backups/medex_YYYYmmdd_HHMMSS.sql.gz | mysql -u root medex_olongapo
set -euo pipefail

HOST="${MYSQL_HOST:-127.0.0.1}"
PORT="${MYSQL_PORT:-3306}"
USER="${MYSQL_USER:-root}"
DB="${MYSQL_DATABASE:-medex_olongapo}"
DIR="${BACKUP_DIR:-$(dirname "$0")/backups}"
KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"

mkdir -p "$DIR"
FILE="$DIR/medex_$(date +%Y%m%d_%H%M%S).sql.gz"

mysqldump -h "$HOST" -P "$PORT" -u "$USER" \
  --single-transaction --routines --triggers --events \
  --default-character-set=utf8mb4 "$DB" | gzip > "$FILE"

# Quick check that the dump is complete.
gunzip -c "$FILE" | tail -n 1 | grep -q "Dump completed" || { echo "Backup looks incomplete: $FILE" >&2; exit 1; }

find "$DIR" -name 'medex_*.sql.gz' -mtime +"$KEEP_DAYS" -delete
echo "Backup saved: $FILE"
