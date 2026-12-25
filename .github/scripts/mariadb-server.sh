#!/usr/bin/env bash
# Starts the live site's database, MariaDB 12.3 with READ COMMITTED, on a Linux runner, for the web's tests:
#   bash .github/scripts/mariadb-server.sh <database> [REPEATABLE-READ]        127.0.0.1:3306, user root, no password
# REPEATABLE READ is the server's own default and the stricter of the two: a transaction goes on seeing the rows as they
# were at its first read. Everything else keeps its default (innodb_snapshot_isolation on, its sql_mode);
# web/config/database.php chooses the rest, as on the live site. Only what costs time and changes no result is turned
# down: the data lies in memory and a commit does not wait for a disk. A workflow's service takes no such options, so the
# server is started here.
# It prints what the server says of itself (@@global: the app's connection may choose others for itself) and stops when it
# is not 12.3, works with another isolation, or innodb_snapshot_isolation is off.
set -euo pipefail

# 12.3.4, by the digest of the official image.
IMAGE=mariadb:12.3@sha256:b34e1f2b9d369e43e98f3345357ad009bbbe05ccba97c83f1ee616b6f614d021
ISOLATION=${2:-READ-COMMITTED}

# The registry refuses or hangs at times, like the packages' mirror. What has been loaded stays for the next try.
for try in 1 2 3; do
  if timeout 150 docker pull --quiet "$IMAGE"; then
    break
  elif [ "$try" = 3 ]; then
    echo "::error::The database server's image could not be loaded in three tries: run this job again."
    exit 1
  fi
  echo "::warning::Try $try of 3: the database server's image did not load."
  sleep $((try * 15))
done

docker run --detach --name mariadb --publish 3306:3306 --tmpfs /var/lib/mysql \
  --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes --env MARIADB_DATABASE="$1" "$IMAGE" \
  --transaction-isolation="$ISOLATION" \
  --innodb-flush-method=nosync --innodb-doublewrite=0 --innodb-flush-log-at-trx-commit=0 --skip-log-bin
for second in $(seq 90); do
  if docker exec mariadb healthcheck.sh --connect --innodb_initialized 2> /dev/null; then
    echo "It answers after $second seconds."
    break
  elif [ "$second" = 90 ]; then
    docker logs mariadb
    echo "::error::The database server did not start in 90 seconds; its log is above."
    exit 1
  fi
  sleep 1
done

ask() { docker exec mariadb mariadb --batch --skip-column-names -e "select $1"; }
for value in 'version()' @@global.innodb_snapshot_isolation @@global.transaction_isolation @@global.sql_mode \
  @@global.character_set_server @@global.collation_server @@global.max_allowed_packet @@global.log_bin; do
  echo "$value = $(ask "$value")"
done
case "$(ask 'version()')" in
  12.3.*) ;;
  *) echo "::error::This server is not MariaDB 12.3, which the live site runs."; exit 1 ;;
esac
if [ "$(ask @@global.transaction_isolation)" != "$ISOLATION" ]; then
  echo "::error::This server does not work with $ISOLATION."
  exit 1
fi
if [ "$(ask @@global.innodb_snapshot_isolation)" != 1 ]; then
  echo "::error::innodb_snapshot_isolation is off on this server; it is on by default."
  exit 1
fi
