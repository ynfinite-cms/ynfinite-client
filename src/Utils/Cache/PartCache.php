<?php

namespace App\Utils\Cache;

/**
 * Large parts of the Ynfinite answer that rarely change (performance program step 53): the template list, the global
 * data. The client keeps the last copy of each part with the hash the server gave it and tells the server which
 * hashes it has (request header ynfinite-parts). When a part is unchanged, the server sends {"$ynPart": "<hash>"}
 * instead of it, and the client puts its copy back before Twig renders: the templates see exactly the same data.
 *
 * Parts are named by their path in the answer: "templates", "data.templates", "data.global".
 * Files: tmp/static_pages/PARTS/<name>-<hash>.json, the newest hash per part in PARTS/index.json.
 */
final class PartCache
{
    public const REQUEST_HEADER = 'ynfinite-parts';
    public const MARKER = '$ynPart';
    public const SAME_AS = '$ynSameAs';
    private const KEEP_PER_PART = 3;

    private static function dir(): string
    {
        return getcwd() . StaticCache::BASIC_PATH . 'PARTS/';
    }

    private static function safe(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '_', $value);
    }

    private static function index(): array
    {
        $file = self::dir() . 'index.json';
        if (!file_exists($file)) {
            return [];
        }
        $index = json_decode((string) file_get_contents($file), true);
        return is_array($index) ? $index : [];
    }

    /** The request header value: the newest hash of every part this client keeps */
    public static function header(): string
    {
        $entries = [];
        foreach (self::index() as $name => $hashes) {
            if (is_array($hashes) && count($hashes) && file_exists(self::file($name, $hashes[0]))) {
                $entries[] = $name . '=' . $hashes[0];
            }
        }
        return implode(',', $entries);
    }

    private static function file(string $name, string $hash): string
    {
        return self::dir() . self::safe($name) . '-' . self::safe($hash) . '.json';
    }

    /** Parses the response header ynfinite-parts: name=hash,... (the full parts of this answer) */
    public static function parseHeader(?string $header): array
    {
        $result = [];
        foreach (explode(',', (string) $header) as $pair) {
            $pieces = explode('=', trim($pair), 2);
            if (count($pieces) === 2 && $pieces[0] !== '' && $pieces[1] !== '') {
                $result[$pieces[0]] = $pieces[1];
            }
        }
        return $result;
    }

    private static function &at(array &$body, string $name)
    {
        $node = &$body;
        foreach (explode('.', $name) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                $missing = null;
                return $missing;
            }
            $node = &$node[$key];
        }
        return $node;
    }

    /**
     * Puts the kept parts back where the answer has a reference, and keeps the full parts the answer announced.
     * Returns false when a referenced part is not here any more (the caller then asks again without parts).
     */
    public static function resolve(array &$body, ?string $responseHeader): bool
    {
        $full = self::parseHeader($responseHeader);
        // templates-once (Phase 10): the server sends the template list once (in data.templates) and marks the other
        // place; it is the same list, put back after the parts below
        $sameAs = isset($body['templates']) && is_array($body['templates']) && count($body['templates']) === 1
            && ($body['templates'][self::SAME_AS] ?? null) === 'data.templates';
        foreach (['templates', 'data.templates', 'data.global'] as $name) {
            $node = &self::at($body, $name);
            if (is_array($node) && count($node) === 1 && isset($node[self::MARKER])) {
                $file = self::file($name, (string) $node[self::MARKER]);
                if (!file_exists($file)) {
                    return false;
                }
                $node = json_decode((string) file_get_contents($file), true);
            } elseif ($node !== null && isset($full[$name])) {
                self::store($name, $full[$name], $node);
            }
            unset($node);
        }
        if ($sameAs) {
            if (!isset($body['data']) || !array_key_exists('templates', $body['data'])) {
                return false;
            }
            $body['templates'] = $body['data']['templates'];
        }
        return true;
    }

    private static function store(string $name, string $hash, $value): void
    {
        $dir = self::dir();
        if (!file_exists($dir)) {
            @mkdir($dir, 0777, true);
        }
        $file = self::file($name, $hash);
        if (!file_exists($file)) {
            // written to a temporary file first: a parallel request never reads half a part
            $temp = $file . '.' . getmypid() . '.tmp';
            if (@file_put_contents($temp, json_encode($value)) === false || !@rename($temp, $file)) {
                @unlink($temp);
                return;
            }
        }
        $index = self::index();
        $hashes = array_values(array_filter($index[$name] ?? [], function ($kept) use ($hash) {
            return $kept !== $hash;
        }));
        array_unshift($hashes, $hash);
        foreach (array_slice($hashes, self::KEEP_PER_PART) as $old) {
            @unlink(self::file($name, $old));
        }
        $index[$name] = array_slice($hashes, 0, self::KEEP_PER_PART);
        $temp = $dir . 'index.json.' . getmypid() . '.tmp';
        if (@file_put_contents($temp, json_encode($index)) !== false) {
            @rename($temp, $dir . 'index.json');
        }
    }
}
