#!/usr/bin/env bash
#
# Fetch the pinned resvg release binary, which turns the graphs in alert emails from SVG into PNG
# (mail clients can't show SVG). Used by build-deb.sh and the Docker image, and for a manual
# install. The download is checked against the checksum pinned in this repo
# (deploy/resvg/SHA256SUMS). Without resvg, alert emails link to the graphs instead.
#
#   deploy/resvg/fetch-resvg.sh                        # -> deploy/resvg/vendor/resvg (amd64)
#   ARCH=arm64 OUT=/tmp/resvg deploy/resvg/fetch-resvg.sh
#
# Bumping the pin: update VERSION and SHA256SUMS together, from the release page.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REF="$(tr -d '[:space:]' < "$SCRIPT_DIR/VERSION")"
ARCH="${ARCH:-amd64}"
OUT="${OUT:-$SCRIPT_DIR/vendor/resvg}"
case "$ARCH" in
    amd64) ASSET=resvg-linux-x86_64.tar.gz ;;
    arm64) ASSET=resvg-linux-aarch64.tar.gz ;;
    *) echo "error: no resvg release for $ARCH" >&2; exit 1 ;;
esac

say() { printf '\033[36m==>\033[0m %s\n' "$*"; }

WANT="$(awk -v a="$ASSET" '$2 == a { print $1 }' "$SCRIPT_DIR/SHA256SUMS")"
[ -n "$WANT" ] || { echo "error: no pinned checksum for $ASSET" >&2; exit 1; }

WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
say "Downloading $ASSET ($REF)"
curl -fsSL --retry 3 -o "$WORK/$ASSET" "https://github.com/linebender/resvg/releases/download/$REF/$ASSET"

GOT="$(sha256sum "$WORK/$ASSET" | awk '{print $1}')"
if [ "$GOT" != "$WANT" ]; then
    echo "error: checksum mismatch for $ASSET: got $GOT, pinned $WANT" >&2
    exit 1
fi

tar -xzf "$WORK/$ASSET" -C "$WORK" resvg
mkdir -p "$(dirname "$OUT")"
install -m0755 "$WORK/resvg" "$OUT"
say "Fetched $OUT (sha256 ok)"
