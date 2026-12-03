#!/usr/bin/env bash
# Usage: ./run-tests.sh   (PHPUnit unit suite)
set -u
cd "$(dirname "$0")"
PHPUNIT="${PHPUNIT:-../../../vendor/bin/phpunit}"
exec "$PHPUNIT" -c phpunit.xml --cache-result --cache-directory=.phpunit.cache
