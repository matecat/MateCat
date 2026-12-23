<?php

declare(strict_types=1);

namespace Matecat\Core\Controllers\Routing;

use Controller\Routing\RouteCacheFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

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
    public function development_keys_the_file_on_the_build_number_and_a_hash_of_the_route_files(): void
    {
        $this->routeFile('router.php', 1_000);
        $this->routeFile('lib/Routes/app_routes.php', 2_000);

        $path = RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);

        $this->assertMatchesRegularExpression('#^' . preg_quote($this->cacheDir(), '#') . '/routes-v5\.0\.20-[0-9a-f]{12}\.php$#', (string)$path);
        $this->assertSame($path, $this->developmentPath(), 'the same files give the same key');
    }

    #[Test]
    public function development_with_no_route_file_still_gives_a_key(): void
    {
        $this->assertMatchesRegularExpression('#/routes-v5\.0\.20-[0-9a-f]{12}\.php$#', (string)$this->developmentPath());
    }

    #[Test]
    public function development_keeps_the_key_when_a_file_that_is_not_a_route_source_changes(): void
    {
        $this->routeFile('lib/Routes/app_routes.php', 2_000);
        $before = $this->developmentPath();

        $this->routeFile('lib/Utils/Other.php', 9_000);
        $this->routeFile('lib/Routes/notes.txt', 9_000);

        $this->assertSame($before, $this->developmentPath());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function routeSources(): array
    {
        return [
            'router'            => ['router.php'],
            'core route file'   => ['lib/Routes/app_routes.php'],
            'plugins loader'    => ['lib/Model/FeaturesBase/PluginsLoader.php'],
            'internal feature'  => ['lib/Plugins/Features/ReviewExtended.php'],
            'plugin manifest'   => ['plugins/aligner/manifest.php'],
            'plugin route file' => ['plugins/aligner/lib/Features/Aligner.php'],
        ];
    }

    #[Test]
    #[DataProvider('routeSources')]
    public function development_moves_the_key_when_a_route_source_changes(string $source): void
    {
        $this->routeFile($source, 2_000);
        $before = $this->developmentPath();

        $this->routeFile($source, 4_000);

        $this->assertNotSame($before, $this->developmentPath());
    }

    #[Test]
    public function development_moves_the_key_when_a_file_goes_back_to_an_older_time(): void
    {
        $this->routeFile('lib/Routes/app_routes.php', 3_000);
        $this->routeFile('lib/Routes/api_v2_routes.php', 2_000);
        $before = $this->developmentPath();

        // Copied back with its old time: still older than app_routes.php, so the newest time does not change
        $this->routeFile('lib/Routes/api_v2_routes.php', 1_000);

        $this->assertNotSame($before, $this->developmentPath());
    }

    #[Test]
    public function development_moves_the_key_when_a_route_file_is_deleted(): void
    {
        $this->routeFile('lib/Routes/old_routes.php', 1_000);
        $this->routeFile('lib/Routes/app_routes.php', 3_000);
        $before = $this->developmentPath();

        unlink($this->root . '/lib/Routes/old_routes.php');

        $this->assertNotSame($before, $this->developmentPath());
    }

    #[Test]
    public function development_moves_the_key_when_a_plugin_is_added(): void
    {
        $this->routeFile('plugins/aligner/manifest.php', 2_000);
        $before = $this->developmentPath();

        $this->routeFile('plugins/newplugin/manifest.php', 1_000);

        $this->assertNotSame($before, $this->developmentPath());
    }

    #[Test]
    public function any_other_environment_keeps_the_cache_off_and_creates_nothing(): void
    {
        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('testing', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertNull(RouteCacheFile::path('', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertNull(RouteCacheFile::path(null, 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertDirectoryDoesNotExist($this->cacheDir());
        $this->assertSame([], $logger->lines);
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

        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertSame(
            [$this->refusedLine($this->cacheDir(), 'can be written by the group or by others')],
            $logger->lines
        );
    }

    #[Test]
    public function a_directory_that_the_group_can_write_keeps_the_cache_off(): void
    {
        mkdir($this->cacheDir(), 0700);
        chmod($this->cacheDir(), 0720);

        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertSame(
            [$this->refusedLine($this->cacheDir(), 'can be written by the group or by others')],
            $logger->lines
        );
    }

    #[Test]
    public function a_readable_directory_that_only_the_owner_writes_is_accepted(): void
    {
        mkdir($this->cacheDir(), 0700);
        chmod($this->cacheDir(), 0755);
        $logger = new RouteCacheFileTestLogger();

        $this->assertSame(
            $this->cacheDir() . '/routes-v5.0.20.php',
            RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger)
        );
        $this->assertSame([], $logger->lines);
    }

    #[Test]
    public function a_symlink_in_place_of_the_directory_keeps_the_cache_off(): void
    {
        mkdir($this->work . '/elsewhere', 0700);
        symlink($this->work . '/elsewhere', $this->cacheDir());

        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertSame(
            [$this->refusedLine($this->cacheDir(), 'is not a directory: a symlink or a file is in its place')],
            $logger->lines
        );
    }

    #[Test]
    public function a_file_in_place_of_the_directory_keeps_the_cache_off(): void
    {
        touch($this->cacheDir());
        chmod($this->cacheDir(), 0600);

        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertSame(
            [$this->refusedLine($this->cacheDir(), 'is not a directory: a symlink or a file is in its place')],
            $logger->lines
        );
    }

    #[Test]
    public function a_file_that_others_can_write_is_refused_as_not_a_directory(): void
    {
        touch($this->cacheDir());
        chmod($this->cacheDir(), 0622);
        $logger = new RouteCacheFileTestLogger();

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $this->temp, $logger));
        $this->assertSame(
            [$this->refusedLine($this->cacheDir(), 'is not a directory: a symlink or a file is in its place')],
            $logger->lines
        );
    }

    #[Test]
    public function a_temp_dir_that_does_not_exist_keeps_the_cache_off(): void
    {
        $logger = new RouteCacheFileTestLogger();
        $missing = $this->work . '/missing';

        $this->assertNull(RouteCacheFile::path('production', 'v5.0.20', $this->root, $missing, $logger));
        $this->assertSame(
            [$this->refusedLine($missing . '/' . basename($this->cacheDir()), 'cannot be created')],
            $logger->lines
        );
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
    /**
     * The warning path() logs when it refuses a cache directory, as the test logger keeps it.
     * Example: "warning: Route cache off: /tmp/x/matecat-route-cache-3f9a1c0e7b2d belongs to another user".
     */
    private function refusedLine(string $dir, string $reason): string
    {
        return 'warning: Route cache off: ' . $dir . ' ' . $reason;
    }

    private function cacheDir(): string
    {
        return $this->temp . '/matecat-route-cache-' . substr(md5($this->root), 0, 12);
    }

    /**
     * The development cache path for the root of this test.
     */
    private function developmentPath(): ?string
    {
        return RouteCacheFile::path('development', 'v5.0.20', $this->root, $this->temp);
    }

    /**
     * Writes a file under the root of this test with the given modification time.
     */
    private function routeFile(string $relative, int $mtime): void
    {
        $file = $this->root . '/' . $relative;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, '<?php');
        touch($file, $mtime);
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

/**
 * Keeps every line logged to it as "level: message", for the assertions.
 */
final class RouteCacheFileTestLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = $level . ': ' . $message;
    }
}
