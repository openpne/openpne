#!/usr/bin/env bash
# The container image of a release (docs/releasing.md, "The container image"):
#
#   source               print tag=, sha= and version= of what to publish: the release $TAG, just published, or the latest one
#                        when $TAG is empty, held to what its draft was checked as. tag= is empty for a release from before
#                        there was an image (needs gh)
#   build <dir>          build the tree in <dir> as openpne:tested, as version $VERSION of commit $SHA
#   push <repository> <archive>...   push what `docker save` wrote, one for each processor, as one image tagged $VERSION, and
#                        `latest` when that is the latest release (needs gh)
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)

die() { printf '::error::%s\n' "$*" >&2; exit 1; }

newest_of() { gh api "repos/$GH_REPO/releases/latest" --jq .tag_name || die "could not ask for the latest release: run this again"; }

source_of() {
  local newest tag sha body assets
  newest=$(newest_of)
  tag=${TAG:-$newest}
  sha=$(git rev-parse --verify --quiet "refs/tags/$tag^{commit}") || die "the tag $tag is not in this checkout: run this again"
  if ! git cat-file -e "$sha:docker/image/Dockerfile" 2>/dev/null; then
    echo "::notice::$tag is from before there was an image" >&2
    tag=
  else
    assets=$(mktemp -d)
    body=$(gh api "repos/$GH_REPO/releases/tags/$tag" --jq .body) || die "could not read the release $tag: run this again"
    "$here/release-validate.sh" attached "$tag" "$assets"
    if [ -n "${TAG:-}" ] && [ "$tag" = "$newest" ]; then
      BODY=$body ASSETS=$assets "$here/release-validate.sh" published "$tag"
    else
      # Out for a while: a higher tag may have come since, and a fault is not put right by deleting the release.
      BODY=$body "$here/release-validate.sh" archives "$tag" "$assets" >&2
      [[ "$body" == *"<!-- release: tag=$tag commit=$sha "* ]] || die "$tag is at $sha, and its release says it was checked as another tag or commit"
    fi
  fi
  printf 'tag=%s\nsha=%s\nversion=%s\n' "$tag" "$sha" "${tag#v}"
}

# The Dockerfile pins each image it starts from by digest, as it was when the release was made. For the two that the system in
# the image comes from, the tag beside it counts here, so that it has today's patches of PHP and Debian.
build() {
  local dir=$1 fresh
  fresh=$(mktemp)
  sed -E '/^FROM (dunglas\/frankenphp|debian):/s/@sha256:[0-9a-f]{64}//' "$dir/docker/image/Dockerfile" > "$fresh"
  cp "$dir/docker/image/Dockerfile.dockerignore" "$fresh.dockerignore"
  docker build --pull -f "$fresh" -t openpne:tested \
    --build-arg "VERSION=$VERSION" --build-arg "REVISION=$SHA" \
    --label "org.opencontainers.image.source=https://github.com/openpne/openpne" \
    --label "org.opencontainers.image.version=$VERSION" \
    --label "org.opencontainers.image.revision=$SHA" \
    --label "org.opencontainers.image.title=OpenPNE" \
    --label "org.opencontainers.image.licenses=Apache-2.0" "$dir"
}

push() {
  local repository=$1 archive digest newest parts=() tags=(-t "$1:$VERSION")
  shift
  digest=$(mktemp)
  for archive in "$@"; do
    # By digest alone: the tags are for the image of all processors, and come last.
    skopeo copy --retry-times 3 --digestfile "$digest" "docker-archive:$archive" "docker://$repository@@unknown-digest@@"
    parts+=("$repository@$(cat "$digest")")
  done
  # Asked only now: another release may have come out since this run began.
  newest=$(newest_of)
  [ "$newest" != "v$VERSION" ] || tags+=(-t "$repository:latest")
  docker buildx imagetools create "${tags[@]}" "${parts[@]}"
  docker buildx imagetools inspect "$repository:$VERSION"
}

case "${1:-}" in
  source) source_of ;;
  build) build "$2" ;;
  push) shift; push "$@" ;;
  *) die "usage: docker-publish.sh source | build <dir> | push <repository> <archive>..." ;;
esac
