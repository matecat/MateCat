<?php

namespace Matecat\Core\Controllers;

use Controller\API\App\TmKeyManagementController;
use Controller\API\Commons\Validators\LoginValidator;
use Klein\HttpStatus;
use Klein\Request;
use Klein\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\AdaptiveEngineFixture;
use Matecat\TestHelpers\ControllerSeedFragments;
use Matecat\TestHelpers\RecordingFakeEngine;
use Model\DataAccess\Database;
use Model\FeaturesBase\FeatureSet;
use Model\TmKeyManagement\MemoryKeyStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use Utils\Logger\MatecatLogger;
use Utils\TmKeyManagement\ClientTmKeyStruct;
use Utils\TmKeyManagement\TmKeyStruct;

/**
 * Real-DB suite for API/App/TmKeyManagementController.
 *
 * Reserved ID block (Playbook §4): base 9004000 (task N=4).
 *   base+1 project (9004001), base+2 job (9004002), base+3 segment (9004003),
 *   base+4 file (9004004), base+5 team (9004005), base+6 user/uid (9004006).
 * Per-suite owner email: ctrltest_9004000@example.org.
 * Clean ONLY by reserved id; never by shared keys.
 */
class TestableTmKeyManagementAppController extends TmKeyManagementController
{
    public function __construct()
    {
    }

    protected function registerValidators(): void
    {
    }

    protected function initDependencies(): void
    {
    }
}

#[AllowMockObjectsWithoutExpectations]
class TmKeyManagementAppControllerTest extends AbstractTest
{
    use ControllerSeedFragments;
    use AdaptiveEngineFixture;

    private const int BASE = 9004000;

    /** @var ReflectionClass<TmKeyManagementController> */
    private ReflectionClass $reflector;
    private TestableTmKeyManagementAppController $controller;
    private Request $requestStub;
    private Response&MockObject $responseMock;

    /**
     * @throws \Throwable
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanFragments(self::BASE);
        $this->cleanAdaptiveEngine(self::BASE);
        $this->seedData();

        $this->controller = new TestableTmKeyManagementAppController();
        $this->reflector = new ReflectionClass(TmKeyManagementController::class);

        $this->requestStub = new Request();
        $this->responseMock = $this->createMock(Response::class);
        // code() is used on the getByUserAndKey 404 branch; make it chainable
        $this->responseMock->method('code')->willReturnSelf();

        $this->setProp('request', $this->requestStub);
        $this->setProp('response', $this->responseMock);
        $this->setProp('database', obtainTestDatabase());
        $this->setProp('logger', $this->createMock(MatecatLogger::class));
        $this->setProp('featureSet', new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));

        $user = new UserStruct();
        $user->uid = $this->userId(self::BASE);
        $user->email = $this->ownerEmail(self::BASE);
        $user->first_name = 'Ctrl';
        $user->last_name = 'Tester';
        $this->setProp('user', $user);
        $this->setProp('userIsLogged', true);
    }

    protected function tearDown(): void
    {
        $this->cleanFragments(self::BASE);
        $this->cleanAdaptiveEngine(self::BASE);
        parent::tearDown();
    }

    private function seedData(): void
    {
        $owner = $this->ownerEmail(self::BASE);
        $this->seedProject(self::BASE, $owner);
        $this->seedFile(self::BASE);
        // job owned by the suite owner; tm_keys empty JSON array
        $this->seedJob(self::BASE, $owner);
        $this->seedUser(self::BASE, $owner);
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
     * @param array<string, string> $params
     *
     * @throws ReflectionException
     */
    private function setRequestParams(array $params): void
    {
        $serverParams = ['REQUEST_URI' => '/api/app/tmkeymanagement', 'REQUEST_METHOD' => 'GET'];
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

    // ─── registerValidators (protected) ───

    /**
     * The Testable subclass overrides registerValidators() as a no-op so the
     * other tests don't require an authenticated Klein request; exercise the
     * real method on a raw (non-overridden) instance instead.
     *
     * @throws \Throwable
     */
    #[Test]
    public function registerValidators_appends_login_validator(): void
    {
        $real = $this->reflector->newInstanceWithoutConstructor();

        $requestProp = $this->reflector->getProperty('request');
        $requestProp->setValue($real, $this->requestStub);

        $validatorsProp = $this->reflector->getProperty('validators');
        $validatorsProp->setValue($real, []);

        $method = $this->reflector->getMethod('registerValidators');
        $method->invoke($real);

        $this->assertCount(1, $validatorsProp->getValue($real));
        $this->assertInstanceOf(LoginValidator::class, $validatorsProp->getValue($real)[0]);
    }

    // ─── sortKeysInTheRightOrder (private) ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_returns_empty_when_no_job_keys(): void
    {
        $key = new ClientTmKeyStruct(['key' => 'abcdef1234567890']);

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$key], []]);

        $this->assertSame([], $result);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_matches_by_exact_key(): void
    {
        $key = new ClientTmKeyStruct(['key' => 'abcdef1234567890', 'name' => 'MyKey']);
        $jobKeyList = [['key' => 'abcdef1234567890']];

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$key], $jobKeyList]);

        $this->assertCount(1, $result);
        $this->assertSame('abcdef1234567890', $result[0]->key);
        $this->assertSame('MyKey', $result[0]->name);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_matches_by_last_five_chars_when_key_differs(): void
    {
        // hidden key (last 5 shared) — controller falls back to suffix match
        $key = new ClientTmKeyStruct(['key' => 'XXXXXXXXXXX67890']);
        $jobKeyList = [['key' => 'abcdef1234567890']];

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$key], $jobKeyList]);

        $this->assertCount(1, $result);
        $this->assertSame('XXXXXXXXXXX67890', $result[0]->key);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_skips_job_key_with_no_matching_user_key(): void
    {
        $key = new ClientTmKeyStruct(['key' => 'aaaaaaaaaaa11111']);
        $jobKeyList = [['key' => 'bbbbbbbbbbb22222']];

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$key], $jobKeyList]);

        $this->assertSame([], $result);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_skips_user_key_with_null_key_value(): void
    {
        $nullKey = new ClientTmKeyStruct(['name' => 'NoKey']);
        $jobKeyList = [['key' => 'ccccccccccc33333']];

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$nullKey], $jobKeyList]);

        $this->assertSame([], $result);
    }

    /**
     * The inverse of what this used to assert.
     *
     * A html_entity_decode over every matched name used to sit in sortKeysInTheRightOrder(), and it
     * existed only to undo the FILTER_SANITIZE_SPECIAL_CHARS that TmKeyManager::sanitize() applied
     * on the way in. Names are stored as typed now, so decoding would corrupt one instead: a
     * resource somebody deliberately called "Foo &amp;amp; Bar" must come back as they wrote it.
     *
     * @throws \Throwable
     */
    #[Test]
    public function sortKeysInTheRightOrder_returns_the_matched_key_name_as_stored(): void
    {
        $key = new ClientTmKeyStruct(['key' => 'ddddddddddd44444', 'name' => 'Foo &amp; Bar']);
        $jobKeyList = [['key' => 'ddddddddddd44444']];

        $result = $this->invokePrivate('sortKeysInTheRightOrder', [[$key], $jobKeyList]);

        $this->assertCount(1, $result);
        $this->assertSame('Foo &amp; Bar', $result[0]->name);
    }

    // ─── getByJob (public action) ───

    // NOTE (corrected): the not-found branch (lines 47-53) and anonymous branch
    // (lines 58-73) both return via response->json()/return; — the previous note
    // claiming they terminate with exit() was stale/incorrect for the current
    // source (verified: no exit() call exists in this method). Both are exercised
    // below with the real IDatabase.

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByJob_returns_404_when_job_not_found(): void
    {
        $this->setRequestParams([
            'id_job' => (string) ($this->jobId(self::BASE) + 500), // no such job seeded
            'password' => 'jobpw',
        ]);

        $status = new HttpStatus(200);
        $this->responseMock->method('status')->willReturn($status);
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertArrayHasKey('errors', $data);
                $this->assertSame(['The job was not found'], $data['errors']);
                return true;
            }));

        $this->controller->getByJob();

        $this->assertSame(404, $status->getCode());
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByJob_anonymous_user_returns_hidden_tm_keys(): void
    {
        $keyValue = 'anonvisiblekey9004000ab';
        $this->seedConnection()->exec(
            "UPDATE jobs SET tm_keys = '[{\"key\":\"$keyValue\",\"name\":\"AnonKey\",\"owner\":true,\"r\":false,\"w\":true}]' WHERE id = " . $this->jobId(self::BASE)
        );

        $this->setProp('userIsLogged', false);

        $this->setRequestParams([
            'id_job' => (string) $this->jobId(self::BASE),
            'password' => 'jobpw',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data) use ($keyValue): bool {
                $this->assertArrayHasKey('tm_keys', $data);
                $this->assertCount(1, $data['tm_keys']);
                $hidden = $data['tm_keys'][0];
                // masked like for a logged-in user without the key: the grants the job really uses, and locked
                $this->assertNotSame($keyValue, $hidden->key);
                $this->assertFalse($hidden->r);
                $this->assertTrue($hidden->w);
                $this->assertTrue($hidden->owner);
                $this->assertTrue($hidden->set_by_other_user);
                return true;
            }));

        $this->controller->getByJob();

        // revert so subsequent tests in this class see the default '[]' tm_keys
        $this->seedConnection()->exec(
            "UPDATE jobs SET tm_keys = '[]' WHERE id = " . $this->jobId(self::BASE)
        );
    }

    /**
     * The OWNER branch is reached via the job's `owner` column (the real
     * jobs-table column holding the job owner's email), which seedJob()
     * already sets to ownerEmail(self::BASE) — the same email as the
     * logged-in user configured in setUp(). No extra seeding is needed to
     * reach controller line 76 (`$this->getUser()->email == $chunk->owner`).
     *
     * To make this a real regression guard (not just line coverage), the job
     * carries one tm_key owned by the logged-in user (memory_keys row seeded
     * under a FRESH uid — see class docblock on Redis caching pitfall).
     * UserKeysModel::getKeys() finds that key in the user's keyring and,
     * because $jobKey->owner is true and the resolved role is OWNER, leaves
     * it untouched (UserKeysModel.php "do Nothing" branch): the key comes
     * back with the plaintext value and owner === true. If the lib fix were
     * reverted to `status_owner`, the OWNER branch would not be reached (the
     * job's status_owner column is unset/'active', not the user's email) and
     * the role would fall through to ROLE_TRANSLATOR, so this key would come
     * back masked with owner === false instead — pinning the fix.
     *
     * @throws \Throwable
     */
    #[Test]
    public function getByJob_owner_returns_tm_keys_payload(): void
    {
        $ownerUid = self::BASE + 13;
        $keyValue = 'ctrlownerkey' . self::BASE;

        $this->seedConnection()->exec(
            'INSERT IGNORE INTO memory_keys (uid, key_value, key_name, key_tm, key_glos, creation_date) '
            . "VALUES ($ownerUid, " . $this->seedConnection()->quote($keyValue) . ", 'CtrlOwnerKey_" . self::BASE . "', 1, 1, NOW())"
        );

        try {
            $jobTmKeys = (string) json_encode([[
                'tm' => true, 'glos' => true, 'owner' => false,
                'uid_transl' => null, 'uid_rev' => null,
                'name' => 'OwnedKey', 'key' => $keyValue,
                'r' => true, 'w' => true, 'r_transl' => true, 'w_transl' => true,
                'r_rev' => true, 'w_rev' => true,
            ]]);
            $this->seedConnection()->exec(
                'UPDATE jobs SET tm_keys = ' . $this->seedConnection()->quote($jobTmKeys)
                . ' WHERE id = ' . $this->jobId(self::BASE)
            );

            $user = new UserStruct();
            $user->uid = $ownerUid;
            $user->email = $this->ownerEmail(self::BASE);
            $user->first_name = 'Ctrl';
            $user->last_name = 'Tester';
            $this->setProp('user', $user);

            $this->setRequestParams([
                'id_job' => (string) $this->jobId(self::BASE),
                'password' => 'jobpw',
            ]);

            // user email == job owner → OWNER role. The seeded key is a NON-owner
            // key (owner:false) present in the user's keyring: as OWNER, getKeys()
            // skips the hideKey() branch (UserKeysModel line 94 requires role !=
            // OWNER) so the real key survives UNMASKED. If the owner-detection fix
            // regressed to $chunk->status_owner, this user would fall through to
            // ROLE_TRANSLATOR and the key would be hideKey()-masked — so asserting
            // the plaintext key value below pins the fix (it fails under the bug).
            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data) use ($keyValue): bool {
                    $this->assertArrayHasKey('tm_keys', $data);
                    $this->assertCount(1, $data['tm_keys']);
                    $key = $data['tm_keys'][0];
                    $this->assertSame($keyValue, $key->key);
                    $this->assertFalse($key->owner);
                    return true;
                }));

            $this->controller->getByJob();
        } finally {
            $this->seedConnection()->exec('DELETE FROM memory_keys WHERE uid = ' . $ownerUid);
            $this->seedConnection()->exec(
                "UPDATE jobs SET tm_keys = '[]' WHERE id = " . $this->jobId(self::BASE)
            );
        }
    }

    /**
     * A key someone else set shows the name it has in the user's keyring, the only one they can change.
     * A key the user set themselves keeps the job name, and so does one with no name in the keyring.
     *
     * @throws \Throwable
     */
    #[Test]
    #[TestWith([false, true, 'Prova', 'Prova'])]
    #[TestWith([false, true, '', 'Job name'])]
    #[TestWith([false, false, 'Prova', 'Job name'])]
    #[TestWith([true, false, 'Prova', 'Prova'])]
    #[TestWith([true, true, 'Prova', 'Job name'])]
    public function getByJob_shows_the_keyring_name_of_a_key_someone_else_set(
        bool $isJobOwner,
        bool $isOwnerKey,
        string $keyringName,
        string $expectedName
    ): void {
        $uid = self::BASE + 14;
        $keyValue = 'ctrlnamedkey' . self::BASE;
        $connection = $this->seedConnection();

        $connection->exec(
            'INSERT INTO memory_keys (uid, key_value, key_name, key_tm, key_glos, creation_date) '
            . "VALUES ($uid, " . $connection->quote($keyValue) . ', ' . $connection->quote($keyringName) . ', 1, 1, NOW())'
        );

        try {
            $jobTmKeys = (string) json_encode([[
                'tm' => true, 'glos' => true, 'owner' => $isOwnerKey,
                'uid_transl' => $isOwnerKey ? null : $uid, 'uid_rev' => null,
                'name' => 'Job name', 'key' => $keyValue,
                'r' => true, 'w' => true, 'r_transl' => true, 'w_transl' => true,
                'r_rev' => null, 'w_rev' => null,
            ]]);
            $connection->exec(
                'UPDATE jobs SET tm_keys = ' . $connection->quote($jobTmKeys) . ' WHERE id = ' . $this->jobId(self::BASE)
            );

            $user = new UserStruct();
            $user->uid = $uid;
            $user->email = $isJobOwner ? $this->ownerEmail(self::BASE) : 'someone_else_9004000@example.org';
            $this->setProp('user', $user);

            $this->setRequestParams([
                'id_job' => (string) $this->jobId(self::BASE),
                'password' => 'jobpw',
            ]);

            $this->responseMock->expects($this->once())
                ->method('json')
                ->with($this->callback(function (array $data) use ($keyValue, $expectedName): bool {
                    $this->assertSame($keyValue, $data['tm_keys'][0]->key);
                    $this->assertSame($expectedName, $data['tm_keys'][0]->name);

                    return true;
                }));

            $this->controller->getByJob();
        } finally {
            $connection->exec('DELETE FROM memory_keys WHERE uid = ' . $uid);
            $connection->exec("UPDATE jobs SET tm_keys = '[]' WHERE id = " . $this->jobId(self::BASE));
        }
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByJob_revisor_role_returns_tm_keys_payload(): void
    {
        // logged-in user whose email != job status_owner; seed a chunk-review
        // row so isRevisionFromIdJobAndPassword() resolves the R1 password to
        // true (controller line 79, via IsJobRevisionValidator/ChunkReviewDao).
        $this->seedChunkReview(self::BASE, 'jobpw', 'revpw');

        $user = new UserStruct();
        $user->uid = $this->userId(self::BASE);
        $user->email = 'someone_else_9004000@example.org';
        $this->setProp('user', $user);

        $this->setRequestParams([
            'id_job' => (string) $this->jobId(self::BASE),
            'password' => 'revpw',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertArrayHasKey('tm_keys', $data);
                $this->assertSame([], $data['tm_keys']);
                return true;
            }));

        $this->controller->getByJob();
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByJob_translator_role_returns_tm_keys_payload(): void
    {
        // logged-in user whose email != job owner and not a revisor → TRANSLATOR
        $user = new UserStruct();
        $user->uid = $this->userId(self::BASE);
        $user->email = 'someone_else_9004000@example.org';
        $this->setProp('user', $user);

        $this->setRequestParams([
            'id_job' => (string) $this->jobId(self::BASE),
            'password' => 'jobpw',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertArrayHasKey('tm_keys', $data);
                $this->assertSame([], $data['tm_keys']);
                return true;
            }));

        $this->controller->getByJob();
    }

    // ─── getByUserAndKey (public action) ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByUserAndKey_returns_404_when_key_absent(): void
    {
        $this->setRequestParams([
            'key' => 'nonexistent_key_for_suite_9004000',
        ]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (array $data): bool {
                $this->assertSame([], $data);
                return true;
            }));

        $this->controller->getByUserAndKey();
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getByUserAndKey_returns_array_when_key_present(): void
    {
        $keyValue = 'ctrlkey9004000abc';
        $this->seedJobKey(self::BASE, $keyValue);

        $this->setRequestParams(['key' => $keyValue]);

        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (mixed $data): bool {
                // _checkForAdaptiveEngines returns a list<string> of engine types;
                // with no adaptive engine licences seeded it is an empty array.
                $this->assertIsArray($data);
                return true;
            }));

        $this->controller->getByUserAndKey();
    }

    // ─── _checkForAdaptiveEngines ───

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function checkForAdaptiveEngines_asks_the_users_own_engine(): void
    {
        $this->seedAdaptiveEngine(self::BASE, $this->userId(self::BASE));

        $this->invokePrivate('_checkForAdaptiveEngines', [$this->memoryKey()]);

        $this->assertTrue(RecordingFakeEngine::$getMemoryIfMineCalled);
    }

    /**
     * @throws ReflectionException
     */
    #[Test]
    public function checkForAdaptiveEngines_ignores_another_users_engine(): void
    {
        $this->seedAdaptiveEngine(self::BASE, $this->userId(self::BASE) + 1);

        $this->assertSame([], $this->invokePrivate('_checkForAdaptiveEngines', [$this->memoryKey()]));
        $this->assertFalse(RecordingFakeEngine::$getMemoryIfMineCalled);
    }

    private function memoryKey(): MemoryKeyStruct
    {
        $memoryKey = new MemoryKeyStruct();
        $memoryKey->uid = $this->userId(self::BASE);
        $memoryKey->tm_key = new TmKeyStruct(['key' => 'ctrlkey9004000abc']);

        return $memoryKey;
    }
}
