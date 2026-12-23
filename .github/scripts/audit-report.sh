#!/usr/bin/env bash
# Usage: audit-report.sh <composer report> <npm report> <run url>
#
# Turns the two audits' JSON reports into the text of the `dependency-audit` issue, one line per
# finding, or into nothing when neither has one. The first line carries a fingerprint of what was
# found, abandoned packages included, which is what tells a new finding from one already reported.
# A report that is not one fails: an audit that could not run says nothing about the dependencies.
set -euo pipefail

composer=$1
npm=$2
run=$3
# GitHub refuses a body over 65,536 characters.
limit=${LIMIT:-60000}

die() { printf '::error::%s\n' "$*" >&2; exit 1; }

jq -e 'has("advisories") and has("abandoned") and has("filter")' "$composer" > /dev/null 2>&1 \
  || die "composer audit did not return a report: $(head -c 300 "$composer")"
jq -e 'has("vulnerabilities")' "$npm" > /dev/null 2>&1 \
  || die "npm audit did not return a report: $(head -c 300 "$npm")"

# "<key><tab><line>" per finding. A title or a suggested replacement is somebody else's text: on one line
# and in a code span, it cannot mention anyone or format the issue.
# `filter` is Composer's lists of packages to refuse, malware first of all. Composer writes an empty map as []; only a root npm advisory carries an object in `via`.
title='def title: "`" + (gsub("\\s+"; " ") | gsub("`"; "\u0027")) + "`"; '
advisories=$(jq -r "$title"'.advisories | to_entries[] | .key as $pkg | .value[]
  | "composer \($pkg) \(.advisoryId)\t- `\($pkg)` (\(.severity // "" | if . == "" then "severity not given" else . end)) \(.title | title): \([.advisoryId, .cve, .link] | map(select(. != null and . != "")) | join(", "))"' "$composer" | sort -u)
refused=$(jq -r '.filter | to_entries[] | .key as $pkg | .value[]
  | "filter \($pkg) \(.id)\t- `\($pkg)` \(.constraint) is on the \(.listName) list: \(.id), \(.url)"' "$composer" | sort -u)
abandoned=$(jq -r "$title"'.abandoned | to_entries[]
  | "abandoned \(.key)\t- `\(.key)`, suggested replacement: \(.value | if . == null then "none" else title end)"' "$composer" | sort -u)
packages=$(jq -r "$title"'.vulnerabilities | to_entries[] | .key as $pkg | .value.via[] | select(type == "object")
  | "npm \($pkg) \(.url)\t- `\($pkg)` (\(.severity)) \(.title | title): \(.url)"' "$npm" | sort -u)

found=$(printf '%s\n%s\n%s\n%s\n' "$refused" "$advisories" "$abandoned" "$packages" | grep . || true)
[ -n "$found" ] || exit 0

# Before the lists, so that a cut leaves it; audit.yml looks for it when an audit failed.
total() { # total <audit> <findings>
  local n
  n=$(grep -c . <<<"$2" || true)
  [ "$n" = 0 ] || printf -- '- %s findings: %s\n' "$1" "$n"
}

section() { # section <heading> <findings>
  [ -z "$2" ] || printf '\n## %s (%s)\n\n%s\n' "$1" "$(grep -c . <<<"$2")" "$(cut -f2- <<<"$2")"
}

body=$(
  printf '<!-- audit-fingerprint:%s -->\n' "$(cut -f1 <<<"$found" | sha256sum | cut -c1-16)"
  printf 'The scheduled audit of every severity has findings ([run](%s)).\n\n' "$run"
  printf 'These do not block PRs — fix with a lock-only bump PR.\n\n'
  total composer "$refused"$'\n'"$advisories"$'\n'"$abandoned"
  total npm "$packages"
  section 'composer: packages on a list to refuse' "$refused"
  section 'composer: advisories' "$advisories"
  section 'composer: abandoned packages' "$abandoned"
  section 'npm: advisories' "$packages"
)

if [ "${#body}" -gt "$limit" ]; then
  cut=${body:0:limit}
  body="${cut%$'\n'*}"$'\n\n'"**Cut here: the list is longer than an issue can hold.** The totals at the top are of the whole list, which \`composer audit --locked\` and \`npm audit\` print."
fi
printf '%s\n' "$body"
