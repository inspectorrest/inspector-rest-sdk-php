<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal include / exclude rules for hosts and paths (`*` wildcard). */
final class UrlFilter
{
    /**
     * @param list<string> $includeHosts
     * @param list<string> $excludeHosts
     * @param list<string> $includePaths
     * @param list<string> $excludePaths
     */
    private function __construct(
        private readonly array $includeHosts,
        private readonly array $excludeHosts,
        private readonly array $includePaths,
        private readonly array $excludePaths,
    ) {
    }

    /** Null when no filter is configured (the hot path then skips URL parsing). */
    public static function fromConfig(Config $config): ?self
    {
        $compile = static fn (array $patterns): array => array_map([Bodies::class, 'patternToRegex'], $patterns);
        $filter = new self(
            $compile($config->includeHosts),
            $compile($config->excludeHosts),
            $compile($config->includePaths),
            $compile($config->excludePaths),
        );

        return count($config->includeHosts) + count($config->excludeHosts) + count($config->includePaths) + count($config->excludePaths) === 0 ? null : $filter;
    }

    public function test(string $url): bool
    {
        [$host, $path] = self::split($url);
        if ($this->includeHosts !== [] && !self::any($this->includeHosts, $host)) {
            return false;
        }
        if (self::any($this->excludeHosts, $host)) {
            return false;
        }
        if ($this->includePaths !== [] && !self::any($this->includePaths, $path)) {
            return false;
        }

        return !self::any($this->excludePaths, $path);
    }

    /** @return array{0: string, 1: string} [lower-case host without port, path without query] */
    public static function split(string $url): array
    {
        $scheme = strpos($url, '://');
        $start = $scheme === false ? 0 : $scheme + 3;
        $length = strlen($url);
        $end = $length;
        for ($i = $start; $i < $length; $i++) {
            $c = $url[$i];
            if ($c === '/' || $c === '?' || $c === '#') {
                $end = $i;
                break;
            }
        }
        $host = substr($url, $start, $end - $start);
        $at = strrpos($host, '@');
        if ($at !== false) {
            $host = substr($host, $at + 1);
        }
        $colon = strrpos($host, ':');
        if ($colon !== false && !str_ends_with($host, ']')) {
            $host = substr($host, 0, $colon);
        }

        $pathEnd = $length;
        for ($i = $end; $i < $length; $i++) {
            if ($url[$i] === '?' || $url[$i] === '#') {
                $pathEnd = $i;
                break;
            }
        }
        $path = substr($url, $end, $pathEnd - $end);

        return [strtolower($host), $path === '' ? '/' : $path];
    }

    /** @param list<string> $regexes */
    private static function any(array $regexes, string $subject): bool
    {
        foreach ($regexes as $regex) {
            if (preg_match($regex, $subject) === 1) {
                return true;
            }
        }

        return false;
    }
}
