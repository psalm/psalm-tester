#!/bin/sh
# Copies the tracked files of a plugin repository and installs the given Psalm there, for oracle.php:
#   tests/oracle/prepare.sh SOURCE TARGET ROOT_VERSION PSALM_VERSION [SUITES]
# ROOT_VERSION is a version of the plugin that Psalm's own requirement on it accepts, such as 1.99.0.
# SUITES is another version of the repository, whose tests/psalm/ and prior implementation to take.
set -eu

mkdir -p "$2"
git -C "$1" ls-files -z | rsync -a --from0 --files-from=- "$1/" "$2/"
if [ -n "${5-}" ]; then
    git -C "$5" ls-files -z tests/psalm | rsync -a --from0 --files-from=- "$5/" "$2/"
fi

cd "$2"
COMPOSER_ROOT_VERSION="$3" composer require --no-interaction --no-progress -W "vimeo/psalm:$4"

if [ -n "${5-}" ]; then
    composer config repositories.prior vcs https://github.com/alies-dev/psalm-tester
    COMPOSER_ROOT_VERSION="$3" composer require --no-interaction --no-progress --dev -W 'alies-dev/psalm-tester:dev-feat/tester-1.1-adoption as 1.0.0'
fi
