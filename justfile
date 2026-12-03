# Release recipes. semantic-release runs locally, never in CI: the tag and the
# release commit are pushed over the developer's own SSH key.

default:
    @just --list

# Show the next version and its notes without tagging or pushing anything
release-dry: _preflight
    PATH="$({{just_executable()}} _node-bin):$PATH" npm run release-dry

# Tag, write CHANGELOG.md and push the release commit to main
[confirm("Tag and push a release of laravel-weclapp-api to main? [y/N]")]
release: _preflight
    PATH="$({{just_executable()}} _node-bin):$PATH" npm run release-local

_preflight:
    #!/bin/sh
    set -eu
    branch="$(git rev-parse --abbrev-ref HEAD)"
    # A remote named `main` makes the ref ambiguous: git reports `heads/main`,
    # semantic-release no longer sees the release branch and skips silently.
    if [ "$branch" = "heads/main" ]; then
        echo "The branch is detected as heads/main because a remote is named main." >&2
        echo "Rename it first: git remote rename main origin" >&2
        exit 1
    fi
    if [ "$branch" != "main" ]; then
        echo "Release from main, not $branch." >&2
        exit 1
    fi
    # @semantic-release/git commits CHANGELOG.md, package.json and package-lock.json as they are on disk.
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        echo "The working tree has uncommitted changes; commit or discard them first." >&2
        exit 1
    fi
    PATH="$({{just_executable()}} _node-bin):$PATH"
    # release.js calls semantic-release's API, so its own engines check never runs.
    if ! node -e 'const [a, b] = process.versions.node.split(".").map(Number); process.exit(a > 26 || (a === 26 && b >= 13) ? 0 : 1)'; then
        echo "Node 26.13 or newer is required, found $(node -v)." >&2
        exit 1
    fi
    # npm writes node_modules/.package-lock.json on every install; a newer lock means a stale install.
    [ node_modules/.package-lock.json -nt package-lock.json ] || npm ci

# package.json requires Node 26; the default node on PATH is usually older, so
# Herd's newest nvm-installed 26.x is put first when present. Without Herd (nvm,
# fnm, .nvmrc) the node on PATH is used, and the preflight checks its version.
_node-bin:
    #!/bin/sh
    dir="$(ls -d "$HOME/Library/Application Support/Herd/config/nvm/versions/node"/v26.* 2>/dev/null | sort -V | tail -1)"
    if [ -n "$dir" ]; then
        echo "$dir/bin"
    elif command -v node >/dev/null 2>&1; then
        dirname "$(command -v node)"
    else
        echo "No Node found: install Node 26.13 or newer (see .nvmrc)." >&2
        exit 1
    fi
