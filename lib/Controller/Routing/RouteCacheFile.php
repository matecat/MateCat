<?php

namespace Controller\Routing;

/**
 * Picks the file where Jagua keeps its route cache, or turns the cache off.
 *
 * Jagua never checks whether the routes changed: with a warm cache it skips the route files, so a route added
 * since the file was written answers 404 until the file name changes. The name therefore holds a key that
 * changes whenever the routes can change:
 *
 * - production: the build number, which every deploy sets from its version tag. A deploy writes a new file
 *   and costs nothing per request. Example: /tmp/matecat-route-cache-3f9a1c0e7b2d/routes-v5.0.20.php
 * - development: the build number and the last change time of the route files, so a pull or an edit of a
 *   route file writes a new file. It costs one stat per route file, about 10 microseconds per request.
 * - any other environment (testing): no cache.
 *
 * An installation that runs develop with ENV = production gets a new key only when version.ini changes:
 * after a pull that changes the routes, restart Apache or delete the cache directory.
 *
 * Jagua includes the cache file as PHP code, so it must sit in a directory only the app user can write. The
 * directory is created under the system temp directory with mode 0700; when it belongs to another user or
 * others can write it, the cache stays off.
 *
 * The cache pays off only with OPcache: the file of about 380 routes is 230 KB of PHP. Measured with mod_php on
 * the web-node packages, including it costs 4 microseconds from OPcache and about 2 milliseconds without, more
 * than registering the routes. router.php asks opcacheIsActive() first.
 */
final class RouteCacheFile
{
    /**
     * The files whose change moves the development key, relative to the root: every file that registers routes.
     */
    private const array ROUTE_SOURCES = [
        'router.php',
        'lib/Routes/*.php',
        'lib/Model/FeaturesBase/PluginsLoader.php',
        'lib/Plugins/Features/*.php',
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
     */
    public static function path(?string $env, string $buildNumber, string $root, string $tempDir): ?string
    {
        $key = match ($env) {
            'production' => $buildNumber,
            'development' => $buildNumber . '-' . self::lastRouteChange($root),
            default => null,
        };
        if ($key === null) {
            return null;
        }

        $dir = rtrim($tempDir, '/') . '/matecat-route-cache-' . substr(md5($root), 0, 12);
        if (!self::isPrivateDirectory($dir)) {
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
     * The last modification time of the route files under the root, 0 when none is found.
     */
    private static function lastRouteChange(string $root): int
    {
        $last = 0;
        foreach (self::ROUTE_SOURCES as $pattern) {
            foreach (glob($root . '/' . $pattern) ?: [] as $file) {
                $last = max($last, (int)filemtime($file));
            }
        }

        return $last;
    }

    /**
     * Whether the directory exists, or was just created, as a real directory that only this process user owns
     * and can write. A symlink, a directory of another user or one that others can write is refused.
     */
    private static function isPrivateDirectory(string $dir): bool
    {
        if (!function_exists('posix_geteuid')) {
            return false;
        }

        // Another process may create it between the two calls: the checks below then judge its directory
        if (!is_dir($dir)) {
            @mkdir($dir, 0700);
        }

        $stat = @lstat($dir);
        if ($stat === false) {
            return false;
        }

        $isDirectory = ($stat['mode'] & 0170000) === 0040000;
        $onlyOwnerWrites = ($stat['mode'] & 0022) === 0;

        return $isDirectory && $onlyOwnerWrites && $stat['uid'] === posix_geteuid();
    }
}
