<?php

namespace Controller\Routing;

use Psr\Log\LoggerInterface;

/**
 * Picks the file where Jagua keeps its route cache, or turns the cache off.
 *
 * Jagua never checks whether the routes changed: with a warm cache it skips the route files, so a route added
 * since the file was written answers 404 until the file name changes. The name therefore holds a key that
 * changes whenever the routes can change:
 *
 * - production: the build number, which every deploy sets from its version tag. A deploy writes a new file
 *   and costs nothing per request. Example: /tmp/matecat-route-cache-3f9a1c0e7b2d/routes-v5.0.20.php
 * - development: the build number and a hash of the path and change time of every route file and plugin
 *   manifest, so a pull, an edit, a deleted route file or a new plugin writes a new file, even when the
 *   changed file ends up older than another one. It costs a few globs and one stat per file: about 0.2 ms per
 *   request on a Mac, 1.8 ms in a bind-mounted container.
 *   Example: /tmp/matecat-route-cache-3f9a1c0e7b2d/routes-v5.0.20-9b1e04c2d7aa.php
 * - any other environment (testing): no cache.
 *
 * An installation that runs develop with ENV = production gets a new key only when version.ini changes:
 * after a pull that changes the routes, delete the cache directory. Restarting Apache is not enough, since the
 * file stays on disk under the same name. With opcache.validate_timestamps=0, OPcache keeps serving the deleted
 * file: restart Apache or reset OPcache after deleting the directory.
 *
 * Jagua includes the cache file as PHP code, so it must sit in a directory only the app user can write. The
 * directory is created under the system temp directory with mode 0700; when it belongs to another user or
 * others can write it, the cache stays off and path() logs a warning with the reason.
 *
 * The cache pays off only with OPcache: the file of about 380 routes is 230 KB of PHP. Measured with mod_php on
 * the web-node packages, including it costs 4 microseconds from OPcache and about 2 milliseconds without, more
 * than registering the routes. router.php asks opcacheIsActive() first.
 */
final class RouteCacheFile
{
    /**
     * The files whose change moves the development key, relative to the root: every file that registers routes,
     * and the plugin manifests, which pick the plugin classes. A file added or deleted changes the list itself.
     */
    private const array ROUTE_SOURCES = [
        'router.php',
        'lib/Routes/*.php',
        'lib/Model/FeaturesBase/PluginsLoader.php',
        'lib/Plugins/Features/*.php',
        'plugins/*/manifest.php',
        'plugins/*/lib/Features/*.php',
    ];

    /**
     * The absolute path of the route cache file, or null when the cache must stay off.
     *
     * Example: path('production', 'v5.0.20', '/var/www/matecat', '/tmp') returns
     * "/tmp/matecat-route-cache-<12 hex chars of the root>/routes-v5.0.20.php".
     *
     * @param ?string $env         AppConfig::$ENV: "production", "development" or "testing"; null before the
     *                             config is read, which keeps the cache off
     * @param string  $buildNumber AppConfig::$BUILD_NUMBER, e.g. "v5.0.20"
     * @param string  $root        AppConfig::$ROOT: two installations on one host get two directories
     * @param string  $tempDir     The directory that holds the cache directory, sys_get_temp_dir() in router.php
     * @param ?LoggerInterface $logger Gets a warning when the cache directory is refused, e.g.
     *                             "Route cache off: /tmp/matecat-route-cache-3f9a1c0e7b2d belongs to another user"
     */
    public static function path(
        ?string $env,
        string $buildNumber,
        string $root,
        string $tempDir,
        ?LoggerInterface $logger = null
    ): ?string {
        $key = match ($env) {
            'production' => $buildNumber,
            'development' => $buildNumber . '-' . self::routeSourcesHash($root),
            default => null,
        };
        if ($key === null) {
            return null;
        }

        $dir = rtrim($tempDir, '/') . '/matecat-route-cache-' . substr(md5($root), 0, 12);
        $problem = self::privateDirectoryProblem($dir);
        if ($problem !== null) {
            $logger?->warning('Route cache off: ' . $dir . ' ' . $problem);

            return null;
        }

        return $dir . '/routes-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $key) . '.php';
    }

    /**
     * Whether OPcache caches the scripts of this request, so that including the cache file is cheap.
     *
     * The command line follows opcache.enable_cli, every other SAPI opcache.enable. Example: with the default
     * settings, mod_php ("apache2handler") gives true and the command line gives false.
     *
     * @param string $sapi The SAPI that runs the request, PHP_SAPI unless a test passes another one
     */
    public static function opcacheIsActive(string $sapi = PHP_SAPI): bool
    {
        // Without the extension ini_get() returns false for both directives
        if (!filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return $sapi !== 'cli' || filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL);
    }

    /**
     * 12 hex characters of a hash of the path and modification time of each route source under the root.
     *
     * A hash of every pair, and not the newest time alone, so that a file whose time goes back still moves the
     * key. Example: a route file copied back with its old time (cp -p, rsync -t) stays older than the newest
     * file, yet its pair changes.
     */
    private static function routeSourcesHash(string $root): string
    {
        $sources = [];
        foreach (self::ROUTE_SOURCES as $pattern) {
            foreach (glob($root . '/' . $pattern) ?: [] as $file) {
                $sources[] = $file . ':' . filemtime($file);
            }
        }

        return substr(md5(implode("\n", $sources)), 0, 12);
    }

    /**
     * Why the directory cannot hold the cache, or null when it exists, or was just created, as a real directory
     * that only this process user owns and can write. A symlink, a directory of another user or one that others
     * can write is refused. Example: "can be written by the group or by others" for a directory with mode 0770.
     */
    private static function privateDirectoryProblem(string $dir): ?string
    {
        if (!function_exists('posix_geteuid')) {
            return 'cannot be checked: the posix extension is missing';
        }

        // Another process may create it between the two calls: the checks below then judge its directory
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }

        $stat = @lstat($dir);
        if ($stat === false) {
            return 'cannot be created';
        }

        if (($stat['mode'] & 0170000) !== 0040000) {
            return 'is not a directory: a symlink or a file is in its place';
        }

        if (($stat['mode'] & 0022) !== 0) {
            return 'can be written by the group or by others';
        }

        if ($stat['uid'] !== posix_geteuid()) {
            return 'belongs to another user';
        }

        return null;
    }
}
