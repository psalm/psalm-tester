# Continuous integration

```shell
vendor/bin/psalm-tester init-ci
```

This writes `.github/workflows/psalm-tester.yml`, unless it exists (`--force` overwrites it). It runs your suites in three jobs:

| Job | What it installs | When |
|---|---|---|
| `lowest` | The lowest PHP and the oldest packages that `composer.json` allows. It fails when you allow a version that your plugin does not work with | Pull requests, every night |
| `highest` | The newest releases, on the newest PHP that all installed packages allow | Pull requests, every night |
| `vimeo/psalm:7.x-dev` | The code of the next Psalm, and the newest releases of the rest. It fails before your users see the problem | Every night, so it blocks no pull request |

The jobs use `composer update`, so a `composer.lock` has no effect on them. ## Test more versions

Add an entry to a matrix:

```yaml
          # to `include` of the job psalm-tester: a version between the lowest and the highest
          - versions: Laravel 12
            php: '8.2'
            update: --with=laravel/framework:^12

          # to `package` of the job development: the next release of a library
          - 'laravel/framework:13.x-dev'
```

GitHub tells whoever changed the schedule last when a nightly run fails. In a public repository it stops the schedule after 60 days without activity.

## The workflow

For a package with `"php": "^8.2"` and its code in `src/`, the workflow is:

```yaml
name: Psalm tests

on:
  pull_request: null
  workflow_dispatch: null
  # Every night, since new versions of Psalm and of the libraries come without a commit here
  schedule:
    - cron: '19 3 * * *'
  # Run on push to the main branch as well:
  # push:
  #   branches:
  #     - main

permissions:
  contents: read

jobs:
  # Tests what Psalm reports for the files in tests/psalm/, with the oldest and with the newest versions
  psalm-tester:
    name: psalm-tester (${{ matrix.versions }})
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        include:
          # The oldest versions of PHP and of all packages that composer.json allows
          - versions: lowest
            php: '8.2'
            update: --prefer-lowest
          # The newest releases, on the newest PHP that all installed packages allow
          - versions: highest
            php: '8.6'
            update: ''
    steps:
      - uses: actions/checkout@v7

      - uses: shivammathur/setup-php@v2
        with:
          php-version: ${{ matrix.php }}
          coverage: none

      - name: Install dependencies
        run: composer update --no-interaction --no-progress --prefer-stable ${{ matrix.update }}

      # Psalm's scan cache pays only between runs that change nothing but fixtures, and saves little with many small suites.
      # The nightly runs fill it for pull requests too. Each run saves its own entry, since one of actions/cache never
      # changes:
      # - uses: actions/cache@v6
      #   with:
      #     path: ~/.cache/psalm-tester
      #     key: psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-${{ hashFiles('composer.json', 'src/**') }}-${{ github.run_id }}
      #     restore-keys: |
      #       psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-${{ hashFiles('composer.json', 'src/**') }}-
      #       psalm-tester-${{ runner.os }}-${{ matrix.php }}-${{ hashFiles('composer.lock') }}-

      # Under GitHub Actions it annotates the pull request with each mistake.
      #
      # Tips:
      #  - in a build of a release, analyse without a cache: --no-cache
      #  - when the job runs out of memory, run fewer processes at once: --jobs=2
      #  - Composer ends a run after 5 minutes: for a longer one, set the variable COMPOSER_PROCESS_TIMEOUT to 0
      - name: Run psalm-tester
        run: composer exec -- psalm-tester run

  # The same with code that is not released yet, to see what the next release breaks. It does not run for pull requests,
  # so it blocks none
  development:
    name: psalm-tester (${{ matrix.package }})
    if: github.event_name != 'pull_request'
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        # A package and its branch, as Packagist names it. Each one gets a job, so add those of your libraries
        package:
          - 'vimeo/psalm:7.x-dev'
    steps:
      - uses: actions/checkout@v7

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.6'
          coverage: none

      - name: Install dependencies
        run: composer update --no-interaction --no-progress --prefer-stable --with='${{ matrix.package }}'

      - name: Run psalm-tester
        run: composer exec -- psalm-tester run
```

## Other services

Under GitHub Actions `run` annotates the pull request. For other services, `--log-junit=FILE` writes a report that most of them can show.

## Plugins that Psalm requires

Psalm requires some plugins itself, such as `psalm/plugin-laravel ^4.22`. In a checkout of such a plugin, Composer does not know that the branch is version 4, and installs an old Psalm that did not require the plugin yet, or none. The variable `COMPOSER_ROOT_VERSION` tells it. `init-ci` sets it for these plugins, to `4.x-dev` for example. Change it when your branch becomes another major version.

## The lowest versions on PHP 8.4

On PHP 8.4 and later, the oldest dependencies of Psalm crash its worker processes. Test the lowest versions on PHP 8.2 or 8.3.
