<?php


namespace Matecat\Core\Model\FeaturesBase;

use Matecat\Jagua\Router;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\CapturesNamedLogs;
use Model\FeaturesBase\BasicFeatureStruct;
use Model\FeaturesBase\FeatureCodes;
use Model\FeaturesBase\PluginsLoader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Plugins\Features\BaseFeature;
use Plugins\Features\ProjectCompletion;
use Plugins\Features\UnknownFeature;
use RuntimeException;
use Utils\Registry\AppConfig;

#[Group('unit')]
class PluginsLoaderTest extends AbstractTest
{
    use CapturesNamedLogs;

    private string $originalIncludePath;
    private string $originalAppConfigRoot;
    private ?PluginsLoader $originalInstance;

    /** @var array<int, string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalIncludePath = get_include_path();
        $this->originalAppConfigRoot = AppConfig::$ROOT;
        // The tests replace the singleton: later tests (RouteCacheTest) need the one the bootstrap loaded
        $instance = new \ReflectionProperty(PluginsLoader::class, '_INSTANCE');
        $this->originalInstance = $instance->isInitialized() ? $instance->getValue() : null;
    }

    protected function tearDown(): void
    {
        AppConfig::$ROOT = $this->originalAppConfigRoot;
        if ($this->originalInstance !== null) {
            (new \ReflectionProperty(PluginsLoader::class, '_INSTANCE'))->setValue(null, $this->originalInstance);
        }

        set_include_path($this->originalIncludePath);

        foreach ($this->tempDirs as $tempDir) {
            $this->deleteDirectory($tempDir);
        }

        parent::tearDown();
    }

    #[Test]
    public function getInstanceLoadsPluginManifestAndReturnsSingletonInstance(): void
    {
        $tmpRoot = sys_get_temp_dir() . '/plugins-loader-test-' . uniqid('', true);
        $this->tempDirs[] = $tmpRoot;

        $pluginDir = $tmpRoot . '/plugins/UnitPlugin';
        mkdir($pluginDir . '/lib', 0777, true);
        file_put_contents(
            $pluginDir . '/manifest.php',
            "<?php\nreturn [\n    'FEATURE_CODE' => 'unit_test_feature',\n    'PLUGIN_CLASS' => '\\\\Plugins\\\\Features\\\\ProjectCompletion',\n];\n"
        );

        AppConfig::$ROOT = $tmpRoot;

        $first = $this->invokeProtectedGetInstance();
        $second = $this->invokeProtectedGetInstance();

        self::assertSame($first, $second);
        self::assertContains(FeatureCodes::PROJECT_COMPLETION, PluginsLoader::getValidCodes());
    }

    #[Test]
    public function getValidCodesReturnsDefaultFeatureCodesOnFreshInstance(): void
    {
        $this->resetSingletonWithFreshInstance();

        $codes = PluginsLoader::getValidCodes();

        self::assertContains(FeatureCodes::PROJECT_COMPLETION, $codes);
        self::assertContains(FeatureCodes::TRANSLATION_VERSIONS, $codes);
        self::assertContains(FeatureCodes::SECOND_PASS_REVIEW, $codes);
        self::assertNotContains('review_extended', $codes);
    }

    #[Test]
    public function populateVarsStoresPluginPathsCodesAndClasses(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'custom_feature',
                'PLUGIN_CLASS' => ProjectCompletion::class,
            ],
            '/tmp/custom-plugin'
        );

        $instance = $this->invokeProtectedGetInstance();
        $reflection = new \ReflectionClass($instance);
        $pluginPaths = $reflection->getProperty('PLUGIN_PATHS');
        $pluginPaths->setAccessible(true);
        $pluginClasses = $reflection->getProperty('PLUGIN_CLASSES');
        $pluginClasses->setAccessible(true);

        /** @var array<string, string> $paths */
        $paths = $pluginPaths->getValue($instance);
        /** @var array<string, string> $classes */
        $classes = $pluginClasses->getValue($instance);

        self::assertArrayHasKey('custom_feature', $paths);
        self::assertSame('/tmp/custom-plugin/lib', $paths['custom_feature']);
        self::assertContains('custom_feature', PluginsLoader::getValidCodes());
        self::assertSame(ProjectCompletion::class, $classes['custom_feature']);
    }

    #[Test]
    public function getPluginClassReturnsConfiguredPluginClassWhenItExists(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'configured_feature',
                'PLUGIN_CLASS' => ProjectCompletion::class,
            ],
            '/tmp/configured-feature'
        );

        self::assertSame(ProjectCompletion::class, PluginsLoader::getPluginClass('configured_feature'));
    }

    #[Test]
    public function getPluginClassFallsBackToInternalPluginClassWhenNotConfigured(): void
    {
        $this->resetSingletonWithFreshInstance();

        self::assertSame('\\Plugins\\Features\\ProjectCompletion', PluginsLoader::getPluginClass(FeatureCodes::PROJECT_COMPLETION));
    }

    #[Test]
    public function getPluginClassReturnsUnknownFeatureWhenConfiguredClassDoesNotExist(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'broken_feature',
                'PLUGIN_CLASS' => '\\Plugins\\Features\\DefinitelyMissingClass',
            ],
            '/tmp/broken-feature'
        );

        self::assertSame(UnknownFeature::class, PluginsLoader::getPluginClass('broken_feature'));
    }

    #[Test]
    public function getPluginClassReturnsUnknownFeatureWhenInternalPluginClassDoesNotExist(): void
    {
        $this->resetSingletonWithFreshInstance();

        self::assertSame(UnknownFeature::class, PluginsLoader::getPluginClass('totally_unknown_feature_code'));
    }

    #[Test]
    public function getFeatureClassDecoratorReturnsDecoratorClassForInternalFeature(): void
    {
        $this->resetSingletonWithFreshInstance();

        $feature = new BasicFeatureStruct(['feature_code' => FeatureCodes::PROJECT_COMPLETION, 'options' => null]);

        $decorator = PluginsLoader::getFeatureClassDecorator($feature, 'CatDecorator');

        self::assertSame('\\Plugins\\Features\\ProjectCompletion\\Decorator\\CatDecorator', $decorator);
    }

    #[Test]
    public function getFeatureClassDecoratorReturnsDecoratorClassForConfiguredFeature(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'configured_decorator_feature',
                'PLUGIN_CLASS' => ProjectCompletion::class,
            ],
            '/tmp/configured-decorator'
        );

        $feature = new BasicFeatureStruct(['feature_code' => 'configured_decorator_feature', 'options' => null]);

        $decorator = PluginsLoader::getFeatureClassDecorator($feature, 'CatDecorator');

        self::assertSame('Plugins\\Features\\ProjectCompletion\\Decorator\\CatDecorator', $decorator);
    }

    #[Test]
    public function getFeatureClassDecoratorReturnsFalseWhenDecoratorDoesNotExist(): void
    {
        $this->resetSingletonWithFreshInstance();

        $feature = new BasicFeatureStruct(['feature_code' => FeatureCodes::PROJECT_COMPLETION, 'options' => null]);

        self::assertFalse(PluginsLoader::getFeatureClassDecorator($feature, 'MissingDecorator'));
    }

    #[Test]
    public function getPluginDirectoryNameReturnsDirectoryNameFromPluginPath(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'directory_feature',
                'PLUGIN_CLASS' => ProjectCompletion::class,
            ],
            '/tmp/MyPluginDirectory'
        );

        self::assertSame('MyPluginDirectory', PluginsLoader::getPluginDirectoryName('directory_feature'));
    }

    #[Test]
    public function setIncludePathAppendsConfiguredPluginLibDirectories(): void
    {
        $this->resetSingletonWithFreshInstance();

        PluginsLoader::populateVars(
            [
                'FEATURE_CODE' => 'include_path_feature',
                'PLUGIN_CLASS' => ProjectCompletion::class,
            ],
            '/tmp/include-path-plugin'
        );

        PluginsLoader::setIncludePath();
        $includePathParts = explode(PATH_SEPARATOR, get_include_path());

        self::assertContains('/tmp/include-path-plugin/lib', $includePathParts);
    }

    #[Test]
    public function loadRoutesRegistersEveryPluginWhateverTheRequestUri(): void
    {
        $this->resetSingletonWithFreshInstance();

        // A URI outside /plugins: the route cache needs the plugin routes on every request
        $_SERVER['REQUEST_URI'] = '/api/v2/ping';

        $prefixes = [];
        $router = $this->createStub(\Matecat\Jagua\Router::class);
        $router->method('with')->willReturnCallback(function (string $namespace, callable $routes) use (&$prefixes): void {
            $prefixes[] = $namespace;
        });

        PluginsLoader::loadRoutes($router);

        self::assertSame(
            [
                '/plugins/' . FeatureCodes::PROJECT_COMPLETION,
                '/plugins/' . FeatureCodes::TRANSLATION_VERSIONS,
                '/plugins/' . FeatureCodes::SECOND_PASS_REVIEW,
            ],
            $prefixes
        );
    }

    #[Test]
    public function loadRoutesRegistersARepeatedCodeOnce(): void
    {
        $this->resetSingletonWithFreshInstance();
        $reflection = new \ReflectionClass(PluginsLoader::class);
        $instance = $reflection->getProperty('_INSTANCE')->getValue();
        $codes = $reflection->getProperty('VALID_CODES');
        $codes->setValue($instance, [FeatureCodes::PROJECT_COMPLETION, FeatureCodes::PROJECT_COMPLETION]);

        $router = $this->createMock(\Matecat\Jagua\Router::class);
        $router->expects(self::once())->method('with')->with('/plugins/' . FeatureCodes::PROJECT_COMPLETION, self::isCallable());

        PluginsLoader::loadRoutes($router);
    }

    #[Test]
    public function aPluginWhoseRoutesThrowIsLoggedAndTheOtherRoutesStillAnswer(): void
    {
        $this->usePlugins(['broken' => PluginsLoaderTestBrokenPlugin::class, 'working' => PluginsLoaderTestWorkingPlugin::class]);
        $log    = $this->captureLog('exception_handler');
        $router = new Router();
        $router->respond('GET', '/api/v2/ping', [PluginsLoaderTestWorkingPlugin::class, 'answer']);

        PluginsLoader::loadRoutes($router);

        self::assertNotEmpty($router->match('/api/v2/ping', 'GET')->routes, 'a core route');
        self::assertNotEmpty($router->match('/plugins/working/status', 'GET')->routes, 'the plugin registered after the broken one');
        self::assertCount(1, $log->getRecords());
        self::assertSame('Routes of plugin broken failed to load: plugin routes failed', $log->getRecords()[0]->message);
        self::assertSame('ERROR', $log->getRecords()[0]->level->getName());
    }

    #[Test]
    public function theRoutesAPluginRegisteredBeforeItThrewStillAnswer(): void
    {
        $this->usePlugins(['half' => PluginsLoaderTestHalfBrokenPlugin::class, 'working' => PluginsLoaderTestWorkingPlugin::class]);
        $log    = $this->captureLog('exception_handler');
        $router = new Router();

        PluginsLoader::loadRoutes($router);

        self::assertNotEmpty($router->match('/plugins/half/first', 'GET')->routes, 'registered before the throw');
        self::assertNotEmpty($router->match('/plugins/half/inner/second', 'GET')->routes, 'registered in a nested with() before the throw');
        self::assertEmpty($router->match('/plugins/half/never', 'GET')->routes, 'after the throw');
        self::assertNotEmpty($router->match('/plugins/working/status', 'GET')->routes, 'the next plugin keeps its own prefix');
        self::assertEmpty($router->match('/plugins/half/inner/status', 'GET')->routes, 'the nested prefix does not leak');
        self::assertSame('Routes of plugin half failed to load: failed after two routes', $log->getRecords()[0]->message);
    }

    #[Test]
    public function aPluginWhoseClassDoesNotLoadIsLoggedAndLeavesNoRouteCache(): void
    {
        $file      = sys_get_temp_dir() . '/matecat-plugins-loader-test-' . bin2hex(random_bytes(6)) . '.php';
        $autoload  = static function (string $class): void {
            if ($class === 'PluginsLoaderTestUnloadable\\Plugin') {
                throw new \ParseError('syntax error, unexpected end of file');
            }
        };
        $this->usePlugins(['unloadable' => 'PluginsLoaderTestUnloadable\\Plugin', 'working' => PluginsLoaderTestWorkingPlugin::class]);
        $log = $this->captureLog('exception_handler');
        spl_autoload_register($autoload);

        try {
            $router = new Router();
            $router->useRouteCache($file);
            PluginsLoader::loadRoutes($router);

            self::assertNotEmpty($router->match('/plugins/working/status', 'GET')->routes);
            self::assertSame('Routes of plugin unloadable failed to load: syntax error, unexpected end of file', $log->getRecords()[0]->message);
            self::assertFileDoesNotExist($file);
        } finally {
            spl_autoload_unregister($autoload);
            Router::clearRouteCache($file);
        }
    }

    #[Test]
    public function aPluginWhoseRoutesThrowLeavesNoRouteCache(): void
    {
        $file = sys_get_temp_dir() . '/matecat-plugins-loader-test-' . bin2hex(random_bytes(6)) . '.php';
        $this->usePlugins(['broken' => PluginsLoaderTestBrokenPlugin::class, 'working' => PluginsLoaderTestWorkingPlugin::class]);
        $this->captureLog('exception_handler');

        try {
            $router = new Router();
            $router->useRouteCache($file);
            PluginsLoader::loadRoutes($router);
            $router->match('/plugins/working/status', 'GET');

            // No cache: the next request registers the routes again, and finds the plugin once it is fixed
            self::assertFileDoesNotExist($file);
        } finally {
            Router::clearRouteCache($file);
        }
    }

    #[Test]
    public function pluginRoutesThatLoadAreWrittenToTheRouteCache(): void
    {
        $file = sys_get_temp_dir() . '/matecat-plugins-loader-test-' . bin2hex(random_bytes(6)) . '.php';
        $this->usePlugins(['working' => PluginsLoaderTestWorkingPlugin::class]);

        try {
            $router = new Router();
            $router->useRouteCache($file);
            PluginsLoader::loadRoutes($router);
            $router->match('/plugins/working/status', 'GET');

            self::assertFileExists($file);
        } finally {
            Router::clearRouteCache($file);
        }
    }

    /**
     * Replaces the plugins of a fresh singleton.
     *
     * @param array<string, class-string<BaseFeature>> $plugins code => class
     */
    private function usePlugins(array $plugins): void
    {
        $this->resetSingletonWithFreshInstance();
        $reflection = new \ReflectionClass(PluginsLoader::class);
        $instance   = $reflection->getProperty('_INSTANCE')->getValue();
        $reflection->getProperty('VALID_CODES')->setValue($instance, array_keys($plugins));
        $reflection->getProperty('PLUGIN_CLASSES')->setValue($instance, $plugins);
    }

    private function invokeProtectedGetInstance(): PluginsLoader
    {
        $reflection = new \ReflectionClass(PluginsLoader::class);
        $method = $reflection->getMethod('getInstance');
        $method->setAccessible(true);

        /** @var PluginsLoader $instance */
        $instance = $method->invoke(null);

        return $instance;
    }

    private function resetSingletonWithFreshInstance(): void
    {
        $reflection = new \ReflectionClass(PluginsLoader::class);
        $instanceProperty = $reflection->getProperty('_INSTANCE');
        $instanceProperty->setAccessible(true);
        $instanceProperty->setValue(null, new PluginsLoader());
    }

    private function deleteDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $itemPath = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($itemPath)) {
                $this->deleteDirectory($itemPath);
                continue;
            }

            @unlink($itemPath);
        }

        @rmdir($path);
    }
}

/**
 * A plugin whose route registration fails, as one does when its code does not match the core.
 */
class PluginsLoaderTestBrokenPlugin extends BaseFeature
{
    public static function loadRoutes(Router $router): void
    {
        throw new RuntimeException('plugin routes failed');
    }
}

/**
 * A plugin that registers two routes, one of them in a nested with(), and then throws.
 */
class PluginsLoaderTestHalfBrokenPlugin extends BaseFeature
{
    public static function loadRoutes(Router $router): void
    {
        $router->respond('GET', '/first', [PluginsLoaderTestWorkingPlugin::class, 'answer']);
        $router->with('/inner', function () use ($router): void {
            $router->respond('GET', '/second', [PluginsLoaderTestWorkingPlugin::class, 'answer']);

            throw new RuntimeException('failed after two routes');
        });
        $router->respond('GET', '/never', [PluginsLoaderTestWorkingPlugin::class, 'answer']);
    }
}

/**
 * A plugin with one route.
 */
class PluginsLoaderTestWorkingPlugin extends BaseFeature
{
    public static function loadRoutes(Router $router): void
    {
        $router->respond('GET', '/status', [self::class, 'answer']);
    }

    public static function answer(): string
    {
        return 'ok';
    }
}
