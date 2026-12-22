#!/usr/bin/env bash
# Usage: audit-issue.sh <text of audit-report.sh> <run url>
#
# Files the `dependency-audit` issue, or closes it when the text is empty. The fingerprint keeps a
# 4-hourly run from re-posting the same findings: the issue only gets a comment when they differ from
# the ones it reported last, whatever people wrote in between.
set -euo pipefail

body=$1
run=$2

open=$(gh issue list --label dependency-audit --state open --json number --jq '.[].number')

if [ ! -s "$body" ]; then
  for issue in $open; do
    gh issue close "$issue" --comment "Scheduled audit is clean again ([run]($run))."
  done
  exit 0
fi

if [ -z "$open" ]; then
  gh label create dependency-audit --description "Open advisories from the scheduled dependency audit" --color D93F0B --force
  gh issue create --title "Dependency audit: open advisories on main" --label dependency-audit --body-file "$body"
  exit 0
fi

issue=${open%%$'\n'*}
reported=$(gh issue view "$issue" --json body,comments \
  --jq '[.body, .comments[].body] | map(select(startswith("<!-- audit-fingerprint:"))) | last // "" | split("\n")[0] | rtrimstr("\r")')
if [ "$reported" = "$(head -n 1 "$body")" ]; then
  echo "Issue #$issue already reports these findings."
else
  gh issue comment "$issue" --body-file "$body"
fi
