<?php

namespace Matecat\Core\Controllers;

use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\JobRestructureLock;
use Controller\API\V2\ChangePasswordController;
use Exception;
use InvalidArgumentException;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Matecat\TestHelpers\FakeLockRedisClient;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\LQA\ChunkReviewDao;
use Model\LQA\ChunkReviewStruct;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;
use Utils\ActiveMQ\JobRoomRevoker;
use Utils\ActiveMQ\SocketRooms;
use Utils\Logger\MatecatLogger;

/**
 * Reserved ID block (Playbook §4): base = 9_032_000 (task N=32).
 *   base+1 project, base+2 job, base+3 segment, base+4 file,
 *   base+5 team, base+6 user/uid, base+12 teams_users row.
 * Per-suite owner email: ctrltest_9032000@example.org (never shared test@example.org).
 */
class TestableChangePasswordController extends ChangePasswordController
{
    public FakeLockRedisClient $redis;

    public function __construct()
    {
        $this->redis = new FakeLockRedisClient();
    }

    /** Runs once the caller is authorized and before the job is held: a request committing in that window. */
    public ?\Closure $beforeTheJobIsHeld = null;

    protected function restructureLock(): JobRestructureLock
    {
        if ($this->beforeTheJobIsHeld !== null) {
            ($this->beforeTheJobIsHeld)();
        }

        return new JobRestructureLock($this->redis);
    }

    protected function registerValidators(): void
    {
    }

    /** @var list<array<string, mixed>> the job room revocations, as they would reach the socket queue */
    public array $revocations = [];

    protected function jobRoomRevoker(): JobRoomRevoker
    {
        return new JobRoomRevoker(function (array $message): void {
            $this->revocations[] = $message;
        }, $this->logger);
    }
}

#[AllowMockObjectsWithoutExpectations]
class ChangePasswordControllerTest extends AbstractTest
{
    use ControllerSeedFragments;

    private const int BASE = 9_032_000;
    private const string PROJECT_PASSWORD = 'cp_projpw';

    /** @var ReflectionClass<ChangePasswordController> */
    private ReflectionClass $reflector;
    private TestableChangePasswordController $controller;
    private Request $requestStub;
    private Response&MockObject $responseMock;

    /**
     * @throws Throwable
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanFragments(self::BASE);
        $this->seedTestData();

        $this->controller = new TestableChangePasswordController();
        $this->reflector = new ReflectionClass(ChangePasswordController::class);

        $this->requestStub = new Request();
        $this->responseMock = $this->createMock(Response::class);

        $this->setProp('request', $this->requestStub);
        $this->setProp('response', $this->responseMock);

        $user = new UserStruct();
        $user->uid = $this->userId(self::BASE);
        $user->email = $this->ownerEmail(self::BASE);
        $user->first_name = 'Ctrl';
        $user->last_name = 'Tester';
        $this->setProp('user', $user);

        $this->setProp('logger', $this->createMock(MatecatLogger::class));
        $this->setProp('featureSet', new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));
        $this->setProp('database', obtainTestDatabase());
    }

    protected function tearDown(): void
    {
        $this->cleanFragments(self::BASE);
        parent::tearDown();
    }

    private const string JOB_PASSWORD = 'cp_jobpw';

    private function seedTestData(): void
    {
        $owner = $this->ownerEmail(self::BASE);
        $this->seedUser(self::BASE, $owner);
        $this->seedTeam(self::BASE);
        $this->seedMembership(self::BASE);
        $this->seedProject(self::BASE, $owner, self::PROJECT_PASSWORD);
        $this->seedFile(self::BASE);
        $this->seedSegment(self::BASE);
        $this->seedJob(self::BASE, $owner, self::JOB_PASSWORD);
        $this->seedSegmentTranslation(self::BASE);
    }

    /**
     * @throws ReflectionException
     */
    private function setProp(string $name, mixed $value): void
    {
        $prop = $this->reflector->getProperty($name);
        $prop->setValue($this->controller, $value);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @throws ReflectionException
     */
    private function setRequestParams(array $params): void
    {
        $serverParams = ['REQUEST_URI' => '/api/v2/jobs/change-password', 'REQUEST_METHOD' => 'POST'];
        $this->requestStub = new Request($params, [], [], $serverParams);
        $this->setProp('request', $this->requestStub);
    }

    /**
     * @param array<int, mixed> $args
     *
     * @throws ReflectionException
     */
    private function invokePrivate(string $method, array $args = []): mixed
    {
        $m = $this->reflector->getMethod($method);

        return $m->invoke($this->controller, ...$args);
    }

    // ─── changePassword() validation failures ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_throws_when_id_is_empty(): void
    {
        $this->setRequestParams(['password' => 'somepass']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required parameters [`id `, `password`]');

        $this->controller->changePassword();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_throws_when_password_is_empty(): void
    {
        $this->setRequestParams(['id' => '123']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required parameters [`id `, `password`]');

        $this->controller->changePassword();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_throws_when_undo_without_new_password(): void
    {
        $this->setRequestParams([
            'id' => '123',
            'password' => 'oldpass',
            'undo' => 'true',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required parameters [`new_password`]');

        $this->controller->changePassword();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_throws_when_the_password_matches_no_phase_of_the_job(): void
    {
        // The password decides what is rotated, so one that matches neither the job nor any review
        // row of it rotates nothing — a client-declared revision_number cannot stand in for it
        // (GHSA-7q94-2fmr-3p42).
        $this->setRequestParams([
            'id' => '123',
            'password' => 'oldpass',
            'revision_number' => '1',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Job not found');

        $this->controller->changePassword();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_throws_on_invalid_res(): void
    {
        $this->setRequestParams([
            'id' => '123',
            'password' => 'oldpass',
            'res' => 'bogus',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value for parameter `res`. Allowed values [`prj`, `job`]');

        $this->controller->changePassword();
    }

    // ─── changePassword() happy path: project password change ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_project_returns_payload_with_id_and_new_pwd(): void
    {
        $projectId = $this->projectId(self::BASE);

        $this->setRequestParams([
            'res' => 'prj',
            'id' => (string) $projectId,
            'password' => self::PROJECT_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->changePassword();

        $this->assertIsArray($captured);
        $this->assertSame((string) $projectId, $captured['id']);
        $this->assertSame(self::PROJECT_PASSWORD, $captured['old_pwd']);
        $this->assertArrayHasKey('new_pwd', $captured);
        $this->assertNotEmpty($captured['new_pwd']);
        $this->assertNotSame(self::PROJECT_PASSWORD, $captured['new_pwd']);

        // Verify the password was actually persisted under the new value.
        $reloaded = (new ProjectDao(obtainTestDatabase()))
            ->findByIdAndPassword($projectId, $captured['new_pwd']);
        $this->assertInstanceOf(ProjectStruct::class, $reloaded);
        $this->assertSame($projectId, $reloaded->id);

        // The project password lets no socket into a job room: there is nothing to revoke.
        $this->assertSame([], $this->controller->revocations);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_project_undo_uses_supplied_new_password(): void
    {
        $projectId = $this->projectId(self::BASE);
        $explicitNewPwd = 'cp_undo_pwd';

        $this->setRequestParams([
            'res' => 'prj',
            'id' => (string) $projectId,
            'password' => self::PROJECT_PASSWORD,
            'undo' => 'true',
            'new_password' => $explicitNewPwd,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->changePassword();

        $this->assertIsArray($captured);
        $this->assertSame($explicitNewPwd, $captured['new_pwd']);
        $this->assertSame(self::PROJECT_PASSWORD, $captured['old_pwd']);
    }

    // ─── changePassword() happy path: job password change ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_returns_payload_and_persists_new_password(): void
    {
        $jobId = $this->jobId(self::BASE);

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->changePassword();

        $this->assertIsArray($captured);
        $this->assertSame((string) $jobId, $captured['id']);
        $this->assertSame(self::JOB_PASSWORD, $captured['old_pwd']);
        $this->assertNotEmpty($captured['new_pwd']);

        $reloaded = (new \Model\Jobs\JobDao(obtainTestDatabase()))
            ->getByIdAndPassword($jobId, $captured['new_pwd']);
        $this->assertInstanceOf(\Model\Jobs\JobStruct::class, $reloaded);
        $this->assertSame($jobId, $reloaded->id);

        $this->assertSame([$this->roomRevokedFor($jobId)], $this->revocationsWithoutTheirTime());
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_refuses_a_chunk_renamed_before_the_job_was_held(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->setRequestParams(['res' => 'job', 'id' => (string) $jobId, 'password' => self::JOB_PASSWORD]);

        $this->controller->beforeTheJobIsHeld = function () use ($jobId): void {
            obtainTestDatabase()->getConnection()
                ->prepare("UPDATE jobs SET password = 'cp_moved' WHERE id = ? AND password = ?")
                ->execute([$jobId, self::JOB_PASSWORD]);
        };
        $this->responseMock->expects($this->never())->method('json');

        try {
            $this->controller->changePassword();
            self::fail('a rotation that renames nothing must be refused');
        } catch (ConflictError $e) {
            self::assertSame('This job was changed by another request, reload it and try again', $e->getMessage());
        }

        self::assertSame([], $this->controller->redis->keys, 'the job is released');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_review_refuses_a_review_row_renamed_before_the_job_was_held(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedChunkReview(self::BASE, self::JOB_PASSWORD, 'cp_revpw', 2);
        $this->setRequestParams(['res' => 'job', 'id' => (string) $jobId, 'password' => 'cp_revpw']);

        $this->controller->beforeTheJobIsHeld = function () use ($jobId): void {
            obtainTestDatabase()->getConnection()
                ->prepare("UPDATE qa_chunk_reviews SET review_password = 'cp_revmoved' WHERE id_job = ? AND review_password = 'cp_revpw'")
                ->execute([$jobId]);
        };
        $this->responseMock->expects($this->never())->method('json');

        $this->expectException(ConflictError::class);
        $this->controller->changePassword();
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_revision_updates_review_password(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedChunkReview(self::BASE, self::JOB_PASSWORD, 'cp_revpw', 2);

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => 'cp_revpw',
            'revision_number' => '1',
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->changePassword();

        $this->assertIsArray($captured);
        $this->assertSame((string) $jobId, $captured['id']);
        $this->assertSame('cp_revpw', $captured['old_pwd']);
        $this->assertNotEmpty($captured['new_pwd']);

        // A review password lets a tab into the same job room as the translate one.
        $this->assertSame([$this->roomRevokedFor($jobId)], $this->revocationsWithoutTheirTime());
    }

    /**
     * The revocations the rotation published, without the time each was stamped with.
     *
     * @return list<array<string, mixed>>
     */
    private function revocationsWithoutTheirTime(): array
    {
        return array_map(static fn(array $message): array => [
            '_type' => $message['_type'],
            'room' => $message['data']['room'],
            'payload' => $message['data']['payload'],
        ], $this->controller->revocations);
    }

    /**
     * The message that drops every socket from the job room.
     *
     * @return array<string, mixed>
     */
    private function roomRevokedFor(int $jobId): array
    {
        return [
            '_type' => 'job_room_revoked',
            'room' => SocketRooms::job($jobId),
            'payload' => ['id_job' => $jobId],
        ];
    }

    #[Test]
    public function changeThePassword_job_throws_when_job_not_found(): void
    {
        $user = $this->controller->getUser();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Job not found');

        $this->invokePrivate('changeThePassword', [
            $user,
            'job',
            $this->jobId(self::BASE),
            'wrong_job_password_zzz',
            'whatever_new',
            null,
        ]);
    }

    // ─── the per-job restructure lock ───

    /**
     * A merge reading the chunk passwords while this rotation runs would sweep the credentials it read
     * and miss the one renamed here: the rotation holds the job, and lets it go once swept.
     *
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_holds_the_job_and_releases_it_after(): void
    {
        $jobId = $this->jobId(self::BASE);

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => self::JOB_PASSWORD,
        ]);

        $this->controller->changePassword();

        $this->assertSame(
            ['set job_restructure:' . $jobId, 'del job_restructure:' . $jobId],
            $this->controller->redis->log
        );
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_revision_holds_the_job_and_releases_it_after(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedChunkReview(self::BASE, self::JOB_PASSWORD, 'cp_revpw', 2);

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => 'cp_revpw',
        ]);

        $this->controller->changePassword();

        $this->assertSame(
            ['set job_restructure:' . $jobId, 'del job_restructure:' . $jobId],
            $this->controller->redis->log
        );
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_answers_conflict_and_rotates_nothing_while_the_job_is_held(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->controller->redis->keys['job_restructure:' . $jobId] = 1;

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => self::JOB_PASSWORD,
        ]);

        try {
            $this->controller->changePassword();
            $this->fail('a held job must be refused');
        } catch (ConflictError) {
        }

        $this->assertInstanceOf(
            JobStruct::class,
            (new JobDao(obtainTestDatabase()))->getByIdAndPassword($jobId, self::JOB_PASSWORD),
            'the password must not have been rotated'
        );
        $this->assertSame([], $this->controller->redis->deleted, 'the holder keeps its lock');
    }

    /**
     * The rotation fails after the job was taken: the transaction rolls back and the job is let go.
     * A review row on source page 1 matches the password but names no revision phase, which makes the
     * review branch throw once it holds the job.
     *
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_releases_the_job_when_the_rotation_fails(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedChunkReview(self::BASE, self::JOB_PASSWORD, 'cp_revpw', 1);

        $this->setRequestParams([
            'res' => 'job',
            'id' => (string) $jobId,
            'password' => 'cp_revpw',
        ]);

        try {
            $this->controller->changePassword();
            $this->fail('a review row outside every revision phase must fail the rotation');
        } catch (Exception $e) {
            $this->assertSame('The matched review row does not belong to a revision phase', $e->getMessage());
        }

        $this->assertSame(
            ['set job_restructure:' . $jobId, 'del job_restructure:' . $jobId],
            $this->controller->redis->log
        );
        $this->assertSame([], $this->controller->redis->keys);
    }

    /**
     * A password that opens nothing must not hold the job: anyone logged in could otherwise keep its
     * owner from splitting it.
     *
     * @throws Throwable
     */
    #[Test]
    public function changeThePassword_job_not_found_never_takes_the_job(): void
    {
        try {
            $this->invokePrivate('changeThePassword', [
                $this->controller->getUser(),
                'job',
                $this->jobId(self::BASE),
                'wrong_job_password_zzz',
                'whatever_new',
            ]);
            $this->fail('an unknown password must be refused');
        } catch (Exception $e) {
            $this->assertSame('Job not found', $e->getMessage());
        }

        $this->assertSame([], $this->controller->redis->log);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_project_does_not_take_any_job(): void
    {
        $this->setRequestParams([
            'res' => 'prj',
            'id' => (string) $this->projectId(self::BASE),
            'password' => self::PROJECT_PASSWORD,
        ]);

        $this->controller->changePassword();

        $this->assertSame([], $this->controller->redis->log);
    }

    // ─── changeThePassword() / checkUserPermissions() failure branches ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function changeThePassword_project_throws_not_found_for_wrong_password(): void
    {
        $user = $this->controller->getUser();

        $this->expectException(\Model\Exceptions\NotFoundException::class);

        $this->invokePrivate('changeThePassword', [
            $user,
            'prj',
            $this->projectId(self::BASE),
            'wrong_password_zzz',
            'whatever_new',
            null,
        ]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function checkUserPermissions_throws_when_user_not_in_team(): void
    {
        $projectId = $this->projectId(self::BASE);
        $project = (new ProjectDao(obtainTestDatabase()))
            ->findByIdAndPassword($projectId, self::PROJECT_PASSWORD);

        $stranger = new UserStruct();
        $stranger->uid = self::BASE + 999;
        $stranger->email = 'stranger_' . self::BASE . '@example.org';

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The logged user does not belong to the right team');

        $this->invokePrivate('checkUserPermissions', [$project, $stranger]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function checkUserPermissions_passes_for_team_member(): void
    {
        $projectId = $this->projectId(self::BASE);
        $project = (new ProjectDao(obtainTestDatabase()))
            ->findByIdAndPassword($projectId, self::PROJECT_PASSWORD);

        $user = $this->controller->getUser();

        // No exception => member permitted. Reflection invoke returns null (void).
        $result = $this->invokePrivate('checkUserPermissions', [$project, $user]);
        $this->assertNull($result);
    }

    // ─── cache invalidation: the replaced credential must stop resolving at once ───

    /**
     * Changing a password is how a translator is shut out of the editor, so the reads the editor
     * authenticates through cannot keep serving the replaced credential until their TTL expires
     * (callers cache them for up to a day).
     *
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_evicts_the_cached_translate_password(): void
    {
        $jobId = $this->jobId(self::BASE);
        $jDao = new JobDao(obtainTestDatabase());

        // Misses are cached too, so the assertions at the end of this test would otherwise leave the
        // key holding a miss for a day and poison the next run: start from a cold key.
        $cold = new JobStruct();
        $cold->id = $jobId;
        $cold->password = self::JOB_PASSWORD;
        $jDao->destroyCache($cold);

        $this->assertInstanceOf(
            JobStruct::class,
            $jDao->getByIdAndPassword($jobId, self::JOB_PASSWORD, 86400),
            'precondition: the credential resolves and is now cached'
        );

        $this->setRequestParams([
            'res'      => 'job',
            'id'       => (string)$jobId,
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use (&$captured): bool {
                $captured = $data;

                return true;
            }));

        $this->controller->changePassword();

        $this->assertIsArray($captured);
        $this->assertNull($jDao->getByIdAndPassword($jobId, self::JOB_PASSWORD, 86400));
        $this->assertInstanceOf(
            JobStruct::class,
            $jDao->getByIdAndPassword($jobId, $captured['new_pwd'], 86400)
        );
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function changePassword_job_revision_evicts_the_cached_review_password(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedChunkReview(self::BASE, self::JOB_PASSWORD, 'cp_revpw', 2);

        $crDao = new ChunkReviewDao(obtainTestDatabase());

        // see the note above: the closing assertions cache a miss on these keys
        $crDao->destroyCachesByJobAndPassword($jobId, 'cp_revpw');

        $this->assertInstanceOf(
            ChunkReviewStruct::class,
            $crDao->findByReviewPasswordAndJobId('cp_revpw', $jobId, 3600),
            'precondition: the review credential resolves and is now cached'
        );

        $this->setRequestParams([
            'res'      => 'job',
            'id'       => (string)$jobId,
            'password' => 'cp_revpw',
        ]);

        $this->responseMock->expects($this->once())->method('json');

        $this->controller->changePassword();

        $this->assertNull($crDao->findByReviewPasswordAndJobId('cp_revpw', $jobId, 3600));
    }

    /**
     * The production seam, which the Testable subclass replaces: a password rotation revokes the job
     * room through the socket queue.
     *
     * @throws ReflectionException
     */
    #[Test]
    public function jobRoomRevoker_revokes_through_the_socket_queue(): void
    {
        $seam = new ReflectionMethod(ChangePasswordController::class, 'jobRoomRevoker');

        $this->assertEquals(JobRoomRevoker::onSocketQueue(), $seam->invoke($this->controller));
    }
}
