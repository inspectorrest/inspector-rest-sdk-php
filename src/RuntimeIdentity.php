<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Adds the three labels that answer "which machine, which package / commit sent this":
 * `server_host`, `app_package`, `app_commit`.
 *
 * `app_package` and `app_commit` describe the package of the code that created the `Inspector`.
 * The calling file is found in the backtrace (the SDK's own files are skipped); from there the
 * nearest `composer.json` wins (also inside `vendor`). The commit is the repository's `HEAD`
 * (found in parent directories too, worktrees included), else the commit Composer locked for the
 * package, else `GIT_COMMIT` / `COMMIT_SHA` / `SOURCE_VERSION`.
 *
 * The result is cached per calling file, in APCu when it is available so PHP-FPM workers do not
 * read the files again on every request. It is resolved when the first batch is built, after
 * the response has gone out, never while the application handles a request.
 */
final class RuntimeIdentity
{
    private const CACHE_TTL = 300;

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /**
     * @param array<int, array<string, mixed>>|null $trace `debug_backtrace()` output
     * @return array<string, string>
     */
    public static function get(?array $trace = null): array
    {
        $callerFile = self::findCallerFile($trace ?? []) ?? ($_SERVER['SCRIPT_FILENAME'] ?? null);
        $key = is_string($callerFile) ? $callerFile : '';

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $apcuKey = 'inspector_rest:identity:' . sha1($key);
        if (ApcuStore::available()) {
            $cached = apcu_fetch($apcuKey, $hit);
            if ($hit && is_array($cached)) {
                return self::$cache[$key] = $cached;
            }
        }

        $identity = self::compute($key !== '' ? $key : null);
        if (ApcuStore::available()) {
            apcu_store($apcuKey, $identity, self::CACHE_TTL);
        }

        return self::$cache[$key] = $identity;
    }

    /**
     * @param array<int, array<string, mixed>> $trace
     */
    public static function findCallerFile(array $trace): ?string
    {
        $ownDir = realpath(__DIR__) ?: __DIR__;

        foreach ($trace as $frame) {
            $file = $frame['file'] ?? null;
            if (!is_string($file)) {
                continue;
            }
            $real = realpath($file) ?: $file;
            if (str_starts_with($real, $ownDir . DIRECTORY_SEPARATOR)) {
                continue;
            }

            return $real;
        }

        return null;
    }

    public static function findPackageRoot(string $startDir): ?string
    {
        $dir = realpath($startDir) ?: $startDir;

        while (true) {
            if (is_file($dir . '/composer.json')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    public static function readPackageName(string $root): ?string
    {
        $json = @file_get_contents($root . '/composer.json');
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) && isset($data['name']) && is_string($data['name']) ? $data['name'] : null;
    }

    /** The git directory of the repository that contains `$startDir` (a `.git` directory, or the target of a `.git` file). */
    public static function findGitDir(string $startDir): ?string
    {
        $dir = realpath($startDir) ?: $startDir;

        while (true) {
            $git = $dir . '/.git';
            if (is_dir($git)) {
                return $git;
            }
            if (is_file($git)) {
                $content = @file_get_contents($git);
                if (is_string($content) && preg_match('/^gitdir:\s*(.+)$/m', $content, $m) === 1) {
                    $target = trim($m[1]);
                    $path = str_starts_with($target, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $target) === 1 ? $target : $dir . '/' . $target;
                    if (is_dir($path)) {
                        return realpath($path) ?: $path;
                    }
                }
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
    }

    /** Full SHA of `HEAD` of the repository containing `$dir` (detached SHA, loose ref or packed-refs). */
    public static function readGitCommit(string $dir): ?string
    {
        $gitDir = self::findGitDir($dir);
        if ($gitDir === null) {
            return null;
        }

        $head = @file_get_contents($gitDir . '/HEAD');
        if (!is_string($head)) {
            return null;
        }
        $head = trim($head);
        if (preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
            return $head;
        }
        if (!str_starts_with($head, 'ref:')) {
            return null;
        }
        $ref = trim(substr($head, 4));

        // A linked worktree keeps its own HEAD but shares refs with the main repository.
        $dirs = [$gitDir];
        $common = @file_get_contents($gitDir . '/commondir');
        if (is_string($common) && trim($common) !== '') {
            $commonPath = trim($common);
            $dirs[] = realpath($gitDir . '/' . $commonPath) ?: $gitDir . '/' . $commonPath;
        }

        foreach ($dirs as $base) {
            $loose = @file_get_contents($base . '/' . $ref);
            if (is_string($loose) && preg_match('/^[0-9a-f]{40}$/', trim($loose)) === 1) {
                return trim($loose);
            }
        }
        foreach ($dirs as $base) {
            $packed = @file_get_contents($base . '/packed-refs');
            if (is_string($packed)) {
                foreach (explode("\n", $packed) as $line) {
                    if (preg_match('/^([0-9a-f]{40}) (.+)$/', trim($line), $m) === 1 && $m[2] === $ref) {
                        return $m[1];
                    }
                }
            }
        }

        return null;
    }

    /** The reference Composer locked (packages in `vendor` have no `.git`). */
    public static function readComposerCommit(?string $package): ?string
    {
        if ($package === null || !class_exists(\Composer\InstalledVersions::class)) {
            return null;
        }

        try {
            if (\Composer\InstalledVersions::isInstalled($package)) {
                $reference = \Composer\InstalledVersions::getReference($package);
            } else {
                $reference = \Composer\InstalledVersions::getRootPackage()['reference'] ?? null;
            }
        } catch (\Throwable) {
            return null;
        }

        return is_string($reference) && preg_match('/^[0-9a-f]{40}$/', $reference) === 1 ? $reference : null;
    }

    /** @return array<string, string> */
    private static function compute(?string $callerFile): array
    {
        $identity = [];

        $host = gethostname();
        if (is_string($host) && $host !== '') {
            $identity['server_host'] = $host;
        }

        $root = self::findPackageRoot($callerFile !== null ? dirname($callerFile) : (getcwd() ?: '.'));
        $package = $root !== null ? self::readPackageName($root) : null;
        if ($package !== null) {
            $identity['app_package'] = $package;
        }

        $commit = null;
        if ($root !== null) {
            $commit = self::readGitCommit($root) ?? self::readComposerCommit($package);
        }
        $commit ??= self::envCommit();

        if ($commit !== null && $commit !== '') {
            $identity['app_commit'] = substr($commit, 0, 12);
        }

        return $identity;
    }

    private static function envCommit(): ?string
    {
        foreach (['GIT_COMMIT', 'COMMIT_SHA', 'SOURCE_VERSION'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
