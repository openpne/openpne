#!/usr/bin/env bash
# Updates from the earlier releases' archives, not the last one's alone: several releases are crossed
# in one update, straight to the newest (docs/updating.md).
#
#   list                             print the releases an update is walked from, newest first: the
#                                    last five, the first, which crosses every migration there is, and
#                                    2027.01.01, which every site from OpenPNE 3 comes through
#                                    (docs/upgrading-from-openpne3.md)
#   download <dir> [<version>...]    put the archives of each, or of those named, in <dir>/<version>,
#                                    checked against what the release was drafted with (needs gh)
#   update <dir> <new dir> <new version>
#                                    walk release-archive.sh update from each of <dir> to the archive in
#                                    <new dir>, at once: on SQLite, and on MySQL too when DB_HOST is
#                                    set (DB_* from the environment, a user who may create databases)
#
# OLDER_LAST is how many of the last releases count, 5 unless set.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=.github/scripts/release-versions.sh
. "$here/release-versions.sh"

die() { printf '::error::%s\n' "$*" >&2; exit 1; }

list() {
  local last
  # Refuses a checkout whose tags are not origin's, which would name too few.
  last=$("$here/release-compat.sh" last-release) || return 1
  [ -n "$last" ] || return 0
  git tag --list 'v[0-9]*' | { grep -E '^v[0-9][^/]*$' || true; } | sed 's/^v//' | by_version \
    | awk -v last="${OLDER_LAST:-5}" '{ all[NR] = $0 } END { for (i = 1; i <= NR; i++) if (i <= last || i == NR || all[i] == "2027.01.01") print all[i] }'
}

download() {
  local dir=$1 versions version body have
  shift
  mkdir -p "$dir"
  versions=${*:-$(list)}
  for version in $versions; do
    body=$(gh release view "v$version" --json body --jq .body) \
      || die "could not read the release v$version (the reason is above). This says nothing about what is being checked: run this again."
    "$here/release-validate.sh" attached "v$version" "$dir/$version"
    have=$(BODY=$body "$here/release-validate.sh" archives "v$version" "$dir/$version")
    if [ "$have" != attached ]; then
      echo "::notice::v$version was released without archives: no update from it is walked"
      rmdir "$dir/$version"
    fi
  done
}

update() {
  local dir new_dir version db name port=8150 logs failed=0 databases=(sqlite-default) runs=() i
  dir=$(cd "$1" && pwd)
  new_dir=$(cd "$2" && pwd)
  logs=$(mktemp -d)
  [ -z "${DB_HOST:-}" ] || databases+=(mysql)
  for db in "${databases[@]}"; do
    for version in $(find "$dir" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | by_version); do
      while [ "$(jobs -rp | wc -l)" -ge "$(nproc)" ]; do wait -n || true; done
      name="openpne_from_$(tr -c 'a-z0-9\n' _ <<<"$version")"
      port=$((port + 1))
      (
        export ARCHIVE_DB=$db ARCHIVE_PORT=$port
        if [ "$db" = mysql ]; then
          export DB_CONNECTION=mysql DB_DATABASE=$name
          php -r '$e = fn ($k) => getenv("DB_$k"); (new PDO("mysql:host={$e("HOST")};port={$e("PORT")}", $e("USERNAME"), $e("PASSWORD")))->exec("CREATE DATABASE {$e("DATABASE")} CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin");'
        else
          unset DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
        fi
        "$here/release-archive.sh" update "$dir/$version" "$version" "$new_dir" "$3"
        touch "$logs/$version-$db.ok"
      ) >"$logs/$version-$db" 2>&1 &
      runs+=("$version-$db")
    done
  done
  wait
  [ "${#runs[@]}" -gt 0 ] || echo "::notice::no release to update from"
  for i in "${runs[@]}"; do
    if [ -e "$logs/$i.ok" ]; then
      grep '^::warning::' "$logs/$i" || true
      tail -n 1 "$logs/$i"
    else
      printf '::group::from %s\n' "$i"
      cat "$logs/$i"
      printf '::endgroup::\n::error::the update from %s failed: %s\n' "$i" "$(grep -hE '::error::|SQLSTATE' "$logs/$i" | tail -n 1 | sed -E 's/^(::error::| +)//')"
      failed=1
    fi
  done
  rm -rf "$logs"
  [ "$failed" = 0 ] || exit 1
}

case "${1:-}" in
  list) [ $# = 1 ] || die "usage: release-older.sh list"; list ;;
  download) [ $# -ge 2 ] || die "usage: release-older.sh download <dir> [<version>...]"; download "${@:2}" ;;
  update) [ $# = 4 ] || die "usage: release-older.sh update <dir> <new dir> <new version>"; update "$2" "$3" "$4" ;;
  *) die "usage: release-older.sh list | download <dir> [<version>...] | update <dir> <new dir> <new version>" ;;
esac
