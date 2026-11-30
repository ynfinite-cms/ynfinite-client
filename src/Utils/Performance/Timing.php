<?php

namespace App\Utils\Performance;

/**
 * Timing of one page request (performance program step 48, client side).
 *
 * Collects how long the steps of a page request take: the request to Ynfinite (with its network parts), decoding the
 * answer, the Twig render. With YN_TIMING=true the page answer carries them as a standard Server-Timing header
 * (visible in the browser's developer tools), together with the Ynfinite server's own steps (yn-server-*).
 * Off by default: the header shows internal step names and times to every visitor.
 */
final class Timing
{
    private static $start = null;
    private static $steps = [];
    private static $server = [];

    public static function enabled(): bool
    {
        $value = $_ENV['YN_TIMING'] ?? 'false';
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) === true;
    }

    public static function start(): void
    {
        self::$start = microtime(true);
        self::$steps = [];
        self::$server = [];
    }

    public static function add(string $name, float $ms): void
    {
        self::$steps[$name] = (self::$steps[$name] ?? 0) + $ms;
    }

    /** Runs $fn and adds its duration under $name */
    /** Milliseconds since start(): for steps that begin with the page view (boot) */
    public static function elapsed(): float
    {
        return self::$start === null ? 0.0 : (microtime(true) - self::$start) * 1000;
    }

    public static function measure(string $name, callable $fn)
    {
        $begin = microtime(true);
        try {
            return $fn();
        } finally {
            self::add($name, (microtime(true) - $begin) * 1000);
        }
    }

    /** The Server-Timing header of the Ynfinite server's answer: only its total and largest steps are passed on */
    public static function addServerTiming(?string $header): void
    {
        if (!$header) {
            return;
        }
        foreach (explode(',', $header) as $part) {
            $pieces = array_map('trim', explode(';', $part));
            $name = array_shift($pieces);
            foreach ($pieces as $piece) {
                if (strpos($piece, 'dur=') === 0) {
                    self::$server[$name] = (float) substr($piece, 4);
                }
            }
        }
    }

    public static function header(): string
    {
        $entries = [];
        if (self::$start !== null) {
            $entries[] = 'yn-total;dur=' . round((microtime(true) - self::$start) * 1000, 1);
        }
        foreach (self::$steps as $name => $ms) {
            $entries[] = 'yn-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . ';dur=' . round($ms, 1);
        }
        $server = self::$server;
        arsort($server);
        $kept = 0;
        foreach ($server as $name => $ms) {
            if ($kept++ >= 8) {
                break;
            }
            $entries[] = 'yn-server-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . ';dur=' . round($ms, 1);
        }
        return implode(', ', $entries);
    }
}
