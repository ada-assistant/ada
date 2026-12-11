#!/bin/sh
# Installs the `ada` CLI: downloads the static binary of this OS/architecture from a GitHub
# release, checks it against the release's SHA256SUMS and puts it in ~/.local/bin.
#
#   curl -fsSL https://github.com/ada-assistant/ada/releases/latest/download/install.sh | sh
#
# ADA_VERSION       version to install (default: the one this script was released with; "latest" is allowed)
# ADA_INSTALL_DIR   target directory (default: ~/.local/bin)
# ADA_DOWNLOAD_BASE override of the download URL, without the version part (tests, mirrors)
set -eu

DEFAULT_VERSION='0.0.0-dev'
REPOSITORY='ada-assistant/ada'

fail() {
    printf 'ada install: %s\n' "$*" >&2
    exit 1
}

warn() {
    printf 'ada install: warning: %s\n' "$*" >&2
}

have() {
    command -v "$1" >/dev/null 2>&1
}

version=${ADA_VERSION:-$DEFAULT_VERSION}
install_dir=${ADA_INSTALL_DIR:-"${HOME:?HOME is not set}/.local/bin"}

case "$(uname -s)" in
    Darwin) os=macos ;;
    Linux) os=linux ;;
    MINGW* | MSYS* | CYGWIN*) fail 'Windows is not supported; use WSL.' ;;
    *) fail "unsupported operating system: $(uname -s)" ;;
esac

case "$(uname -m)" in
    x86_64 | amd64) arch=x86_64 ;;
    arm64 | aarch64) arch=aarch64 ;;
    *) fail "unsupported architecture: $(uname -m)" ;;
esac

# a shell running under Rosetta reports x86_64 on an Apple silicon Mac
if [ "$os" = macos ] && [ "$arch" = x86_64 ] && [ "$(sysctl -n sysctl.proc_translated 2>/dev/null || echo 0)" = 1 ]; then
    arch=aarch64
fi

asset="ada-${os}-${arch}"

if [ -n "${ADA_DOWNLOAD_BASE:-}" ]; then
    base=${ADA_DOWNLOAD_BASE%/}
elif [ "$version" = latest ] || [ "$version" = "$DEFAULT_VERSION" ]; then
    base="https://github.com/${REPOSITORY}/releases/latest/download"
else
    base="https://github.com/${REPOSITORY}/releases/download/${version}"
fi

if have curl; then
    download() { curl -fsSL -o "$2" "$1"; }
elif have wget; then
    download() { wget -qO "$2" "$1"; }
else
    fail 'curl or wget is required.'
fi

if have sha256sum; then
    checksum() { sha256sum "$1" | awk '{print $1}'; }
elif have shasum; then
    checksum() { shasum -a 256 "$1" | awk '{print $1}'; }
else
    fail 'sha256sum or shasum is required.'
fi

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT INT TERM

printf 'Downloading %s (%s)...\n' "$asset" "$version"
download "$base/$asset" "$tmp/$asset" || fail "cannot download $base/$asset"
download "$base/SHA256SUMS" "$tmp/SHA256SUMS" || fail "cannot download $base/SHA256SUMS"

expected=$(awk -v f="$asset" '$2 == f { print $1 }' "$tmp/SHA256SUMS")
[ -n "$expected" ] || fail "$asset is not listed in SHA256SUMS."
actual=$(checksum "$tmp/$asset")
[ "$expected" = "$actual" ] || fail "checksum mismatch for $asset (expected $expected, got $actual); nothing was installed."

mkdir -p "$install_dir"
install -m 0755 "$tmp/$asset" "$install_dir/ada"
printf 'Installed %s\n' "$install_dir/ada"

case ":${PATH}:" in
    *":${install_dir}:"*) ;;
    *) warn "$install_dir is not in your PATH." ;;
esac

if [ "$os" = linux ] && ! have bwrap; then
    warn 'bubblewrap (bwrap) is not installed: the assistant will not be offered the shell tools until it is.'
fi
