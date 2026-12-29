<?php

namespace Matecat\Core\Controllers;

use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\API\V3\RevisionFeedbackController;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\Database;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewStruct;
use Model\ReviseFeedback\FeedbackDAO;
use Model\ReviseFeedback\FeedbackStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use Utils\Constants\SourcePages;

class TestableRevisionFeedbackController extends RevisionFeedbackController
{
    public function __construct()
    {
    }

    public ?FeedbackDAO $injectedFeedbackDao = null;

    protected function createFeedbackDao(): FeedbackDAO
    {
        return $this->injectedFeedbackDao ?? new FeedbackDAO(obtainTestDatabase());
    }

}

#[AllowMockObjectsWithoutExpectations]
class RevisionFeedbackControllerTest extends AbstractTest
{
    private ReflectionClass $reflector;
    private TestableRevisionFeedbackController $controller;
    /** @var Request&MockObject */
    private Request&MockObject $requestStub;
    /** @var Response&MockObject */
    private Response&MockObject $responseMock;

    /** @throws ReflectionException */
    protected function setUp(): void
    {
        parent::setUp();

        $this->reflector = new ReflectionClass(TestableRevisionFeedbackController::class);
        $this->controller = $this->reflector->newInstanceWithoutConstructor();

        $this->requestStub = $this->createMock(Request::class);
        $this->responseMock = $this->createMock(Response::class);
        $this->responseMock->method('json')->willReturnSelf();

        $this->reflector->getProperty('request')->setValue($this->controller, $this->requestStub);
        $this->reflector->getProperty('response')->setValue($this->controller, $this->responseMock);
        $this->reflector->getProperty('database')->setValue($this->controller, obtainTestDatabase());

        $this->setCredential(SourcePages::SOURCE_PAGE_REVISION);
    }

    /**
     * Stands in for ChunkPasswordValidator: the chunk carries the phase the presented password
     * belongs to, and the matched review row carries the row key the feedback is written under.
     *
     * @throws ReflectionException
     */
    private function setCredential(int $sourcePage): void
    {
        $chunk = $this->createStub(JobStruct::class);
        $chunk->method('isDeleted')->willReturn(false);
        $chunk->method('getSourcePage')->willReturn($sourcePage);
        $this->reflector->getProperty('chunk')->setValue($this->controller, $chunk);

        $chunkReview = null;
        if ($sourcePage !== SourcePages::SOURCE_PAGE_TRANSLATE) {
            $chunkReview = new ChunkReviewStruct();
            $chunkReview->id_job = 123;
            $chunkReview->review_password = 'abc';
            $chunkReview->source_page = $sourcePage;
        }
        (new ReflectionClass(RevisionFeedbackController::class))
            ->getProperty('chunkReview')
            ->setValue($this->controller, $chunkReview);
    }

    private function setRequestParams(): void
    {
        $this->requestStub->method('param')->willReturnCallback(
            static fn(string $key): ?string => match ($key) {
                'feedback' => 'Good translation',
                default => null,
            }
        );
    }

    #[Test]
    public function registerValidatorsAppendsLoginAndChunkPasswordValidators(): void
    {
        $realReflector = new ReflectionClass(RevisionFeedbackController::class);
        /** @var RevisionFeedbackController $realController */
        $realController = $realReflector->newInstanceWithoutConstructor();

        $request = $this->createMock(Request::class);
        $response = $this->createMock(Response::class);

        $realReflector->getProperty('request')->setValue($realController, $request);
        $realReflector->getProperty('response')->setValue($realController, $response);
        $realReflector->getProperty('params')->setValue($realController, [
            'id_job' => 123,
            'password' => 'abc',
            'revision_number' => 1,
        ]);

        $realReflector->getMethod('registerValidators')->invoke($realController);

        /** @var list<mixed> $validators */
        $validators = $realReflector->getProperty('validators')->getValue($realController);
        $this->assertCount(2, $validators);
        $this->assertInstanceOf(LoginValidator::class, $validators[0]);
        $this->assertInstanceOf(ChunkPasswordValidator::class, $validators[1]);

        /** @var ChunkPasswordValidator $chunkValidator */
        $chunkValidator = $validators[1];
        $validatorReflector = new ReflectionClass($chunkValidator);

        $expectedChunk = $this->createStub(JobStruct::class);
        $validatorReflector->getProperty('chunk')->setValue($chunkValidator, $expectedChunk);

        $callbacks = $validatorReflector->getParentClass()->getProperty('_validationCallbacks')->getValue($chunkValidator);
        $this->assertNotEmpty($callbacks);
        $callbacks[0]();

        $assignedChunk = $realReflector->getProperty('chunk')->getValue($realController);
        $this->assertSame($expectedChunk, $assignedChunk);
    }

    #[Test]
    public function createFeedbackDaoReturnsConcreteDaoWhenNotInjected(): void
    {
        $realReflector = new ReflectionClass(RevisionFeedbackController::class);
        /** @var RevisionFeedbackController $realController */
        $realController = $realReflector->newInstanceWithoutConstructor();

        $request = $this->createMock(Request::class);
        $response = $this->createMock(Response::class);

        $realReflector->getProperty('request')->setValue($realController, $request);
        $realReflector->getProperty('response')->setValue($realController, $response);
        $realReflector->getProperty('database')->setValue($realController, obtainTestDatabase());

        $method = $realReflector->getMethod('createFeedbackDao');
        /** @var FeedbackDAO $dao */
        $dao = $method->invoke($realController);

        $this->assertInstanceOf(FeedbackDAO::class, $dao);
    }

    #[Test]
    public function feedbackReturnsOkWhenInsertOrUpdateAffectsRows(): void
    {
        $this->setRequestParams();

        $mockDao = $this->createMock(FeedbackDAO::class);
        $mockDao
            ->expects($this->once())
            ->method('insertOrUpdate')
            ->with($this->callback(function (FeedbackStruct $struct): bool {
                $this->assertSame(123, $struct->id_job);
                $this->assertSame('abc', $struct->password);
                $this->assertSame(1, $struct->revision_number);
                $this->assertSame('Good translation', $struct->feedback);

                return true;
            }))
            ->willReturn(1);

        $this->controller->injectedFeedbackDao = $mockDao;

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with(['status' => 'ok'])
            ->willReturnSelf();

        $this->controller->feedback();
    }

    #[Test]
    public function feedbackReturnsKoWhenInsertOrUpdateDoesNotAffectRows(): void
    {
        $this->setRequestParams();

        $mockDao = $this->createMock(FeedbackDAO::class);
        $mockDao
            ->expects($this->once())
            ->method('insertOrUpdate')
            ->willReturn(0);

        $this->controller->injectedFeedbackDao = $mockDao;

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with(['status' => 'ko'])
            ->willReturnSelf();

        $this->controller->feedback();
    }

    /** @throws ReflectionException */
    #[Test]
    public function feedbackRejectsATranslateCredential(): void
    {
        $this->setCredential(SourcePages::SOURCE_PAGE_TRANSLATE);
        $this->setRequestParams();

        $mockDao = $this->createMock(FeedbackDAO::class);
        $mockDao->expects($this->never())->method('insertOrUpdate');
        $this->controller->injectedFeedbackDao = $mockDao;

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionCode(401);

        $this->controller->feedback();
    }

    /** @throws ReflectionException */
    #[Test]
    public function feedbackWritesTheSecondRevisionRowForASecondPassCredential(): void
    {
        $this->setCredential(SourcePages::SOURCE_PAGE_REVISION_2);
        $this->setRequestParams();

        $mockDao = $this->createMock(FeedbackDAO::class);
        $mockDao
            ->expects($this->once())
            ->method('insertOrUpdate')
            ->with($this->callback(function (FeedbackStruct $struct): bool {
                $this->assertSame(2, $struct->revision_number);

                return true;
            }))
            ->willReturn(1);

        $this->controller->injectedFeedbackDao = $mockDao;

        $this->controller->feedback();
    }
}
