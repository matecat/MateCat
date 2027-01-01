<?php

namespace Model\FeaturesBase;

use DirectoryIterator;
use Matecat\Jagua\Router;
use Plugins\Features\BaseFeature;
use Plugins\Features\UnknownFeature;
use RuntimeException;
use Throwable;
use Utils\Logger\LoggerFactory;
use Utils\Registry\AppConfig;
use Utils\Tools\Utils;


/**
 * Class PluginsLoader
 *
 * This class is an autoloader for Matecat PluginsLoader, load external plugins classes
 * defined in the
 *      <matecat_root>/plugins/<plugin>/manifest.php
 *
 * and the internal ones
 * by making a fallback on the default internal namespace for \PluginsLoader
 *
 */
class PluginsLoader
{

    /**
     * @var self
     */
    protected static PluginsLoader $_INSTANCE;

    /** @var array<int, mixed> */
    protected array $VALID_CODES = [
        FeatureCodes::PROJECT_COMPLETION,
        FeatureCodes::TRANSLATION_VERSIONS,
        FeatureCodes::SECOND_PASS_REVIEW
    ];

    /** @var array<string, mixed> */
    protected array $PLUGIN_CLASSES = [];

    /** @var array<string, mixed> */
    protected array $PLUGIN_PATHS = [];

    /**
     * @return array<int, mixed>
     * @throws RuntimeException
     */
    public static function getValidCodes(): array
    {
        return static::getInstance()->VALID_CODES;
    }

    /** @throws RuntimeException */
    protected static function getInstance(): PluginsLoader
    {
        if (empty(self::$_INSTANCE)) {
            //singleton
            // @phpstan-ignore-next-line new.static: late static binding is intentional for singleton initialization.
            static::$_INSTANCE = new static();

            //autoload feature codes
            $iterator = new DirectoryIterator(AppConfig::$ROOT . DIRECTORY_SEPARATOR . 'plugins');

            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isDir() && $fileInfo->getBasename()[0] != '.') {
                    $manifest = @include_once($fileInfo->getPathname() . DIRECTORY_SEPARATOR . 'manifest.php');
                    if (!empty($manifest)) { //Autoload external plugins
                        if (array_key_exists('FEATURE_CODE', $manifest)) {
                            static::populateVars($manifest, $fileInfo->getPathname());
                        } else {
                            foreach ($manifest as $key => $_manifest) {
                                static::populateVars($_manifest, $fileInfo->getPathname());
                            }
                        }
                    }
                }
            }
        }

        return static::$_INSTANCE;
    }

    /** @param array<string, mixed> $manifest */
    public static function populateVars(array $manifest, string $pathName): void
    {
        static::$_INSTANCE->PLUGIN_PATHS[$manifest['FEATURE_CODE']] = $pathName . DIRECTORY_SEPARATOR . "lib";
        static::$_INSTANCE->VALID_CODES[] = $manifest['FEATURE_CODE'];
        //load class for autoloading
        static::$_INSTANCE->PLUGIN_CLASSES[$manifest['FEATURE_CODE']] = $manifest['PLUGIN_CLASS'];
    }

    /**
     * @param $code string
     *
     * @return string
     * @throws RuntimeException
     */
    public static function getPluginDirectoryName(string $code): string
    {
        $instance = static::getInstance();
        $path = $instance->PLUGIN_PATHS[$code];
        $pathExploded = explode(DIRECTORY_SEPARATOR, $path);

        return $pathExploded[count($pathExploded) - 2];
    }


    /**
     * @param $code string
     *
     * @return class-string<BaseFeature>
     * @throws RuntimeException
     */
    public static function getPluginClass(string $code): string
    {
        $instance = static::getInstance();
        /** @var class-string<BaseFeature> $className */
        $className = $instance->PLUGIN_CLASSES[$code] ?? null;
        if (!$className) {
            //try default autoloading for internal plugins
            /** @var class-string<BaseFeature> $className */
            $className = '\\Plugins\\Features\\' . Utils::underscoreToCamelCase($code);
        }

        return class_exists($className) ? $className : UnknownFeature::class;
    }

    /**
     * @param BasicFeatureStruct $feature
     * @param string $decoratorName
     *
     * @return bool|string
     * @throws RuntimeException
     */
    public static function getFeatureClassDecorator(BasicFeatureStruct $feature, string $decoratorName): bool|string
    {
        $instance = static::getInstance();

        if (!isset($instance->PLUGIN_CLASSES[$feature->feature_code])) {
            //try default autoloading for internal plugins
            $baseClass = '\\Plugins\\Features\\' . Utils::underscoreToCamelCase($feature->feature_code);
        } else {
            $baseClass = $instance->PLUGIN_CLASSES[$feature->feature_code];
        }

        //convention for decorators
        $cls = "$baseClass\\Decorator\\$decoratorName";

        // if this line is missing, it won't log load errors.
        LoggerFactory::getLogger('decorators')->debug('Loading Decorator ' . $cls);

        if (class_exists($cls)) {
            return $cls;
        }

        // if this line is missing, it won't log load errors.
        LoggerFactory::getLogger('decorators')->debug('Failed Loading Decorator ' . $cls);

        return false;
    }

    /**
     *
     * @throws RuntimeException
     */
    public static function setIncludePath(): void
    {
        $instance = static::getInstance();
        set_include_path(get_include_path() . PATH_SEPARATOR . implode(PATH_SEPARATOR, $instance->PLUGIN_PATHS));
    }

    /**
     * Registers the routes of every plugin, each under /plugins/<code>.
     *
     * Every request registers all of them, whatever its URI: the route cache needs the same routes on every
     * request (see router.php). A plugin with no routes registers nothing.
     *
     * When a plugin throws, while its class loads or while it registers its routes, the error is logged and the
     * next plugin is registered, so the core routes and the other plugins still answer. The failing plugin
     * stops where it threw: the routes it registered before the throw stay and answer, the rest are missing.
     * Jagua writes no route cache after a failed registration: every request registers the routes again, and
     * the first request after the fix writes the cache.
     *
     * The class is resolved inside the with() block, so that a class that does not load (a ParseError in its
     * file, for example) also marks the registration failed and leaves no cache.
     *
     * Example: the aligner registers GET /plugins/aligner/index; second_pass_review registers
     * POST /plugins/second_pass_review/project/[:id_project]/[:password]/reviews.
     *
     * @param Router $router
     * @throws RuntimeException
     */
    public static function loadRoutes(Router $router): void
    {
        foreach (array_unique(static::getInstance()->VALID_CODES) as $code) {
            try {
                $router->with('/plugins/' . $code, function () use ($code, $router): void {
                    static::getPluginClass($code)::loadRoutes($router);
                });
            } catch (Throwable $e) {
                LoggerFactory::getLogger('exception_handler', 'fatal_errors.txt')->error(
                    'Routes of plugin ' . $code . ' failed to load: ' . $e->getMessage(),
                    ['exception' => $e]
                );
            }
        }
    }

}
