<?php

declare(strict_types=1);

namespace Matecat\Core\Controllers\Routing;

use Controller\Routing\RouteCacheFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see RouteCacheFile}: each case works in its own temp directory, which stands for both the
 * installation root and the system temp directory.
 */
class RouteCacheFileTest extends TestCase
{
    private string $work;
    private string $root;
    private string $temp;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/route-cache-file-test-' . bin2hex(random_bytes(6));
        $this->root = $this->work . '/root';
        $this->temp = $this->work . '/tmp';
        mkdir($this->root, 0700, true);
        mkdir($this->temp, 0700);
    }

    protected function tearDown(): void
    {
        $this->remove($this->work);
    }

    #[Test]
    public function production_keys_the_file_on_the_build_number(): void
    {
        $path = RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp);

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20.php', $path);
    }

    #[Test]
    public function the_cache_directory_is_created_private(): void
    {
        RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp);

        $this->assertDirectoryExists($this->cacheDir());
        $this->assertSame(0700, fileperms($this->cacheDir()) & 0777);
    }

    #[Test]
    public function a_trailing_slash_on_the_temp_dir_gives_the_same_path(): void
    {
        $this->assertSame(
            RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp),
            RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp . '/')
        );
    }

    #[Test]
    public function two_roots_get_two_directories(): void
    {
        mkdir($this->work . '/other');

        $this->assertNotSame(
            dirname((string)RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp)),
            dirname((string)RouteCacheFile::path('production', 'v5.0.20', $this->work . '/other', $this->temp))
        );
    }

    #[Test]
    public function development_keys_the_file_on_the_build_number_and_the_newest_route_file(): void
    {
        $this->routeFile('router.php', 1_000);
        $this->routeFile('lib/Routes/api_v2_routes.php', 3_000);
        $this->routeFile('lib/Routes/app_routes.php', 2_000);

        $path = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-3000.php', $path);
    }

    #[Test]
    public function development_moves_the_key_when_a_plugin_route_file_changes(): void
    {
        $this->routeFile('lib/Routes/app_routes.php', 2_000);
        $before = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        $this->routeFile('plugins/aligner/lib/Features/Aligner.php', 4_000);

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-2000.php', $before);
        $this->assertSame(
            $this->cacheDir() . '/routes-v5.0.20-4000.php',
            RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp)
        );
    }

    #[Test]
    public function development_moves_the_key_when_a_plugin_manifest_changes(): void
    {
        $this->routeFile('plugins/aligner/lib/Features/Aligner.php', 2_000);
        $this->routeFile('plugins/aligner/manifest.php', 1_000);
        $before = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        $this->routeFile('plugins/aligner/manifest.php', 5_000);

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-2000.php', $before);
        $this->assertSame(
            $this->cacheDir() . '/routes-v5.0.20-5000.php',
            RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp)
        );
    }

    #[Test]
    public function development_moves_the_key_when_an_older_route_file_is_deleted(): void
    {
        $this->routeFile('lib/Routes/old_routes.php', 1_000);
        $this->routeFile('lib/Routes/app_routes.php', 3_000);
        $before = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        unlink($this->root . '/lib/Routes/old_routes.php');

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-3000.php', $before);
        $this->assertNotSame($before, RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function development_moves_the_key_when_a_plugin_is_added(): void
    {
        $this->routeFile('plugins/aligner/lib/Features/Aligner.php', 2_000);
        $before = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        mkdir($this->root . '/plugins/newplugin');

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-2000.php', $before);
        $this->assertNotSame($before, RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function development_with_no_route_file_keys_on_zero(): void
    {
        $path = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        $this->assertSame($this->cacheDir() . '/routes-v5.0.20-0.php', $path);
    }

    #[Test]
    public function any_other_environment_keeps_the_cache_off_and_creates_nothing(): void
    {
        $this->assertNull(RouteCacheFile::path('testing', 'v5.0.20', $this->root, $this->temp));
        $this->assertNull(RouteCacheFile::path('', 'v5.0.20', $this->root, $this->temp));
        $this->assertNull(RouteCacheFile::path(null, 'v5.0.20', $this->root, $this->temp));
        $this->assertDirectoryDoesNotExist($this->cacheDir());
    }

    #[Test]
    public function the_key_keeps_only_safe_file_name_characters(): void
    {
        $path = RouteCacheFile::path('production', "v5/../x y\0", $this->root, $this->temp);

        $this->assertSame($this->cacheDir() . '/routes-v5_.._x_y_.php', $path);
    }

    #[Test]
    public function a_directory_that_others_can_write_keeps_the_cache_off(): void
    {
        mkdir($this->cacheDir(), 0700);
        chmod($this->cacheDir(), 0702);

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function a_directory_that_the_group_can_write_keeps_the_cache_off(): void
    {
        mkdir($this->cacheDir(), 0700);
        chmod($this->cacheDir(), 0720);

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function a_readable_directory_that_only_the_owner_writes_is_accepted(): void
    {
        mkdir($this->cacheDir(), 0700);
        chmod($this->cacheDir(), 0755);

        $this->assertSame(
            $this->cacheDir() . '/routes-v5.0.20.php',
            RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp)
        );
    }

    #[Test]
    public function a_symlink_in_place_of_the_directory_keeps_the_cache_off(): void
    {
        mkdir($this->work . '/elsewhere', 0700);
        symlink($this->work . '/elsewhere', $this->cacheDir());

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function a_file_in_place_of_the_directory_keeps_the_cache_off(): void
    {
        touch($this->cacheDir());
        chmod($this->cacheDir(), 0600);

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp));
    }

    #[Test]
    public function a_temp_dir_that_does_not_exist_keeps_the_cache_off(): void
    {
        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->work . '/missing'));
    }

    /**
     * Each case runs in a new PHP process with its own OPcache settings: they are fixed at startup, so this
     * process cannot change them.
     *
     * @param list<string> $settings The -d options of the process; "-n" also drops the php.ini that loads OPcache
     */
    #[Test]
    #[DataProvider('opcacheSettings')]
    public function opcache_is_active_only_where_the_sapi_enables_it(string $sapi, array $settings, bool $expected): void
    {
        if (!extension_loaded('Zend OPcache')) {
            $this->markTestSkipped('this PHP has no OPcache extension to turn on and off');
        }

        $code = sprintf(
            'require %s; var_export(%s::opcacheIsActive(%s));',
            var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true),
            RouteCacheFile::class,
            var_export($sapi, true)
        );
        $command = array_merge([PHP_BINARY], $settings, ['-r', $code]);
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(var_export($expected, true), implode("\n", $output));
    }

    /**
     * @return array<string, array{string, list<string>, bool}>
     */
    public static function opcacheSettings(): array
    {
        $on = ['-d', 'opcache.enable=1'];

        return [
            'mod_php with opcache.enable' => ['apache2handler', [...$on, '-d', 'opcache.enable_cli=0'], true],
            'mod_php without opcache.enable' => ['apache2handler', ['-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=1'], false],
            'command line with opcache.enable_cli' => ['cli', [...$on, '-d', 'opcache.enable_cli=1'], true],
            'command line without opcache.enable_cli' => ['cli', [...$on, '-d', 'opcache.enable_cli=0'], false],
            'command line without opcache.enable' => ['cli', ['-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=1'], false],
            'no OPcache extension' => ['apache2handler', ['-n'], false],
        ];
    }

    /**
     * The cache directory RouteCacheFile derives from the root of this test.
     */
    private function cacheDir(): string
    {
        return $this->temp . '/matecat-route-cache-' . substr(md5($this->root), 0, 12);
    }

    /**
     * Writes a route source with the given time, and sets every directory under the root to time 100, so that
     * only the files decide the key until a test adds or deletes one.
     */
    private function routeFile(string $relative, int $mtime): void
    {
        $file = $this->root . '/' . $relative;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, '<?php');
        touch($file, $mtime);

        $directories = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($directories as $entry) {
            if ($entry->isDir()) {
                touch($entry->getPathname(), 100);
            }
        }
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        chmod($path, 0700);
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
