#!/usr/bin/env bash
# Carries the release notes to the Release workflow without publishing them before the release
# (RELEASE.md): they can describe a security fix no release has yet, and in a public repository the
# inputs and the log of a run are public.
#
#   seal <notes file>   print the notes encrypted, as the workflow's `notes` input takes them
#   open <file>         write to <file> what was sealed ($NOTES), with the key ($NOTES_KEY)
#
# Anyone can seal; only the workflow can open. release-notes.pem is the public half of the key and
# the repository secret RELEASE_NOTES_KEY the private one. Nothing here may print the notes.
set -euo pipefail

cert="$(dirname "$0")/../release-notes.pem"

die() { printf '::error::%s\n' "$*" >&2; exit 1; }

usable() { # usable <notes file>
  grep -q '[^[:space:]]' "$1" || die "the release notes are empty"
  # The checks after publishing read the first such line of the body.
  ! grep -q '<!-- release:' "$1" \
    || die "the release notes hold a \"<!-- release: … -->\" line: the workflow writes that line, and the list of changes, itself"
}

seal() {
  # A pipe would be empty by the time it is encrypted.
  [ -f "$1" ] && [ -r "$1" ] || die "$1 is not a file that can be read"
  usable "$1"
  openssl cms -encrypt -binary -aes-256-gcm -in "$1" -outform DER -recip "$cert" -keyopt rsa_padding_mode:oaep | base64 | tr -d '\n'
  echo
}

unseal() {
  [ -n "${NOTES_KEY:-}" ] || die "the repository secret RELEASE_NOTES_KEY is not set, so the notes cannot be opened (RELEASE.md, \"The key of the notes\")"
  printf '%s' "${NOTES:-}" | base64 -d 2> /dev/null \
    | openssl cms -decrypt -binary -inform DER -inkey <(printf '%s\n' "$NOTES_KEY") -out "$1" 2> /dev/null \
    || die "the notes do not open: they are not the whole output of \"release-notes.sh seal\", they were sealed for another key (seal them again from an up-to-date main), or RELEASE_NOTES_KEY is not the key of .github/release-notes.pem"
  usable "$1"
}

case "${1:-}" in
  seal) [ $# = 2 ] || die "usage: release-notes.sh seal <notes file>"; seal "$2" ;;
  open) [ $# = 2 ] || die "usage: release-notes.sh open <file>"; unseal "$2" ;;
  *) die "usage: release-notes.sh seal <notes file> | open <file>" ;;
esac
