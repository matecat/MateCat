<?php

namespace Matecat\Core\Controllers;

use Controller\Views\QualityReportController;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Model\FeaturesBase\FeatureSet;
use Model\DataAccess\IDatabase;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Throwable;
use Utils\Logger\MatecatLogger;

/**
 * Records the view variables of the Quality Report page: the render pipeline cannot complete in a
 * unit checkout, so they are only observable on the way into setView().
 */
class TestableQualityReportController extends QualityReportController
{
    /** @var array<string, mixed> */
    public array $capturedViewParams = [];

    public function __construct()
    {
    }

    protected function registerValidators(): void
    {
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws \Exception
     */
    public function setView(string $template_name, array $params = [], int $code = 200): void
    {
        $this->capturedViewParams = $params;

        parent::setView($template_name, $params, $code);
    }
}

/**
 * Real-DB view-controller suite for {@see QualityReportController}.
 *
 * Reserved ID block: base = 9076000 (see ControllerSeedFragments for the offsets).
 */
#[AllowMockObjectsWithoutExpectations]
class QualityReportControllerTest extends AbstractTest
{
    use ControllerSeedFragments;

    private const int BASE = 9076000;

    private TestableQualityReportController $controller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanFragments(self::BASE);
        $this->seedTeam(self::BASE, 'personal');
        $this->seedUser(self::BASE, $this->ownerEmail(self::BASE));
        $this->seedMembership(self::BASE);
        $this->seedProject(self::BASE, $this->ownerEmail(self::BASE));
        $this->seedFile(self::BASE);
        $this->seedJob(self::BASE, $this->ownerEmail(self::BASE), 'jobpw');
        $this->seedSegment(self::BASE);

        $this->controller = new TestableQualityReportController();
        $reflector = new ReflectionClass(QualityReportController::class);

        $request = new Request([], [], [], ['REQUEST_URI' => '/revise-summary/x', 'REQUEST_METHOD' => 'GET']);
        $request->paramsNamed()->set('jid', (string)$this->jobId(self::BASE));
        $request->paramsNamed()->set('password', 'jobpw');

        $user = new UserStruct();
        $user->uid = $this->userId(self::BASE);
        $user->email = $this->ownerEmail(self::BASE);

        $reflector->getProperty('request')->setValue($this->controller, $request);
        $reflector->getProperty('response')->setValue($this->controller, $this->createMock(Response::class));
        $reflector->getProperty('user')->setValue($this->controller, $user);
        $reflector->getProperty('logger')->setValue($this->controller, $this->createMock(MatecatLogger::class));
        $reflector->getProperty('featureSet')->setValue($this->controller, new FeatureSet($this->createStub(IDatabase::class)));
        $reflector->getProperty('database')->setValue($this->controller, obtainTestDatabase());
        $reflector->getProperty('userIsLogged')->setValue($this->controller, false);
        $this->injectSessionStore($this->controller);
    }

    protected function tearDown(): void
    {
        $this->cleanFragments(self::BASE);
        parent::tearDown();
    }

    #[Test]
    public function renderView_hands_the_page_the_segment_range_of_its_chunk(): void
    {
        try {
            $this->controller->renderView();
        } catch (Throwable) {
            // the render pipeline cannot complete in this checkout
        }

        $params = $this->controller->capturedViewParams;

        // A split job shares one socket room: without its range the page reacts to every chunk.
        $this->assertSame($this->segmentId(self::BASE), $params['first_job_segment']);
        $this->assertSame($this->segmentId(self::BASE), $params['last_job_segment']);
        $this->assertSame($this->jobId(self::BASE), $params['id_job']);
    }
}
