<?php

declare(strict_types=1);

/*
 * A small test harness: test('name', fn () => ...) registers a test; the assertions throw
 * AssertionFailed. tests/run.php runs them all.
 */

use AllsWeb\NixiEpp\NixiEppException;

final class AssertionFailed extends Exception
{
}

final class SkipTest extends Exception
{
}

/** @var array<string, Closure> $GLOBALS['__tests'] */
$GLOBALS['__tests'] = [];

function test(string $name, Closure $fn): void
{
    if (isset($GLOBALS['__tests'][$name])) {
        throw new LogicException("duplicate test name: $name");
    }
    $GLOBALS['__tests'][$name] = $fn;
}

function export(mixed $v): string
{
    $s = var_export($v, true);
    return strlen($s) > 600 ? substr($s, 0, 600) . '...' : $s;
}

function eq(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($what !== '' ? "$what: " : '') . 'expected ' . export($expected) . ', got ' . export($actual));
    }
}

function ok(bool $condition, string $what = 'condition'): void
{
    if (!$condition) {
        throw new AssertionFailed("not true: $what");
    }
}

function contains(string $needle, string $haystack, string $what = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new AssertionFailed(($what !== '' ? "$what: " : '') . export($needle) . ' not found in ' . export($haystack));
    }
}

function notContains(string $needle, string $haystack, string $what = ''): void
{
    if ($needle !== '' && str_contains($haystack, $needle)) {
        throw new AssertionFailed(($what !== '' ? "$what: " : '') . export($needle) . ' must not appear in ' . export($haystack));
    }
}

/** Runs $fn, expects a NixiEppException of $kind whose message contains $text; returns it. */
function throwsKind(callable $fn, string $kind, string $text = ''): NixiEppException
{
    try {
        $fn();
    } catch (NixiEppException $e) {
        if ($e->kind !== $kind) {
            throw new AssertionFailed("expected kind $kind, got {$e->kind}: " . $e->getMessage());
        }
        if ($text !== '' && stripos($e->getMessage(), $text) === false) {
            throw new AssertionFailed('message ' . export($e->getMessage()) . ' does not contain ' . export($text));
        }
        return $e;
    }
    throw new AssertionFailed("expected a NixiEppException of kind $kind, nothing was thrown");
}

/** @param class-string<Throwable> $class */
function throwsClass(callable $fn, string $class, string $text = ''): Throwable
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            throw new AssertionFailed("expected $class, got " . get_class($e) . ': ' . $e->getMessage());
        }
        if ($text !== '' && stripos($e->getMessage(), $text) === false) {
            throw new AssertionFailed('message ' . export($e->getMessage()) . ' does not contain ' . export($text));
        }
        return $e;
    }
    throw new AssertionFailed("expected $class, nothing was thrown");
}

function skip(string $why): never
{
    throw new SkipTest($why);
}
