#!/usr/bin/env bash
# The cases of the release scripts and of the dependency audit's report. Each release case starts
# from the same small origin, changes one thing, and has to be accepted, or refused for its own reason.
set -uo pipefail

scripts=$(cd "$(dirname "$0")/.." && pwd)
root=$(mktemp -d)
trap 'rm -rf "$root"' EXIT
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.com \
  GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.com GIT_TERMINAL_PROMPT=0
unset DIFFERS BODY ASSETS ALLOWED LIMIT
cases=0 failed=0

report() { # report <what went wrong>
  failed=$((failed + 1))
  printf 'FAIL %s\n     %s\n' "$name" "$1"
  printf '%s\n' "$out" | sed 's/^/     | /'
}

# accepts <name> <text the output has to carry> <command...>
accepts() {
  name=$1; local want=$2 status=0; shift 2; cases=$((cases + 1))
  out=$("$@" 2>&1) || status=$?
  if [ "$status" != 0 ]; then report "refused (exit $status)"
  elif ! grep -qF -- "$want" <<<"$out"; then report "accepted, without saying: $want"
  fi
}

# refuses <name> <reason the output has to give> <command...>
refuses() {
  name=$1; local want=$2 status=0; shift 2; cases=$((cases + 1))
  out=$("$@" 2>&1) || status=$?
  if [ "$status" = 0 ]; then report "accepted"
  elif ! grep -qF -- "$want" <<<"$out"; then report "refused, for another reason than: $want"
  fi
}

# prints <name> <the exact output> <command...>
prints() {
  name=$1; local want=$2 status=0; shift 2; cases=$((cases + 1))
  out=$("$@" 2>&1) || status=$?
  [ "$status" = 0 ] && [ "$out" = "$want" ] || report "exit $status, expected exactly: ${want:-nothing}"
}

commit() { # commit <path> <content> <message>: prints the new commit
  mkdir -p "$(dirname "$1")"
  printf '%s\n' "$2" > "$1"
  git add -A && git commit -qm "$3" && git rev-parse HEAD
}

# main: base, a migration, v4.0.0-alpha.1 and alpha.2 (on a branch with one copied fix), then a
# fix and later work. release/2027.01.01 is cut from main after that fix.
make_origin() {
  git init -q -b main "$root/seed" && cd "$root/seed" || exit 1
  commit app.txt one base > /dev/null
  commit .github/workflows/ci.yml ci workflow > /dev/null
  commit database/migrations/2026_01_01_000000_a.php a "migration" > /dev/null
  git tag v4.0.0-alpha.1
  commit other.txt later "later work" > /dev/null
  git switch -qc release/4.0.0-alpha.2
  git switch -q main
  shipped_fix=$(commit fix1.txt fix "a fix in alpha.2")
  git switch -q release/4.0.0-alpha.2
  git cherry-pick -x "$shipped_fix" > /dev/null
  git tag v4.0.0-alpha.2
  git switch -q main
  git branch -qD release/4.0.0-alpha.2
  commit more.txt more "more work" > /dev/null
  git switch -qc release/2027.01.01
  git switch -q main
  fix=$(commit fix2.txt fix "a fix after the branch")
  conflicting=$(commit app.txt two "a fix that changes a shared line")
  migrating=$(commit database/migrations/2026_02_01_000000_b.php b "a fix with a migration")
  git clone -q --bare "$root/seed" "$root/origin.git"
}

# A checkout of its own for the next case, on the release branch.
fresh() {
  cd "$root" && rm -rf work origin && cp -r origin.git origin && git clone -q origin work && cd work || exit 1
  git switch -q release/2027.01.01
}
push() { git push -q --force origin HEAD 2> /dev/null && git fetch -q origin; }
copy() { git cherry-pick -x "$1" > /dev/null 2>&1; }
validate() { "$scripts/release-validate.sh" "$@"; }
compat() { "$scripts/release-compat.sh" "$@"; }
check() { validate check 2027.01.01 "$(git rev-parse HEAD)"; }

make_origin

# --- release-versions.sh ---------------------------------------------------------------------------
. "$scripts/release-versions.sh"
prints "versions sort by what they are, not by their text" "4.0.1 4.0.0 4.0.0-rc.1 4.0.0-beta.2 4.0.0-alpha.10 4.0.0-alpha.9" \
  bash -c '. "$0"; printf "%s\n" 4.0.0-alpha.9 4.0.0 4.0.0-beta.2 4.0.1 4.0.0-alpha.10 4.0.0-rc.1 | by_version | paste -sd" "' "$scripts/release-versions.sh"
prints "a date is after every version before 2027, and another release of that day after the first" "2027.10.05 2027.09.30 2027.01.02 2027.01.01.10 2027.01.01.2 2027.01.01 4.0.0-alpha.5" \
  bash -c '. "$0"; printf "%s\n" 2027.01.01 4.0.0-alpha.5 2027.10.05 2027.01.01.10 2027.09.30 2027.01.01.2 2027.01.02 | by_version | paste -sd" "' "$scripts/release-versions.sh"
accepts "a version is newer than none" "" newer 4.0.0-alpha.1 ""
refuses "a version is not newer than itself" "" newer 4.0.0 4.0.0
refuses "a prerelease is not newer than its release" "" newer 4.0.0-rc.1 4.0.0

# --- release-compat.sh: last-release, baseline -----------------------------------------------------
fresh
prints "the last release" v4.0.0-alpha.2 compat last-release
prints "the last release but one tag" v4.0.0-alpha.1 compat last-release v4.0.0-alpha.2
git tag v4.0.0-alpha.10 && git tag nightly && git tag v5/not-a-release && git push -q origin --tags
prints "alpha.10 is after alpha.2, and only a version is a release tag" v4.0.0-alpha.10 compat last-release
fresh; git tag -d v4.0.0-alpha.2 > /dev/null
refuses "a checkout without all release tags" "the release tags here differ from origin's (here: 1, origin: 2)" compat last-release
fresh; git remote set-url origin "$root/nowhere"
refuses "an origin that does not answer" "This says nothing about what is being checked: run this again." compat last-release
fresh; git tag -l | xargs git push -q --delete origin; git tag -l | xargs git tag -d > /dev/null
prints "no release yet" "" compat last-release
fresh
prints "a release branch ahead of the last tag is the baseline" origin/release/2027.01.01 compat baseline main
prints "a change going onto a release branch is held to the last tag" v4.0.0-alpha.2 compat baseline release/2027.01.01
git push -q origin HEAD:refs/heads/release/2027.01.02-copy-fix HEAD:refs/heads/release/2026.12.31; git fetch -q
prints "somebody's branch and an old release branch are not the baseline" origin/release/2027.01.01 compat baseline main
git tag v2027.01.01 && git push -q origin v2027.01.01
prints "the tag, once the branch is released" v2027.01.01 compat baseline main
fresh; git update-ref -d refs/remotes/origin/release/2027.01.01
refuses "a checkout without all release branches" "the release branches here differ from origin's (here: 0, origin: 1)" compat baseline main

# --- release-older.sh: list ------------------------------------------------------------------------
older() { OLDER_LAST=2 "$scripts/release-older.sh" list; }
fresh
prints "both releases there are" $'4.0.0-alpha.2\n4.0.0-alpha.1' older
git tag v4.0.0-alpha.10; git tag v4.0.0-beta.1; git push -q origin v4.0.0-alpha.10 v4.0.0-beta.1
prints "the last ones and the first" $'4.0.0-beta.1\n4.0.0-alpha.10\n4.0.0-alpha.1' older
git tag v2027.01.01; git tag v2027.02.01; git tag v2027.03.01; git push -q origin v2027.01.01 v2027.02.01 v2027.03.01; git tag v2027.04.01; git push -q origin v2027.04.01
prints "the one that sites from OpenPNE 3 come through too" $'2027.04.01\n2027.03.01\n2027.01.01\n4.0.0-alpha.1' older
git push -q --delete origin v2027.01.01 v2027.02.01 v2027.03.01 v2027.04.01; git tag -d v2027.01.01 v2027.02.01 v2027.03.01 v2027.04.01 > /dev/null
git tag -d v4.0.0-alpha.10 > /dev/null
refuses "a checkout without every tag" "the release tags here differ from origin's" older
git push -q --delete origin v4.0.0-alpha.10 v4.0.0-beta.1; git tag -d v4.0.0-beta.1 > /dev/null

# --- doc-blocks.py --block -------------------------------------------------------------------------
printf '%s\n' '# Guide' '## Pack' '```bash' 'tar a' '```' 'or' '```bash' 'tar b \\' '  c' '```' > guide.txt
block() { python3 -I "$scripts/doc-blocks.py" --block guide.txt "$@"; }
prints "the one block with the text" $'tar b \\\\\nc' block Pack "tar b"
refuses "a text two blocks have" 'has 2 blocks under "Pack" with "tar"' block Pack tar
refuses "a heading the guide lost" 'has 0 blocks under "Unpack"' block Unpack tar
rm guide.txt

# --- release-compat.sh: migrations -----------------------------------------------------------------
migrations() { compat migrations v4.0.0-alpha.2 HEAD; }
a=database/migrations/2026_01_01_000000_a.php
fresh; commit database/migrations/2026_03_01_000000_c.php c new > /dev/null
accepts "a new migration after the shipped ones" "migrations: no unlisted change" migrations
fresh; commit database/migrations/2025_12_31_000000_c.php c new > /dev/null
refuses "a new migration that sorts before a shipped one" "sorts before $a" migrations
fresh; commit "$a" changed edit > /dev/null
refuses "an edit of a shipped migration" "v4.0.0-alpha.2 shipped this migration, and a site that has run it will not run it again" migrations
listed="$(git rev-parse "v4.0.0-alpha.2:$a") $(git rev-parse "HEAD:$a") $a"
mkdir -p "$root/listing/scripts" && cp "$scripts"/release-*.sh "$root/listing/scripts/" && printf '%s\n' "$listed" > "$root/listing/release-compat-allow"
accepts "an edit that is listed" "allowed by .github/release-compat-allow: $a" "$root/listing/scripts/release-compat.sh" migrations v4.0.0-alpha.2 HEAD
commit "$a" "changed again" edit > /dev/null
refuses "another edit of the listed migration" "will not run it again" "$root/listing/scripts/release-compat.sh" migrations v4.0.0-alpha.2 HEAD
fresh; git rm -q "$a" && git commit -qm gone
refuses "a shipped migration that is gone" "shipped this migration and it is gone (status D)" migrations
fresh; git mv "$a" database/migrations/2026_01_02_000000_a.php && git commit -qm renamed
refuses "a shipped migration under another name" "shipped this migration and it is gone (status D)" migrations
refuses "a baseline that is not here" "v9.9.9 is not a commit in this repository" compat migrations v9.9.9 HEAD

# --- release-validate.sh: check --------------------------------------------------------------------
fresh; copy "$fix"; push
prints "a branch with a copied fix" "release/2027.01.01 at $(git rev-parse HEAD): 1 copied fix(es) on top of main at $(git merge-base HEAD origin/main), updating from v4.0.0-alpha.2
sha=$(git rev-parse HEAD)
baseline=v4.0.0-alpha.2
baseline_sha=$(git rev-parse v4.0.0-alpha.2)" check
for version in v2027.01.01 4.0.0 4.0.0-alpha.7 2027.1.1 2027.13.01 2027.01.32 2027.01 2027.01.01.0 2027.01.01-beta.1 "2027.01.01 "; do
  refuses "\"$version\" is not a version to release" "is not a version like 2027.01.01" validate check "$version" "$(git rev-parse HEAD)"
done
git tag v2027.01.01 && git push -q origin v2027.01.01
refuses "a day there is not" "is not a day there is" validate check 2027.02.31 "$(git rev-parse HEAD)"
refuses "a version already released" "the tag v2027.01.01 already exists" check
git push -q --delete origin v2027.01.01; git tag -d v2027.01.01 > /dev/null
refuses "a version without a branch" "origin has no release/2027.01.02 branch" validate check 2027.01.02 "$(git rev-parse HEAD)"
refuses "a branch name for the commit" "\"release/2027.01.01\" is not a full commit id" validate check 2027.01.01 release/2027.01.01
refuses "a commit that is not here" "is not a commit in this repository" validate check 2027.01.01 "$(printf 'a%.0s' {1..40})"
refuses "a commit behind the branch" "the branch moved after the notes were written" validate check 2027.01.01 "$(git rev-parse HEAD^)"
git tag v2027.01.01.1 && git push -q origin v2027.01.01.1
refuses "a version older than the last release" "2027.01.01 is not newer than v2027.01.01.1" check

fresh; git switch -q main; commit .github/workflows/ci.yml changed "a workflow on main" > /dev/null; push; git switch -q release/2027.01.01
refuses "main's workflows changed after the cut" "differ under .github/workflows" check
fresh; commit extra.txt x "work of its own" > /dev/null; push
refuses "a commit that copies nothing" 'has to name exactly one "(cherry picked from commit <sha>)"' check
fresh; commit extra.txt x "copy of two

(cherry picked from commit $fix)
(cherry picked from commit $conflicting)" > /dev/null; push
refuses "a commit that names two originals" 'has to name exactly one' check
fresh; commit extra.txt x "copy

(cherry picked from commit $(printf 'b%.0s' {1..40}))" > /dev/null; push
refuses "a copy of a commit that is not here" "which is not a commit here" check
fresh; git switch -qc side; own=$(commit side.txt x "never on main"); git push -q origin side; git switch -q release/2027.01.01; copy "$own"; push
refuses "a copy of a commit that is not on main" "which is not on main" check
fresh; commit fix1.txt again "copy

(cherry picked from commit $shipped_fix)" > /dev/null; push
refuses "a copy of what the branch holds already" "which main had before the branch left it" check
fresh; git switch -qc side; copy "$fix"; git switch -q release/2027.01.01; git merge -q --no-ff -m merge side; push
refuses "a merge commit" "holds a merge commit" check
fresh; copy "$migrating"; push
refuses "a copy with a migration" "touches database/migrations" check
fresh; git cherry-pick -n "$migrating" > /dev/null; git rm -qrf --cached database/migrations/2026_02_01_000000_b.php; rm -f database/migrations/2026_02_01_000000_b.php
commit extra.txt x "the fix without its migration

(cherry picked from commit $migrating)" > /dev/null; push
refuses "a copy that left the migration out" "touches database/migrations" check

fresh; commit app.txt "two, by hand" "by hand

(cherry picked from commit $conflicting)" > /dev/null; push
refuses "an undeclared copy that differs" "the copies that differ from their original are [$(git rev-parse HEAD) ] but the release was started with []" check
DIFFERS=$(git rev-parse HEAD) accepts "a declared copy that differs" "1 copied fix(es)" check
DIFFERS="$(git rev-parse HEAD), $(git rev-parse HEAD^)" refuses "a copy declared that does not differ" "start it with the list the release notes give" check
DIFFERS=nothing refuses "a declared copy that is not a commit" "given as a differing copy, is not a commit here" check

fresh; git reset -q --hard v4.0.0-alpha.1; push
refuses "a branch that leaves main before the last release did" "a site on v4.0.0-alpha.2 would go back in time" check
fresh; git reset -q --hard "$(git merge-base v4.0.0-alpha.2 origin/main)"; push
refuses "a branch without a fix the last release carries" "v4.0.0-alpha.2 carries a fix (main's $shipped_fix) that release/2027.01.01 does not" check
copy "$shipped_fix"; push
accepts "the same with the fix copied" "1 copied fix(es)" check
git reset -q --hard v4.0.0-alpha.2; copy "$fix"; push
accepts "an urgent fix on top of the last release's tag" "2 copied fix(es)" check
fresh; git tag -l | xargs git push -q --delete origin; git tag -l | xargs git tag -d > /dev/null
accepts "the first release" "updating from nothing" check
fresh; git push -q origin HEAD:refs/heads/release/2027.01.01.1; git fetch -q
prints "a second release of the day is ahead of the first" origin/release/2027.01.01.1 compat baseline main
accepts "a second release of the day" "release/2027.01.01.1 at" validate check 2027.01.01.1 "$(git rev-parse HEAD)"
git push -q --delete origin release/2027.01.01.1

# --- release-validate.sh: archives, published ------------------------------------------------------
tag=v2027.01.01
assets=$root/assets
attach() { # the three files a draft of $tag is given, and the marker that pins them
  rm -rf "$assets" && mkdir "$assets"
  (cd "$assets" && echo tar > openpne-2027.01.01.tar.gz && echo zip > openpne-2027.01.01.zip && sha256sum openpne-* > SHA256SUMS)
  sums=$(sha256sum "$assets/SHA256SUMS" | cut -d' ' -f1)
}
marker() { # marker <sums> [<baseline> <its commit>]
  printf 'Notes.\n<!-- release: tag=%s commit=%s baseline=%s baseline_commit=%s sums=%s -->\n' "$tag" "$(git rev-parse HEAD)" "${2:-v4.0.0-alpha.2}" "${3:-$(git rev-parse v4.0.0-alpha.2)}" "$1"
}
archives() { validate archives "$tag" "$assets"; }
published() { ASSETS=$assets validate published "$tag"; }
fresh; git tag $tag; git push -q origin $tag

attach; BODY=$(marker "$sums"); export BODY
prints "the files the draft was given" attached archives
accepts "a published release that is what was checked" "archives: attached" published
echo changed > "$assets/openpne-2027.01.01.zip"
refuses "an archive replaced" "an archive attached to $tag is not the file its SHA256SUMS was written for" archives
(cd "$assets" && sha256sum openpne-* > SHA256SUMS)
refuses "an archive replaced together with its sum" "the SHA256SUMS attached to $tag is not the one its draft was given" archives
refuses "the same, right after publishing" "Delete the release and the tag, and draft it again." published
attach; echo x > "$assets/extra.txt"
refuses "a file added" "has [ SHA256SUMS extra.txt openpne-" archives
attach; rm "$assets/openpne-2027.01.01.zip"
refuses "a file missing" "was drafted with openpne-2027.01.01.tar.gz, openpne-2027.01.01.zip and SHA256SUMS" archives
attach; (cd "$assets" && sha256sum openpne-*.zip > SHA256SUMS); BODY=$(marker "$(sha256sum "$assets/SHA256SUMS" | cut -d' ' -f1)")
refuses "a SHA256SUMS that leaves an archive out" "lists [ openpne-2027.01.01.zip ], not the two archives" archives
BODY=$(marker none)
refuses "a file on a release drafted without archives" "was drafted without archives (sums=none)" archives
rm -rf "$assets"
prints "a release without archives" none archives
accepts "the same, published" "archives: none" published
BODY="Notes only."
refuses "a body without the line" "does not have the line its draft carries" published
BODY=$(marker none | sed "s/tag=$tag/tag=v2027.01.02/")
refuses "a release published under another tag" "drafted as v2027.01.02 and published as $tag" published
BODY=$(marker none | sed -E "s/ commit=[0-9a-f]+/ commit=$fix/")
refuses "a tag on another commit" "but the draft was checked as $fix" published
BODY=$(marker none v4.0.0-alpha.1 "$(git rev-parse v4.0.0-alpha.1)")
refuses "another release published in between" "but the highest other release is v4.0.0-alpha.2" published
BODY=$(marker none v4.0.0-alpha.2 "$fix")
refuses "the last release's tag on another commit" "but the highest other release is v4.0.0-alpha.2" published
BODY=$(marker none)
git tag -d $tag > /dev/null
refuses "a tag that is not in the checkout" "the tag $tag is not in this checkout: run this again." published
git tag -l | xargs git push -q --delete origin $tag; git tag -l | xargs git tag -d > /dev/null; git tag $tag; git push -q origin $tag
BODY=$(marker none v4.0.0-alpha.2 "$fix")
refuses "the last release's tag is gone" "was checked as an update from v4.0.0-alpha.2, which is not a tag here" published
BODY=$(marker none none none)
accepts "the first release, published" "updating from none" published
refuses "no directory of attached files" 'published needs $ASSETS' validate published "$tag"
unset BODY

# --- release-validate.sh: attached, with a gh that answers from here -------------------------------
mkdir "$root/bin"
cat > "$root/bin/gh" <<'GH'
#!/usr/bin/env bash
case "$2" in
  view) [ "$GH_ANSWERS" != nothing ] || exit 1; printf '%s' "$GH_ASSETS" ;;
  download) [ "$GH_ANSWERS" = all ] || exit 1; echo file > "$5/SHA256SUMS" ;;
esac
GH
chmod +x "$root/bin/gh"
attached() { rm -rf "$root/down"; PATH="$root/bin:$PATH" validate attached "$tag" "$root/down" && ls "$root/down"; }
GH_ANSWERS=all GH_ASSETS=SHA256SUMS prints "what is attached is downloaded" SHA256SUMS attached
GH_ANSWERS=all GH_ASSETS="" prints "nothing is attached" "" attached
mkdir "$root/full" && touch "$root/full/old"
GH_ANSWERS=all GH_ASSETS="" PATH="$root/bin:$PATH" refuses "files of an earlier download" "$root/full is not empty" validate attached "$tag" "$root/full"
GH_ANSWERS=nothing GH_ASSETS="" refuses "GitHub does not list the files" "could not list what is attached to $tag" attached
GH_ANSWERS=list GH_ASSETS=SHA256SUMS refuses "GitHub does not give the files" "could not download what is attached to $tag" attached

# --- docker-publish.sh: source --------------------------------------------------------------------
cat > "$root/bin/gh" <<'GH'
#!/usr/bin/env bash
case "$*" in
  *releases/latest*) printf '%s\n' "$GH_LATEST" ;;
  *releases/tags/*) printf '%s' "$GH_BODY" ;;
  *"release view"*) ;;
esac
GH
source_of() { PATH="$root/bin:$PATH" GH_REPO=o/r "$scripts/docker-publish.sh" source; }
fresh; git tag v2027.01.01
mkdir -p docker/image; touch docker/image/Dockerfile; git add docker; git commit -qm image; git tag v2027.01.04; git push -q origin v2027.01.01 v2027.01.04
export TAG="" GH_LATEST=v2027.01.04
GH_BODY="<!-- release: tag=v2027.01.04 commit=$(git rev-parse HEAD) baseline=v2027.01.01 baseline_commit=$(git rev-parse v2027.01.01) sums=none -->"
export GH_BODY
accepts "the weekly run takes the latest release" "version=2027.01.04" source_of
accepts "the image says which commit it is" "sha=$(git rev-parse HEAD)" source_of
TAG=v2027.01.04 accepts "an image for the release just published" "version=2027.01.04" source_of
TAG=v2027.01.01 accepts "a release from before there was an image" "is from before there was an image" source_of
GH_BODY="Notes only." refuses "a release that is not what its draft was checked as" "does not have the line its draft carries" source_of
TAG=v2027.02.01 refuses "a tag that is not in the checkout, for an image" "the tag v2027.02.01 is not in this checkout" source_of
git tag v2027.01.05; git push -q origin v2027.01.05
accepts "an image again, with a higher tag left from a release taken back" "version=2027.01.04" source_of
TAG=v2027.01.04 refuses "just published, and made before another release" "another release was published in between" source_of
TAG=v2027.01.04 GH_LATEST=v2027.01.05 accepts "the run of an earlier release, started again" "version=2027.01.04" source_of
git checkout -q v2027.01.05; git commit -q --allow-empty -m moved; git tag -f v2027.01.04 > /dev/null; git push -qf origin v2027.01.04
refuses "a tag that moved" "checked as another tag or commit" source_of
unset TAG GH_LATEST GH_BODY

# --- release-audit.sh, audit-report.sh -------------------------------------------------------------
cd "$root" || exit 1
none='{"advisories": [], "abandoned": [], "filter": []}'
one='{"advisories": {"acme/a": [{"advisoryId": "PKSA-aaaa-bbbb-cccc", "cve": "CVE-2026-1", "severity": "high", "title": "Bad `thing`\n@someone", "link": "https://github.com/acme/a/security/advisories/GHSA-1111-2222-3333", "sources": [{"remoteId": "GHSA-1111-2222-3333"}]}]}, "abandoned": [], "filter": []}'
malware='{"advisories": [], "abandoned": [], "filter": {"acme/evil": [{"listName": "malware", "constraint": "1.0", "id": "PKFE-aaaa", "url": "https://packagist.org/evil"}]}}'
npm_none='{"vulnerabilities": {}}'
npm_one='{"vulnerabilities": {"left": {"via": [{"title": "Slow", "severity": "low", "url": "https://github.com/advisories/GHSA-4444-5555-6666"}]}, "user": {"via": ["left"]}}}'
judge() { printf '%s' "$1" > c.json; printf '%s' "$2" > n.json; "$scripts/release-audit.sh" judge c.json n.json; }
accepts "nothing to audit" "No advisory against what the release ships." judge "$none" "$npm_none"
refuses "an advisory of Composer's" "not accepted for this release: acme/a CVE-2026-1 GHSA-1111-2222-3333 PKSA-aaaa-bbbb-cccc" judge "$one" "$npm_none"
refuses "a package on the malware list" "on Composer's list of packages to refuse: acme/evil PKFE-aaaa." judge "$malware" "$npm_none"
ALLOWED=PKFE-aaaa refuses "the same, named as accepted" "on Composer's list of packages to refuse" judge "$malware" "$npm_none"
refuses "an advisory of npm's" "not accepted for this release: left GHSA-4444-5555-6666" judge "$none" "$npm_one"
for id in PKSA-aaaa-bbbb-cccc GHSA-1111-2222-3333 CVE-2026-1; do
  ALLOWED=$id accepts "an advisory accepted as $id" "Every one of them was accepted" judge "$one" "$npm_none"
done
ALLOWED="GHSA-1111-2222-3333, GHSA-4444-5555-6666" accepts "two accepted" "Every one of them was accepted" judge "$one" "$npm_one"
ALLOWED=GHSA-1111-2222-3333 refuses "one of two accepted" "not accepted for this release: left" judge "$one" "$npm_one"
refuses "Composer's audit did not run" "composer audit did not return a report" judge "" "$npm_none"
refuses "npm's audit did not run" "npm audit did not return a report" judge "$none" '{"error": {}}'

issue() { printf '%s' "$1" > c.json; printf '%s' "$2" > n.json; "$scripts/audit-report.sh" c.json n.json https://example.com/run; }
fingerprint() { issue "$@" | head -n 1; }
differ() { local a b; a=$(fingerprint "$1" "$2"); b=$(fingerprint "$3" "$4"); echo "$a / $b"; [ -n "$a" ] && [ "$a" != "$b" ]; }
abandoned() { printf '{"advisories": [], "abandoned": {%s}, "filter": []}' "$1"; }
prints "a clean audit makes no issue" "" issue "$none" "$npm_none"
accepts "an advisory of Composer's in the issue" "- \`acme/a\` (high) \`Bad 'thing' @someone\`: PKSA-aaaa-bbbb-cccc, CVE-2026-1, https://github.com/acme/a/security/advisories/GHSA-1111-2222-3333" issue "$one" "$npm_none"
accepts "an advisory of npm's in the issue, without the packages it reaches" "## npm: advisories (1)" issue "$none" "$npm_one"
accepts "an abandoned package in the issue" "- \`acme/b\`, suggested replacement: none" issue "$(abandoned '"acme/b": null')" "$npm_none"
accepts "a suggested replacement is text, on one line" "- \`acme/b\`, suggested replacement: \`the fork by @someone ## done\`" issue "$(abandoned '"acme/b": "the fork by @someone\n## done"')" "$npm_none"
accepts "a package on the malware list in the issue" "- \`acme/evil\` 1.0 is on the malware list: PKFE-aaaa, https://packagist.org/evil" issue "$malware" "$npm_none"
accepts "a package on the malware list is a new finding" "" differ "$one" "$npm_none" "$(jq -sc '.[0] * {filter: .[1].filter}' <<<"$one$malware")" "$npm_none"
accepts "a second abandoned package is a new finding" "" differ "$(abandoned '"acme/b": null')" "$npm_none" "$(abandoned '"acme/b": null, "acme/c": "acme/d"')" "$npm_none"
accepts "an advisory of npm's is a new finding" "" differ "$one" "$npm_none" "$one" "$npm_one"
refuses "the same findings are not new" "" differ "$one" "$npm_one" "$one" "$npm_one"
refuses "a changed severity is not a new finding" "" differ "$one" "$npm_none" "${one/high/low}" "$npm_none"
refuses "Composer's report leaves a list out" "composer audit did not return a report" issue '{"advisories": []}' "$npm_none"
refuses "Composer's report is not one" "composer audit did not return a report: could not resolve host" issue "could not resolve host" "$npm_none"
refuses "npm's report is not one" "npm audit did not return a report" issue "$none" ""
many=$(jq -nc '{abandoned: [], filter: [], advisories: {"acme/a": [range(1000) | {advisoryId: "PKSA-\(.)", cve: null, severity: null, title: "A title of the usual length for one of these", link: "https://example.com/\(.)"}]}}')
accepts "a list too long for an issue says it is cut" "**Cut here: the list is longer than an issue can hold.**" issue "$many" "$npm_none"
accepts "and still counts every finding" "- composer findings: 1000" issue "$many" "$npm_one"
accepts "and the findings of the list that was cut off" "- npm findings: 1" issue "$many" "$npm_one"
fits() { local size; size=$(issue "$many" "$npm_none" | wc -m); echo "$size"; [ "$size" -le 65536 ]; }
accepts "and fits" "" fits

# --- audit-issue.sh, with a gh that says what it was asked to write --------------------------------
cat > "$root/bin/gh" <<'GH'
#!/usr/bin/env bash
[ "$1 $2" != "issue $GH_FAILS" ] || exit 1
case "$1 $2" in
  "issue list") printf '%s' "$GH_OPEN" ;;
  "issue view") jq -r "${@: -1}" "$GH_ISSUE" ;;
  *) echo "asked: gh $1 $2 $3" ;;
esac
GH
file() { PATH="$root/bin:$PATH" "$scripts/audit-issue.sh" "${1:-found.md}" https://example.com/run; }
export GH_FAILS="" GH_OPEN="" GH_ISSUE="$root/issue.json"
issue "$one" "$npm_none" > found.md; : > clean.md
accepts "findings and no issue" "asked: gh issue create" file
GH_OPEN=7
prints "clean again" "asked: gh issue close 7" file clean.md
jq -n --rawfile b found.md '{body: $b, comments: [{body: "I am on it"}]}' > issue.json
prints "reported already, and a person wrote since" "Issue #7 already reports these findings." file
jq -n --rawfile b found.md '{body: $b, comments: [{body: "<!-- audit-fingerprint:0 -->\nother findings"}]}' > issue.json
prints "findings that differ from the last reported" "asked: gh issue comment 7" file
GH_FAILS=view refuses "GitHub does not show the issue" "" file
GH_FAILS=list refuses "GitHub does not list the issues" "" file clean.md
GH_OPEN=""
prints "clean, and no issue" "" file clean.md

printf '%s cases, %s failed\n' "$cases" "$failed"
[ "$failed" = 0 ]
