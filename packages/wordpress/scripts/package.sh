#!/bin/sh
# Usage: scripts/package.sh [output.zip]
set -eu

root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
slug=rasmify-for-wordpress
out=${1:-$root/$slug.zip}
case $out in /*) ;; *) out=$PWD/$out ;; esac

stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT

mkdir "$stage/$slug"
cp -R "$root/src" "$root/$slug.php" "$root/uninstall.php" "$root/readme.txt" "$root/LICENSE" "$stage/$slug/"
rm -f "$out"
(cd "$stage" && zip -qrX "$out" "$slug")
unzip -tq "$out"
