<?php

declare(strict_types=1);

namespace Psalm\Tester\Version;

use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;

/**
 * Psalm requires its first-party plugins. In a checkout of one, Composer knows no version that satisfies this, and then
 * installs the newest Psalm that did not require the plugin yet, without a word. COMPOSER_ROOT_VERSION tells it one.
 */
final class RootVersion
{
    /**
     * @param string $constraint on the package, by Psalm
     * @param list<string> $aliases of the branches of the package, from its composer.json
     * @return ?string the branch version that satisfies the constraint, such as `4.x-dev`
     */
    public static function satisfying(string $constraint, array $aliases = []): ?string
    {
        $parser = new VersionParser();

        try {
            $parsed = $parser->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            return null;
        }

        $intervals = Intervals::get($parsed)['numeric'];
        $last = end($intervals);

        if ($last !== false && preg_match('/^(\d+)\.(\d+)\./', $last->getStart()->getVersion(), $match) === 1) {
            $aliases = [...$aliases, $match[1] . '.x-dev', $match[1] . '.' . $match[2] . '.x-dev'];
        }

        foreach ($aliases as $alias) {
            if (self::matches($parser, $parsed, $alias)) {
                return $alias;
            }
        }

        return null;
    }

    private static function matches(VersionParser $parser, ConstraintInterface $constraint, string $version): bool
    {
        try {
            return $constraint->matches($parser->parseConstraints($version));
        } catch (\UnexpectedValueException) {
            return false;
        }
    }
}
