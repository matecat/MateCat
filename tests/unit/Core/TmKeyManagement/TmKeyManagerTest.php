<?php

namespace Matecat\Core\TmKeyManagement;

use Exception;
use JsonException;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\CapturesNamedLogs;
use Model\DataAccess\IDatabase;
use PDOException;
use PHPUnit\Framework\MockObject\Exception as MockObjectException;
use Utils\TmKeyManagement\Filter;
use Utils\TmKeyManagement\TmKeyManager;
use Utils\TmKeyManagement\TmKeyStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class TmKeyManagerTest extends AbstractTest
{
    use CapturesNamedLogs;

    #[Test]
    public function testSanitizePreservesCurlyBraces()
    {
        $obj = new TmKeyStruct();
        $obj->name = 'New resource created for project {{pid}}';
        
        TmKeyManager::sanitize($obj);
        
        $this->assertEquals('New resource created for project {{pid}}', $obj->name);
    }

    /**
     * The inverse of what this used to assert.
     *
     * The allowlist `[^.\-_\p{L}\p{N}\s{}]+` used to delete anything outside it, so markup in a
     * resource name was flattened here. That was the wrong place for it: deleting characters on the
     * way in also cost `Smith & Sons` its ampersand and every non-Latin name its letters, while
     * doing nothing for the sinks that actually printed the value. The name is stored as typed and
     * each output escapes for its own context.
     */
    #[Test]
    public function testSanitizeKeepsTheNameAsTyped()
    {
        $obj = new TmKeyStruct();
        $obj->name = 'Resource with <script>alert(1)</script> and {{pid}}';

        TmKeyManager::sanitize($obj);

        $this->assertSame('Resource with <script>alert(1)</script> and {{pid}}', $obj->name);
    }

    #[Test]
    public function testSanitizeStripsControlCharactersFromTheName()
    {
        $obj = new TmKeyStruct();
        $obj->name = "Resource\r\nBcc: victim";

        TmKeyManager::sanitize($obj);

        $this->assertSame('Resource Bcc: victim', $obj->name);
    }

    #[Test]
    public function testSanitizeCutsTheNameToTheColumnWidth()
    {
        $obj = new TmKeyStruct();
        $obj->name = str_repeat('a', TmKeyManager::RESOURCE_NAME_MAX_LENGTH + 10);

        TmKeyManager::sanitize($obj);

        // Truncated rather than refused: this runs on the job-keys merge path, over keys the caller
        // already owns, where one over-long legacy name must not fail the whole merge.
        $this->assertSame(str_repeat('a', TmKeyManager::RESOURCE_NAME_MAX_LENGTH), $obj->name);
    }

    #[Test]
    public function testSanitizeKeepsANonLatinName()
    {
        $obj = new TmKeyStruct();
        $obj->name = 'メモリ';

        TmKeyManager::sanitize($obj);

        $this->assertSame('メモリ', $obj->name);
    }

    #[Test]
    public function testGetOwnerJobTmKeysReturnsOnlyOwnerKeysWithTheGrant()
    {
        $tmKeys = json_encode([
            ['tm' => true, 'glos' => true, 'owner' => true, 'uid_transl' => null, 'uid_rev' => null, 'key' => 'owner_rw', 'r' => true, 'w' => true, 'r_transl' => null, 'w_transl' => null, 'r_rev' => null, 'w_rev' => null],
            ['tm' => true, 'glos' => true, 'owner' => true, 'uid_transl' => null, 'uid_rev' => null, 'key' => 'owner_r', 'r' => true, 'w' => false, 'r_transl' => null, 'w_transl' => null, 'r_rev' => null, 'w_rev' => null],
            ['tm' => true, 'glos' => true, 'owner' => false, 'uid_transl' => 42, 'uid_rev' => null, 'key' => 'translator', 'r' => false, 'w' => false, 'r_transl' => true, 'w_transl' => true, 'r_rev' => null, 'w_rev' => null],
            ['tm' => false, 'glos' => true, 'owner' => true, 'uid_transl' => null, 'uid_rev' => null, 'key' => 'owner_glossary', 'r' => true, 'w' => true, 'r_transl' => null, 'w_transl' => null, 'r_rev' => null, 'w_rev' => null],
        ]);

        $this->assertSame(['owner_rw', 'owner_r'], TmKeyManager::getOwnerJobTmKeys($tmKeys, 'r'));
        $this->assertSame(['owner_rw'], TmKeyManager::getOwnerJobTmKeys($tmKeys, 'w'));
        $this->assertSame([], TmKeyManager::getOwnerJobTmKeys('[]', 'r'));
    }

    /**
     * A string that is not valid JSON is logged and refused with code -2.
     *
     * @throws Exception
     */
    #[Test]
    public function getOwnerKeysLogsAndThrowsOnInvalidJson(): void
    {
        $log = $this->captureLog('engines');

        // The code throws a plain Exception, which is also the parent of PHPUnit's own failures,
        // so a fail() inside the try would be caught here. Keep the exception and assert after.
        $thrown = null;
        try {
            TmKeyManager::getOwnerKeys(['{not json']);
        } catch (Exception $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'An invalid JSON string must be refused.');
        $this->assertSame(-2, $thrown->getCode());
        $this->assertTrue($log->hasErrorThatContains('Invalid JSON.'));
    }

    /**
     * A new client key is still merged into the job when it cannot be saved to the user's
     * keyring: the error is logged and the merge goes on.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysLogsTheErrorAndKeepsTheNewKeyWhenTheKeyringCannotBeRead(): void
    {
        $log = $this->captureLog('engines');

        $database = $this->createStub(IDatabase::class);
        $database->method('getConnection')->willThrowException(new PDOException('Keyring read failed'));

        $merged = TmKeyManager::mergeJsonKeys(
            '[{"key":"0123456789abcdef0123","name":"New key","r":true,"w":true,"tm":true,"glos":true}]',
            '[]',
            $database,
            Filter::OWNER,
            9_937_001
        );

        $this->assertTrue($log->hasErrorThatContains('Keyring read failed'));
        $this->assertCount(1, $merged);
        $this->assertSame('0123456789abcdef0123', $merged[0]->key);
        $this->assertTrue($merged[0]->owner);
    }

    /**
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysKeepsEachNewKeyWhenSeveralAreAdded(): void
    {
        $merged = TmKeyManager::mergeJsonKeys(
            '[{"key":"aaaaaaaaaaaaaaaaaaa1","name":"A","r":true,"w":true,"tm":true,"glos":true},{"key":"bbbbbbbbbbbbbbbbbbb2","name":"B","r":true,"w":true,"tm":true,"glos":true}]',
            '[]',
            $this->createStub(IDatabase::class),
            Filter::OWNER,
            null
        );

        $this->assertCount(2, $merged);
        $this->assertSame(['aaaaaaaaaaaaaaaaaaa1', 'bbbbbbbbbbbbbbbbbbb2'], array_map(fn($k) => $k->key, array_values($merged)));
        $this->assertSame(['A', 'B'], array_map(fn($k) => $k->name, array_values($merged)));
    }

    /**
     * The client keys getNewKeys() reads, with the job keys it compares them to.
     *
     * @return array<string, array{list<string>, list<string>, list<string>}> client keys, job keys, expected
     */
    public static function newKeysCases(): array
    {
        return [
            'a key not in the job'          => [['aaaaaaaaaaaaaaaaaaa1'], [], ['aaaaaaaaaaaaaaaaaaa1']],
            'a key already in the job'      => [['aaaaaaaaaaaaaaaaaaa1'], ['aaaaaaaaaaaaaaaaaaa1'], []],
            'the masked form of a job key'  => [[(new TmKeyStruct(['key' => 'aaaaaaaaaaaaaaaaaaa1']))->getCrypt()], ['aaaaaaaaaaaaaaaaaaa1'], []],
            'a masked key not in the job'   => [['****************zzz9'], [], []],
            'an empty key'                  => [[''], [], []],
            'only the new one of two keys'  => [['aaaaaaaaaaaaaaaaaaa1', 'bbbbbbbbbbbbbbbbbbb2'], ['aaaaaaaaaaaaaaaaaaa1'], ['bbbbbbbbbbbbbbbbbbb2']],
        ];
    }

    /**
     * @param list<string> $clientKeys
     * @param list<string> $jobKeys
     * @param list<string> $expected
     *
     * @throws JsonException
     */
    #[Test]
    #[DataProvider('newKeysCases')]
    public function getNewKeysReturnsTheClientKeysThatAreNotInTheJob(array $clientKeys, array $jobKeys, array $expected): void
    {
        $clientJson = (string) json_encode(array_map(fn(string $k) => ['key' => $k, 'name' => 'A', 'r' => true, 'w' => true, 'tm' => true, 'glos' => true], $clientKeys));
        $jobJson    = (string) json_encode(array_map(fn(string $k) => ['key' => $k, 'owner' => true, 'r' => true, 'w' => true], $jobKeys));

        $this->assertSame($expected, TmKeyManager::getNewKeys($clientJson, $jobJson));
    }

    /**
     * A key the job owner chose, as stored in the job: lookup only, with a penalty.
     */
    private const string OWNER_JOB_KEY_JSON = '[{"key":"0123456789abcdef0123","name":"Owner key","owner":true,"tm":true,"glos":true,'
    . '"r":true,"w":false,"uid_transl":null,"uid_rev":null,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"penalty":10}]';

    /**
     * A key a translator added to the job, with their own grants.
     */
    private const string TRANSLATOR_JOB_KEY_JSON = '[{"key":"0123456789abcdef0123","name":"Translator key","owner":false,"tm":true,"glos":true,'
    . '"r":null,"w":null,"uid_transl":9937005,"uid_rev":null,"r_transl":true,"w_transl":false,"r_rev":null,"w_rev":null,"penalty":10}]';

    /**
     * The same key sent back by a client that turned on Update, changed the penalty, the name and the type flags.
     */
    private const string EDITED_CLIENT_KEY_JSON = '[{"key":"0123456789abcdef0123","name":"Renamed","tm":false,"glos":false,'
    . '"r":true,"w":true,"penalty":50}]';

    /**
     * @return array<string, array{string}>
     */
    public static function nonOwnerRoles(): array
    {
        return [
            'translator' => [Filter::ROLE_TRANSLATOR],
            'revisor'    => [Filter::ROLE_REVISOR],
        ];
    }

    /**
     * A non-owner cannot change a key the job owner chose: the stored key comes back unchanged.
     *
     * Before, the request wrote r_transl/w_transl (r_rev/w_rev), which nothing reads for an owner key, and
     * overwrote the owner's penalty, name and type flags.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    #[DataProvider('nonOwnerRoles')]
    public function mergeJsonKeysLeavesAnOwnerKeyUnchangedForANonOwner(string $role): void
    {
        $merged = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::OWNER_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            $role,
            9_937_002
        );

        $this->assertCount(1, $merged);
        $key = $merged[0];
        $this->assertTrue($key->owner);
        $this->assertTrue($key->r);
        $this->assertFalse($key->w);
        $this->assertNull($key->r_transl);
        $this->assertNull($key->w_transl);
        $this->assertNull($key->r_rev);
        $this->assertNull($key->w_rev);
        $this->assertSame(10, $key->penalty);
        $this->assertSame('Owner key', $key->name);
        $this->assertTrue($key->tm);
        $this->assertTrue($key->glos);
    }

    /**
     * The owner still changes its own key.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysLetsTheOwnerChangeItsKey(): void
    {
        $merged = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::OWNER_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::OWNER,
            9_937_003
        );

        $this->assertCount(1, $merged);
        $key = $merged[0];
        $this->assertTrue($key->r);
        $this->assertTrue($key->w);
        $this->assertSame(50, $key->penalty);
        $this->assertSame('Renamed', $key->name);
        $this->assertFalse($key->tm);
        $this->assertFalse($key->glos);
    }

    /**
     * The mirror case: a key a translator added, sent back by the job owner who holds it.
     * The job uses it with the translator's grants, so the owner's edit leaves it as it is.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysLeavesAKeyAnotherUserAddedUnchangedForTheOwner(): void
    {
        $merged = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::TRANSLATOR_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::OWNER,
            9_937_004
        );

        $this->assertCount(1, $merged);
        $key = $merged[0];
        $this->assertFalse($key->owner);
        $this->assertNull($key->r);
        $this->assertNull($key->w);
        $this->assertSame(9_937_005, $key->uid_transl);
        $this->assertTrue($key->r_transl);
        $this->assertFalse($key->w_transl);
        $this->assertSame(10, $key->penalty);
        $this->assertSame('Translator key', $key->name);
        $this->assertTrue($key->tm);
        $this->assertTrue($key->glos);
    }

    /**
     * Skipping a key another user added does not stop the owner's edits to the keys after it.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysStillAppliesTheOwnersEditsAfterAKeyAnotherUserAdded(): void
    {
        $ownerKey = '{"key":"fedcba9876543210fedc","name":"Second key","owner":true,"tm":true,"glos":true,'
            . '"r":true,"w":false,"uid_transl":null,"uid_rev":null,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"penalty":0}';
        $jobJson = substr(self::TRANSLATOR_JOB_KEY_JSON, 0, -1) . ',' . $ownerKey . ']';
        $clientJson = substr(self::EDITED_CLIENT_KEY_JSON, 0, -1)
            . ',{"key":"fedcba9876543210fedc","name":"Second key","tm":true,"glos":true,"r":true,"w":true,"penalty":0}]';

        $merged = TmKeyManager::mergeJsonKeys($clientJson, $jobJson, $this->createStub(IDatabase::class), Filter::OWNER, 9_937_004);

        $this->assertCount(2, $merged);
        $this->assertSame('Translator key', $merged[0]->name);
        $this->assertSame('fedcba9876543210fedc', $merged[1]->key);
        $this->assertTrue($merged[1]->w);
    }

    /**
     * A key translator 9_937_010 linked, lookup only, as stored in the job.
     */
    private const string LINKED_JOB_KEY_JSON = '[{"key":"0123456789abcdef0123","name":"Linked key","owner":false,"tm":true,"glos":true,'
    . '"r":null,"w":null,"uid_transl":9937010,"uid_rev":null,"r_transl":true,"w_transl":false,"r_rev":null,"w_rev":null,"penalty":0}]';

    /**
     * Only the user who linked a key in a role sets its grants for that role: another translator who knows the key
     * cannot turn its Update on, which would send the linking translator's saves to it.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysLetsOnlyTheUserWhoLinkedAKeyChangeItsRoleGrants(): void
    {
        $byAnotherTranslator = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::LINKED_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::ROLE_TRANSLATOR,
            9_937_011
        );

        $this->assertCount(1, $byAnotherTranslator);
        $this->assertTrue($byAnotherTranslator[0]->r_transl);
        $this->assertFalse($byAnotherTranslator[0]->w_transl);
        $this->assertSame('Linked key', $byAnotherTranslator[0]->name);

        $byTheLinkingTranslator = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::LINKED_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::ROLE_TRANSLATOR,
            9_937_010
        );

        $this->assertTrue($byTheLinkingTranslator[0]->w_transl);
        $this->assertSame('Renamed', $byTheLinkingTranslator[0]->name);

        // a revisor sets only the revisor grants, which nobody linked yet
        $byARevisor = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            self::LINKED_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::ROLE_REVISOR,
            9_937_012
        );

        $this->assertFalse($byARevisor[0]->w_transl);
        $this->assertTrue($byARevisor[0]->w_rev);
    }

    /**
     * The same holds for a key a revisor linked: another revisor cannot change its revisor grants.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysKeepsTheRevisorGrantsOfAKeyAnotherRevisorLinked(): void
    {
        $revisorLinked = str_replace(
            ['"uid_transl":9937010,', '"r_transl":true,"w_transl":false,', '"uid_rev":null,', '"r_rev":null,"w_rev":null'],
            ['"uid_transl":null,', '"r_transl":null,"w_transl":null,', '"uid_rev":9937020,', '"r_rev":true,"w_rev":false'],
            self::LINKED_JOB_KEY_JSON
        );

        $merged = TmKeyManager::mergeJsonKeys(
            self::EDITED_CLIENT_KEY_JSON,
            $revisorLinked,
            $this->createStub(IDatabase::class),
            Filter::ROLE_REVISOR,
            9_937_021
        );

        $this->assertTrue($merged[0]->r_rev);
        $this->assertFalse($merged[0]->w_rev);
    }

    /**
     * The editor does not show, nor send back, a key the user added in the other phase: saving the keys of this
     * phase leaves it linked, with its grants.
     *
     * @throws Exception
     * @throws MockObjectException
     */
    #[Test]
    public function mergeJsonKeysKeepsAKeyTheUserAddedInTheOtherPhaseWhenItIsNotSentBack(): void
    {
        $merged = TmKeyManager::mergeJsonKeys(
            '[]',
            self::LINKED_JOB_KEY_JSON,
            $this->createStub(IDatabase::class),
            Filter::ROLE_REVISOR,
            9_937_010
        );

        $this->assertCount(1, $merged);
        $this->assertSame(9_937_010, $merged[0]->uid_transl);
        $this->assertTrue($merged[0]->r_transl);
        $this->assertFalse($merged[0]->w_transl);
        $this->assertNull($merged[0]->uid_rev);
    }
}
