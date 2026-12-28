#!/usr/bin/env bash
# What a release has to be before it is drafted, and what a published one has to match
# (docs/releasing.md).
#
#   check <version> <sha>   refuse anything but the tip of release/<version>, made of main up to
#                           where the branch left it plus copies of fixes main also has; prints
#                           sha=, baseline= and baseline_sha= for the workflow
#   published <tag>         refuse a published release that is not the one its draft was checked as
#                           (the release body in $BODY, the files attached to it in $ASSETS)
#   attached <tag> <dir>    download every file attached to <tag> into <dir> (needs gh)
#   archives <tag> <dir>    refuse files in <dir> that are not the ones the draft of <tag> was
#                           given (the release body in $BODY), for a release that is already out;
#                           prints attached, or none for a release drafted without archives
#
# `check` reads $DIFFERS: the copies the release notes list as differing from their original.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=.github/scripts/release-versions.sh
. "$here/release-versions.sh"
cd "$(git rev-parse --show-toplevel)"

die() { printf '::error::%s\n' "$*" >&2; exit 1; }
note() { printf '%s\n' "$*" >&2; }

original_of() {
  local ids
  ids=$(git log -1 --format=%B "$1" | grep -oE '\(cherry picked from commit [0-9a-f]{7,40}\)' | grep -oE '[0-9a-f]{7,40}' | sort -u || true)
  [ "$(printf '%s' "$ids" | grep -c . || true)" = 1 ] \
    || die "$1 has to name exactly one \"(cherry picked from commit <sha>)\": a release branch holds copies of fixes on main and nothing else"
  git rev-parse --verify --quiet "$ids^{commit}" || die "$1 says it copies $ids, which is not a commit here"
}

# A copy is the same as its original when it is exactly what applying the original to the copy's
# parent gives; one whose conflict was resolved by hand never is, whatever the resolution.
same_as_original() { # same_as_original <copy> <original>
  local merged status=0
  merged=$(git merge-tree --write-tree --merge-base="$2^" "$1^" "$2") || status=$?
  # 1 is a conflict; anything above is git failing, which is not "differs".
  [ "$status" -le 1 ] || die "git merge-tree could not compare $1 with $2 (its own message is above; it needs git 2.40 or later)"
  [ "$status" = 0 ] && [ "${merged%%$'\n'*}" = "$(git rev-parse "$1^{tree}")" ]
}

check() {
  local version=$1 given=$2 last tip sha point copies c orig touched originals="" differing="" expected last_point listed=${DIFFERS:-}
  export LC_ALL=C

  [[ "$version" =~ ^$version_re$ ]] \
    || die "\"$version\" is not a version like 2027.01.01, or 2027.01.01.1 for another release of that day (no leading v), nor 4.0.0-alpha.7, for a fix before the first of those"
  [[ "$version" == *-* ]] || date -d "${version:0:4}-${version:5:2}-${version:8:2}" >/dev/null 2>&1 || die "\"$version\" is not a day there is"
  last=$("$here/release-compat.sh" last-release)
  ! git rev-parse --verify --quiet "refs/tags/v$version" >/dev/null || die "the tag v$version already exists"
  [ -z "$last" ] || newer "$version" "${last#v}" || die "$version is not newer than $last: cut or rename the branch as a later version"

  tip=$(git rev-parse --verify --quiet "refs/remotes/origin/release/$version^{commit}") \
    || die "origin has no release/$version branch"
  # A branch name would follow the branch, and say nothing about what the notes were written for.
  [[ "$given" =~ ^[0-9a-f]{40}$ ]] || die "\"$given\" is not a full commit id"
  sha=$(git rev-parse --verify --quiet "$given^{commit}") || die "$given is not a commit in this repository"
  [ "$sha" = "$tip" ] \
    || die "release/$version is at $tip, not $sha: the branch moved after the notes were written, or this is the wrong commit"

  git diff --quiet "$sha" origin/main -- .github/workflows \
    || die "release/$version and main differ under .github/workflows, and a release cannot be drafted from here across that difference: copy the workflow change onto the release branch, or cut the branch again"

  point=$(git merge-base "$sha" origin/main)
  copies=$(git rev-list --reverse "$point..$sha")
  [ -z "$(git rev-list --merges "$point..$sha")" ] || die "release/$version holds a merge commit: a copy is one commit with one parent"
  for c in $copies; do
    orig=$(original_of "$c")
    git merge-base --is-ancestor "$orig" origin/main || die "$c says it copies $orig, which is not on main"
    ! git merge-base --is-ancestor "$orig" "$point" \
      || die "$c says it copies $orig, which main had before the branch left it: the branch holds it already, or main has taken it back"
    touched=$(git diff-tree --no-commit-id --name-only -r "$c"; git diff-tree --no-commit-id --name-only -r "$orig")
    if grep -q '^database/migrations/' <<<"$touched"; then
      die "$c, or the fix it copies ($orig), touches database/migrations: a migration added here would run on updated sites in another order than on a fresh install. Cut the release from main instead."
    fi
    originals+="$orig"$'\n'
    # A copy the last release already carried was compared, and declared if it differed, then.
    if [ -n "$last" ] && git merge-base --is-ancestor "$c" "$last"; then continue; fi
    same_as_original "$c" "$orig" || differing+="$c"$'\n'
  done

  expected=""
  for c in ${listed//,/ }; do
    expected+="$(git rev-parse --verify --quiet "$c^{commit}" || die "$c, given as a differing copy, is not a commit here")"$'\n'
  done
  [ "$(printf '%s' "$differing" | sort)" = "$(printf '%s' "$expected" | sort)" ] \
    || die "the copies that differ from their original are [$(printf '%s' "$differing" | tr '\n' ' ')] but the release was started with [$(printf '%s' "$expected" | tr '\n' ' ')]: start it with the list the release notes give"

  if [ -n "$last" ]; then
    last_point=$(git merge-base "$last" origin/main)
    git merge-base --is-ancestor "$last_point" "$point" \
      || die "release/$version leaves main at $point, before $last did ($last_point): a site on $last would go back in time"
    for c in $(git rev-list --reverse "$last_point..$last"); do
      orig=$(original_of "$c")
      git merge-base --is-ancestor "$orig" "$sha" || grep -qx "$orig" <<<"$originals" \
        || die "$last carries a fix (main's $orig) that release/$version does not: copy it onto the branch"
    done
  fi

  note "release/$version at $sha: $(printf '%s' "$copies" | grep -c . || true) copied fix(es) on top of main at $point, updating from ${last:-nothing}"
  printf 'sha=%s\nbaseline=%s\nbaseline_sha=%s\n' "$sha" "$last" "$([ -z "$last" ] || git rev-parse "$last^{commit}")"
}

# What a failed check asks for: a release just published is drafted again, one sites already run is put right.
remedy="Delete the release and the tag, and draft it again."

# The line a draft's body carries; a body a maintainer rewrote without it says nothing checkable.
marker_of() { # marker_of <tag>
  local marker
  marker=$(printf '%s' "${BODY:-}" | grep -oE '<!-- release: tag=[^ ]+ commit=[0-9a-f]{40} baseline=[^ ]+ baseline_commit=[^ ]+ sums=(none|[0-9a-f]{64}) -->' | head -n 1 || true)
  [ -n "$marker" ] || die "the body of $1 does not have the line its draft carries (docs/releasing.md, \"By hand\"): nothing says which commit was checked, or which archives. $remedy"
  printf '%s' "$marker"
}

# GitHub not answering is reported as that: an empty directory would read as a release with nothing attached.
attached() { # attached <tag> <dir>
  local tag=$1 dir=$2 names
  names=$(gh release view "$tag" --json assets --jq '.assets[].name') \
    || die "could not list what is attached to $tag (the reason is above). This says nothing about the release: run this again."
  mkdir -p "$dir"
  [ -z "$(find "$dir" -mindepth 1 -print -quit)" ] || die "$dir is not empty"
  [ -z "$names" ] || gh release download "$tag" --dir "$dir" \
    || die "could not download what is attached to $tag (the reason is above). This says nothing about the release: run this again."
}

# SHA256SUMS is what the marker pins, and the two archives are what SHA256SUMS pins: a file
# replaced after the draft, with or without its line in SHA256SUMS, fails one of the two.
archives() { # archives <tag> <dir>
  local tag=$1 dir=$2 version=${1#v} marker sums found listed
  export LC_ALL=C
  marker=$(marker_of "$tag")
  sums=$(printf '%s' "$marker" | sed -E 's/.* sums=([^ ]+) .*/\1/')
  found=""
  [ ! -d "$dir" ] || found=$(find "$dir" -mindepth 1 -maxdepth 1 -printf '%f\n' | sort | tr '\n' ' ')
  if [ "$sums" = none ]; then
    [ -z "$found" ] || die "$tag was drafted without archives (sums=none) and has [ $found] attached: a release carries the three files the Release workflow gave its draft, or none (docs/releasing.md). $remedy"
    echo none
    return
  fi
  [ "$found" = "SHA256SUMS openpne-$version.tar.gz openpne-$version.zip " ] \
    || die "$tag was drafted with openpne-$version.tar.gz, openpne-$version.zip and SHA256SUMS, and has [ $found] attached. $remedy"
  [ "$(sha256sum "$dir/SHA256SUMS" | cut -d' ' -f1)" = "$sums" ] \
    || die "the SHA256SUMS attached to $tag is not the one its draft was given. $remedy"
  listed=$(sed -E 's/^[0-9a-f]{64} [ *]//' "$dir/SHA256SUMS" | sort | tr '\n' ' ')
  [ "$listed" = "openpne-$version.tar.gz openpne-$version.zip " ] \
    || die "the SHA256SUMS attached to $tag lists [ $listed], not the two archives. $remedy"
  (cd "$dir" && sha256sum --check --quiet SHA256SUMS >&2) \
    || die "an archive attached to $tag is not the file its SHA256SUMS was written for. $remedy"
  echo attached
}

published() {
  local tag=$1 marker drafted commit baseline baseline_sha at top attached
  export LC_ALL=C
  marker=$(marker_of "$tag")
  drafted=$(printf '%s' "$marker" | sed -E 's/.* tag=([^ ]+) .*/\1/')
  commit=$(printf '%s' "$marker" | sed -E 's/.* commit=([0-9a-f]{40}) .*/\1/')
  baseline=$(printf '%s' "$marker" | sed -E 's/.* baseline=([^ ]+) .*/\1/')
  baseline_sha=$(printf '%s' "$marker" | sed -E 's/.* baseline_commit=([^ ]+) .*/\1/')

  [ "$tag" = "$drafted" ] \
    || die "the release was drafted as $drafted and published as $tag: the checks find a release by its tag name. $remedy"
  at=$(git rev-parse --verify --quiet "refs/tags/$tag^{commit}") || die "the tag $tag is not in this checkout: run this again. If it is still missing, the tag was removed after the release was published: delete the release and draft it again."
  [ "$at" = "$commit" ] \
    || die "$tag points at $at, but the draft was checked as $commit: the release holds something that was not checked. $remedy"

  # Every other tag counts, a higher one too: this runs when the release is published, and a
  # draft is checked as an update from the highest tag there was.
  top=$("$here/release-compat.sh" last-release "$tag")
  if [ -z "$top" ]; then
    [ "$baseline" = none ] || die "the draft of $tag was checked as an update from $baseline, which is not a tag here. $remedy"
  else
    if [ "$baseline" != "$top" ] || [ "$baseline_sha" != "$(git rev-parse "$top^{commit}")" ]; then
      die "the draft of $tag was checked as an update from $baseline, but the highest other release is $top: another release was published in between. $remedy"
    fi
  fi
  [ -n "${ASSETS:-}" ] || die "published needs \$ASSETS: the directory the release's attached files were downloaded to"
  attached=$(archives "$tag" "$ASSETS")
  note "$tag is at $commit, the commit its draft was checked as, updating from $baseline, archives: $attached"
}

case "${1:-}" in
  check) [ $# = 3 ] || die "usage: release-validate.sh check <version> <sha>"; check "$2" "$3" ;;
  published) [ $# = 2 ] || die "usage: release-validate.sh published <tag>"; published "$2" ;;
  attached) [ $# = 3 ] || die "usage: release-validate.sh attached <tag> <dir>"; attached "$2" "$3" ;;
  archives)
    [ $# = 3 ] || die "usage: release-validate.sh archives <tag> <dir>"
    remedy="$2 is published and sites run it: put back what was changed after it was published (docs/releasing.md, \"After publishing\")."
    archives "$2" "$3" ;;
  *) die "usage: release-validate.sh check <version> <sha> | published <tag> | attached <tag> <dir> | archives <tag> <dir>" ;;
esac
