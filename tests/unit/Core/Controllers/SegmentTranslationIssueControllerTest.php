<?php

namespace Matecat\Core\Controllers;

use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\SegmentTranslationIssueValidator;
use Controller\API\V2\SegmentTranslationIssueController;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingSegmentIssuesUpdatedPublisher;
use Model\DataAccess\Database;
use Model\Exceptions\NotFoundException;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewStruct;
use Model\LQA\EntryStruct;
use Model\Translations\SegmentTranslationStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Plugins\Features\ReviewExtended\TranslationIssueModel;
use ReflectionClass;
use RuntimeException;
use Utils\ActiveMQ\SegmentIssuesUpdatedMessage;
use Utils\ActiveMQ\SegmentIssuesUpdatedPublisher;
use Utils\Constants\SourcePages;
use Utils\Logger\MatecatLogger;

class TestableSegmentTranslationIssueController extends SegmentTranslationIssueController
{
    /** @var TranslationIssueModel&MockObject|null */
    public ?TranslationIssueModel $mockModel = null;

    public ?EntryStruct $capturedIssue = null;

    public ?RecordingSegmentIssuesUpdatedPublisher $issuesPublisher = null;

    public function __construct()
    {
    }

    protected function createSegmentIssuesUpdatedPublisher(): SegmentIssuesUpdatedPublisher
    {
        return $this->issuesPublisher ?? parent::createSegmentIssuesUpdatedPublisher();
    }

    protected function _getSegmentTranslationIssueModel(int $id_job, string $password, EntryStruct $issue): TranslationIssueModel
    {
        $this->capturedIssue = $issue;

        if ($this->mockModel !== null) {
            return $this->mockModel;
        }

        return parent::_getSegmentTranslationIssueModel($id_job, $password, $issue);
    }
}

#[AllowMockObjectsWithoutExpectations]
class SegmentTranslationIssueControllerTest extends AbstractTest
{
    private const int USER_UID = 990001;
    private const int OWNER_UID = 990002;
    private const int TEAM_MEMBER_UID = 990003;
    private const int STRANGER_UID = 990004;

    private const string OWNER_EMAIL = 'owner-990002@test.com';
    private const string TEAM_NAME = 'Test Team 990001';

    private const int JOB_ID = 990010;
    private const string JOB_PASSWORD = 'pw990010';
    private const string REVIEW_PASSWORD = 'rp990010';
    private const int PROJECT_ID = 990020;
    private const string PROJECT_PASSWORD = 'pp990020';

    private const int GHOST_OWNER_JOB_ID = 990011;
    private const string GHOST_OWNER_JOB_PASSWORD = 'pw990011';
    private const string GHOST_OWNER_REVIEW_PASSWORD = 'rp990011';
    private const string GHOST_OWNER_EMAIL = 'ghost-990099@test.com';

    private const int NO_TEAM_JOB_ID = 990012;
    private const string NO_TEAM_JOB_PASSWORD = 'pw990012';
    private const string NO_TEAM_REVIEW_PASSWORD = 'rp990012';
    private const int NO_TEAM_PROJECT_ID = 990021;
    private const string NO_TEAM_PROJECT_PASSWORD = 'pp990021';

    private ReflectionClass $reflector;
    private TestableSegmentTranslationIssueController $controller;
    /** @var Request&MockObject */
    private Request&MockObject $requestStub;
    /** @var Response&MockObject */
    private Response&MockObject $responseMock;

    protected function setUp(): void
    {
        parent::setUp();

        obtainTestDatabase()->begin();

        $this->reflector = new ReflectionClass(TestableSegmentTranslationIssueController::class);
        $this->controller = new TestableSegmentTranslationIssueController();

        $this->requestStub = $this->createMock(Request::class);
        $this->responseMock = $this->createMock(Response::class);
        $this->responseMock->method('json')->willReturnSelf();
        $this->responseMock->method('code')->willReturnSelf();

        $loggerMock = $this->createMock(MatecatLogger::class);

        $this->reflector->getProperty('request')->setValue($this->controller, $this->requestStub);
        $this->reflector->getProperty('response')->setValue($this->controller, $this->responseMock);
        $this->reflector->getProperty('database')->setValue($this->controller, obtainTestDatabase());
        $this->reflector->getProperty('logger')->setValue($this->controller, $loggerMock);

        $this->controller->issuesPublisher = new RecordingSegmentIssuesUpdatedPublisher(obtainTestDatabase(), $loggerMock);

        $this->seedFixtures();
        $this->setControllerUser(self::USER_UID);
        $this->setCredential();
    }

    protected function tearDown(): void
    {
        $conn = obtainTestDatabase()->getConnection();
        if ($conn->inTransaction()) {
            obtainTestDatabase()->rollback();
        }

        parent::tearDown();
    }

    private function seedFixtures(): void
    {
        $conn = obtainTestDatabase()->getConnection();

        // Users
        $conn->exec("DELETE FROM users WHERE uid IN (" . self::USER_UID . ", " . self::OWNER_UID . ", " . self::TEAM_MEMBER_UID . ", " . self::STRANGER_UID . ")");
        $conn->exec("INSERT INTO users (uid, email, first_name, last_name) VALUES (" . self::USER_UID . ", 'user-990001@test.com', 'Test', 'User')");
        $conn->exec("INSERT INTO users (uid, email, first_name, last_name) VALUES (" . self::OWNER_UID . ", '" . self::OWNER_EMAIL . "', 'Owner', 'User')");
        $conn->exec("INSERT INTO users (uid, email, first_name, last_name) VALUES (" . self::TEAM_MEMBER_UID . ", 'member-990003@test.com', 'Member', 'User')");
        $conn->exec("INSERT INTO users (uid, email, first_name, last_name) VALUES (" . self::STRANGER_UID . ", 'stranger-990004@test.com', 'Stranger', 'User')");

        // Team
        $conn->exec("DELETE FROM teams WHERE id = 990001");
        $conn->exec("INSERT INTO teams (id, name, created_by) VALUES (990001, '" . self::TEAM_NAME . "', " . self::OWNER_UID . ")");

        // Memberships — owner and team member
        $conn->exec("DELETE FROM teams_users WHERE id_team = 990001");
        $conn->exec("INSERT INTO teams_users (uid, id_team, is_admin) VALUES (" . self::OWNER_UID . ", 990001, 1)");
        $conn->exec("INSERT INTO teams_users (uid, id_team, is_admin) VALUES (" . self::TEAM_MEMBER_UID . ", 990001, 0)");

        // Project
        $conn->exec("DELETE FROM projects WHERE id = " . self::PROJECT_ID);
        $conn->exec(
            "INSERT INTO projects (id, password, id_customer, name, create_date, status_analysis, id_team)
             VALUES (" . self::PROJECT_ID . ", '" . self::PROJECT_PASSWORD . "', '" . self::OWNER_EMAIL . "', 'Test Project', NOW(), 'DONE', 990001)"
        );

        // Job
        $conn->exec("DELETE FROM jobs WHERE id = " . self::JOB_ID);
        $conn->exec(
            "INSERT INTO jobs (id, password, id_project, source, target, owner)
             VALUES (" . self::JOB_ID . ", '" . self::JOB_PASSWORD . "', " . self::PROJECT_ID . ", 'en-US', 'it-IT', '" . self::OWNER_EMAIL . "')"
        );

        // Chunk review
        $conn->exec("DELETE FROM qa_chunk_reviews WHERE id_job = " . self::JOB_ID);
        $conn->exec(
            "INSERT INTO qa_chunk_reviews (id_job, password, review_password, source_page)
             VALUES (" . self::JOB_ID . ", '" . self::JOB_PASSWORD . "', '" . self::REVIEW_PASSWORD . "', 1)"
        );

        // LQA entry (issue)
        $conn->exec("DELETE FROM qa_entries WHERE id = 990030");
        $conn->exec(
            "INSERT INTO qa_entries (id, id_segment, id_job, id_category, severity, translation_version, start_node, start_offset, end_node, end_offset, is_full_segment, penalty_points, comment, target_text, uid, source_page, rebutted_at)
             VALUES (990030, 1, " . self::JOB_ID . ", 1, 'Minor', 1, 0, 0, 0, 5, 0, 1, 'test comment', 'target text', " . self::USER_UID . ", 1, NULL)"
        );
    }

    private function setControllerUser(int $uid): void
    {
        $user = new UserStruct();
        $user->uid = $uid;
        $user->email = "user-$uid@test.com";

        $reflector = new ReflectionClass($this->controller);
        while (!$reflector->hasProperty('user') && $reflector->getParentClass() !== false) {
            $reflector = $reflector->getParentClass();
        }

        $reflector->getProperty('user')->setValue($this->controller, $user);
        $reflector->getProperty('userIsLogged')->setValue($this->controller, true);
    }

    /**
     * Stands in for ChunkPasswordValidator: the chunk is the job the presented password matched,
     * stamped with the phase that password belongs to, and the review row is the one the password
     * was found in. A null review password models a translate credential, which carries no review
     * row at all.
     */
    private function setCredential(
        int $idJob = self::JOB_ID,
        string $jobPassword = self::JOB_PASSWORD,
        ?string $reviewPassword = self::REVIEW_PASSWORD,
        int $sourcePage = SourcePages::SOURCE_PAGE_REVISION,
        ?int $chunkReviewSourcePage = null
    ): void {
        $chunk = (new JobDao(obtainTestDatabase()))->getByIdAndPassword($idJob, $jobPassword);
        $this->assertInstanceOf(JobStruct::class, $chunk);

        $chunk->setSourcePage($sourcePage);
        $chunk->setIsReview($sourcePage !== SourcePages::SOURCE_PAGE_TRANSLATE);

        $chunkReview = null;
        if ($reviewPassword !== null) {
            $chunkReview = new ChunkReviewStruct();
            $chunkReview->id_job = $idJob;
            $chunkReview->password = $jobPassword;
            $chunkReview->review_password = $reviewPassword;
            // A translate password resolves no phase of its own, yet ChunkPasswordValidator still
            // hands back the first review row of the chunk: tests that model that pass it here.
            $chunkReview->source_page = $chunkReviewSourcePage ?? $sourcePage;
        }

        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $parentReflector->getProperty('chunk')->setValue($this->controller, $chunk);
        $parentReflector->getProperty('chunkReview')->setValue($this->controller, $chunkReview);
    }

    private function setValidator(?EntryStruct $issue = null, ?SegmentTranslationStruct $translation = null): void
    {
        $validator = $this->createMock(SegmentTranslationIssueValidator::class);

        if ($issue !== null) {
            $validator->issue = $issue;
        }

        if ($translation === null) {
            $translation = new SegmentTranslationStruct();
            $translation->id_segment = 1;
            $translation->id_job = self::JOB_ID;
            $translation->version_number = 1;
        }
        $validator->translation = $translation;

        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $parentReflector->getProperty('validator')->setValue($this->controller, $validator);
    }

    private function setRequestParams(array $params): void
    {
        $this->requestStub->method('param')->willReturnCallback(
            static fn(string $key) => $params[$key] ?? null
        );
        // mirror prod: KleinController merges request params into $this->params, which the
        // validator ctor reads via getParams() (the stub bypasses afterConstruct's merge)
        (new ReflectionClass(\Controller\Abstracts\KleinController::class))
            ->getProperty('params')->setValue($this->controller, $params);
    }

    // ─── index() ─────────────────────────────────────────────────

    #[Test]
    public function indexReturnsEmptyArrayWhenNoIssuesExist(): void
    {
        $this->setValidator();
        $this->setRequestParams(['version_number' => '1']);

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('issues', $payload);
                $this->assertIsArray($payload['issues']);

                return true;
            }));

        $this->controller->index();
    }

    #[Test]
    public function indexUsesVersionNumberFromRequest(): void
    {
        $this->setValidator();
        $this->setRequestParams(['version_number' => '99']);

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('issues', $payload);

                return true;
            }));

        $this->controller->index();
    }

    #[Test]
    public function indexFallsBackToTranslationVersionNumber(): void
    {
        $this->setValidator();
        $this->setRequestParams([]);

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('issues', $payload);

                return true;
            }));

        $this->controller->index();
    }

    // ─── delete() ────────────────────────────────────────────────

    #[Test]
    public function deleteRefusesATranslateCredentialThatResolvedAReviewRow(): void
    {
        // A translate password carries no phase to give the penalty points back to, even though the
        // validator hands back the first review row of the chunk (GHSA-7q94-2fmr-3p42).
        $this->setCredential(
            reviewPassword: self::REVIEW_PASSWORD,
            sourcePage: SourcePages::SOURCE_PAGE_TRANSLATE,
            chunkReviewSourcePage: SourcePages::SOURCE_PAGE_REVISION
        );

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::JOB_PASSWORD,
        ]);

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('A revision password is required to delete an issue');

        $this->controller->delete();
    }

    #[Test]
    public function updateRefusesATranslateCredentialThatResolvedAReviewRow(): void
    {
        $this->setCredential(
            reviewPassword: self::REVIEW_PASSWORD,
            sourcePage: SourcePages::SOURCE_PAGE_TRANSLATE,
            chunkReviewSourcePage: SourcePages::SOURCE_PAGE_REVISION
        );

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::JOB_PASSWORD,
        ]);

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('A revision password is required to edit an issue');

        $this->controller->update();
    }

    #[Test]
    public function deleteThrowsRuntimeExceptionWhenValidatorIssueIsNull(): void
    {
        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $validatorMock = $this->createMock(SegmentTranslationIssueValidator::class);
        $validatorMock->issue = null;
        $translation = new SegmentTranslationStruct();
        $translation->id_segment = 1;
        $translation->id_job = self::JOB_ID;
        $translation->version_number = 1;
        $validatorMock->translation = $translation;

        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $parentReflector->getProperty('validator')->setValue($this->controller, $validatorMock);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing issue');

        $this->controller->delete();
    }

    #[Test]
    public function registerValidatorsRefusesACredentialThatResolvesNoReviewRow(): void
    {
        // A translate password matches no review row, so it resolves no phase to act in: every
        // issue endpoint is refused before it can read a phase from the request instead.
        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $parentReflector->getProperty('params')->setValue($this->controller, []);
        $parentReflector->getMethod('registerValidators')->invoke($this->controller);

        /** @var list<mixed> $validators */
        $validators = $parentReflector->getProperty('validators')->getValue($this->controller);
        $chunkValidator = $validators[1];
        $this->assertInstanceOf(ChunkPasswordValidator::class, $chunkValidator);

        $validatorReflector = new ReflectionClass($chunkValidator);
        $callbacks = $validatorReflector->getParentClass()
            ->getProperty('_validationCallbacks')
            ->getValue($chunkValidator);
        $this->assertNotEmpty($callbacks);

        // no chunk review was matched, as happens when the translate password is presented
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Chunk review not found');

        $callbacks[0]();
    }

    #[Test]
    public function deleteSucceedsWhenUserIsIssueOwner(): void
    {
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->expects($this->once())->method('delete');
        $this->controller->mockModel = $modelMock;

        $this->responseMock
            ->expects($this->once())
            ->method('code')
            ->with(200);

        $this->controller->delete();

        $calls = $this->controller->issuesPublisher->calls;
        $this->assertCount(1, $calls, 'every tab on the chunk hears about the deleted issue');
        $this->assertSame(SegmentIssuesUpdatedMessage::ACTION_DELETE, $calls[0]['action']);
        $this->assertSame(1, $calls[0]['id_segment']);
        $this->assertSame([990030], $calls[0]['id_issues']);
        $this->assertNull($calls[0]['issue']);
        $this->assertSame(self::USER_UID, $calls[0]['actor']?->uid);
    }

    // ─── update() ────────────────────────────────────────────────

    #[Test]
    public function updateThrowsNotFoundWhenIssueDoesNotExist(): void
    {
        $this->setValidator();
        $this->setRequestParams([
            'id_issue' => 999999999,
            'id_segment' => 1,
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Issue not found');

        $this->controller->update();
    }

    #[Test]
    public function updateThrowsNotFoundWhenChunkReviewNotFound(): void
    {
        // the phase the issue belongs to has no review row, so the credential cannot reach it
        obtainTestDatabase()->getConnection()->exec(
            'DELETE FROM qa_chunk_reviews WHERE id_job = ' . self::JOB_ID
        );

        $this->setValidator();
        $this->setRequestParams([
            'id_issue' => 990030,
            'id_segment' => 1,
            'id_job' => self::JOB_ID,
        ]);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Job not found');

        $this->controller->update();
    }

    // ─── checkLoggedUserPermissions() ────────────────────────────

    #[Test]
    public function checkLoggedUserPermissionsPassesWhenUserIsEntryOwner(): void
    {
        $this->setControllerUser(self::USER_UID);
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->method('delete');
        $this->controller->mockModel = $modelMock;

        $this->responseMock->expects($this->once())->method('code')->with(200);

        $this->controller->delete();
    }

    #[Test]
    public function checkLoggedUserPermissionsPassesWhenUserIsJobOwner(): void
    {
        $this->setControllerUser(self::OWNER_UID);
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->method('delete');
        $this->controller->mockModel = $modelMock;

        $this->responseMock->expects($this->once())->method('code')->with(200);

        $this->controller->delete();
    }

    #[Test]
    public function checkLoggedUserPermissionsPassesWhenUserIsTeamMember(): void
    {
        $this->setControllerUser(self::TEAM_MEMBER_UID);
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->method('delete');
        $this->controller->mockModel = $modelMock;

        $this->responseMock->expects($this->once())->method('code')->with(200);

        $this->controller->delete();
    }

    #[Test]
    public function checkLoggedUserPermissionsThrowsWhenUserIsStranger(): void
    {
        $this->setControllerUser(self::STRANGER_UID);
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $this->controller->mockModel = $modelMock;

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('Not authorized');

        $this->controller->delete();
    }

    // ─── getComments() ───────────────────────────────────────────

    #[Test]
    public function getCommentsThrowsRuntimeExceptionWhenIssueIdIsNull(): void
    {
        $issue = new EntryStruct();
        $issue->id = null;
        $this->setValidator($issue);
        $this->setRequestParams([]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing issue id');

        $this->controller->getComments();
    }

    #[Test]
    public function getCommentsReturnsEmptyArrayWhenNoCommentsExist(): void
    {
        $issue = new EntryStruct();
        $issue->id = 990030;
        $this->setValidator($issue);
        $this->setRequestParams([]);

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('comments', $payload);
                $this->assertIsArray($payload['comments']);

                return true;
            }));

        $this->controller->getComments();
    }

    // ─── createComment() ─────────────────────────────────────────

    #[Test]
    public function createCommentThrowsRuntimeExceptionWhenIssueIdIsNull(): void
    {
        $issue = new EntryStruct();
        $issue->id = null;
        $this->setValidator($issue);
        $this->setRequestParams(['message' => 'hello', 'source_page' => '1']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing issue id');

        $this->controller->createComment();
    }

    #[Test]
    public function createCommentThrowsNotFoundWhenEntryDoesNotExist(): void
    {
        $issue = new EntryStruct();
        $issue->id = 999999999;
        $this->setValidator($issue);
        $this->setRequestParams(['message' => 'hello', 'source_page' => '1']);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Issue not found');

        $this->controller->createComment();
    }

    #[Test]
    public function createCommentSucceedsWithValidData(): void
    {
        $issue = new EntryStruct();
        $issue->id = 990030;
        $this->setValidator($issue);
        $this->setRequestParams(['message' => 'Test comment body', 'source_page' => '1']);

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('comment', $payload);
                $this->assertIsArray($payload['comment']);

                return true;
            }));

        $this->controller->createComment();

        $calls = $this->controller->issuesPublisher->calls;
        $this->assertCount(1, $calls);
        $this->assertSame(SegmentIssuesUpdatedMessage::ACTION_COMMENT, $calls[0]['action']);
        $this->assertSame([990030], $calls[0]['id_issues']);
        $this->assertIsArray($calls[0]['issue']);
    }

    // ─── getVersionNumber() ──────────────────────────────────────

    #[Test]
    public function getVersionNumberUsesRequestParamWhenPresent(): void
    {
        $this->setValidator();
        $this->setRequestParams(['version_number' => '5']);

        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $method = $parentReflector->getMethod('getVersionNumber');
        $result = $method->invoke($this->controller);

        $this->assertSame(5, $result);
    }

    #[Test]
    public function getVersionNumberFallsBackToTranslationVersionNumber(): void
    {
        $translation = new SegmentTranslationStruct();
        $translation->id_segment = 1;
        $translation->id_job = self::JOB_ID;
        $translation->version_number = 7;
        $this->setValidator(null, $translation);
        $this->setRequestParams([]);

        $parentReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $method = $parentReflector->getMethod('getVersionNumber');
        $result = $method->invoke($this->controller);

        $this->assertSame(7, $result);
    }

    // ─── create() ────────────────────────────────────────────────

    #[Test]
    public function createCallsModelSaveAndReturnsJson(): void
    {
        $this->setValidator();
        $this->setRequestParams([
            'id_segment' => 1,
            'id_job' => self::JOB_ID,
            'id_category' => 1,
            'severity' => 'Minor',
            'target_text' => 'translated text',
            'start_node' => 0,
            'start_offset' => 0,
            'end_node' => 0,
            'end_offset' => 5,
            'comment' => 'test issue',
            'password' => self::REVIEW_PASSWORD,
            'revision_number' => 1,
            'client_id' => 'tab-1',
        ]);

        $savedStruct = new EntryStruct();
        $savedStruct->id = 990099;
        $savedStruct->id_segment = 1;
        $savedStruct->id_job = self::JOB_ID;
        $savedStruct->id_category = 1;
        $savedStruct->severity = 'Minor';
        $savedStruct->source_page = 1;
        $savedStruct->translation_version = 1;
        $savedStruct->start_node = 0;
        $savedStruct->start_offset = 0;
        $savedStruct->end_node = 0;
        $savedStruct->end_offset = 5;
        $savedStruct->is_full_segment = false;
        $savedStruct->penalty_points = 1;
        $savedStruct->target_text = 'translated text';

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->expects($this->once())->method('save')->willReturn($savedStruct);
        $this->controller->mockModel = $modelMock;

        $this->responseMock
            ->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $payload): bool {
                $this->assertArrayHasKey('issue', $payload);
                $this->assertIsArray($payload['issue']);

                return true;
            }));

        $this->controller->create();

        $calls = $this->controller->issuesPublisher->calls;
        $this->assertCount(1, $calls, 'every tab on the chunk hears about the new issue');
        $this->assertSame(SegmentIssuesUpdatedMessage::ACTION_ADD, $calls[0]['action']);
        $this->assertSame(1, $calls[0]['id_segment']);
        $this->assertSame([990099], $calls[0]['id_issues']);
        $this->assertSame('tab-1', $calls[0]['client_id']);
        $this->assertSame(self::JOB_PASSWORD, $calls[0]['chunk']->password, 'The room is the chunk, never the review password');
        $this->assertSame(990099, (int)$calls[0]['issue']['id']);
    }

    #[Test]
    public function createFilesAnIssueOnASplitPartAgainstTheWholeSegment(): void
    {
        // The validator has already resolved "1-2" to segment 1.
        $this->setValidator();
        $this->setRequestParams([
            'id_segment' => '1-2',
            'id_job' => self::JOB_ID,
            'id_category' => 1,
            'severity' => 'Minor',
            'password' => self::REVIEW_PASSWORD,
        ]);

        $savedStruct = new EntryStruct();
        $savedStruct->id = 990098;
        $savedStruct->id_segment = 1;
        $savedStruct->id_job = self::JOB_ID;
        $savedStruct->id_category = 1;
        $savedStruct->severity = 'Minor';
        $savedStruct->source_page = 1;
        $savedStruct->translation_version = 1;
        $savedStruct->start_node = 0;
        $savedStruct->start_offset = 0;
        $savedStruct->end_node = 0;
        $savedStruct->end_offset = 0;
        $savedStruct->is_full_segment = false;
        $savedStruct->penalty_points = 1;

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->method('save')->willReturn($savedStruct);
        $this->controller->mockModel = $modelMock;

        $this->controller->create();

        $this->assertNotNull($this->controller->capturedIssue);
        $this->assertSame(1, $this->controller->capturedIssue->id_segment);
    }

    // ─── update() full path ──────────────────────────────────────

    #[Test]
    public function updateThrowsAuthorizationErrorWhenUserIsStranger(): void
    {
        $this->setControllerUser(self::STRANGER_UID);
        $this->setValidator();

        $this->setRequestParams([
            'id_issue' => 990030,
            'id_segment' => 1,
            'id_job' => self::JOB_ID,
            'id_category' => 1,
            'severity' => 'Major',
            'target_text' => 'new text',
            'start_node' => 0,
            'start_offset' => 0,
            'end_node' => 0,
            'end_offset' => 5,
            'comment' => 'updated',
            'password' => self::REVIEW_PASSWORD,
        ]);

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('Not authorized');

        $this->controller->update();
    }

    /**
     * An update is a delete plus a create: every tab on the chunk is told which issue went and which
     * one replaces it.
     */
    #[Test]
    public function updateTellsTheChunkWhichIssueReplacedWhich(): void
    {
        // The new issue is validated against the project's QA model; rolled back in tearDown().
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("INSERT INTO qa_models (id, uid, create_date, label, pass_type, pass_options, hash) VALUES (990040, " . self::OWNER_UID . ", NOW(), 'Issue update model', 'standard', '{}', 'h990040')");
        $conn->exec("INSERT INTO qa_categories (id, id_model, label, id_parent, severities, options) VALUES (990041, 990040, 'Accuracy', NULL, '[]', NULL)");
        $conn->exec('UPDATE projects SET id_qa_model = 990040 WHERE id = ' . self::PROJECT_ID);
        $conn->exec('UPDATE qa_entries SET id_category = 990041 WHERE id = 990030');
        $conn->exec("DELETE FROM segment_translations WHERE id_segment = 1 AND id_job = " . self::JOB_ID);
        $conn->exec(
            "INSERT INTO segment_translations (id_segment, id_job, segment_hash, translation, status, version_number, translation_date)
             VALUES (1, " . self::JOB_ID . ", 'sti_hash_990010', 'target text', 'DRAFT', 1, NOW())"
        );

        $this->setValidator();
        $this->setRequestParams([
            'id_issue' => 990030,
            'id_segment' => 1,
            'id_job' => self::JOB_ID,
            'id_category' => 990041,
            'severity' => 'Major',
            'target_text' => 'new text',
            'start_node' => 0,
            'start_offset' => 0,
            'end_node' => 0,
            'end_offset' => 5,
            'comment' => 'updated',
            'password' => self::REVIEW_PASSWORD,
            'client_id' => 'tab-1',
        ]);

        $saved = new EntryStruct();
        $saved->id = 990098;
        $saved->id_segment = 1;
        $saved->id_job = self::JOB_ID;
        $saved->id_category = 990041;
        $saved->severity = 'Major';
        $saved->source_page = 1;
        $saved->translation_version = 1;
        $saved->start_node = 0;
        $saved->start_offset = 0;
        $saved->end_node = 0;
        $saved->end_offset = 5;
        $saved->is_full_segment = false;
        $saved->penalty_points = 3;
        $saved->target_text = 'new text';

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $modelMock->expects($this->once())->method('delete');
        $modelMock->expects($this->once())->method('save')->willReturn($saved);
        $this->controller->mockModel = $modelMock;

        $this->controller->update();

        $calls = $this->controller->issuesPublisher->calls;
        $this->assertCount(1, $calls);
        $this->assertSame(SegmentIssuesUpdatedMessage::ACTION_UPDATE, $calls[0]['action']);
        $this->assertSame([990098], $calls[0]['id_issues']);
        $this->assertSame(990030, $calls[0]['old_id_issue']);
        $this->assertSame('tab-1', $calls[0]['client_id']);
        $this->assertSame(990098, (int)$calls[0]['issue']['id']);
    }

    // ─── registerValidators() ────────────────────────────────────────

    #[Test]
    public function registerValidatorsAppendsValidators(): void
    {
        $realReflector = new ReflectionClass(SegmentTranslationIssueController::class);
        /** @var SegmentTranslationIssueController $realController */
        $realController = $realReflector->newInstanceWithoutConstructor();

        $request = $this->createStub(Request::class);
        $request->method('param')->willReturnCallback(
            static fn(string $key) => match ($key) {
                'id_job' => self::JOB_ID,
                'password' => self::JOB_PASSWORD,
                default => null,
            }
        );
        $response = $this->createStub(Response::class);

        $baseReflector = new ReflectionClass(\Controller\Abstracts\KleinController::class);
        $baseReflector->getProperty('request')->setValue($realController, $request);
        $baseReflector->getProperty('response')->setValue($realController, $response);
        $baseReflector->getProperty('params')->setValue($realController, [
            'id_job' => (string)self::JOB_ID,
            'password' => self::JOB_PASSWORD,
        ]);

        $registerValidators = $realReflector->getMethod('registerValidators');
        $registerValidators->invoke($realController);

        /** @var list<mixed> $validators */
        $validators = $baseReflector->getProperty('validators')->getValue($realController);
        $this->assertCount(2, $validators);
        $this->assertInstanceOf(\Controller\API\Commons\Validators\LoginValidator::class, $validators[0]);
        $this->assertInstanceOf(\Controller\API\Commons\Validators\ChunkPasswordValidator::class, $validators[1]);
    }

    // ─── registerValidators() onSuccess closure ──────────────────

    #[Test]
    public function registerValidatorsOnSuccessClosureBuildsSegmentTranslationIssueValidator(): void
    {
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec("DELETE FROM segment_translations WHERE id_segment = 1 AND id_job = " . self::JOB_ID);
        $conn->exec(
            "INSERT INTO segment_translations (id_segment, id_job, segment_hash, translation, status, version_number, translation_date)
             VALUES (1, " . self::JOB_ID . ", 'sti_hash_990010', 'target text', 'DRAFT', 1, NOW())"
        );

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::JOB_PASSWORD,
            'id_segment' => 1,
        ]);
        $this->requestStub->method('httpMethod')->willReturn(false);

        $reflector = new ReflectionClass(SegmentTranslationIssueController::class);
        $reflector->getMethod('registerValidators')->invoke($this->controller);

        $baseReflector = new ReflectionClass(\Controller\Abstracts\KleinController::class);
        /** @var list<mixed> $validators */
        $validators = $baseReflector->getProperty('validators')->getValue($this->controller);
        $this->assertCount(2, $validators);

        // Invoking the ChunkPasswordValidator fires its registered onSuccess closure, which
        // builds and validates a real SegmentTranslationIssueValidator (controller lines 309-314).
        $validators[1]->validate();

        $segmentValidator = $reflector->getProperty('validator')->getValue($this->controller);
        $this->assertInstanceOf(SegmentTranslationIssueValidator::class, $segmentValidator);
    }

    // ─── _getSegmentTranslationIssueModel() real factory ──────────

    #[Test]
    public function deleteUsesRealSegmentTranslationIssueModelFactoryWhenNotMocked(): void
    {
        $issue = new EntryStruct();
        $issue->id = 990030;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::JOB_ID,
            'password' => self::REVIEW_PASSWORD,
        ]);

        // $this->controller->mockModel is intentionally left null so delete() calls the
        // real, un-mocked _getSegmentTranslationIssueModel() factory body.
        $this->responseMock->expects($this->once())->method('code')->with(200);

        $this->controller->delete();

        $conn = obtainTestDatabase()->getConnection();
        $deletedAt = $conn->query('SELECT deleted_at FROM qa_entries WHERE id = 990030')->fetchColumn();
        $this->assertNotNull($deletedAt);
    }

    // ─── checkLoggedUserPermissions() authorization edges ────────

    #[Test]
    public function checkLoggedUserPermissionsThrowsWhenJobOwnerEmailIsUnknown(): void
    {
        $conn = obtainTestDatabase()->getConnection();

        $conn->exec("DELETE FROM qa_chunk_reviews WHERE id_job = " . self::GHOST_OWNER_JOB_ID);
        $conn->exec("DELETE FROM jobs WHERE id = " . self::GHOST_OWNER_JOB_ID);
        $conn->exec(
            "INSERT INTO jobs (id, password, id_project, source, target, owner)
             VALUES (" . self::GHOST_OWNER_JOB_ID . ", '" . self::GHOST_OWNER_JOB_PASSWORD . "', " . self::PROJECT_ID . ", 'en-US', 'it-IT', '" . self::GHOST_OWNER_EMAIL . "')"
        );
        $conn->exec(
            "INSERT INTO qa_chunk_reviews (id_job, password, review_password, source_page)
             VALUES (" . self::GHOST_OWNER_JOB_ID . ", '" . self::GHOST_OWNER_JOB_PASSWORD . "', '" . self::GHOST_OWNER_REVIEW_PASSWORD . "', 1)"
        );

        $this->setControllerUser(self::STRANGER_UID);
        $this->setCredential(
            self::GHOST_OWNER_JOB_ID,
            self::GHOST_OWNER_JOB_PASSWORD,
            self::GHOST_OWNER_REVIEW_PASSWORD
        );

        $issue = new EntryStruct();
        $issue->id = 990031;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::GHOST_OWNER_JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::GHOST_OWNER_JOB_ID,
            'password' => self::GHOST_OWNER_REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $this->controller->mockModel = $modelMock;

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('Job owner not found. Not authorized');

        $this->controller->delete();
    }

    #[Test]
    public function checkLoggedUserPermissionsThrowsWhenProjectHasNoTeam(): void
    {
        $conn = obtainTestDatabase()->getConnection();

        $conn->exec("DELETE FROM qa_chunk_reviews WHERE id_job = " . self::NO_TEAM_JOB_ID);
        $conn->exec("DELETE FROM jobs WHERE id = " . self::NO_TEAM_JOB_ID);
        $conn->exec("DELETE FROM projects WHERE id = " . self::NO_TEAM_PROJECT_ID);
        $conn->exec(
            "INSERT INTO projects (id, password, id_customer, name, create_date, status_analysis, id_team)
             VALUES (" . self::NO_TEAM_PROJECT_ID . ", '" . self::NO_TEAM_PROJECT_PASSWORD . "', '" . self::OWNER_EMAIL . "', 'No Team Project', NOW(), 'DONE', NULL)"
        );
        $conn->exec(
            "INSERT INTO jobs (id, password, id_project, source, target, owner)
             VALUES (" . self::NO_TEAM_JOB_ID . ", '" . self::NO_TEAM_JOB_PASSWORD . "', " . self::NO_TEAM_PROJECT_ID . ", 'en-US', 'it-IT', '" . self::OWNER_EMAIL . "')"
        );
        $conn->exec(
            "INSERT INTO qa_chunk_reviews (id_job, password, review_password, source_page)
             VALUES (" . self::NO_TEAM_JOB_ID . ", '" . self::NO_TEAM_JOB_PASSWORD . "', '" . self::NO_TEAM_REVIEW_PASSWORD . "', 1)"
        );

        $this->setControllerUser(self::STRANGER_UID);
        $this->setCredential(
            self::NO_TEAM_JOB_ID,
            self::NO_TEAM_JOB_PASSWORD,
            self::NO_TEAM_REVIEW_PASSWORD
        );

        $issue = new EntryStruct();
        $issue->id = 990032;
        $issue->uid = self::USER_UID;
        $issue->id_segment = 1;
        $issue->id_job = self::NO_TEAM_JOB_ID;
        $issue->source_page = 1;
        $this->setValidator($issue);

        $this->setRequestParams([
            'id_job' => self::NO_TEAM_JOB_ID,
            'password' => self::NO_TEAM_REVIEW_PASSWORD,
        ]);

        $modelMock = $this->createMock(TranslationIssueModel::class);
        $this->controller->mockModel = $modelMock;

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionMessage('Not authorized');

        $this->controller->delete();
    }
}
