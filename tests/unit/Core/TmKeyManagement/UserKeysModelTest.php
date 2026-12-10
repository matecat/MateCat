<?php

namespace Matecat\Core\TmKeyManagement;

use Exception;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\CapturesNamedLogs;
use Model\DataAccess\IDatabase;
use Model\TmKeyManagement\MemoryKeyDao;
use Model\TmKeyManagement\MemoryKeyStruct;
use Model\TmKeyManagement\UserKeysModel;
use Model\Users\UserStruct;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception as MockObjectException;
use TypeError;
use Utils\TmKeyManagement\ClientTmKeyStruct;
use Utils\TmKeyManagement\Filter;
use Utils\TmKeyManagement\TmKeyStruct;

class UserKeysModelTest extends AbstractTest
{
    use CapturesNamedLogs;

    private const int ME = 9_937_201;
    private const int OTHER = 9_937_202;

    private const string OWNER_KEY = 'a0a0a0a0a0a0a0a0a0a1';
    private const string ADDED_KEY = 'b0b0b0b0b0b0b0b0b0b2';
    private const string UNRELATED_KEY = 'c0c0c0c0c0c0c0c0c0c3';

    protected function setUp(): void
    {
        parent::setUp();
        // the keyring rows a test adds are rolled back by AbstractTest::tearDown()
        obtainTestDatabase()->begin();
    }

    /**
     * When the user's keyring cannot be read, getKeys() logs the error and goes on with an empty
     * keyring: the job keys are still returned, masked, as for a user with no keys.
     *
     * @throws Exception
     * @throws MockObjectException
     * @throws TypeError
     */
    #[Test]
    public function getKeysLogsTheErrorAndReturnsTheJobKeysWhenTheKeyringCannotBeRead(): void
    {
        $log = $this->captureLog('engines');

        $database = $this->createStub(IDatabase::class);
        $database->method('getConnection')->willThrowException(new PDOException('Keyring read failed'));

        $model = new UserKeysModel(new UserStruct(['uid' => 9_937_101]), $database);

        $keys = $model->getKeys('[{"key":"0123456789abcdef0123","name":"Job key","r":true,"w":true,"owner":true}]');

        $this->assertTrue($log->hasErrorThatContains('Keyring read failed'));
        $this->assertSame([], $keys['totals']);
        $this->assertCount(1, $keys['job_keys']);
        // An owner key stays an owner key, with the grants the owner chose.
        $this->assertTrue($keys['job_keys'][0]->owner);
        $this->assertTrue($keys['job_keys'][0]->r);
        $this->assertTrue($keys['job_keys'][0]->w);
        // Only the last characters stay readable.
        $this->assertSame('***************f0123', $keys['job_keys'][0]->key);
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function theJobOwnerSeesTheirOwnKeyWithTheGrantsTheyChose(): void
    {
        $this->addToKeyring(self::ME, self::OWNER_KEY);

        $key = $this->onlyJobKey(Filter::OWNER, [$this->ownerKey(r: false, w: true)]);

        $this->assertSame(self::OWNER_KEY, $key->key);
        $this->assertTrue($key->owner);
        $this->assertFalse($key->r);
        $this->assertTrue($key->w);
    }

    /**
     * A key a translator added to the job, which the job owner also holds (e.g. shared with them): the owner
     * sees it in full, active with the translator's grants, and not among the inactive keys of the keyring.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function theJobOwnerSeesAKeyATranslatorAddedWithTheTranslatorsGrants(): void
    {
        $this->addToKeyring(self::ME, self::ADDED_KEY);

        $keys = $this->keysFor(Filter::OWNER, [$this->addedKey(uidTransl: self::OTHER, rTransl: true, wTransl: false)]);

        $key = $keys['job_keys'][0];
        $this->assertSame(self::ADDED_KEY, $key->key);
        $this->assertFalse($key->owner);
        $this->assertTrue($key->r);
        $this->assertFalse($key->w);
        $this->assertTrue($key->edit);
        $this->assertSame([], $keys['totals']);
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function theJobOwnerSeesAKeyNotInTheirKeyringMaskedWithTheGrantsOfWhoeverAddedIt(): void
    {
        $this->addToKeyring(self::ME, self::UNRELATED_KEY);

        $key = $this->onlyJobKey(Filter::OWNER, [$this->addedKey(uidRev: self::OTHER, rRev: false, wRev: true)]);

        $this->assertSame('***************0b0b2', $key->key);
        $this->assertFalse($key->edit);
        $this->assertFalse($key->owner);
        $this->assertFalse($key->r);
        $this->assertTrue($key->w);
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aTranslatorSeesAnOwnerKeyNotInTheirKeyringMaskedWithTheOwnersGrants(): void
    {
        $this->addToKeyring(self::ME, self::UNRELATED_KEY);

        $key = $this->onlyJobKey(Filter::ROLE_TRANSLATOR, [$this->ownerKey(r: false, w: true)]);

        $this->assertSame('***************0a0a1', $key->key);
        $this->assertFalse($key->edit);
        $this->assertTrue($key->owner);
        $this->assertFalse($key->r);
        $this->assertTrue($key->w);
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aTranslatorWithAnEmptyKeyringSeesAKeyARevisorAddedWithTheRevisorsGrants(): void
    {
        $key = $this->onlyJobKey(Filter::ROLE_TRANSLATOR, [$this->addedKey(uidRev: self::OTHER, rRev: true, wRev: false)]);

        $this->assertSame('***************0b0b2', $key->key);
        $this->assertFalse($key->owner);
        $this->assertTrue($key->r);
        $this->assertFalse($key->w);
    }

    /**
     * A key another user added, which I also hold: masked, with their grants, not with my role's empty ones.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aTranslatorSeesAKeyAnotherUserAddedMaskedWithTheirGrantsEvenWhenTheyHoldIt(): void
    {
        $this->addToKeyring(self::ME, self::ADDED_KEY);

        $key = $this->onlyJobKey(Filter::ROLE_TRANSLATOR, [$this->addedKey(uidRev: self::OTHER, rRev: true, wRev: true)]);

        $this->assertSame('***************0b0b2', $key->key);
        $this->assertFalse($key->edit);
        $this->assertTrue($key->r);
        $this->assertTrue($key->w);
    }

    /**
     * A key I added while revising: in translate I see it in full, with my translator grants.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aUserSeesTheKeyTheyAddedInFullWithTheGrantsOfTheirCurrentRole(): void
    {
        $this->addToKeyring(self::ME, self::ADDED_KEY);

        $key = $this->onlyJobKey(Filter::ROLE_TRANSLATOR, [$this->addedKey(uidRev: self::ME, rRev: true, wRev: true)]);

        $this->assertSame(self::ADDED_KEY, $key->key);
        $this->assertTrue($key->edit);
        $this->assertNull($key->r);
        $this->assertNull($key->w);
    }

    /**
     * Keys an anonymous translator or revisor added carry no uid: their grants tell which role added them.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aKeyAddedAnonymouslyShowsTheGrantsOfTheRoleThatSetThem(): void
    {
        $keys = $this->keysFor(Filter::OWNER, [
            // a translator that turned on Update only: the empty lookup grant still tells the role
            $this->addedKey(wTransl: true),
            $this->addedKey(rRev: true, wRev: false, key: self::UNRELATED_KEY),
        ]);

        $this->assertNull($keys['job_keys'][0]->r);
        $this->assertTrue($keys['job_keys'][0]->w);
        $this->assertTrue($keys['job_keys'][1]->r);
        $this->assertFalse($keys['job_keys'][1]->w);
    }

    /**
     * @throws Exception
     */
    private function addToKeyring(int $uid, string $key): void
    {
        (new MemoryKeyDao(obtainTestDatabase()))->create(new MemoryKeyStruct([
            'uid' => $uid,
            'tm_key' => new TmKeyStruct(['key' => $key, 'name' => 'Keyring key']),
        ]));
    }

    /**
     * @param list<array<string, mixed>> $jobKeys
     *
     * @return array{totals: array<int, ClientTmKeyStruct>, job_keys: list<ClientTmKeyStruct>}
     * @throws Exception
     * @throws TypeError
     */
    private function keysFor(string $role, array $jobKeys): array
    {
        $model = new UserKeysModel(new UserStruct(['uid' => self::ME]), obtainTestDatabase(), $role);

        return $model->getKeys((string)json_encode($jobKeys));
    }

    /**
     * @param list<array<string, mixed>> $jobKeys
     *
     * @throws Exception
     * @throws TypeError
     */
    private function onlyJobKey(string $role, array $jobKeys): ClientTmKeyStruct
    {
        $keys = $this->keysFor($role, $jobKeys);
        $this->assertCount(1, $keys['job_keys']);

        return $keys['job_keys'][0];
    }

    /**
     * @return array<string, mixed>
     */
    private function ownerKey(bool $r, bool $w): array
    {
        return ['key' => self::OWNER_KEY, 'name' => 'Owner key', 'owner' => true, 'r' => $r, 'w' => $w];
    }

    /**
     * @return array<string, mixed>
     */
    private function addedKey(
        ?int $uidTransl = null,
        ?bool $rTransl = null,
        ?bool $wTransl = null,
        ?int $uidRev = null,
        ?bool $rRev = null,
        ?bool $wRev = null,
        string $key = self::ADDED_KEY
    ): array {
        return [
            'key' => $key,
            'name' => 'Added key',
            'owner' => false,
            'r' => null,
            'w' => null,
            'uid_transl' => $uidTransl,
            'r_transl' => $rTransl,
            'w_transl' => $wTransl,
            'uid_rev' => $uidRev,
            'r_rev' => $rRev,
            'w_rev' => $wRev,
        ];
    }
}
