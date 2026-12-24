#!/usr/bin/env bash
# Moves the sample of a modified site (tests/modified-site) from the release it is made on to a
# commit, by the commands of docs/updating-with-an-agent.md, and asks it for its pages.
#
#   modified-site.sh base                  print the release the sample is made on
#   modified-site.sh rehearse <dir> <ref>  <dir> holds that release's openpne-<version>.tar.gz
#
# The sample, the documents and the scripts are those beside this one, so commit what is to be tried.
# `rehearse` needs php, composer, node and the internet, and a database for release-archive.sh update
# (ARCHIVE_DB, DB_*; SQLite unless set). MODIFIED_KEEP=1 leaves its directory, with the merged source in
# `work`, in place.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
repo=$(cd "$here/../.." && pwd)
sample=$repo/tests/modified-site
guide=$repo/docs/updating-with-an-agent.md
new=0.0.0-ci
root=""

die() { printf '::error::%s\n' "$*" >&2; exit 1; }
step() { printf '\n== %s\n' "$*"; }
cleanup() {
  [ -n "$root" ] || return 0
  if [ -n "${MODIFIED_KEEP:-}" ]; then echo "left in place: $root"; else rm -rf "$root"; fi
}
trap cleanup EXIT

# guide <directory> <heading> <text in the block>: runs that block of the guide there, with this
# run's names in place of the guide's, and stops at the first command that fails. A pipe ends as its
# last command does, as in the reader's shell.
guide() {
  local block
  # Said outright: `set -e` does not reach into a function whose caller tests how it ended.
  block=$(python3 -I "$here/doc-blocks.py" --block "$guide" "$2" "$3") || exit 1
  block=$(sed -e "s#https://github.com/openpne/openpne.git#$root/openpne.git#; s#/path/to/site#$root/site#g; s#/path/to/openpne-NEW#$root/openpne-$new#g" \
    -e "s#\bvOLD#v$old#g; s#\bvNEW#v$new#g; s#openpne-OLD#openpne-$old#g; s#\bNEW-site#$new-site#g" <<<"$block")
  sed 's/^/$ /' <<<"$block"
  (cd "$1" && bash -eu -c "$block")
}

rehearse() {
  local ref given file listed secret status built want
  given=$(cd "$1" && pwd)
  cd "$repo"
  ref=$(git rev-parse --verify --quiet "$2^{commit}") || die "$2 is not a commit in this repository"
  [ "$(git rev-parse --is-shallow-repository)" = false ] || die "this clone is shallow, and a merge needs the history: git fetch --unshallow"
  old=$(cat "$sample/BASE")
  [ -f "$given/openpne-$old.tar.gz" ] || die "$given has no openpne-$old.tar.gz"
  root=$(cd "$(mktemp -d)" && pwd -P)
  export GIT_AUTHOR_NAME=site GIT_AUTHOR_EMAIL=site@example.com GIT_COMMITTER_NAME=site GIT_COMMITTER_EMAIL=site@example.com

  step "a site on $old whose source was changed (tests/modified-site)"
  tar -xzf "$given/openpne-$old.tar.gz" -C "$root"
  cp -a "$root/openpne-$old" "$root/site"
  cp -R "$sample/files/." "$root/site/"
  patch --no-backup-if-mismatch -d "$root/site" -p1 <"$sample/edits.patch"
  # The archive of it, which the last step installs: what the site runs before the update.
  mkdir "$root/from"
  mv "$root/site" "$root/openpne-$old-site.0"
  tar -czf "$root/from/openpne-$old-site.0.tar.gz" -C "$root" "openpne-$old-site.0"
  mv "$root/openpne-$old-site.0" "$root/site"
  secret=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
  echo "APP_KEY=$secret" >"$root/site/.env"
  echo "$secret" | tee "$root/site/storage/logs/laravel.log" "$root/site/storage/app/private/upload" >"$root/site/database/database.sqlite"

  # The release the site moves to, as the guide's reader finds it: a tag, and an unpacked archive.
  git clone --quiet --bare "$repo" "$root/openpne.git"
  git -C "$root/openpne.git" tag "v$new" "$ref"
  mkdir "$root/openpne-$new"
  echo "sha=$ref" >"$root/openpne-$new/RELEASE"

  step "the guide's step 2: find the changes"
  listed=$(guide "$root" "2. Find the changes" "diff -rq")
  printf '%s\n' "$listed"
  while IFS= read -r file; do
    if [ -e "$root/openpne-$old/$file" ]; then
      want="Files openpne-$old/$file and $root/site/$file differ"
    else
      # A directory the release does not have is listed itself, not what is in it.
      while [ ! -e "$root/openpne-$old/$(dirname "$file")" ]; do file=$(dirname "$file"); done
      want="Only in $root/site/$(dirname "$file"): $(basename "$file")"
      want=${want/"/site/.:"/"/site:"}
    fi
    grep -qxF "$want" <<<"$listed" || die "the guide's comparison does not show $file, which the site changed"
  done < <(cd "$sample/files" && find . -type f | sed 's#^\./##'; sed -n 's#^+++ b/##p' "$sample/edits.patch")

  step "the guide's step 3: bring the changes onto the release"
  # Its last command looks for the site's keys and data in the package, and ends with 1 when it finds none.
  status=0
  guide "$root" "3. Bring the changes onto the release" "site-source.tar.gz -C" || status=$?
  [ "$status" = 1 ] || die "the guide's package of the source holds the site's keys or data, or was not made"
  ! tar -xzOf "$root/site-source.tar.gz" | grep -aF "$secret" >/dev/null || die "the guide's package of the source holds the site's keys or data"
  guide "$root" "3. Bring the changes onto the release" "git switch -c site vOLD"
  guide "$root/work" "3. Bring the changes onto the release" "The site's changes on OLD"
  ! git -C "$root/work" grep -l "$secret" HEAD || die "the guide's commands put the site's keys or data into the repository"
  if ! guide "$root/work" "3. Bring the changes onto the release" "git merge vNEW"; then
    die "$2 does not merge with the sample of a modified site ($(git -C "$root/work" diff --name-only --diff-filter=U | tr '\n' ' ')): tests/modified-site/README.md says what to do"
  fi
  if [ -f "$sample/adapt.patch" ]; then
    git -C "$root/work" apply --index "$sample/adapt.patch"
    git -C "$root/work" commit --quiet -m "What the release asks of the site's code"
  fi

  step "the guide's step 4: the frontend"
  guide "$root/work" "4. Look for what broke without a conflict" "npm run type-check" \
    || die "the frontend of a modified site no longer passes its type check: tests/modified-site/README.md says what to do"

  step "the guide's step 5: the site's own archive"
  guide "$root/work" "5. Build the site's own archive" "release-archive.sh build"
  built=$root/out/openpne-$new-site.1.tar.gz
  tar -xzOf "$built" "openpne-$new-site.1/public/build/manifest.json" | grep -F pages/site/links.tsx >/dev/null \
    || die "the archive's frontend does not have the site's own page"
  tar -xzOf "$built" --wildcards "openpne-$new-site.1/public/build/assets/*.js" | grep -F '/our-links' >/dev/null \
    || die "the archive's frontend does not have the site's link in the menu"

  step "the guide's step 6: put it in place"
  ARCHIVE_SITE_PROBE=tests/site-probe.php "$here/release-archive.sh" update "$root/from" "$old-site.0" "$root/out" "$new-site.1" \
    || die "a modified site does not come through the update: tests/modified-site/README.md says what to do"
}

case "${1:-}" in
  base) cat "$sample/BASE" ;;
  rehearse) [ $# = 3 ] || die "usage: modified-site.sh rehearse <dir> <ref>"; rehearse "$2" "$3" ;;
  *) die "usage: modified-site.sh base | rehearse <dir> <ref>" ;;
esac
