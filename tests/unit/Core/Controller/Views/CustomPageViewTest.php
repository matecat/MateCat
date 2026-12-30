<?php

namespace Matecat\Core\Controller\Views;

use Controller\Abstracts\JaguaController;
use Controller\Views\CustomPageView;
use Matecat\Jagua\App;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;

class CustomPageViewTest extends AbstractTest
{
    /**
     * CustomPageView's constructor injects the database by registering a
     * `getDatabase` provider on a Jagua App and handing that App to the parent
     * controller. This verifies the resulting resolution contract — the injected
     * IDatabase is what `getDatabase()` returns — without running the heavy
     * JaguaController constructor (session/user/feature-set init), which is not
     * exercisable as a unit.
     */
    #[Test]
    public function resolves_injected_database_from_jagua_app(): void
    {
        $database = $this->createStub(IDatabase::class);

        $app = new App();
        $app->register('getDatabase', fn() => $database);

        $view = (new ReflectionClass(CustomPageView::class))->newInstanceWithoutConstructor();

        $appProp = new ReflectionProperty(JaguaController::class, 'app');
        $appProp->setValue($view, $app);

        $this->assertSame($database, $view->getDatabase());
    }
}
