#!/bin/sh
# Exercises cli/install.sh against a fake release read from a directory through file:// (needs curl). Run it inside the
# container (or on the host) you want to check: `sh .github/scripts/test-install.sh`.
set -eu

root=$(cd "$(dirname "$0")/../.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

case "$(uname -s)" in Darwin) os=macos ;; *) os=linux ;; esac
case "$(uname -m)" in arm64 | aarch64) arch=aarch64 ;; *) arch=x86_64 ;; esac
asset="ada-${os}-${arch}"

release="$work/release"
mkdir -p "$release"
printf '#!/bin/sh\necho "ada 9.9.9"\n' > "$release/$asset"
sum() { if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi; }
(cd "$release" && sum "$asset" > SHA256SUMS)

run() {
    ADA_DOWNLOAD_BASE="file://$release" ADA_INSTALL_DIR="$work/bin" sh "$root/cli/install.sh"
}

run
[ "$("$work/bin/ada")" = "ada 9.9.9" ] || { echo 'installed binary does not run' >&2; exit 1; }

# a binary that does not match its checksum is refused, and nothing is installed over the old one
rm -rf "${work:?}/bin"
printf 'tampered\n' >> "$release/$asset"
if run; then echo 'a tampered binary was installed' >&2; exit 1; fi
[ ! -e "$work/bin/ada" ] || { echo 'a refused binary was left behind' >&2; exit 1; }

# a target missing from SHA256SUMS is refused
: > "$release/SHA256SUMS"
if run; then echo 'an unlisted binary was installed' >&2; exit 1; fi

echo 'install.sh: ok'
