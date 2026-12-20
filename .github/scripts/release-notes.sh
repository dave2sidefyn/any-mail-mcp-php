#!/bin/sh
# Prints the CHANGELOG.md section of a version (1.2.0 or v1.2.0). Fails when the section is missing or empty,
# or when McpServer::VERSION is a different version.
set -eu
version="${1#v}"
code="$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" src/McpServer.php)"
if [ "$code" != "$version" ]; then
    echo "src/McpServer.php says version $code, the tag says $version" >&2
    exit 1
fi
notes="$(awk -v start="## [$version]" '
    index($0, start) == 1 { on = 1; next }
    on && (/^## / || /^\[[^]]+\]: /) { exit }
    on { print }' CHANGELOG.md)"
if [ -z "$(printf %s "$notes" | tr -d '[:space:]')" ]; then
    echo "CHANGELOG.md has no section \"## [$version]\"" >&2
    exit 1
fi
printf '%s\n' "$notes" | sed '/./,$!d'
