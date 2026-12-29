<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Paeire\LaravelDeployWatch\VersionResolver;
use PHPUnit\Framework\TestCase;

class VersionResolverTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/deploy-watch-'.bin2hex(random_bytes(6));
        mkdir($this->path.'/.git/refs/heads', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->path));
    }

    public function test_the_configured_version_wins(): void
    {
        file_put_contents($this->path.'/REVISION', 'file');

        $this->assertSame('v3', $this->resolve('v3'));
    }

    public function test_it_reads_the_version_file(): void
    {
        file_put_contents($this->path.'/REVISION', "abc123\n");

        $this->assertSame('abc123', $this->resolve());
    }

    public function test_it_reads_a_git_branch(): void
    {
        file_put_contents($this->path.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->path.'/.git/refs/heads/main', str_repeat('a', 40)."\n");

        $this->assertSame(str_repeat('a', 40), $this->resolve());
    }

    public function test_it_reads_packed_references(): void
    {
        file_put_contents($this->path.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->path.'/.git/packed-refs', "# pack-refs\n".str_repeat('b', 40)." refs/heads/main\n");

        $this->assertSame(str_repeat('b', 40), $this->resolve());
    }

    public function test_it_returns_null_when_nothing_is_available(): void
    {
        $this->assertNull($this->resolve());
    }

    public function test_it_uses_the_name_of_the_release_directory(): void
    {
        $release = $this->path.'/releases/20261228120000';
        mkdir($release, 0777, true);
        symlink($release, $this->path.'/current');

        $this->assertSame('20261228120000', (new VersionResolver(null, null, $this->path.'/current'))->resolve());
    }

    public function test_a_git_reference_cannot_leave_the_repository(): void
    {
        file_put_contents($this->path.'/secret', str_repeat('c', 40));

        foreach (['../secret', 'refs/../../secret', $this->path.'/secret'] as $reference) {
            file_put_contents($this->path.'/.git/HEAD', "ref: {$reference}\n");
            $this->assertNull($this->resolve());
        }
    }

    public function test_only_commits_are_read_from_git(): void
    {
        file_put_contents($this->path.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->path.'/.git/refs/heads/main', "DB_PASSWORD=secret\n");

        $this->assertNull($this->resolve());
    }

    public function test_only_the_first_line_of_the_version_file_is_used(): void
    {
        file_put_contents($this->path.'/REVISION', "\n v1\t\e[31m \nDB_PASSWORD=secret\n");

        $this->assertSame('v1[31m', $this->resolve());
    }

    public function test_a_huge_version_file_does_not_use_up_the_memory(): void
    {
        $file = fopen($this->path.'/REVISION', 'w');
        ftruncate($file, 300 * 1024 * 1024);
        fseek($file, 0);
        fwrite($file, "v1\n");
        fclose($file);
        $before = memory_get_peak_usage();

        $this->assertSame('v1', $this->resolve());
        $this->assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    private function resolve(?string $version = null): ?string
    {
        return (new VersionResolver($version, $this->path.'/REVISION', $this->path))->resolve();
    }
}
