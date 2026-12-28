# Performance

## Speed

Fastest of several runs with Psalm 7.54.0 on a 16 core M4 that was also doing other work, so read them as proportions:

| Suites | Cold | Filling the cache | Warm |
|---|---|---|---|
| psalm-plugin-mockery: 1 suite, 8 fixtures | 1.7 s | 2.2 s | 0.8 s |
| psalm-plugin-phpunit: 13 suites, 483 fixtures | 2.9 s | 5.6 s | 2.7 s |
| psalm-plugin-laravel: 5 suites, 1,099 fixtures | 9.3 s | 12.5 s | 5.5 s |

- Every suite starts Psalm and boots the plugin once more. Add a fixture to an existing suite when its config fits.
- A run takes at least as long as its slowest suite. Large suites get worker threads, one more per 48 fixtures and at most 8.
- By default a run uses one job per core, but no more than one per GB of free memory. Lower `--jobs` if the machine swaps.
- While you work on one fixture, pass its path or `--filter`.

## Cache

psalm/tester keeps Psalm's scan cache between runs, one for each suite. The caches are in `$XDG_CACHE_HOME/psalm-tester` (`~/.cache/psalm-tester` by default), and one is only used again while these stay the same:

- the versions of Psalm and PHP, and the installed packages
- every file of the project, except `vendor/`, `.git`, `node_modules` and the PHP files in `fixtures/`
- the files outside of the project that `composer.json` loads or `psalm.xml` names as stubs

After a change, the first run is cold, the second one fills the cache and is slower, and later ones are warm. The first run leaves only a marker, not a filled scan cache.

A filled cache takes about 50 to 75 MB and 2,700 files for each suite, however small the suite is: most of it is what Psalm reads of `vendor/` and of PHP itself. Any edit in the project outside of `fixtures/` leaves the caches of all suites behind, and the second run after it fills new ones. A run that uses a cache removes the older ones of its suites once nothing has used them for 10 minutes, so edits in quick succession add up until then. Each git worktree has caches of its own. Those of a suite that nobody ran for 30 days go too, and you can delete the directory at any time.

Pass `--no-cache` when filling costs more than it saves:

- With many small suites. The 13 suites of psalm-plugin-phpunit take 2.9 s cold, 5.6 s to fill and 2.7 s warm, see [Speed](#speed).
- While you edit the plugin or `support/` before almost every run.
- In CI, unless the job restores the directory. It is cold there anyway, which is best for most plugins.

A suite also runs cold when psalm/tester cannot know what it depends on: a link that leads nowhere, a plugin file or an autoloader outside of the project, a `classmap` with a wildcard outside of it, more than 20,000 files or 256 MB outside of `vendor/`. `-v` says why. A suite whose `psalm.xml` sets `cacheDirectory` always runs cold, and so does every suite when neither `XDG_CACHE_HOME` nor `HOME` is set.

Psalm scans a changed fixture again, but not the others. If your plugin reads one fixture while Psalm scans another, or a file outside of the project, declare those files with `Psalm\Plugin\PluginFileReadsInterface`: Psalm then keys its caches on them. For anything else, such as an environment variable, pass `--no-cache`.
