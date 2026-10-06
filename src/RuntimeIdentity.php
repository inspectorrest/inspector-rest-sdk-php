<?php

declare(strict_types=1);

namespace Sqaft\InspectorSdk;

/**
 * Event'lere "hangi makine, hangi PAKET/commit'ten" sorusunu cevaplayan üç label'ı ekler:
 * `server_host`, `app_package`, `app_commit`.
 *
 * `app_package`/`app_commit`, `Inspector`'ı OLUŞTURAN KODUN bulunduğu paketi işaret eder.
 * Çağıran dosya backtrace'ten bulunur (SDK'nın kendi dosyaları atlanır); oradan yukarı
 * doğru en yakın `composer.json` kazanır (vendor içinde olsa bile).
 */
final class RuntimeIdentity
{
    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /**
     * @param array<int, array<string, mixed>>|null $trace `debug_backtrace()` çıktısı
     * @return array<string, string>
     */
    public static function get(?array $trace = null): array
    {
        $callerFile = self::findCallerFile($trace ?? []) ?? ($_SERVER['SCRIPT_FILENAME'] ?? null);
        $key = is_string($callerFile) ? $callerFile : '';

        return self::$cache[$key] ??= self::compute(is_string($callerFile) ? $callerFile : null);
    }

    /**
     * @param array<int, array<string, mixed>> $trace
     */
    public static function findCallerFile(array $trace): ?string
    {
        $ownRoot = dirname(__DIR__, 2);

        foreach ($trace as $frame) {
            $file = $frame['file'] ?? null;
            if (!is_string($file)) {
                continue;
            }
            $real = realpath($file) ?: $file;
            if ($real === $ownRoot || str_starts_with($real, $ownRoot . DIRECTORY_SEPARATOR)) {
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

    /** `.git/HEAD`'den (detached SHA, loose ref veya packed-refs) tam SHA'yı okur. */
    public static function readGitCommit(string $root): ?string
    {
        $head = @file_get_contents($root . '/.git/HEAD');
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
        $loose = @file_get_contents($root . '/.git/' . $ref);
        if (is_string($loose) && preg_match('/^[0-9a-f]{40}$/', trim($loose)) === 1) {
            return trim($loose);
        }

        $packed = @file_get_contents($root . '/.git/packed-refs');
        if (is_string($packed)) {
            foreach (explode("\n", $packed) as $line) {
                if (preg_match('/^([0-9a-f]{40}) (.+)$/', trim($line), $m) === 1 && $m[2] === $ref) {
                    return $m[1];
                }
            }
        }

        return null;
    }

    /** Composer'ın kilitlediği referans (vendor içinde `.git` olmayan paketler için). */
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

    private static function shortSha(?string $sha): ?string
    {
        return $sha === null || $sha === '' ? null : substr($sha, 0, 12);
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

        $short = self::shortSha($commit);
        if ($short !== null) {
            $identity['app_commit'] = $short;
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
