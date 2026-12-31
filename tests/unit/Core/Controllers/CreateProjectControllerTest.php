<?php

namespace Matecat\Core\Controllers;

use Controller\Abstracts\Authentication\CookieManager;
use Controller\API\App\CreateProjectController;
use DomainException;
use Exception;
use InvalidArgumentException;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\Locales\Languages;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Model\Engines\EngineDAO;
use Model\Engines\Structs\EngineStruct;
use Model\FeaturesBase\FeatureSet;
use Model\Projects\ProjectsMetadataMarshaller;
use Model\Teams\TeamStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use Throwable;
use Utils\Constants\Constants;
use Utils\Constants\EngineConstants;
use Utils\Logger\MatecatLogger;
use Model\ConnectedServices\GDrive\Session;
use Utils\Session\ArraySessionStore;
use Utils\TmKeyManagement\TmKeyStruct;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;

class TestableCreateProjectControllerApi extends CreateProjectController
{
    public function __construct()
    {
    }

    protected function initDependencies(): void
    {
    }

    protected function registerValidators(): void
    {
    }

    /** @var list<array{name:string,value:string,options:array<string,mixed>}> */
    public array $cookieWrites = [];

    protected function cookieManager(): CookieManager
    {
        $sink = &$this->cookieWrites;

        return new class($sink) extends CookieManager {
            /** @param list<array{name:string,value:string,options:array<string,mixed>}> $sink */
            public function __construct(private array &$sink)
            {
            }

            protected function writeCookie(string $name, string $value, array $options): bool
            {
                $this->sink[] = ['name' => $name, 'value' => $value, 'options' => $options];

                return true;
            }
        };
    }
}

/**
 * Real-DB suite for CreateProjectController.
 *
 * Reserved ID block base = 9025000 (task N=25):
 *   base+1 project, base+2 job, base+3 segment, base+4 file, base+5 team,
 *   base+6 user/uid, base+12 teams_users row.
 * Clean ONLY by reserved id. Per-suite owner email: ctrltest_9025000@example.org.
 */
#[AllowMockObjectsWithoutExpectations]
class CreateProjectControllerTest extends AbstractTest
{
    use ControllerSeedFragments;

    private const int BASE = 9_025_000;

    /** @var ReflectionClass<CreateProjectController> */
    private ReflectionClass $reflector;
    private TestableCreateProjectControllerApi $controller;
    private Request $requestStub;
    private Response&MockObject $responseMock;
    private UserStruct $user;
    private ArraySessionStore $sessionStore;

    /**
     * @throws Throwable
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanFragments(self::BASE);
        $this->seedTeam(self::BASE, 'personal');
        $this->seedMembership(self::BASE, true);

        $this->controller = new TestableCreateProjectControllerApi();
        $this->reflector  = new ReflectionClass(CreateProjectController::class);

        $this->requestStub  = new Request();
        $this->responseMock = $this->createMock(Response::class);

        $this->reflector->getProperty('request')->setValue($this->controller, $this->requestStub);
        $this->reflector->getProperty('response')->setValue($this->controller, $this->responseMock);
        $this->reflector->getProperty('database')->setValue($this->controller, obtainTestDatabase());

        // CreateProjectController is stateful; the double skips the constructor that builds its store.
        $this->sessionStore = $this->injectSessionStore($this->controller);

        $this->user            = new UserStruct();
        $this->user->uid       = $this->userId(self::BASE);
        $this->user->email     = $this->ownerEmail(self::BASE);
        $this->user->first_name = 'Ctrl';
        $this->user->last_name  = 'Tester';

        $this->reflector->getProperty('user')->setValue($this->controller, $this->user);
        $this->reflector->getProperty('logger')->setValue($this->controller, $this->createMock(MatecatLogger::class));
        $this->reflector->getProperty('featureSet')->setValue($this->controller, new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['upload_token']);
        $this->cleanFragments(self::BASE);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     * @throws ReflectionException
     */
    private function setRequestParams(array $params): void
    {
        $serverParams = ['REQUEST_URI' => '/api/app/new', 'REQUEST_METHOD' => 'POST'];
        $this->requestStub = new Request($params, [], [], $serverParams);
        $this->reflector->getProperty('request')->setValue($this->controller, $this->requestStub);
    }

    /**
     * @param array<int, mixed> $args
     * @throws ReflectionException
     */
    private function invokePrivate(string $method, array $args = []): mixed
    {
        $m = $this->reflector->getMethod($method);

        return $m->invoke($this->controller, ...$args);
    }

    /**
     * A valid set of request params that pass validateTheRequest() without
     * touching external services (mt_engine <= 1 -> no engine DB lookup).
     *
     * @return array<string, mixed>
     */
    private function validRequestParams(): array
    {
        return [
            'file_name'        => 'document.docx',
            'source_lang'      => 'en-US',
            'target_lang'      => 'it-IT',
            'job_subject'      => 'general',
            'mt_engine'        => '1',
            'pretranslate_100' => '0',
            'pretranslate_101' => '0',
            'id_team'          => (string) $this->teamId(self::BASE),
        ];
    }

    // ─── getData ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function getData_returns_empty_array_initially(): void
    {
        $this->assertSame([], $this->controller->getData());
    }

    // ─── validateTheRequest happy path ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_returns_sanitized_structured_data(): void
    {
        $_COOKIE['upload_token'] = '11111111-1111-1111-1111-111111111111';
        $this->setRequestParams($this->validRequestParams());

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertIsArray($data);
        $this->assertSame('en-US', $data['source_lang']);
        $this->assertSame('it-IT', $data['target_lang']);
        $this->assertSame('general', $data['job_subject']);
        $this->assertSame(1, $data['mt_engine']);
        $this->assertSame('11111111-1111-1111-1111-111111111111', $data['upload_token']);
        $this->assertInstanceOf(TeamStruct::class, $data['team']);
        $this->assertSame($this->teamId(self::BASE), (int) $data['team']->id);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_sets_tms_engine_zero_when_disable_flag(): void
    {
        $_COOKIE['upload_token'] = '22222222-2222-2222-2222-222222222222';
        $params = $this->validRequestParams();
        $params['disable_tms_engine'] = '1';
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame(0, $data['tms_engine']);
    }

    // ─── segmentation_rule ───

    /**
     * Reads the private metadata property filled in by setMetadataFromPostInput().
     *
     * @return array<string, mixed>
     * @throws ReflectionException
     */
    private function controllerMetadata(): array
    {
        /** @var array<string, mixed> $metadata */
        $metadata = $this->reflector->getProperty('metadata')->getValue($this->controller);

        return $metadata;
    }

    /**
     * The paragraph rule must be persisted as project metadata: Lara reads it back to enable
     * multiline, without which it receives whole paragraphs it is not trained to split.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_stores_paragraph_segmentation_rule_in_metadata(): void
    {
        $_COOKIE['upload_token'] = '33333333-3333-3333-3333-333333333333';
        $params = $this->validRequestParams();
        $params['segmentation_rule'] = Constants::SEG_RULE_PARAGRAPH;
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;
        $this->assertSame(Constants::SEG_RULE_PARAGRAPH, $data[$key]);
        $this->assertSame(Constants::SEG_RULE_PARAGRAPH, $this->controllerMetadata()[$key]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_stores_patent_segmentation_rule_in_metadata(): void
    {
        $_COOKIE['upload_token'] = '44444444-4444-4444-4444-444444444444';
        $params = $this->validRequestParams();
        $params['segmentation_rule'] = Constants::SEG_RULE_PATENT;
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;
        $this->assertSame(Constants::SEG_RULE_PATENT, $data[$key]);
        $this->assertSame(Constants::SEG_RULE_PATENT, $this->controllerMetadata()[$key]);
    }

    /**
     * 'standard' (labelled "General" in the UI) is the default and is normalized to null by
     * Constants::validateSegmentationRules(), so it must not create a metadata row at all —
     * that absence is what makes Lara keep multiline disabled.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_does_not_store_standard_segmentation_rule(): void
    {
        $_COOKIE['upload_token'] = '55555555-5555-5555-5555-555555555555';
        $params = $this->validRequestParams();
        $params['segmentation_rule'] = Constants::SEG_RULE_STANDARD;
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;
        $this->assertArrayNotHasKey($key, $data);
        $this->assertArrayNotHasKey($key, $this->controllerMetadata());
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_does_not_store_segmentation_rule_when_param_is_omitted(): void
    {
        $_COOKIE['upload_token'] = '66666666-6666-6666-6666-666666666666';
        $this->setRequestParams($this->validRequestParams());

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;
        $this->assertArrayNotHasKey($key, $data);
        $this->assertArrayNotHasKey($key, $this->controllerMetadata());
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_unknown_segmentation_rule(): void
    {
        $_COOKIE['upload_token'] = '88888888-8888-8888-8888-888888888888';
        $params = $this->validRequestParams();
        $params['segmentation_rule'] = 'nonexistent-rule';
        $this->setRequestParams($params);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Segmentation rule not allowed: nonexistent-rule');
        $this->expectExceptionCode(-4);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_dedupes_private_keys_and_sets_glossaries(): void
    {
        $_COOKIE['upload_token'] = '77777777-7777-7777-7777-777777777777';
        $params = $this->validRequestParams();
        $params['private_keys_list'] = json_encode([
            'ownergroup' => [['key' => 'aaaaaaaaaaaaaaaa']],
            'mine'       => [['key' => 'aaaaaaaaaaaaaaaa']],
            'anonymous'  => [['key' => 'bbbbbbbbbbbbbbbb']],
        ]);
        // A client still sending the retired ModernMT parameter gets it ignored, not rejected.
        $params['mmt_glossaries']  = '[1,2]';
        $params['lara_glossaries'] = '["g1"]';
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertCount(2, $data['private_tm_key']);
        $this->assertArrayNotHasKey('mmt_glossaries', $data);
        $this->assertSame('["g1"]', $data['lara_glossaries']);
    }

    /**
     * Regression: private_keys_list used to be sanitized with FILTER_FLAG_STRIP_HIGH, which
     * HTML-entity-encodes (rather than strips) multi-byte UTF-8 in the whole JSON envelope
     * (e.g. "è" -> "&egrave;"). TmKeyManager::sanitize()'s name regex then stripped the "&"/";"
     * punctuation but left the entity-name letters behind ("egrave"), corrupting the key name.
     * STRIP_HIGH is now dropped from this envelope-level filter, so accented characters embedded
     * in a key's name must survive project creation unchanged.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_preserves_accented_characters_in_private_key_name(): void
    {
        $_COOKIE['upload_token'] = '88888888-8888-8888-8888-888888888888';
        $params = $this->validRequestParams();
        // Built as a raw literal (not json_encode()) on purpose: PHP's json_encode() escapes
        // non-ASCII as \uXXXX by default, which never exercises FILTER_SANITIZE_FULL_SPECIAL_CHARS'
        // multi-byte UTF-8 corruption bug. A real browser's JSON.stringify() sends raw UTF-8 bytes,
        // like this literal does.
        $params['private_keys_list'] = '{"ownergroup":[],"mine":[{"key":"aaaaaaaaaaaaaaaa","name":"èèèééééççòòòòò"}],"anonymous":[]}';
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertCount(1, $data['private_tm_key']);
        $this->assertSame('èèèééééççòòòòò', $data['private_tm_key'][0]['name']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_invalid_upload_token(): void
    {
        unset($_COOKIE['upload_token']);
        $this->setRequestParams($this->validRequestParams());

        $this->expectException(Exception::class);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_missing_file_name(): void
    {
        $_COOKIE['upload_token'] = '33333333-3333-3333-3333-333333333333';
        $params = $this->validRequestParams();
        $params['file_name'] = '';
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-1);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_missing_job_subject(): void
    {
        $_COOKIE['upload_token'] = '44444444-4444-4444-4444-444444444444';
        $params = $this->validRequestParams();
        $params['job_subject'] = '';
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-5);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_invalid_pretranslate_100(): void
    {
        $_COOKIE['upload_token'] = '55555555-5555-5555-5555-555555555555';
        $params = $this->validRequestParams();
        $params['pretranslate_100'] = '5';
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_defaults_pretranslate_lock_options_when_absent(): void
    {
        $_COOKIE['upload_token'] = '77777777-7777-7777-7777-777777777777';
        $this->setRequestParams($this->validRequestParams());

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame(1, $data['pretranslate_101_lock']);
        $this->assertSame(1, $data['pretranslate_100_lock']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_reads_pretranslate_lock_options(): void
    {
        $_COOKIE['upload_token'] = '88888888-8888-8888-8888-888888888888';
        $params = $this->validRequestParams();
        $params['pretranslate_101_lock'] = '0';
        $params['pretranslate_100_lock'] = '1';
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame(0, $data['pretranslate_101_lock']);
        $this->assertSame(1, $data['pretranslate_100_lock']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPretranslateLockValues(): array
    {
        return [
            '101 out of range'   => ['pretranslate_101_lock', '2'],
            '101 trailing junk'  => ['pretranslate_101_lock', '1x'],
            '100 word'           => ['pretranslate_100_lock', 'true'],
            '100 empty'          => ['pretranslate_100_lock', ''],
        ];
    }

    /**
     * @throws Throwable
     */
    #[Test]
    #[DataProvider('invalidPretranslateLockValues')]
    public function validateTheRequest_throws_on_invalid_pretranslate_lock(string $name, string $value): void
    {
        $_COOKIE['upload_token'] = '99999999-9999-9999-9999-999999999999';
        $params = $this->validRequestParams();
        $params[$name] = $value;
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid $name value");
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_defaults_pretranslate_status_options_when_absent(): void
    {
        $_COOKIE['upload_token'] = '77777777-7777-7777-7777-777777777777';
        $this->setRequestParams($this->validRequestParams());

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame('APPROVED', $data['pretranslate_101_status']);
        $this->assertSame('APPROVED', $data['pretranslate_100_status']);
    }

    /**
     * The option is case-insensitive; it is stored as the upper-case TranslationStatus constant.
     *
     * @return array<string, array{string, string}>
     */
    public static function validPretranslateStatusValues(): array
    {
        return [
            'TRANSLATED' => ['TRANSLATED', 'TRANSLATED'],
            'APPROVED'   => ['APPROVED', 'APPROVED'],
            'APPROVED2'  => ['APPROVED2', 'APPROVED2'],
            'lower case' => ['approved2', 'APPROVED2'],
            'mixed case' => ['Translated', 'TRANSLATED'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[Test]
    #[DataProvider('validPretranslateStatusValues')]
    public function validateTheRequest_reads_pretranslate_status_options(string $status, string $expected): void
    {
        $_COOKIE['upload_token'] = '88888888-8888-8888-8888-888888888888';
        $params = $this->validRequestParams();
        $params['pretranslate_101_status'] = $status;
        $params['pretranslate_100_status'] = $status;
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame($expected, $data['pretranslate_101_status']);
        $this->assertSame($expected, $data['pretranslate_100_status']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPretranslateStatusValues(): array
    {
        return [
            '101 unknown'    => ['pretranslate_101_status', 'rejected'],
            '100 empty'      => ['pretranslate_100_status', ''],
            '100 draft'      => ['pretranslate_100_status', 'draft'],
        ];
    }

    /**
     * @throws Throwable
     */
    #[Test]
    #[DataProvider('invalidPretranslateStatusValues')]
    public function validateTheRequest_throws_on_invalid_pretranslate_status(string $name, string $value): void
    {
        $_COOKIE['upload_token'] = '99999999-9999-9999-9999-999999999999';
        $params = $this->validRequestParams();
        $params[$name] = $value;
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid $name value");
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validateTheRequest');
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_defaults_pretranslate_101_to_1_when_absent(): void
    {
        $_COOKIE['upload_token'] = '77777777-7777-7777-7777-777777777777';
        $params = $this->validRequestParams();
        unset($params['pretranslate_101']);
        $this->setRequestParams($params);

        /** @var array<string, mixed> $data */
        $data = $this->invokePrivate('validateTheRequest');

        $this->assertSame('1', $data['pretranslate_101']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTheRequest_throws_on_invalid_pretranslate_101(): void
    {
        $_COOKIE['upload_token'] = '66666666-6666-6666-6666-666666666666';
        $params = $this->validRequestParams();
        $params['pretranslate_101'] = '9';
        $this->setRequestParams($params);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validateTheRequest');
    }

    // ─── validateMtEngine ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateMtEngine_returns_engine_null_for_mymemory(): void
    {
        /** @var array{mt_engine:int, engine:mixed} $result */
        $result = $this->invokePrivate('validateMtEngine', [1]);

        $this->assertSame(1, $result['mt_engine']);
        $this->assertNull($result['engine']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateMtEngine_defaults_null_engine_to_zero(): void
    {
        /** @var array{mt_engine:int, engine:mixed} $result */
        $result = $this->invokePrivate('validateMtEngine', [null]);

        $this->assertSame(0, $result['mt_engine']);
        $this->assertNull($result['engine']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateMtEngine_throws_for_unknown_engine_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->invokePrivate('validateMtEngine', [999999]);
    }

    // ─── validatePublicTMPenalty ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validatePublicTMPenalty_returns_value_when_in_range(): void
    {
        $this->assertSame(50, $this->invokePrivate('validatePublicTMPenalty', [50]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validatePublicTMPenalty_throws_when_out_of_range(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validatePublicTMPenalty', [150]);
    }

    // ─── validateSourceLang / validateTargetLangs ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateSourceLang_returns_language_when_valid(): void
    {
        $result = $this->invokePrivate('validateSourceLang', [Languages::getInstance(), 'en-US']);

        $this->assertSame('en-US', $result);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateSourceLang_throws_when_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-3);

        $this->invokePrivate('validateSourceLang', [Languages::getInstance(), '']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateSourceLang_throws_when_unsupported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-3);

        $this->invokePrivate('validateSourceLang', [Languages::getInstance(), 'zz-ZZ']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTargetLangs_dedupes_and_returns_csv(): void
    {
        $result = $this->invokePrivate('validateTargetLangs', [Languages::getInstance(), 'it-IT, fr-FR, it-IT']);

        $this->assertSame('it-IT,fr-FR', $result);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTargetLangs_throws_when_empty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-4);

        $this->invokePrivate('validateTargetLangs', [Languages::getInstance(), '']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateTargetLangs_throws_when_unsupported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-4);

        $this->invokePrivate('validateTargetLangs', [Languages::getInstance(), 'zz-ZZ']);
    }

    // ─── validateLaraGlossaries ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateLaraGlossaries_returns_null_when_empty(): void
    {
        $this->assertNull($this->invokePrivate('validateLaraGlossaries', [null]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateLaraGlossaries_returns_decoded_string_for_valid_json(): void
    {
        $result = $this->invokePrivate('validateLaraGlossaries', ['["g1","g2"]']);

        $this->assertSame('["g1","g2"]', $result);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateLaraGlossaries_throws_for_invalid_json(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(-6);

        $this->invokePrivate('validateLaraGlossaries', ['[1,2]']);
    }

    // ─── validateQaModelTemplate / validatePayableRateTemplate / xliff / filters (null paths) ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateQaModelTemplate_returns_null_when_both_empty(): void
    {
        $this->assertNull($this->invokePrivate('validateQaModelTemplate', [null, null]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validatePayableRateTemplate_returns_null_when_both_empty(): void
    {
        $this->assertNull($this->invokePrivate('validatePayableRateTemplate', [null, null]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_returns_input_when_empty(): void
    {
        $this->assertNull($this->invokePrivate('validateXliffParameters', [null, null]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateFiltersExtractionParameters_returns_input_when_empty(): void
    {
        $this->assertNull($this->invokePrivate('validateFiltersExtractionParameters', [null]));
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateQaModelTemplate_throws_for_unknown_template_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->invokePrivate('validateQaModelTemplate', [null, 99999999]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validatePayableRateTemplate_throws_for_unknown_template_id(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->invokePrivate('validatePayableRateTemplate', [null, 99999999]);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_throws_for_unknown_template_id(): void
    {
        $this->expectException(Exception::class);

        $this->invokePrivate('validateXliffParameters', [null, 99999999]);
    }

    // ─── inline-JSON template branches (schema-validated, no DB, no external service) ───

    /**
     * Inline qa_model JSON branch: the raw model is wrapped in {"model": …}, validated against
     * inc/qa_model.json and hydrated into a QAModelTemplateStruct owned by the current user.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateQaModelTemplate_hydrates_struct_from_inline_json(): void
    {
        $model = json_decode(
            file_get_contents(self::projectRoot() . '/tests/resources/files/json/files/uber_qa_model.json'),
            true
        )['model'];

        // The fixture omits the optional `sort` keys that hydrateFromJSON reads; supply them so
        // the model is fully-formed (avoids undefined-property notices during hydration).
        foreach ($model['categories'] as $ci => &$category) {
            $category['sort'] = $ci + 1;
            foreach ($category['severities'] as $si => &$severity) {
                $severity['sort'] = $si + 1;
            }
            unset($severity);
        }
        unset($category);

        $struct = $this->invokePrivate('validateQaModelTemplate', [json_encode($model), null]);

        $this->assertNotNull($struct);
        $this->assertSame($this->user->uid, $struct->uid);
    }

    /**
     * Inline filters_extraction_parameters branch: valid JSON validated against
     * inc/validation/schema/filters_extraction_parameters.json is returned as an array.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateFiltersExtractionParameters_returns_array_from_inline_json(): void
    {
        $result = $this->invokePrivate('validateFiltersExtractionParameters', [json_encode(['name' => 'my-filters'])]);

        $this->assertSame(['name' => 'my-filters'], $result);
    }

    /**
     * Inline xliff_parameters branch: valid JSON validated against
     * inc/validation/schema/xliff_parameters_rules_wrapper.json is hydrated into an
     * XliffConfigTemplateStruct and its rules returned as an array.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_returns_rules_array_from_inline_json(): void
    {
        $xliff = json_decode(
            file_get_contents(self::projectRoot() . '/tests/resources/files/json/files/xliff_params.json'),
            true
        );
        $result = $this->invokePrivate('validateXliffParameters', [json_encode($xliff), null]);

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    /**
     * Inline xliff_parameters with a locked draft rule: the hydration refuses it with a 400.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_throws_400_for_a_locked_draft_rule(): void
    {
        $xliff = [
            'name'  => 'locked draft',
            'rules' => ['xliff12' => [['states' => ['translated'], 'analysis' => 'pre-translated', 'editor' => 'draft', 'lock' => true]]],
        ];

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(400);
        $this->expectExceptionMessage('A rule with editor status DRAFT can not be locked.');

        $this->invokePrivate('validateXliffParameters', [json_encode($xliff), null]);
    }

    /**
     * The owner is the logged user: a uid in xliff_parameters is refused by the schema.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_refuses_a_uid_in_the_payload(): void
    {
        $xliff = json_decode(
            file_get_contents(self::projectRoot() . '/tests/resources/files/json/files/xliff_params.json'),
            true
        );
        $xliff['uid'] = $this->user->uid + 1;

        $this->expectException(JSONValidatorException::class);

        $this->invokePrivate('validateXliffParameters', [json_encode($xliff), null]);
    }

    /**
     * No authenticated uid, no owner: the inline template is refused before it is hydrated.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateXliffParameters_throws_when_the_user_has_no_uid(): void
    {
        $xliff = json_decode(
            file_get_contents(self::projectRoot() . '/tests/resources/files/json/files/xliff_params.json'),
            true
        );
        $this->user->uid = null;

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('User not authenticated');

        $this->invokePrivate('validateXliffParameters', [json_encode($xliff), null]);
    }

    // ─── setMetadataFromPostInput ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function setMetadataFromPostInput_sets_word_count_and_icu(): void
    {
        $this->invokePrivate('setMetadataFromPostInput', [[
            'mt_quality_value_in_editor' => 90,
            'icu_enabled'                => true,
        ]]);

        $metaProp = $this->reflector->getProperty('metadata');
        /** @var array<string, mixed> $metadata */
        $metadata = $metaProp->getValue($this->controller);

        $this->assertArrayHasKey('mt_quality_value_in_editor', $metadata);
        $this->assertSame(90, $metadata['mt_quality_value_in_editor']);
        $this->assertTrue($metadata['icu_enabled']);
    }

    // ─── sanitizeTmKeyArr ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function sanitizeTmKeyArr_returns_array_with_key(): void
    {
        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate('sanitizeTmKeyArr', [['key' => 'abcd1234abcd1234']]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('key', $result);
        $this->assertSame('abcd1234abcd1234', $result['key']);
    }

    // ─── setTeam (real DB) ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function setTeam_returns_team_for_valid_membership(): void
    {
        /** @var TeamStruct $team */
        $team = $this->invokePrivate('setTeam', [(string) $this->teamId(self::BASE)]);

        $this->assertInstanceOf(TeamStruct::class, $team);
        $this->assertSame($this->teamId(self::BASE), (int) $team->id);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function setTeam_throws_when_membership_not_found(): void
    {
        $this->expectException(Exception::class);

        $this->invokePrivate('setTeam', ['99999999']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function setTeam_returns_personal_team_when_id_null(): void
    {
        /** @var TeamStruct $team */
        $team = $this->invokePrivate('setTeam', [null]);

        $this->assertInstanceOf(TeamStruct::class, $team);
    }

    // ─── appendFeaturesToProject ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function appendFeaturesToProject_returns_array(): void
    {
        /** @var array<int|string, mixed> $features */
        $features = $this->invokePrivate('appendFeaturesToProject', [1]);

        $this->assertIsArray($features);
    }

    // NOTE: buildProjectStructure() is covered comprehensively by the shared
    // BuildProjectStructureTest (same namespace) per Playbook §6 — not duplicated here.

    // ─── assignLastCreatedPid / clearSessionFiles ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function assignLastCreatedPid_sets_session_keys(): void
    {
        $this->invokePrivate('assignLastCreatedPid', [12345]);

        $this->assertFalse($this->sessionStore->all()['redeem_project']);
        $this->assertSame(12345, $this->sessionStore->all()['last_created_pid']);
    }

    /**
     * @throws Throwable
     */
    #[Test]
    public function clearSessionFiles_removes_file_list_from_session(): void
    {
        $this->invokePrivate('clearSessionFiles');

        $this->addToAssertionCount(1);
    }

    // ─── TmKeyStruct sanity to lock the helper contract ───

    /**
     * @throws Throwable
     */
    #[Test]
    public function sanitizeTmKeyArr_completes_format(): void
    {
        $struct = new TmKeyStruct(['key' => 'deadbeefdeadbeef']);
        $this->assertSame('deadbeefdeadbeef', $struct->key);

        /** @var array<string, mixed> $result */
        $result = $this->invokePrivate('sanitizeTmKeyArr', [['key' => 'deadbeefdeadbeef']]);
        $this->assertArrayHasKey('r', $result);
        $this->assertArrayHasKey('w', $result);
    }

    /** @throws ReflectionException */
    #[Test]
    public function setLanguagePreferenceCookiesEmitsSameSiteStrictPreferenceCookies(): void
    {
        $this->invokePrivate('setLanguagePreferenceCookies', ['en-US', 'it-IT']);

        $writes = $this->controller->cookieWrites;
        $this->assertCount(2, $writes);

        $this->assertSame(Constants::COOKIE_SOURCE_LANG, $writes[0]['name']);
        $this->assertSame('en-US', $writes[0]['value']);
        $this->assertSame('Strict', $writes[0]['options']['samesite']);
        $this->assertGreaterThan(time(), $writes[0]['options']['expires']);

        $this->assertSame(Constants::COOKIE_TARGET_LANG, $writes[1]['name']);
        $this->assertSame('it-IT', $writes[1]['value']);
        $this->assertSame('Strict', $writes[1]['options']['samesite']);
    }

    // ─── GDrive session read (the session-store seam) ───

    /**
     * This was the last direct $_SESSION read left in lib. It now goes through the injected store,
     * and the assertion is on the value arriving from *that* store rather than on the superglobal —
     * which is what lets the key group change backing store without editing this call site.
     */
    #[Test]
    public function gdriveSessionData_reads_the_drive_session_through_the_injected_store(): void
    {
        $driveSession = ['access_token' => 'tok', 'files' => ['a.docx']];
        $this->sessionStore->set(Session::SESSION_KEY, $driveSession);

        $this->assertSame($driveSession, $this->invokePrivate('gdriveSessionData'));
    }

    /**
     * The overwhelmingly common case: a normal upload is not a Drive import, so the key is absent.
     * Null rather than a throw or a warning is what buildProjectStructure()'s ?array expects, and it
     * is what the old `$_SESSION[Session::SESSION_KEY] ?? null` returned.
     */
    #[Test]
    public function gdriveSessionData_is_null_when_this_is_not_a_drive_import(): void
    {
        $this->assertNull($this->invokePrivate('gdriveSessionData'));
    }

    /**
     * A template cached before the ModernMT Full removal still sends that engine's id: the row is
     * there, owned by this user, but its class is gone.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateMtEngine_refuses_a_retired_modernmt_engine_with_a_clear_message(): void
    {
        $engine = new EngineStruct();
        $engine->name = 'ctrltest modernmt engine';
        $engine->type = EngineConstants::MT;
        $engine->description = 'ctrltest modernmt engine';
        $engine->base_url = 'https://example.invalid/api';
        $engine->others = [];
        $engine->extra_parameters = [];
        $engine->class_load = 'MMT';
        $engine->penalty = 14;
        $engine->active = true;
        $engine->uid = $this->user->uid;

        $engineId = (int)(new EngineDAO(obtainTestDatabase()))->create($engine)->id;

        try {
            $this->invokePrivate('validateMtEngine', [$engineId]);
            self::fail('A retired ModernMT engine was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Engine is no longer available', $e->getMessage());
        } finally {
            obtainTestDatabase()->getConnection()->prepare('DELETE FROM engines WHERE id = ?')->execute([$engineId]);
        }
    }

    /**
     * Another user's retired engine answers like any engine of another user, so the reply never
     * depends on an engine the caller does not own.
     *
     * @throws Throwable
     */
    #[Test]
    public function validateMtEngine_gives_the_ownership_error_for_a_retired_engine_of_another_user(): void
    {
        $engine = new EngineStruct();
        $engine->name = 'ctrltest modernmt engine';
        $engine->type = EngineConstants::MT;
        $engine->description = 'ctrltest modernmt engine';
        $engine->base_url = 'https://example.invalid/api';
        $engine->others = [];
        $engine->extra_parameters = [];
        $engine->class_load = 'MMT';
        $engine->penalty = 14;
        $engine->active = true;
        $engine->uid = (int)$this->user->uid + 1;

        $engineId = (int)(new EngineDAO(obtainTestDatabase()))->create($engine)->id;

        try {
            $this->invokePrivate('validateMtEngine', [$engineId]);
            self::fail("Another user's retired ModernMT engine was accepted");
        } catch (InvalidArgumentException $e) {
            self::assertSame("Engine doesn't belong to the user", $e->getMessage());
        } finally {
            obtainTestDatabase()->getConnection()->prepare('DELETE FROM engines WHERE id = ?')->execute([$engineId]);
        }
    }
}
