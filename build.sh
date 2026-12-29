#!/bin/sh
# Makes one uploadable zip per dashlet in dist/. config.php (your API key) is left out.
set -e
cd "$(dirname "$0")"
rm -rf dist
mkdir dist
for d in cryptodash cloudstatus nagvismap; do
    zip -qr "dist/$d-dashlet.zip" "$d-dashlet" -x '*/config.php'
done
ls -l dist
