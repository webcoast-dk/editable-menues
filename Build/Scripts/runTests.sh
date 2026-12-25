#!/usr/bin/env bash

# Runs the functional tests in a Docker container, locally and in GitHub Actions.

set -euo pipefail

usage() {
    cat <<EOF
Usage: Build/Scripts/runTests.sh [-t <12|13|14>] [-p <8.2|8.3|8.4|8.5|8.6>] [-- <PHPUnit options>]

  -t  TYPO3 version (default: 13)
  -p  PHP version (default: 8.4)
  -h  Show this help

Example: Build/Scripts/runTests.sh -t 14 -p 8.5 -- --filter workspace
EOF
}

TYPO3_VERSION=13
PHP_VERSION=8.4

while getopts ':t:p:h' option; do
    case "$option" in
        t) TYPO3_VERSION=$OPTARG ;;
        p) PHP_VERSION=$OPTARG ;;
        h) usage; exit 0 ;;
        *) usage >&2; exit 1 ;;
    esac
done
shift $((OPTIND - 1))

case "$TYPO3_VERSION" in
    12) TYPO3_CONSTRAINT='^12.4' ;;
    13) TYPO3_CONSTRAINT='^13.4' ;;
    14) TYPO3_CONSTRAINT='^14.0' ;;
    *) echo "Unsupported TYPO3 version: $TYPO3_VERSION" >&2; usage >&2; exit 1 ;;
esac

case "$PHP_VERSION" in
    8.2|8.3|8.4|8.5|8.6) ;;
    *) echo "Unsupported PHP version: $PHP_VERSION" >&2; usage >&2; exit 1 ;;
esac

if [[ "$TYPO3_VERSION" == 12 && "$PHP_VERSION" =~ ^8\.[56]$ ]]; then
    echo "TYPO3 12 supports PHP up to 8.4" >&2
    exit 1
fi

ROOT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
IMAGE="ghcr.io/typo3/core-testing-php${PHP_VERSION/./}:latest"
mkdir -p "$ROOT_DIR/.cache"

# Composer's security blocking is disabled, as the tests check for errors, not for outdated packages.
# Without this, TYPO3 12 could not be installed, as its last public releases have known advisories.
run() {
    docker run --rm --init \
        --user "$(id -u):$(id -g)" \
        --volume "$ROOT_DIR:$ROOT_DIR" \
        --workdir "$ROOT_DIR" \
        --env HOME="$ROOT_DIR/.cache" \
        --env COMPOSER_CACHE_DIR="$ROOT_DIR/.cache/composer" \
        --env COMPOSER_ROOT_VERSION=2.x-dev \
        --env COMPOSER_NO_SECURITY_BLOCKING=1 \
        --env typo3DatabaseDriver=pdo_sqlite \
        "$IMAGE" "$@"
}

echo "Testing with TYPO3 $TYPO3_CONSTRAINT and PHP $PHP_VERSION"

# Start from scratch, as the dependencies differ between the versions
rm -rf "$ROOT_DIR/.Build" "$ROOT_DIR/composer.lock"

run composer update --no-interaction --no-progress --with "typo3/cms-core:$TYPO3_CONSTRAINT"
run php -v
run composer show typo3/cms-core --format=json | grep -m1 -A1 '"versions"'
run php .Build/bin/phpunit -c Build/phpunit/FunctionalTests.xml "$@"
