#!/bin/sh
# Encrypted backups of the Margin database and uploaded files.
#
#   loop            back up whenever the newest backup is a day old, and test a
#                   restore every 30 days (the service's default)
#   now             back up once
#   verify [file]   restore the newest (or named) backup into a scratch database,
#                   compare it with what was recorded, then drop it
#   restore <file>  replace the database and the uploaded files with a backup
#                   (stop the application first; backup.ps1 does)
#
# Each backup is one file: a tar of the database dump, the uploaded files, the
# application key and a manifest, encrypted with AES-256 (GnuPG, which also
# detects any change to the file). The passphrase is not stored with the backup.
set -eu

DIR=/backups
KEEP=${BACKUP_KEEP:-14}
MAX_AGE_HOURS=${BACKUP_MAX_AGE_HOURS:-24}
DB=margin_db
TABLES="users universities courses enrollments assignments submissions grades audit_logs"

export PGHOST=db PGUSER=postgres PGSSLMODE=verify-full PGSSLROOTCERT=/run/margin-db-ca/ca.crt
: "${PGPASSWORD:?PGPASSWORD is not set}"
: "${BACKUP_PASSPHRASE:?BACKUP_PASSPHRASE is not set}"

log() { echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') $*"; }

gpg_() { gpg --batch --quiet --no-symkey-cache --pinentry-mode loopback --passphrase-fd 3 "$@" 3<<PASS
$BACKUP_PASSPHRASE
PASS
}

newest() { ls -1 "$DIR"/margin-*.tar.gpg 2>/dev/null | sort | tail -n 1; }

counts() { # database -> "table rows" lines
  for t in $TABLES; do
    echo "$t $(psql -d "$1" -At -v ON_ERROR_STOP=1 -c "select count(*) from $t")"
  done
}

backup() (
  work=$(mktemp -d)
  trap 'rm -rf "$work"' EXIT
  name="margin-$(date -u '+%Y%m%d-%H%M%S').tar.gpg"
  # The counts and the dump use one snapshot, so they agree even while in use.
  psql -d $DB -At -v ON_ERROR_STOP=1 > "$work/manifest.txt" <<SQL
begin isolation level repeatable read read only;
select pg_export_snapshot() as snapshot \gset
\setenv SNAPSHOT :snapshot
\! pg_dump --format=custom --snapshot="\$SNAPSHOT" --file="$work/database.dump" $DB
$(for t in $TABLES; do echo "select '$t ' || count(*) from $t;"; done)
commit;
SQL
  sed -i '/^BEGIN$/d; /^COMMIT$/d' "$work/manifest.txt"
  [ -s "$work/database.dump" ] || { log "ERROR: the database dump failed"; exit 1; }
  tar -C /files -cf "$work/files.tar" .
  echo "files $(tar -tf "$work/files.tar" | grep -vc '/$' || true)" >> "$work/manifest.txt"
  # Needed to read encrypted columns (authenticator secrets) after a rebuild.
  printf 'APP_KEY=%s\n' "${APP_KEY:-}" > "$work/app-key.env"
  tar -C "$work" -cf - database.dump files.tar app-key.env manifest.txt \
    | gpg_ --symmetric --cipher-algo AES256 --output "$work/archive.gpg"
  cp "$work/archive.gpg" "$DIR/$name.part"
  mv "$DIR/$name.part" "$DIR/$name"
  log "backup written: $name ($(wc -c < "$DIR/$name") bytes)"
  ls -1 "$DIR"/margin-*.tar.gpg | sort -r | tail -n +$((KEEP + 1)) | while read -r old; do
    rm -f "$old"
    log "old backup removed: $(basename "$old")"
  done
)

unpack() { # file, directory
  gpg_ --decrypt --output "$2/bundle.tar" "$1"
  tar -C "$2" -xf "$2/bundle.tar"
}

pick() { # optional file name -> full path
  if [ -n "${1:-}" ]; then f="$DIR/$(basename "$1")"; else f=$(newest); fi
  [ -n "$f" ] && [ -f "$f" ] || { log "ERROR: no such backup" >&2; return 1; }
  echo "$f"
}

load() { # dump, database: create it as db-init.sh does, then restore
  psql -d postgres -q -v ON_ERROR_STOP=1 <<SQL
create database $2 owner margin_owner;
revoke all on database $2 from public;
grant connect on database $2 to margin_runtime;
SQL
  pg_restore --exit-on-error --dbname "$2" "$1"
}

verify() (
  file=$(pick "${1:-}")
  work=$(mktemp -d)
  scratch=margin_restore_check
  trap 'psql -d postgres -q -c "drop database if exists $scratch with (force)" >/dev/null 2>&1; rm -rf "$work"' EXIT
  start=$(date +%s)
  unpack "$file" "$work"
  PGOPTIONS="-c client_min_messages=warning" psql -d postgres -q -c "drop database if exists $scratch with (force)"
  load "$work/database.dump" $scratch
  counts $scratch > "$work/restored.txt"
  mkdir "$work/files"
  tar -C "$work/files" -xf "$work/files.tar"
  echo "files $(find "$work/files" -type f | wc -l | tr -d ' ')" >> "$work/restored.txt"
  if ! diff "$work/manifest.txt" "$work/restored.txt"; then
    log "ERROR: restore of $(basename "$file") does not match its manifest"
    exit 1
  fi
  result="restore test passed: $(basename "$file") in $(($(date +%s) - start)) s; $(tr '\n' ',' < "$work/restored.txt" | sed 's/,$//; s/,/, /g')"
  log "$result"
  echo "$(date -u '+%Y-%m-%dT%H:%M:%SZ') $result" >> "$DIR/restore-tests.log"
)

restore() (
  file=$(pick "${1:?name the backup file}")
  work=$(mktemp -d)
  trap 'rm -rf "$work"' EXIT
  start=$(date +%s)
  # The service sees the files read-only; a restore mounts them writable.
  target=${RESTORE_FILES_DIR:-/files}
  touch "$target/.restore-check" && rm "$target/.restore-check"     || { log "ERROR: $target is not writable; nothing changed"; exit 1; }
  unpack "$file" "$work"   # fails here, before anything is touched, if unreadable
  psql -d postgres -q -v ON_ERROR_STOP=1 -c "drop database if exists $DB with (force)"
  load "$work/database.dump" $DB
  find "$target" -mindepth 1 -delete
  tar -C "$target" -xf "$work/files.tar"
  log "restored $(basename "$file") in $(($(date +%s) - start)) s"
  if [ "$(cat "$work/app-key.env")" != "APP_KEY=${APP_KEY:-}" ]; then
    log "NOTE: this backup was made with a different APP_KEY. Put its value in .env:"
    cat "$work/app-key.env"
  fi
)

older_than_hours() { # file, hours
  [ ! -f "$1" ] || [ $(($(date +%s) - $(stat -c %Y "$1"))) -ge $(($2 * 3600)) ]
}

case "${1:-loop}" in
  now) backup ;;
  verify) verify "${2:-}" ;;
  restore) restore "${2:-}" ;;
  loop)
    while :; do
      last=$(newest)
      if [ -z "$last" ] || older_than_hours "$last" "$MAX_AGE_HOURS"; then
        backup || log "ERROR: backup failed"
      fi
      if [ -n "$(newest)" ] && older_than_hours "$DIR/restore-tests.log" 720; then
        verify || log "ERROR: restore test failed"
      fi
      sleep 900
    done
    ;;
  *) echo "usage: margin-backup loop|now|verify [file]|restore <file>" >&2; exit 2 ;;
esac
