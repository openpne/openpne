# What a version looks like and which one is the newer, for the release scripts to source: one answer
# for all of them.
# shellcheck shell=bash

# The planned day of the release, 2027.01.01, and .1, .2 for another one of that day. The form before it,
# 4.0.0-alpha.7, is for an urgent fix to 4.0.0-alpha.6 until 2027.01.01 is out: it is older than any date, so
# it is refused by itself from then on, and this arm can go.
# shellcheck disable=SC2034 # read by the scripts that source this
version_re='([0-9]{4}\.(0[1-9]|1[0-2])\.(0[1-9]|[12][0-9]|3[01])(\.[1-9][0-9]*)?|4\.0\.0-alpha\.[1-9][0-9]*)'

# Bare versions on stdin, highest first. `~` sorts below the end of a string under `sort -V`, which
# is what puts 4.0.0-rc.1 below 4.0.0. The releases before 2027 were 4.0.0-alpha.1 and on.
by_version() { sed 's/-/~/' | LC_ALL=C sort -V -r | sed 's/~/-/'; }

newer() { # newer <version> <than this one, or nothing>
  [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | by_version | head -n 1)" = "$1" ]
}
