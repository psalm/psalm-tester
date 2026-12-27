#!/bin/sh
# Copies the tracked files of a plugin repository and installs the given Psalm there, for oracle.php:
#   tests/oracle/prepare.sh SOURCE TARGET ROOT_VERSION PSALM_VERSION [SUITES]
# ROOT_VERSION is a version of the plugin that Psalm's own requirement on it accepts, such as 1.99.0.
# SUITES is another version of the repository, whose tests/psalm/ and prior implementation to take.
set -eu

# copy REPOSITORY TARGET [PATH]: a pipe would hide a failure of git
copy() {
    files=$(mktemp)
    git -C "$1" ls-files -z ${3+"$3"} > "$files"
    [ -s "$files" ] || { echo "No tracked files in $1${3+/$3}" >&2; exit 1; }
    rsync -a --from0 --files-from="$files" "$1/" "$2/"
    rm "$files"
}

mkdir -p "$2"
copy "$1" "$2"
[ -z "${5-}" ] || copy "$5" "$2" tests/psalm

cd "$2"
COMPOSER_ROOT_VERSION="$3" composer require --no-interaction --no-progress -W "vimeo/psalm:$4"

if [ -n "${5-}" ]; then
    composer config repositories.prior vcs https://github.com/alies-dev/psalm-tester
    COMPOSER_ROOT_VERSION="$3" composer require --no-interaction --no-progress --dev -W 'alies-dev/psalm-tester:dev-feat/tester-1.1-adoption as 1.0.0'
fi
