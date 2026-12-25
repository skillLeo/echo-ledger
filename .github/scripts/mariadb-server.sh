#!/usr/bin/env bash
# Starts the live site's database, MariaDB 11.8, on a Linux runner, for the web's tests:
#   bash .github/scripts/mariadb-server.sh <database>        127.0.0.1:3306, user root, no password
# It keeps its own defaults (innodb_snapshot_isolation on, REPEATABLE READ, its sql_mode); web/config/database.php chooses
# the rest, as on the live site. Only what costs time and changes no result is turned down: the data lies in memory and a
# commit does not wait for a disk. A workflow's service takes no such options, so the server is started here.
# It prints what the server says of itself (@@global: the app's connection may choose others for itself) and stops when it
# is not 11.8 or innodb_snapshot_isolation is off.
set -euo pipefail

# 11.8.10, by the digest of the official image.
IMAGE=mariadb:11.8@sha256:2b25eed044d8a905fc485627cd479a424b44561ae5f5a39b63cc3e89edbb20d8

docker run --detach --name mariadb --publish 3306:3306 --tmpfs /var/lib/mysql \
  --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes --env MARIADB_DATABASE="$1" "$IMAGE" \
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
for value in 'version()' @@global.innodb_snapshot_isolation @@global.tx_isolation @@global.sql_mode \
  @@global.character_set_server @@global.collation_server @@global.max_allowed_packet @@global.log_bin; do
  echo "$value = $(ask "$value")"
done
case "$(ask 'version()')" in
  11.8.*) ;;
  *) echo "::error::This server is not MariaDB 11.8, which the live site runs."; exit 1 ;;
esac
if [ "$(ask @@global.innodb_snapshot_isolation)" != 1 ]; then
  echo "::error::innodb_snapshot_isolation is off on this server; it is on by default in 11.8."
  exit 1
fi
