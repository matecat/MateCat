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
        $this->assertFalse($key->edit);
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
        $this->assertTrue($key->added_in_other_phase);
    }

    /**
     * The editor leaves out a key the user added in the other phase, where alone the job uses it.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function onlyAKeyTheUserAddedInTheOtherPhaseIsMarkedAsSuch(): void
    {
        $this->addToKeyring(self::ME, self::ADDED_KEY);

        $asTranslator = $this->addedKey(uidTransl: self::ME, rTransl: true);
        $asRevisor = $this->addedKey(uidRev: self::ME, rRev: true);
        $inBoth = $this->addedKey(uidTransl: self::ME, rTransl: true, uidRev: self::ME, rRev: true);
        $byOther = $this->addedKey(uidTransl: self::OTHER, rTransl: true);
        $owned = ['uid_transl' => self::ME] + $this->ownerKey(true, true);

        $flags = fn(string $role): array => array_map(
            fn(array $jobKey): bool => $this->onlyJobKey($role, [$jobKey])->added_in_other_phase,
            [$asTranslator, $asRevisor, $inBoth, $byOther, $owned]
        );

        $this->assertSame([false, true, false, false, false], $flags(Filter::ROLE_TRANSLATOR));
        $this->assertSame([true, false, false, false, false], $flags(Filter::ROLE_REVISOR));
        $this->assertSame([false, false, false, false, false], $flags(Filter::OWNER));
    }

    /**
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aKeyAddedInTheOtherPhaseIsMarkedEvenWhenItLeftTheKeyring(): void
    {
        $key = $this->onlyJobKey(Filter::ROLE_REVISOR, [$this->addedKey(uidTransl: self::ME, rTransl: true)]);

        $this->assertTrue($key->added_in_other_phase);
        $this->assertTrue($key->jsonSerialize()['added_in_other_phase']);
    }

    /**
     * getKeys() also feeds the public API: the name stays the job's, and the keyring one comes beside it.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aJobKeyKeepsTheJobNameAndCarriesTheKeyringOne(): void
    {
        $this->addToKeyring(self::ME, self::OWNER_KEY, 'Prova');

        $keys = $this->keysFor(Filter::ROLE_TRANSLATOR, [$this->ownerKey(true, true), $this->addedKey(uidRev: self::OTHER, rRev: true)]);

        $this->assertSame('Owner key', $keys['job_keys'][0]->name);
        $this->assertSame('Prova', $keys['job_keys'][0]->keyring_name);
        $this->assertArrayNotHasKey('keyring_name', $keys['job_keys'][0]->jsonSerialize());
        $this->assertNull($keys['job_keys'][1]->keyring_name);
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
            $this->addedKey(rTransl: true, key: self::OWNER_KEY),
        ]);

        // a grant never set reads as off, not as null
        $this->assertFalse($keys['job_keys'][0]->r);
        $this->assertTrue($keys['job_keys'][0]->w);
        $this->assertTrue($keys['job_keys'][1]->r);
        $this->assertFalse($keys['job_keys'][1]->w);
        $this->assertTrue($keys['job_keys'][2]->r);
        $this->assertFalse($keys['job_keys'][2]->w);
    }

    /**
     * Removing a key clears the remover's grants but keeps their uid: the key shows the grants of the side
     * still using it.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aKeyItsTranslatorRemovedShowsTheGrantsOfTheRevisorStillUsingIt(): void
    {
        // either revisor grant still set is enough
        $keys = $this->keysFor(Filter::OWNER, [
            $this->addedKey(uidTransl: self::OTHER, uidRev: self::OTHER + 1, rRev: true),
            $this->addedKey(uidTransl: self::OTHER, uidRev: self::OTHER + 1, wRev: true, key: self::UNRELATED_KEY),
        ])['job_keys'];

        $this->assertTrue($keys[0]->r);
        $this->assertFalse($keys[0]->w);
        $this->assertFalse($keys[1]->r);
        $this->assertTrue($keys[1]->w);
    }

    /**
     * The editor locks a key by this flag: only whoever sets how the job uses a key can change it.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function eachJobKeyTellsWhetherSomeoneElseSetsItsGrants(): void
    {
        $jobKeys = [$this->ownerKey(true, true), $this->addedKey(uidTransl: self::ME, rTransl: true, wTransl: true)];

        $forTheOwner = $this->keysFor(Filter::OWNER, $jobKeys)['job_keys'];
        $forTheTranslator = $this->keysFor(Filter::ROLE_TRANSLATOR, $jobKeys)['job_keys'];

        $this->assertSame([false, true], array_map(fn(ClientTmKeyStruct $k) => $k->set_by_other_user, $forTheOwner));
        $this->assertSame([true, false], array_map(fn(ClientTmKeyStruct $k) => $k->set_by_other_user, $forTheTranslator));
        $this->assertTrue($forTheTranslator[0]->jsonSerialize()['set_by_other_user']);

        // a stored key without the owner flag is not an owner key
        $this->assertFalse((new TmKeyStruct(['key' => self::ADDED_KEY]))->isSetByOtherThan(Filter::ROLE_TRANSLATOR));
    }

    /**
     * The job does not know who shares a key: the flag comes from the keyring.
     *
     * @throws Exception
     * @throws TypeError
     */
    #[Test]
    public function aJobKeyIsSharedWhenAnotherUserHoldsItToo(): void
    {
        $this->addToKeyring(self::ME, self::OWNER_KEY);
        $this->addToKeyring(self::ME, self::ADDED_KEY);
        $this->addToKeyring(self::OTHER, self::ADDED_KEY);

        $keys = $this->keysFor(Filter::OWNER, [$this->ownerKey(true, true), $this->addedKey(uidTransl: self::OTHER, rTransl: true)]);

        $this->assertSame([false, true], array_map(fn(ClientTmKeyStruct $key) => $key->isShared(), $keys['job_keys']));
    }

    /**
     * @throws Exception
     */
    private function addToKeyring(int $uid, string $key, string $name = 'Keyring key'): void
    {
        (new MemoryKeyDao(obtainTestDatabase()))->create(new MemoryKeyStruct([
            'uid' => $uid,
            'tm_key' => new TmKeyStruct(['key' => $key, 'name' => $name]),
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
