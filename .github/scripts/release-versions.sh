# Which version is the newer one, for the release scripts to source: one answer for all of them.
# shellcheck shell=bash

# Bare versions on stdin, highest first. `~` sorts below the end of a string under `sort -V`, which
# is what puts 4.0.0-alpha.2 below 4.0.0.
by_version() { sed 's/-/~/' | LC_ALL=C sort -V -r | sed 's/~/-/'; }

newer() { # newer <version> <than this one, or nothing>
  [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | by_version | head -n 1)" = "$1" ]
}
