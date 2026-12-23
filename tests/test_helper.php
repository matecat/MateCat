<?php

putenv('phpunit=1');
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);

declare(ticks=10);
require('inc/functions.php');

define('PROJECT_ROOT', realpath(dirname(__FILE__) . '/../') . DIRECTORY_SEPARATOR);
define('TEST_DIR', realpath(dirname(__FILE__)));

set_include_path(get_include_path() . PATH_SEPARATOR . TEST_DIR);
require_once(PROJECT_ROOT . 'lib/Bootstrap.php');

if (getenv('USE_LOCAL_DEVELOPMENT_ENV')) {
    Bootstrap::start();
} elseif (getenv('CI_ENV')) {
    Bootstrap::start(new SplFileInfo(TEST_DIR . '/inc/config.travis.ini'), new SplFileInfo(TEST_DIR . '/inc/task_manager_config.ini'));
} elseif (getenv('MATECAT_TEST_CONTAINER') || file_exists('/.dockerenv')) {
    // Inside Docker, amq, redis and proxysql are host names on the Docker network
    Bootstrap::start(new SplFileInfo(TEST_DIR . '/inc/config.container.ini'), new SplFileInfo(TEST_DIR . '/inc/task_manager_config.ini'));
} else {
    Bootstrap::start(new SplFileInfo(TEST_DIR . '/inc/config.local.ini'), new SplFileInfo(TEST_DIR . '/inc/task_manager_config.ini'));
}

// Worktree autoloader prepend: ensures worktree lib/ shadows the symlinked vendor PSR-4 root.
// vendor/ is a symlink to the original checkout; its autoload_psr4.php resolves '' => original lib/.
// Prepending here guarantees classes modified in this worktree are loaded from THIS lib/.
spl_autoload_register(static function (string $class): void {
    $file = PROJECT_ROOT . 'lib/' . str_replace('\\', DIRECTORY_SEPARATOR, $class) . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
}, prepend: true);

global $router;
try {
    $router = mockJaguaFramework();
    disableAmqWorkerClientHelper();
    setupSignalHandler();
} catch (Throwable $ignore) {
}