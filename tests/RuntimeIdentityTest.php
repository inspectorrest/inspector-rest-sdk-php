<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\RuntimeIdentity;
use PHPUnit\Framework\TestCase;

final class RuntimeIdentityTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = (string) realpath(sys_get_temp_dir()) . '/inspector-sdk-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->tmp);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }

    private function write(string $file, string $content): void
    {
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);
    }

    public function testPackageAndCommitFromTheNearestComposerJsonAndGit(): void
    {
        $sha = str_repeat('ab', 20);
        $this->write($this->tmp . '/composer.json', '{"name":"acme/app"}');
        $this->write($this->tmp . '/.git/HEAD', "ref: refs/heads/main\n");
        $this->write($this->tmp . '/.git/refs/heads/main', $sha . "\n");
        mkdir($this->tmp . '/src');

        $this->assertSame($this->tmp, RuntimeIdentity::findPackageRoot($this->tmp . '/src'));
        $this->assertSame('acme/app', RuntimeIdentity::readPackageName($this->tmp));
        $this->assertSame($sha, RuntimeIdentity::readGitCommit($this->tmp));
    }

    public function testCallerFileSkipsTheSdkItself(): void
    {
        $caller = RuntimeIdentity::findCallerFile([
            ['file' => dirname(__DIR__) . '/src/Inspector.php'],
            ['file' => dirname(__DIR__) . '/src/Internal/Rec.php'],
            ['file' => $this->tmp . '/src/app.php'],
        ]);
        $this->write($this->tmp . '/src/app.php', '<?php');
        $this->assertSame($this->tmp . '/src/app.php', RuntimeIdentity::findCallerFile([['file' => $this->tmp . '/src/app.php']]));
        $this->assertNull(RuntimeIdentity::findCallerFile([['file' => dirname(__DIR__) . '/src/Inspector.php']]));
        $this->assertIsString($caller);
    }

    public function testDetachedHeadAndPackedRefs(): void
    {
        $sha = str_repeat('cd', 20);
        $this->write($this->tmp . '/a/.git/HEAD', $sha . "\n");
        $this->assertSame($sha, RuntimeIdentity::readGitCommit($this->tmp . '/a'));

        $packed = str_repeat('ef', 20);
        $this->write($this->tmp . '/b/.git/HEAD', "ref: refs/heads/main\n");
        $this->write($this->tmp . '/b/.git/packed-refs', "# pack-refs\n{$packed} refs/heads/main\n");
        $this->assertSame($packed, RuntimeIdentity::readGitCommit($this->tmp . '/b'));
    }

    public function testTheRepositoryIsFoundInParentDirectories(): void
    {
        $sha = str_repeat('12', 20);
        $this->write($this->tmp . '/.git/HEAD', $sha . "\n");
        $this->write($this->tmp . '/packages/lib/composer.json', '{"name":"acme/lib"}');

        $this->assertSame($sha, RuntimeIdentity::readGitCommit($this->tmp . '/packages/lib'));
    }

    public function testLinkedWorktreesReadHeadFromTheirOwnGitDirAndRefsFromTheCommonOne(): void
    {
        $sha = str_repeat('34', 20);
        $this->write($this->tmp . '/main/.git/refs/heads/feature', $sha . "\n");
        $this->write($this->tmp . '/main/.git/worktrees/wt/HEAD', "ref: refs/heads/feature\n");
        $this->write($this->tmp . '/main/.git/worktrees/wt/commondir', "../..\n");
        $this->write($this->tmp . '/wt/.git', 'gitdir: ' . $this->tmp . "/main/.git/worktrees/wt\n");
        $this->write($this->tmp . '/wt/composer.json', '{"name":"acme/wt"}');

        $this->assertSame($sha, RuntimeIdentity::readGitCommit($this->tmp . '/wt'));
    }

    public function testNoRepositoryNoCommit(): void
    {
        $this->write($this->tmp . '/x/composer.json', '{"name":"acme/x"}');

        // Only meaningful when no parent directory is a repository; the temp dir is not one.
        $this->assertNull(RuntimeIdentity::readGitCommit($this->tmp . '/x'));
    }
}
