<?php

declare(strict_types=1);

namespace Psalm\Tester\Suite;

/**
 * What the names of functions mean at a place of a file, by its namespace and its `use` statements.
 */
final class ImportedNames
{
    private string $namespace = '';

    /** @var array<string, string> the function of each alias, in lower case */
    private array $functions = [];

    /** @var array<string, string> the namespace or class of each alias, in lower case */
    private array $namespaces = [];

    /**
     * @param \PhpToken $name what follows `namespace`
     */
    public function enter(\PhpToken $name): void
    {
        $this->namespace = $name->is([\T_STRING, \T_NAME_QUALIFIED]) ? \strtolower($name->text) . '\\' : '';
        $this->functions = [];
        $this->namespaces = [];
    }

    /**
     * @param list<\PhpToken> $statement what follows `use`, up to the semicolon
     */
    public function import(array $statement): void
    {
        // of a closure
        if (($statement[0]->text ?? '(') === '(') {
            return;
        }

        $prefix = '';
        $name = '';
        $alias = null;
        $isFunction = $statement[0]->id === \T_FUNCTION;
        $isFunctionItem = false;

        foreach ([...$statement, null] as $token) {
            if ($token === null || $token->text === ',' || $token->text === '}') {
                $full = \strtolower(\ltrim($prefix . $name, '\\'));
                $last = (string) \strrchr('\\' . $full, '\\');
                $key = $alias ?? \substr($last, 1);

                if ($name !== '' && ($isFunction || $isFunctionItem)) {
                    $this->functions[$key] = $full;
                } elseif ($name !== '') {
                    $this->namespaces[$key] = $full;
                }

                [$name, $alias, $isFunctionItem] = ['', null, false];
            } elseif ($token->text === '{') {
                [$prefix, $name] = [$name . '\\', ''];
            } elseif ($token->id === \T_FUNCTION) {
                $isFunctionItem = true;
            } elseif ($token->id === \T_AS) {
                $alias = '';
            } elseif ($token->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                $alias === null ? $name = $token->text : $alias = \strtolower($token->text);
            }
        }
    }

    /**
     * The function that a call of this name calls first, in lower case and without the leading backslash.
     */
    public function resolve(\PhpToken $name): string
    {
        $text = \strtolower($name->text);

        if ($name->id === \T_NAME_FULLY_QUALIFIED) {
            return \substr($text, 1);
        }

        if ($name->id === \T_NAME_RELATIVE) {
            return $this->namespace . \substr($text, \strlen('namespace\\'));
        }

        if ($name->id === \T_NAME_QUALIFIED) {
            $length = \strcspn($text, '\\');
            $first = \substr($text, 0, $length);

            return ($this->namespaces[$first] ?? $this->namespace . $first) . \substr($text, $length);
        }

        return $this->functions[$text] ?? $this->namespace . $text;
    }
}
