#!/bin/sh
# Copies the tracked files of a plugin repository and installs the given Psalm there, for oracle.php:
#   tests/oracle/prepare.sh SOURCE TARGET ROOT_VERSION PSALM_VERSION
# PSALM_VERSION is a constraint, also `dev-master#COMMIT`.
# ROOT_VERSION is a version of the plugin that Psalm's own requirement on it accepts, such as 1.99.0.
set -eu

mkdir -p "$2"
git -C "$1" ls-files -z | rsync -a --from0 --files-from=- "$1/" "$2/"
cd "$2"
COMPOSER_ROOT_VERSION="$3" composer require --no-interaction --no-progress -W "vimeo/psalm:$4"
