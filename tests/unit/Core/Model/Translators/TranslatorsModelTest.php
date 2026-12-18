<?php

namespace Matecat\Core\Model\Translators;

use InvalidArgumentException;
use Matecat\TestHelpers\AbstractTest;
use Model\DataAccess\IDatabase;
use Model\Jobs\JobDao;
use Model\Jobs\JobStruct;
use Model\Outsource\TranslatedConfirmationStruct;
use Model\Projects\ProjectStruct;
use Model\Translators\TranslatorsModel;
use Model\Users\UserStruct;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use TypeError;

class TranslatorsModelTest extends AbstractTest
{
    private IDatabase $dbStub;
    private PDOStatement $stmtStub;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->dbStub, , $this->stmtStub] = $this->createDatabaseMock();
        $this->stmtStub->method('fetchAll')->willReturn([]);
        $this->stmtStub->method('rowCount')->willReturn(1); // the rotation found its chunk
    }

    private function makeJobStructWithProject(
        ?int $id = 1,
        ?string $password = 'abc123',
        string $source = 'en-US',
        string $target = 'it-IT',
    ): JobStruct {
        $project = new ProjectStruct();
        $project->id = 999;
        $project->name = 'Test Project';

        $job = $this->createStub(JobStruct::class);
        $job->id = $id;
        $job->password = $password;
        $job->source = $source;
        $job->target = $target;
        $job->id_project = 999;

        $job->method('getProject')->willReturn($project);

        return $job;
    }

    private function makeModel(
        ?int $id = 1,
        ?string $password = 'abc123',
    ): TranslatorsModel {
        $job = $this->makeJobStructWithProject(id: $id, password: $password);

        return new TranslatorsModel($job, $this->dbStub);
    }

    #[Test]
    public function constructorThrowsWhenPasswordIsNull(): void
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('password cannot be null');

        $project = new ProjectStruct();
        $project->id = 1;
        $project->name = 'Test';

        $job = $this->createStub(JobStruct::class);
        $job->id = 1;
        $job->password = null;
        $job->method('getProject')->willReturn($project);

        new TranslatorsModel($job, $this->dbStub);
    }

    #[Test]
    public function constructorSetsPropertiesFromJobStruct(): void
    {
        $model = $this->makeModel(id: 42, password: 'testpwd');

        $reflection = new \ReflectionClass($model);

        $idProp = $reflection->getProperty('id_job');
        $this->assertSame(42, $idProp->getValue($model));

        $pwProp = $reflection->getProperty('job_password');
        $this->assertSame('testpwd', $pwProp->getValue($model));
    }

    #[Test]
    public function setDeliveryDateWithIntegerTimestamp(): void
    {
        $model = $this->makeModel();
        $timestamp = 1700000000;

        $result = $model->setDeliveryDate($timestamp);

        $this->assertSame($model, $result);
        $reflection = new \ReflectionProperty($model, 'delivery_date');
        $this->assertSame($timestamp, $reflection->getValue($model));
    }

    #[Test]
    public function setDeliveryDateWithNumericString(): void
    {
        $model = $this->makeModel();

        $model->setDeliveryDate('1700000000');

        $reflection = new \ReflectionProperty($model, 'delivery_date');
        $this->assertSame(1700000000, $reflection->getValue($model));
    }

    #[Test]
    public function setDeliveryDateWithValidDateString(): void
    {
        $model = $this->makeModel();

        $model->setDeliveryDate('2025-06-15 10:00:00');

        $reflection = new \ReflectionProperty($model, 'delivery_date');
        $this->assertSame(strtotime('2025-06-15 10:00:00'), $reflection->getValue($model));
    }

    #[Test]
    public function setDeliveryDateThrowsOnInvalidDateString(): void
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Invalid date string');

        $model = $this->makeModel();
        $model->setDeliveryDate('not-a-valid-date-at-all-xyz');
    }

    #[Test]
    public function setEmailStoresValue(): void
    {
        $model = $this->makeModel();

        $result = $model->setEmail('test@example.com');

        $this->assertSame($model, $result);
        $reflection = new \ReflectionProperty($model, 'email');
        $this->assertSame('test@example.com', $reflection->getValue($model));
    }

    #[Test]
    public function setNewJobPasswordStoresValue(): void
    {
        $model = $this->makeModel();

        $result = $model->setNewJobPassword('newpass');

        $this->assertSame($model, $result);
        $reflection = new \ReflectionProperty($model, 'job_password');
        $this->assertSame('newpass', $reflection->getValue($model));
    }

    #[Test]
    public function setJobOwnerTimezoneStoresValue(): void
    {
        $model = $this->makeModel();

        $result = $model->setJobOwnerTimezone(-5.5);

        $this->assertSame($model, $result);
        $reflection = new \ReflectionProperty($model, 'job_owner_timezone');
        $this->assertSame(-5.5, $reflection->getValue($model));
    }

    #[Test]
    public function setUserInviteStoresUser(): void
    {
        $model = $this->makeModel();

        $user = new UserStruct();
        $user->uid = 100;
        $user->email = 'inviter@example.com';

        $result = $model->setUserInvite($user);

        $this->assertSame($model, $result);
        $reflection = new \ReflectionProperty($model, 'callingUser');
        $this->assertSame($user, $reflection->getValue($model));
    }

    #[Test]
    #[Group('PersistenceNeeded')]
    public function getTranslatorReturnsNullWhenNoTranslatorExists(): void
    {
        $model = $this->makeModel(id: 999999, password: 'nonexistent_pw');

        $result = $model->getTranslator(0);

        $this->assertNull($result);
    }

    #[Test]
    #[Group('PersistenceNeeded')]
    public function updateThrowsWhenCallingUserUidIsNull(): void
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('Calling user uid cannot be null');

        $model = $this->makeModel();

        $user = new UserStruct();
        $user->uid = null;
        $user->email = 'user@example.com';

        $model->setUserInvite($user)
            ->setEmail('translator@example.com')
            ->setDeliveryDate(time() + 86400);

        $model->update();
    }

    #[Test]
    public function updateThrowsWhenTheJobIsAlreadyOutsourced(): void
    {
        // A fresh mock is required: the fetchAll() matcher installed in setUp() cannot be re-stubbed.
        [$dbStub, , $stmtStub] = $this->createDatabaseMock();
        $stmtStub->method('fetchAll')->willReturn([new TranslatedConfirmationStruct()]);

        $model = new TranslatorsModel($this->makeJobStructWithProject(), $dbStub);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The job is outsourced.');
        $this->expectExceptionCode(400);

        $model->update();
    }

    #[Test]
    public function changeJobPasswordRotatesTheCredentialOnTheStruct(): void
    {
        $job = $this->makeJobStructWithProject(password: 'old-pw');
        $model = new TranslatorsModel($job, $this->dbStub);

        $model->changeJobPassword('new-pw');

        self::assertSame('new-pw', $job->password);
    }

    #[Test]
    public function changeJobPasswordGeneratesACredentialWhenNoneIsGiven(): void
    {
        $job = $this->makeJobStructWithProject(password: 'old-pw');
        $model = new TranslatorsModel($job, $this->dbStub);

        $model->changeJobPassword();

        self::assertNotSame('old-pw', $job->password);
        self::assertNotEmpty($job->password);
    }

    /**
     * The credential sweep, which also revokes the socket job room, is queued on the commit and
     * marked critical: a rotated password still answering out of the cache, or a tab still in the
     * job room on it, is a security problem rather than a stale read.
     */
    #[Test]
    public function changeJobPasswordQueuesTheCriticalCredentialSweepOnTheCommit(): void
    {
        $stmtStub = $this->createStub(PDOStatement::class);
        $stmtStub->queryString = '';
        $stmtStub->method('fetchAll')->willReturn([]);
        $stmtStub->method('execute')->willReturn(true);
        // The rotation checks that it renamed the row it read.
        $stmtStub->method('rowCount')->willReturn(1);

        $pdoStub = $this->createStub(PDO::class);
        $pdoStub->method('prepare')->willReturn($stmtStub);

        $dbMock = $this->createMock(IDatabase::class);
        $dbMock->method('getConnection')->willReturn($pdoStub);
        $dbMock->method('transaction')->willReturnCallback(static fn(callable $work) => $work());
        // Queued, not run: the sweep must wait for the commit that makes the new password real.
        $dbMock->expects($this->once())
            ->method('onCommit')
            ->with($this->isCallable(), true);

        (new TranslatorsModel($this->makeJobStructWithProject(password: 'old-pw'), $dbMock))->changeJobPassword('new-pw');
    }

    #[Test]
    public function changeJobPasswordLetsAFailedRotationReachTheTransactionScope(): void
    {
        $failure = new PDOException('write failed');

        $stmtStub = $this->createStub(PDOStatement::class);
        $stmtStub->queryString = '';
        $stmtStub->method('fetchAll')->willReturn([]);

        $pdoStub = $this->createStub(PDO::class);
        // The rotation is the only statement that fails: everything else the constructor and the
        // scope ask for still has to work, or the test would never reach the catch.
        $pdoStub->method('prepare')->willReturnCallback(
            function (string $sql) use ($stmtStub, $failure): PDOStatement {
                if (str_contains($sql, 'UPDATE jobs')) {
                    throw $failure;
                }

                return $stmtStub;
            }
        );
        $dbMock = $this->createMock(IDatabase::class);
        $dbMock->method('getConnection')->willReturn($pdoStub);
        // Runs the body and lets the failure through, which is what the real scope does before it
        // aborts. The abort itself belongs to the scope and is pinned by TransactionScopeTest.
        $dbMock->expects($this->once())
            ->method('transaction')
            ->willReturnCallback(static fn(callable $work) => $work());

        $job = $this->makeJobStructWithProject(password: 'old-pw');
        $model = new TranslatorsModel($job, $dbMock);

        try {
            $model->changeJobPassword('new-pw');
            self::fail('changeJobPassword() should have re-thrown the failure');
        } catch (PDOException $e) {
            self::assertSame($failure, $e);
        }

        // The struct keeps the credential the row still holds.
        self::assertSame('old-pw', $job->password);
    }
}
