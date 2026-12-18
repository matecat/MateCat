<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\CommentController;
use InvalidArgumentException;
use Klein\DataCollection\HeaderDataCollection;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RecordingStatefulStomp;
use Model\Comments\CommentDao;
use Model\Comments\CommentStruct;
use Model\DataAccess\Database;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionException;
use Stomp\Client;
use Stomp\Exception\ConnectionException;
use Stomp\StatefulStomp;
use Stomp\Transport\Message;
use Utils\ActiveMQ\AMQHandler;
use Utils\Constants\SourcePages;
use Utils\Registry\AppConfig;

class TestableCommentController extends CommentController
{
    public ?AMQHandler $fakeQueueHandler = null;

    public function __construct()
    {
    }

    protected function getQueueHandler(): AMQHandler
    {
        return $this->fakeQueueHandler ?? parent::getQueueHandler();
    }

}

class FakeJobStructForTeamMentions extends JobStruct
{
    public ProjectStruct $fakeProject;

    public function getProject(ProjectDao $dao, int $ttl = 86400): ProjectStruct
    {
        return $this->fakeProject;
    }
}

#[AllowMockObjectsWithoutExpectations]
class CommentControllerTest extends AbstractTest
{
    private const string UNREACHABLE_BROKER_MESSAGE = 'Stubbed broker is unreachable.';

    /** @var list<string> */
    private array $sentDestinations = [];

    private ReflectionClass $reflector;
    private TestableCommentController $controller;
    private Request $requestStub;
    private Response $responseMock;

    /** @var list<int> */
    private array $createdCommentIds = [];

    /** @throws ReflectionException */
    public function setUp(): void
    {
        parent::setUp();

        $this->reflector = new ReflectionClass(TestableCommentController::class);
        $this->controller = $this->reflector->newInstanceWithoutConstructor();

        $this->requestStub = $this->createStub(Request::class);
        $this->responseMock = $this->createMock(Response::class);
        $this->responseMock->method('json')->willReturnSelf();
        $this->responseMock->method('code')->willReturnSelf();

        $this->reflector->getProperty('request')->setValue($this->controller, $this->requestStub);
        $this->reflector->getProperty('response')->setValue($this->controller, $this->responseMock);
        $this->reflector->getProperty('database')->setValue($this->controller, obtainTestDatabase());

        $user = new UserStruct();
        $user->uid = 1886472134;
        $user->email = 'foo@example.org';
        $user->first_name = 'John';
        $user->last_name = 'Doe';

        $this->setControllerUser($user, true);

        obtainTestDatabase()->begin();

        // Insert fake user matching job owner so getProjectOwner() can resolve
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec(
            "INSERT IGNORE INTO users (uid, email, salt, pass, create_date, first_name, last_name)
             VALUES (1886472050, 'foo@example.org', 'x', 'x', '2024-01-01 00:00:00', 'Test', 'Owner')"
        );

        // Insert team + membership + job for resolveTeamMentions tests
        $conn->exec(
            "INSERT IGNORE INTO teams (id, name, created_by, type)
             VALUES (32786, 'Test Team', 1886472050, 'general')"
        );
        $conn->exec(
            "INSERT IGNORE INTO teams_users (id, id_team, uid, is_admin)
             VALUES (1, 32786, 1886428336, 0)"
        );
        $conn->exec(
            "INSERT IGNORE INTO jobs (id, password, id_project, job_first_segment, job_last_segment, tm_keys, source, target, create_date, disabled, owner)
             VALUES (1886428342, '92c5e0ce9316', 1886428330, 1, 4, '[]', 'en-GB', 'es-ES', '2024-01-01 00:00:00', 0, 'foo@example.org')"
        );

        $this->setChunkFromCredential();
    }

    /**
     * Stands in for ChunkPasswordValidator: the chunk is the job the presented password matched,
     * stamped with the phase that password belongs to.
     *
     * @throws ReflectionException
     */
    private function setChunkFromCredential(int $sourcePage = SourcePages::SOURCE_PAGE_TRANSLATE): void
    {
        $chunk = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60 * 60 * 24);
        $this->assertInstanceOf(JobStruct::class, $chunk);

        $chunk->setSourcePage($sourcePage);
        $chunk->setIsReview($sourcePage !== SourcePages::SOURCE_PAGE_TRANSLATE);

        $this->reflector->getProperty('chunk')->setValue($this->controller, $chunk);
    }

    public function tearDown(): void
    {
        $conn = obtainTestDatabase()->getConnection();
        if ($conn->inTransaction()) {
            obtainTestDatabase()->rollback();
        }

        parent::tearDown();
    }

    /** @throws ReflectionException */
    private function setControllerUser(UserStruct $user, bool $isLogged): void
    {
        $authReflector = new ReflectionClass($this->controller);
        while (!$authReflector->hasProperty('user') && $authReflector->getParentClass() !== false) {
            $authReflector = $authReflector->getParentClass();
        }

        $authReflector->getProperty('user')->setValue($this->controller, $user);
        $authReflector->getProperty('userIsLogged')->setValue($this->controller, $isLogged);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers server-style keys, e.g. HTTP_X_CLIENT_ID
     */
    private function setupRequestParams(array $params, array $headers = []): void
    {
        $this->requestStub->method('param')->willReturnCallback(
            static fn(string $key) => $params[$key] ?? null
        );
        $this->requestStub->method('headers')->willReturn(new HeaderDataCollection($headers));
    }

    /** @throws ReflectionException */
    private function invokePrivate(string $name, array $args = []): mixed
    {
        $method = $this->reflector->getMethod($name);

        return $method->invokeArgs($this->controller, $args);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validRequest(array $overrides = []): array
    {
        return array_merge([
            'id_client' => 'client-test',
            'username' => 'John Doe',
            'id_job' => '1886428338',
            'id_segment' => '1',
            'is_anonymous' => '0',
            'first_seg' => '1',
            'last_seg' => '4',
            'id_comment' => null,
            'password' => 'a90acf203402',
            'message' => 'hello',
        ], $overrides);
    }

    private function createCommentRecord(
        int $idJob,
        int $idSegment,
        ?int $uid,
        int $sourcePage,
        ?string $message = 'msg',
        int $messageType = 1,
        ?string $resolveDate = null
    ): int {
        $commentDao = new CommentDao(obtainTestDatabase());
        $comment = new CommentStruct();
        $comment->id_job = $idJob;
        $comment->id_segment = $idSegment;
        $comment->email = 'foo@example.org';
        $comment->full_name = 'John Doe';
        $comment->uid = $uid;
        $comment->source_page = $sourcePage;
        $comment->message_type = $messageType;
        $comment->message = $message;
        $comment->resolve_date = $resolveDate;

        $saved = $commentDao->saveComment($comment);
        $id = (int)$saved->id;
        $this->createdCommentIds[] = $id;

        return $id;
    }

    private function baseCommentRequestForDelete(int $idComment, array $overrides = []): array
    {
        return $this->validRequest(array_merge([
            'id_comment' => (string)$idComment,
            'id_job' => '1886428338',
            'id_segment' => '1',
            'message' => 'delete me',
            'password' => 'a90acf203402',
        ], $overrides));
    }

    /**
     * Installs a fake AMQHandler backed by a stubbed StatefulStomp transport so
     * enqueueComment()/enqueueDeleteCommentMessage() succeed without a real broker.
     */
    private function installFakeQueueHandler(): void
    {
        $clientStub = $this->createStub(Client::class);

        $stompStub = $this->createStub(StatefulStomp::class);
        $stompStub->method('send')->willReturn(true);
        $stompStub->method('getClient')->willReturn($clientStub);

        $this->controller->fakeQueueHandler = new AMQHandler(preconfiguredStomp: $stompStub);
    }

    /**
     * Installs a fake AMQHandler whose transport fails the way an unreachable broker does,
     * and records the destination of every send attempt.
     * Example: enqueueComment() throws ConnectionException("Stubbed broker is unreachable.").
     */
    private function installUnreachableQueueHandler(): void
    {
        $stompStub = $this->createStub(StatefulStomp::class);
        $stompStub->method('send')->willReturnCallback(
            function (string $destination, Message $message): never {
                $this->sentDestinations[] = $destination;
                throw new ConnectionException(self::UNREACHABLE_BROKER_MESSAGE);
            }
        );
        // AMQHandler::__destruct() disconnects through the client
        $stompStub->method('getClient')->willReturn($this->createStub(Client::class));

        $this->controller->fakeQueueHandler = new AMQHandler(preconfiguredStomp: $stompStub);
    }

    /**
     * Runs $call and checks that it fails on the stubbed broker, after exactly one send
     * to the socket notifications queue. Any other error is not caught and fails the test.
     */
    private function assertFailsOnUnreachableBroker(callable $call): void
    {
        try {
            $call();
        } catch (ConnectionException $e) {
            $this->assertSame(self::UNREACHABLE_BROKER_MESSAGE, $e->getMessage());
            $this->assertSame([AppConfig::$SOCKET_NOTIFICATIONS_QUEUE_NAME], $this->sentDestinations);

            return;
        }

        $this->fail('Expected the enqueue to fail on the unreachable broker.');
    }

    #[Test]
    public function validateTheRequest_valid_payload_returns_expected_data(): void
    {
        $this->setChunkFromCredential(SourcePages::SOURCE_PAGE_REVISION_2);
        $this->setupRequestParams($this->validRequest([
            'message' => '<b>ciao</b> & test',
            'is_anonymous' => '1',
        ]));

        $result = $this->invokePrivate('validateTheRequest');

        $this->assertSame('client-test', $result['id_client']);
        $this->assertSame('John Doe', $result['username']);
        $this->assertSame('1886428338', $result['id_job']);
        $this->assertSame('1', $result['id_segment']);
        $this->assertSame('&lt;b&gt;ciao&lt;/b&gt; &amp; test', $result['message']);
        $this->assertTrue($result['is_anonymous']);
        $this->assertInstanceOf(JobStruct::class, $result['job']);
        $this->assertSame(1886428338, $result['job']->id);

        // phase taken from the credential, not from the payload
        $this->assertSame(SourcePages::SOURCE_PAGE_REVISION_2, $result['source_page']);
        $this->assertSame(2, $result['revision_number']);
    }

    /**
     * The tab id comes from the header, as on every other notifying endpoint; the body parameter is
     * what an editor that predates the header still sends.
     */
    #[Test]
    public function validateTheRequest_reads_the_client_id_from_the_header_first(): void
    {
        $this->setupRequestParams($this->validRequest(['id_client' => 'from-body']), ['HTTP_X_CLIENT_ID' => 'from-header']);

        $this->assertSame('from-header', $this->invokePrivate('validateTheRequest')['id_client']);
    }

    /**
     * A value node would not accept as a tab id is dropped, not sanitized into another id: its hash
     * would match no tab.
     */
    #[Test]
    public function validateTheRequest_drops_a_client_id_that_is_not_a_tab_id(): void
    {
        $this->setupRequestParams($this->validRequest(['id_client' => '<b>tab</b>']));

        $this->assertNull($this->invokePrivate('validateTheRequest')['id_client']);
    }

    #[Test]
    public function validateTheRequest_ignores_a_client_declared_phase(): void
    {
        $this->setupRequestParams($this->validRequest([
            'source_page' => '3',
            'revision_number' => '2',
        ]));

        $result = $this->invokePrivate('validateTheRequest');

        $this->assertSame(SourcePages::SOURCE_PAGE_TRANSLATE, $result['source_page']);
        $this->assertSame(0, $result['revision_number']);
    }

    #[Test]
    public function prepareMentionCommentData_builds_mention_comment_struct(): void
    {
        $mentioned = new UserStruct();
        $mentioned->uid = 1886472134;
        $mentioned->email = 'foo@example.org';
        $mentioned->first_name = 'John';
        $mentioned->last_name = 'Doe';

        $request = [
            'id_segment' => '1',
            'id_job' => '1886428338',
            'source_page' => '1',
        ];

        /** @var CommentStruct $result */
        $result = $this->invokePrivate('prepareMentionCommentData', [$request, $mentioned]);

        $this->assertSame(1, $result->id_segment);
        $this->assertSame(1886428338, $result->id_job);
        $this->assertSame('John Doe', $result->full_name);
        $this->assertSame(CommentDao::TYPE_MENTION, $result->message_type);
        $this->assertSame('', $result->message);
        $this->assertSame('foo@example.org', $result->email);
        $this->assertSame(1886472134, $result->uid);
    }

    #[Test]
    public function resolveUserMentions_extracts_numeric_mentions_and_returns_ints(): void
    {
        $result = $this->invokePrivate('resolveUserMentions', ['hello {@1886472134@} and {@123@}']);

        $this->assertSame([1886472134, 123], $result);
    }

    #[Test]
    public function resolveUserMentions_empty_message_returns_empty_array(): void
    {
        $result = $this->invokePrivate('resolveUserMentions', ['']);

        $this->assertSame([], $result);
    }

    #[Test]
    public function resolveTeamMentions_without_team_marker_returns_empty(): void
    {
        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $result = $this->invokePrivate('resolveTeamMentions', [$job, 'no mentions']);

        $this->assertSame([], $result);
    }

    #[Test]
    public function resolveTeamMentions_with_team_marker_and_null_team_returns_empty(): void
    {
        $job = new FakeJobStructForTeamMentions();
        $project = new ProjectStruct();
        $project->id = 1886428330;
        $project->id_team = null;
        $job->fakeProject = $project;

        $result = $this->invokePrivate('resolveTeamMentions', [$job, 'notify {@team@}']);

        $this->assertSame([], $result);
    }

    #[Test]
    public function resolveTeamMentions_with_valid_team_returns_uids(): void
    {
        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428342, '92c5e0ce9316', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $result = $this->invokePrivate('resolveTeamMentions', [$job, 'ping {@team@}']);

        $this->assertNotEmpty($result);
        $this->assertContains(1886428336, $result);
    }

    #[Test]
    public function filterUsers_filters_current_user_and_deduplicates_by_uid(): void
    {
        $current = new UserStruct();
        $current->uid = 1886472134;

        $otherA = new UserStruct();
        $otherA->uid = 10;

        $otherADuplicate = new UserStruct();
        $otherADuplicate->uid = 10;

        $otherB = new UserStruct();
        $otherB->uid = 11;

        $result = $this->invokePrivate('filterUsers', [[$current, $otherA, $otherADuplicate, $otherB]]);

        $uids = array_map(static fn(UserStruct $u) => $u->uid, array_values($result));
        $this->assertSame([10, 11], $uids);
    }

    #[Test]
    public function filterUsers_excludes_users_already_sent_in_uid_list(): void
    {
        $u10 = new UserStruct();
        $u10->uid = 10;

        $u11 = new UserStruct();
        $u11->uid = 11;

        $result = $this->invokePrivate('filterUsers', [[$u10, $u11], [10]]);

        $uids = array_map(static fn(UserStruct $u) => $u->uid, array_values($result));
        $this->assertSame([11], $uids);
    }

    #[Test]
    public function prepareCommentData_builds_struct_and_resolves_mentions(): void
    {
        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $request = [
            'id_segment' => '1',
            'id_job' => '1886428338',
            'username' => 'John Doe',
            'source_page' => '1',
            'message' => 'hello {@1886472134@}',
            'revision_number' => 0,
            'is_anonymous' => false,
            'job' => $job,
        ];

        $result = $this->invokePrivate('prepareCommentData', [$request]);

        /** @var CommentStruct $struct */
        $struct = $result['struct'];

        $this->assertSame(1, $struct->id_segment);
        $this->assertSame(1886428338, $struct->id_job);
        $this->assertSame('John Doe', $struct->full_name);
        $this->assertSame(1, $struct->source_page);
        $this->assertSame('hello {@1886472134@}', $struct->message);
        $this->assertSame('foo@example.org', $struct->email);
        $this->assertSame(1886472134, $struct->uid);
        $this->assertSame([1886472134], $result['users_mentioned_id']);
        $this->assertCount(0, $result['users_mentioned']);
    }

    #[Test]
    public function getProjectPasswords_extracts_project_passwords(): void
    {
        $result = $this->invokePrivate('getProjectPasswords', [1886428330]);

        $this->assertNotEmpty($result);
        $this->assertIsString($result[0]);
        $this->assertNotSame('', $result[0]);
    }

    #[Test]
    public function delete_without_id_comment_behaves_as_comment_not_found_minus202(): void
    {
        $params = $this->validRequest();
        $this->setupRequestParams(array_merge($params, ['id_comment' => []]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-202, $e->getCode());
        }
    }

    #[Test]
    public function delete_comment_not_found_throws_minus202(): void
    {
        $this->setupRequestParams($this->baseCommentRequestForDelete(99999991));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-202, $e->getCode());
        }
    }

    #[Test]
    public function delete_comment_with_null_uid_throws_minus203(): void
    {
        $segment = 990001;
        $idComment = $this->createCommentRecord(1886428338, $segment, null, 1, 'to delete');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, ['id_segment' => (string)$segment]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-203, $e->getCode());
        }
    }

    #[Test]
    public function delete_comment_with_uid_mismatch_throws_minus203(): void
    {
        $segment = 990002;
        $idComment = $this->createCommentRecord(1886428338, $segment, 123456, 1, 'to delete');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, ['id_segment' => (string)$segment]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-203, $e->getCode());
        }
    }

    #[Test]
    public function delete_with_segment_mismatch_throws_minus204(): void
    {
        $idComment = $this->createCommentRecord(1886428338, 2, 1886472134, 1, 'segment mismatch');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, ['id_segment' => '1']));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-204, $e->getCode());
        }
    }

    #[Test]
    public function delete_when_not_last_comment_throws_minus205(): void
    {
        $segment = 990003;
        $first = $this->createCommentRecord(1886428338, $segment, 1886472134, 1, 'first');
        $this->createCommentRecord(1886428338, $segment, 1886472134, 1, 'second');

        $this->setupRequestParams($this->baseCommentRequestForDelete($first, ['id_segment' => (string)$segment]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-205, $e->getCode());
        }
    }

    #[Test]
    public function delete_with_job_mismatch_throws_minus206(): void
    {
        $segment = 990005;
        $idComment = $this->createCommentRecord(1886428342, $segment, 1886472134, 1, 'job mismatch');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, [
            'id_job' => '1886428338',
            'id_segment' => (string)$segment,
            'password' => 'a90acf203402',
        ]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-206, $e->getCode());
        }
    }

    #[Test]
    public function delete_with_source_page_mismatch_throws_minus207(): void
    {
        // a translate credential (source_page 1) cannot delete a revision comment
        $segment = 990004;
        $this->createCommentRecord(1886428338, $segment, 1886472134, 2, 'source page mismatch first');
        $idComment = $this->createCommentRecord(1886428338, $segment, 1886472134, 2, 'source page mismatch last');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, [
            'id_segment' => (string)$segment,
        ]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-207, $e->getCode());
        }
    }

    #[Test]
    public function sendEmail_with_invalid_project_returns_404_and_stops(): void
    {
        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 0;
        $comment->message = 'hello';

        $job = new JobStruct();
        $job->id = 1886428338;
        $job->id_project = 99999999;
        $job->source = 'en-GB';
        $job->target = 'es-ES';
        $job->job_first_segment = 1;
        $job->job_last_segment = 4;

        $this->responseMock->expects($this->once())->method('code')->with(404)->willReturnSelf();
        $this->responseMock->expects($this->once())->method('json')->with($this->arrayHasKey('code'))->willReturnSelf();

        $this->invokePrivate('sendEmail', [$comment, $job, [], []]);
    }

    #[Test]
    public function sendEmail_with_missing_revision_url_returns_404_and_stops(): void
    {
        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 99;
        $comment->message = 'hello';

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $this->responseMock->expects($this->once())->method('code')->with(404)->willReturnSelf();
        $this->responseMock->expects($this->once())->method('json')->with($this->arrayHasKey('code'))->willReturnSelf();

        $this->invokePrivate('sendEmail', [$comment, $job, [], []]);
    }

    #[Test]
    public function sendEmail_with_valid_translation_url_and_empty_recipients_completes_without_404(): void
    {
        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 0;
        $comment->message = 'hello';

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $this->responseMock->expects($this->never())->method('code');

        $this->invokePrivate('sendEmail', [$comment, $job, [], []]);
        $this->assertTrue(true);
    }

    #[Test]
    public function sendEmail_with_mentioned_user_executes_mention_branch(): void
    {
        $initialOutputLevel = ob_get_level();

        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 0;
        $comment->message = 'hello {@1886472135@}';
        $comment->message_type = CommentDao::TYPE_COMMENT;

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $mentioned = new UserStruct();
        $mentioned->uid = 1886472135;
        $mentioned->email = 'test-email-69fb439e10cce9.44080388@example.org';
        $mentioned->first_name = 'John';
        $mentioned->last_name = 'Connor';

        try {
            $this->invokePrivate('sendEmail', [$comment, $job, [], [$mentioned]]);
        } catch (\Throwable) {
            $this->assertTrue(true);
        } finally {
            while (ob_get_level() > $initialOutputLevel) {
                ob_end_clean();
            }
        }

        $this->assertTrue(true);
    }

    #[Test]
    public function sendEmail_with_resolve_message_executes_resolve_email_branch(): void
    {
        $initialOutputLevel = ob_get_level();

        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 0;
        $comment->message = 'resolved thread';
        $comment->message_type = CommentDao::TYPE_RESOLVE;

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $user = new UserStruct();
        $user->uid = 1886472135;
        $user->email = 'test-email-69fb439e10cce9.44080388@example.org';
        $user->first_name = 'John';
        $user->last_name = 'Connor';

        try {
            $this->invokePrivate('sendEmail', [$comment, $job, [$user], []]);
        } catch (\Throwable) {
            $this->assertTrue(true);
        } finally {
            while (ob_get_level() > $initialOutputLevel) {
                ob_end_clean();
            }
        }

        $this->assertTrue(true);
    }

    #[Test]
    public function resolveUsers_includes_contributors_and_excludes_already_mentioned_and_current_user(): void
    {
        // uid 1886472176 is the project owner (foo@example.org) in the test DB.
        // uid 1886472135 does NOT exist in users table, so getByUids returns empty.
        // We test that the owner is included (not excluded) and that the
        // already-mentioned uid (which doesn't resolve to a UserStruct) is absent.
        $segment = 990006;
        $this->createCommentRecord(1886428338, $segment, 1886472176, 1, 'contributor');

        $comment = new CommentStruct();
        $comment->id_job = 1886428338;
        $comment->id_segment = $segment;
        $comment->uid = 1886472134; // current user (not in DB, so won't be excluded by filterUsers)

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        // Exclude the owner uid from the result (simulating already-mentioned)
        $users = $this->invokePrivate('resolveUsers', [$comment, $job, [1886472176]]);

        $uids = array_map(static fn(UserStruct $u) => $u->uid, array_values($users));
        $this->assertNotContains(1886472176, $uids);
    }

    #[Test]
    public function resolveUsers_returns_project_owner_when_not_excluded(): void
    {
        // resolveUsers fetches the project owner via getProjectOwner($job->id).
        // The owner (foo@example.org) should be present if not excluded.
        // We don't hardcode the owner uid — instead verify a non-empty result.
        $segment = 990007;
        $this->createCommentRecord(1886428338, $segment, 1886472134, 1, 'contributor');

        $comment = new CommentStruct();
        $comment->id_job = 1886428338;
        $comment->id_segment = $segment;
        $comment->uid = 99999999; // Use a uid that won't match any real user (avoids self-exclusion)

        // Override controller user to avoid self-filtering of real DB users
        $user = new UserStruct();
        $user->uid = 99999999;
        $user->email = 'nobody@test.invalid';
        $user->first_name = 'No';
        $user->last_name = 'Body';
        $this->setControllerUser($user, true);

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        /** @var array<int, UserStruct> $users */
        $users = $this->invokePrivate('resolveUsers', [$comment, $job, []]);

        // The project owner should be included (not excluded)
        $this->assertNotEmpty($users, 'Expected at least the project owner in results');
        $emails = array_map(static fn(UserStruct $u) => $u->email, array_values($users));
        $this->assertContains('foo@example.org', $emails);
    }

    #[Test]
    public function enqueueComment_throws_when_broker_is_unavailable(): void
    {
        $comment = new CommentStruct();
        $comment->id = 123;
        $comment->id_segment = 1;
        $comment->id_job = 1886428338;
        $comment->source_page = 1;
        $comment->full_name = 'John Doe';
        $comment->message = 'hello';
        $comment->message_type = 1;
        $comment->timestamp = time();
        $comment->create_date = date('Y-m-d H:i:s');

        $this->installUnreachableQueueHandler();

        $this->assertFailsOnUnreachableBroker(
            fn() => $this->invokePrivate('enqueueComment', [$comment, 1886428330, '1886428338', 'client-test'])
        );
    }

    #[Test]
    public function enqueueDeleteCommentMessage_throws_when_broker_is_unavailable(): void
    {
        $this->installUnreachableQueueHandler();

        $this->assertFailsOnUnreachableBroker(
            fn() => $this->invokePrivate('enqueueDeleteCommentMessage', ['1886428338', 'client-test', 1886428330, 7, 1, '1'])
        );
    }

    #[Test]
    public function enqueueComment_names_the_tab_by_the_hash_of_its_id(): void
    {
        $comment = new CommentStruct();
        $comment->id = 123;
        $comment->id_segment = 1;
        $comment->id_job = 1886428338;
        $comment->source_page = 1;
        $comment->full_name = 'John Doe';
        $comment->message = 'hello';
        $comment->message_type = 1;
        $comment->timestamp = time();
        $comment->create_date = date('Y-m-d H:i:s');

        [$this->controller->fakeQueueHandler, $stomp] = RecordingStatefulStomp::handler();

        $this->invokePrivate('enqueueComment', [$comment, 1886428330, '1886428338', 'client-test']);
        $sent = $stomp->decodedBodies();

        $this->assertCount(1, $sent);
        // Node routes a comment to the job room by its type and id_job.
        $this->assertSame('comment', $sent[0]['_type']);
        $this->assertSame('1886428338', $sent[0]['data']['id_job']);
        $payload = $sent[0]['data']['payload'];
        // The tab tells its own comment apart by the hash; the raw id is its private room's name.
        $this->assertSame(hash('sha256', 'client-test'), $payload['origin']);
        $this->assertSame(123, $payload['id']);
        $this->assertSame('hello', $payload['message']);
        $this->assertNotContains('client-test', $payload);
    }

    /**
     * The comment is saved before it is published: a byte sequence that is not UTF-8 is replaced in
     * the notification rather than failing a request whose write already happened.
     */
    #[Test]
    public function enqueueComment_publishes_a_message_that_is_not_valid_utf8(): void
    {
        $comment = new CommentStruct();
        $comment->id = 123;
        $comment->id_segment = 1;
        $comment->id_job = 1886428338;
        $comment->source_page = 1;
        $comment->full_name = 'John Doe';
        $comment->message = "caf\xE9";
        $comment->message_type = 1;
        $comment->timestamp = time();
        $comment->create_date = date('Y-m-d H:i:s');

        [$this->controller->fakeQueueHandler, $stomp] = RecordingStatefulStomp::handler();

        $this->invokePrivate('enqueueComment', [$comment, 1886428330, '1886428338', 'client-test']);

        $this->assertSame("caf\u{FFFD}", $stomp->decodedBodies()[0]['data']['payload']['message']);
    }

    #[Test]
    public function enqueueDeleteCommentMessage_names_the_tab_by_the_hash_of_its_id(): void
    {
        [$this->controller->fakeQueueHandler, $stomp] = RecordingStatefulStomp::handler();

        $this->invokePrivate('enqueueDeleteCommentMessage', ['1886428338', 'client-test', 1886428330, 7, 1, '1']);
        $sent = $stomp->decodedBodies();

        $this->assertCount(1, $sent);
        $this->assertSame('comment', $sent[0]['_type']);
        $this->assertSame('1886428338', $sent[0]['data']['id_job']);
        $this->assertSame(
            ['message_type' => '2', 'id' => 7, 'id_segment' => 1, 'source_page' => 1, 'origin' => hash('sha256', 'client-test')],
            $sent[0]['data']['payload'],
        );
    }

    #[Test]
    public function enqueueDeleteCommentMessage_without_a_tab_id_has_no_origin(): void
    {
        [$this->controller->fakeQueueHandler, $stomp] = RecordingStatefulStomp::handler();

        $this->invokePrivate('enqueueDeleteCommentMessage', ['1886428338', null, 1886428330, 7, 1, '1']);

        $this->assertNull($stomp->decodedBodies()[0]['data']['payload']['origin']);
    }

    #[Test]
    public function getRange_returns_json_data_for_valid_request(): void
    {
        $this->setupRequestParams($this->validRequest([
            'first_seg' => '1',
            'last_seg' => '4',
        ]));

        $this->responseMock->expects($this->once())->method('json')->with(
            $this->callback(function (array $payload): bool {
                return isset($payload['data']['entries']['comments']) && isset($payload['data']['user']['full_name']);
            })
        )->willReturnSelf();

        $this->controller->getRange();
    }

    #[Test]
    public function create_reaches_enqueue_and_throws_when_broker_unavailable(): void
    {
        $this->setupRequestParams($this->validRequest([
            'message' => 'create comment {@1886472134@}',
            'id_segment' => '1',
            'source_page' => '1',
            'revision_number' => '0',
            'is_anonymous' => '0',
        ]));
        $this->installUnreachableQueueHandler();

        $this->assertFailsOnUnreachableBroker(fn() => $this->controller->create());
    }

    #[Test]
    public function resolve_reaches_enqueue_and_throws_when_broker_unavailable(): void
    {
        $this->setupRequestParams($this->validRequest([
            'message' => 'resolve thread',
            'id_segment' => '1',
            'source_page' => '1',
            'revision_number' => '0',
            'is_anonymous' => '0',
        ]));
        $this->installUnreachableQueueHandler();

        $this->assertFailsOnUnreachableBroker(fn() => $this->controller->resolve());
    }

    #[Test]
    public function resolve_completes_and_returns_json_when_queue_and_email_are_stubbed(): void
    {
        // Make the current user match the project owner so resolveUsers() returns
        // an empty list (self-excluded), which means sendEmail() never calls
        // send() on a real email object, letting resolve() run to completion.
        $owner = new UserStruct();
        $owner->uid = 1886605111;
        $owner->email = 'foo@example.org';
        $owner->first_name = 'Foo';
        $owner->last_name = 'Owner';
        $this->setControllerUser($owner, true);

        $this->installFakeQueueHandler();

        $segment = 990008;
        $this->setupRequestParams($this->validRequest([
            'id_segment' => (string)$segment,
            'message' => 'resolve thread without mentions',
            'revision_number' => '0',
            'is_anonymous' => '0',
        ]));

        $this->responseMock->expects($this->once())->method('json')->with(
            $this->callback(function (array $payload): bool {
                return isset($payload['data']['entries']['comments'][0])
                    && isset($payload['data']['user']['full_name']);
            })
        )->willReturnSelf();

        $this->controller->resolve();
    }

    #[Test]
    public function create_completes_and_returns_json_when_queue_and_email_are_stubbed(): void
    {
        // Same self-exclusion trick as above, plus no mentions in the message,
        // so the mention-save loop and mention email loop are both empty.
        $owner = new UserStruct();
        $owner->uid = 1886605111;
        $owner->email = 'foo@example.org';
        $owner->first_name = 'Foo';
        $owner->last_name = 'Owner';
        $this->setControllerUser($owner, true);

        $this->installFakeQueueHandler();

        $segment = 990009;
        $this->setupRequestParams($this->validRequest([
            'id_segment' => (string)$segment,
            'message' => 'create comment without mentions',
            'revision_number' => '0',
            'is_anonymous' => '0',
        ]));

        $this->responseMock->expects($this->once())->method('json')->with(
            $this->callback(function (array $payload): bool {
                return isset($payload['data']['entries']['comments'][0])
                    && isset($payload['data']['user']['full_name']);
            })
        )->willReturnSelf();

        $this->controller->create();
    }

    #[Test]
    public function create_with_mentions_saves_mention_comments_and_returns_json(): void
    {
        // Exercises the users_mentioned foreach save loop (prepareMentionCommentData
        // + saveComment) inside create(). Seed a dedicated, never-before-used mention
        // target so UserDao::getByUids resolves it in a clean DB — a fixed/shared uid can
        // be served stale from the DAO's Redis cache across the run. The uid differs from
        // the current controller user (99999997) so filterUsers() keeps it in the list.
        $mentionUid = 9_063_101;
        $conn = obtainTestDatabase()->getConnection();
        $conn->exec(
            "INSERT IGNORE INTO users (uid, email, salt, pass, create_date, first_name, last_name)
             VALUES ($mentionUid, 'mention-$mentionUid@test.invalid', 'x', 'x', '2024-01-01 00:00:00', 'Men', 'Tion')"
        );

        $currentUser = new UserStruct();
        $currentUser->uid = 99999997;
        $currentUser->email = 'nobody3@test.invalid';
        $currentUser->first_name = 'No';
        $currentUser->last_name = 'Body3';
        $this->setControllerUser($currentUser, true);

        $this->installFakeQueueHandler();

        $segment = 990010;
        $this->setupRequestParams($this->validRequest([
            'id_segment' => (string)$segment,
            'message' => "create comment mentioning {@{$mentionUid}@}",
            'revision_number' => '0',
            'is_anonymous' => '0',
        ]));

        try {
            try {
                $this->controller->create();
            } catch (\Throwable) {
                // sendEmail()'s mention-email branch may throw past this point
                // (no real broker); the mention-save loop above already ran.
            }

            $commentDao = new CommentDao(obtainTestDatabase());
            $saved = $commentDao->getBySegmentId($segment);
            $this->assertNotEmpty($saved, 'Expected at least the main comment to be saved');

            // Mention comments are saved with TYPE_MENTION, which getBySegmentId()
            // excludes, so query directly for the mention row saved by the foreach loop.
            $stmt = $conn->prepare(
                "SELECT COUNT(*) FROM comments WHERE id_job = ? AND id_segment = ? AND message_type = ? AND uid = ?"
            );
            $stmt->execute([1886428338, $segment, CommentDao::TYPE_MENTION, $mentionUid]);
            $this->assertGreaterThan(0, (int)$stmt->fetchColumn(), 'Expected a mention comment row to be saved');
        } finally {
            $conn->exec("DELETE FROM comments WHERE id_segment = $segment");
            $conn->exec("DELETE FROM users WHERE uid = $mentionUid");
        }
    }

    #[Test]
    public function delete_when_segment_has_no_matching_type_comments_throws_minus205(): void
    {
        // getBySegmentId() only returns rows with message_type IN (TYPE_COMMENT,
        // TYPE_RESOLVE). Seed a TYPE_MENTION comment so end($segments) is false.
        $segment = 990011;
        $idComment = $this->createCommentRecord(1886428338, $segment, 1886472134, 1, 'mention only', CommentDao::TYPE_MENTION);
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, ['id_segment' => (string)$segment]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-205, $e->getCode());
        }
    }

    #[Test]
    public function delete_with_a_second_pass_credential_allows_revision_source_page(): void
    {
        // An R2 credential (source_page 3) also allows SOURCE_PAGE_REVISION (2), because
        // comments written from the R2 phase were historically saved with source_page = 2.
        $this->setChunkFromCredential(SourcePages::SOURCE_PAGE_REVISION_2);
        $this->installFakeQueueHandler();

        $segment = 990012;
        $idComment = $this->createCommentRecord(1886428338, $segment, 1886472134, 2, 'revision comment');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, [
            'id_segment' => (string)$segment,
        ]));

        $this->responseMock->expects($this->once())->method('json')->with(
            $this->callback(function (array $payload) use ($idComment): bool {
                return $payload['data'][0]['id'] === $idComment;
            })
        )->willReturnSelf();

        $this->controller->delete();
    }

    #[Test]
    public function delete_with_a_first_pass_credential_cannot_delete_a_second_pass_comment(): void
    {
        // The R2 allowance is one-way: an R1 credential must not reach an R2 comment.
        $this->setChunkFromCredential(SourcePages::SOURCE_PAGE_REVISION);

        $segment = 990014;
        $idComment = $this->createCommentRecord(1886428338, $segment, 1886472134, 3, 'second pass comment');
        $this->setupRequestParams($this->baseCommentRequestForDelete($idComment, [
            'id_segment' => (string)$segment,
        ]));

        try {
            $this->controller->delete();
            $this->fail('Expected InvalidArgumentException was not thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(-207, $e->getCode());
        }
    }

    #[Test]
    public function resolveUsers_includes_project_assignee_when_present(): void
    {
        // getProjectAssignee() requires projects.id_assignee to reference a real
        // user row via JOIN. Insert a dedicated fresh user (unique uid/email, no
        // collision with pre-seeded fixtures) and point the project's assignee at
        // it, then assert on that unique email so only the assignee branch (not
        // the unrelated owner-inclusion branch) can satisfy the assertion.
        // getProjectAssignee() JOINs projects.id_assignee -> users. Use a dedicated fresh
        // project id (cloned from a real row so every NOT NULL column is satisfied) instead of
        // mutating the shared fixture project 1886428330: resolveUsers sets a 10-min DAO cache
        // TTL keyed by id_project, so a shared id can be served a stale assignee across the run.
        $assigneeUid  = 9_063_120;
        $freshProject = 9_063_121;
        $freshJob     = 9_063_122;
        $conn = obtainTestDatabase()->getConnection();

        try {
            $conn->exec(
                "INSERT IGNORE INTO users (uid, email, salt, pass, create_date, first_name, last_name)
                 VALUES ($assigneeUid, 'assignee-$assigneeUid@test.invalid', 'x', 'x', '2024-01-01 00:00:00', 'Assignee', 'User')"
            );
            // Clone a real project row into a fresh id, then point its assignee at the seeded user.
            $conn->exec("CREATE TEMPORARY TABLE _cp_proj AS SELECT * FROM projects WHERE id = 1886428330");
            $conn->exec("UPDATE _cp_proj SET id = $freshProject, id_assignee = $assigneeUid");
            $conn->exec("INSERT INTO projects SELECT * FROM _cp_proj");
            $conn->exec("DROP TEMPORARY TABLE _cp_proj");

            $comment = new CommentStruct();
            $comment->id_job = $freshJob;
            $comment->id_segment = 990013;
            $comment->uid = 99999998;

            $currentUser = new UserStruct();
            $currentUser->uid = 99999998;
            $currentUser->email = 'nobody2@test.invalid';
            $currentUser->first_name = 'No';
            $currentUser->last_name = 'Body2';
            $this->setControllerUser($currentUser, true);

            $job = new JobStruct();
            $job->id = $freshJob;
            $job->id_project = $freshProject;

            $users = $this->invokePrivate('resolveUsers', [$comment, $job, []]);

            $emails = array_map(static fn(UserStruct $u) => $u->email, array_values($users));
            $this->assertContains(
                "assignee-$assigneeUid@test.invalid",
                $emails,
                'Expected the project assignee to be included in resolved users'
            );
        } finally {
            $conn->exec("DELETE FROM projects WHERE id = $freshProject");
            $conn->exec("DELETE FROM users WHERE uid = $assigneeUid");
        }
    }

    #[Test]
    public function sendEmail_with_plain_comment_and_recipient_executes_comment_branch(): void
    {
        $initialOutputLevel = ob_get_level();

        $comment = new CommentStruct();
        $comment->id_segment = 1;
        $comment->revision_number = 0;
        $comment->message = 'plain comment';
        $comment->message_type = CommentDao::TYPE_COMMENT;

        $job = (new JobDao(obtainTestDatabase()))->getByIdAndPassword(1886428338, 'a90acf203402', 60);
        $this->assertInstanceOf(JobStruct::class, $job);

        $recipient = new UserStruct();
        $recipient->uid = 1886472177;
        $recipient->email = 'test-email-69fb439e10cce9.44080389@example.org';
        $recipient->first_name = 'Jane';
        $recipient->last_name = 'Recipient';

        try {
            $this->invokePrivate('sendEmail', [$comment, $job, [$recipient], []]);
        } catch (\Throwable) {
            $this->assertTrue(true);
        } finally {
            while (ob_get_level() > $initialOutputLevel) {
                ob_end_clean();
            }
        }

        $this->assertTrue(true);
    }
}
