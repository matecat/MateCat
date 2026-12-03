<?php

/** @noinspection PhpConditionAlreadyCheckedInspection */
declare(strict_types=1);

namespace Matecat\Core\Engines;
use Exception;
use InvalidArgumentException;
use Lara\AccessKey;
use Lara\Glossaries;
use Lara\Internal\HttpClient;
use Lara\LaraApiException;
use Lara\LaraException;
use Lara\Memories;
use Lara\Memory;
use Lara\TextBlock;
use Lara\TextResult;
use Lara\TranslateOptions;
use Matecat\TestHelpers\AbstractTest;
use Model\Engines\Structs\EngineStruct;
use Model\TmKeyManagement\MemoryKeyStruct;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use Throwable;
use Utils\Constants\Constants;
use Utils\Constants\EngineConstants;
use Utils\Engines\AbstractEngine;
use Utils\Engines\Lara;
use Utils\Engines\Lara\HeaderField;
use Utils\Engines\Lara\Headers;
use Utils\Engines\Lara\HttpClientInterface;
use Utils\Engines\Lara\LaraClient;
use Utils\Engines\MMT;
use Utils\Registry\AppConfig;
use Utils\Engines\Results\MyMemory\Matches;
use Utils\Engines\MMT\MMTServiceApiException;
use Utils\Engines\Results\MyMemory\GetMemoryResponse;
use Model\Projects\MetadataDao;
use Model\Projects\ProjectsMetadataMarshaller;
use Utils\Logger\MatecatLogger;
use Utils\Redis\RedisHandler;
use Utils\TmKeyManagement\TmKeyStruct;

class LaraEngineTest extends AbstractTest
{
    private TestLara $engine;

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();
        $struct = EngineStruct::getStruct();
        $struct->class_load = Lara::class;
        $struct->name = 'Lara';
        $struct->type = EngineConstants::MT;
        $struct->extra_parameters = [
            'Lara-AccessKeyId' => 'id',
            'Lara-AccessKeySecret' => 'secret',
            'MMT-License' => 'license',
        ];
        $this->engine = new TestLara($struct, obtainTestDatabase());
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSuccessReturnsGetMemoryResponseWithMatch(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createMock(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->expects(self::once())
            ->method('translate')
            ->willReturn(new TextResult('application/xliff+xml', 'en-US', [
                new TextBlock('translated segment', true),
            ]));
        $this->engine->setMockClient($client);
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'keys' => ['k1', 'k2'],
            'context_list_before' => [],
            'context_list_after' => [],
        ]);
        self::assertInstanceOf(GetMemoryResponse::class, $response);
        self::assertSame(200, $response->responseStatus);
        self::assertCount(1, $response->matches);
        self::assertSame('translated segment', $response->matches[0]->raw_translation);
        self::assertSame('ext_my_k1,ext_my_k2', $httpClient->capturedHeaders[Headers::LARA_MEMORIES_IDS] ?? null);
    }
    /**
     * Regression test for the Lara "glossaries" implode() crash.
     *
     * MetadataDao::getValue() returns the ALREADY-unmarshalled LARA_GLOSSARIES value.
     * For that key the marshaller decodes it to a string[] array (not a MetadataStruct),
     * so the debug-log line in get() must implode the array itself. Because that debug
     * array is built unconditionally (regardless of log level), the previous
     * `implode(",", $laraGlossaries->value)` dereferenced ->value on a plain array and
     * raised an Error/TypeError, aborting EVERY Lara get() contribution for any project
     * that had lara_glossaries metadata set. This test drives get() with a project whose
     * lara_glossaries metadata is a real JSON array and asserts it completes normally.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithProjectLaraGlossariesMetadataDoesNotThrowBuildingDebugLog(): void
    {
        $idProject  = 1;
        $glossaryKey = ProjectsMetadataMarshaller::LARA_GLOSSARIES->value;

        // Seed real project_metadata: LARA_GLOSSARIES is persisted as a JSON array string
        // and getValue() unmarshalls it back into a string[] array.
        $metadataDao = new MetadataDao(obtainTestDatabase());
        $metadataDao->delete($idProject, $glossaryKey);
        $metadataDao->set($idProject, $glossaryKey, json_encode(['mem_abc', 'mem_def']));

        // Contract lock (the exact assumption line 351 of Lara::get() depends on):
        // the value get() reads back is a string[] array, NOT a struct nor a string.
        self::assertSame(['mem_abc', 'mem_def'], $metadataDao->getValue($idProject, $glossaryKey));

        $httpClient = new TestHttpClient();
        $client = $this->createMock(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->expects(self::once())
            ->method('translate')
            ->willReturn(new TextResult('application/xliff+xml', 'en-US', [
                new TextBlock('glossary translation', true),
            ]));
        $this->engine->setMockClient($client);

        try {
            $response = $this->engine->get([
                'segment' => 'source segment',
                'source' => 'en-US',
                'target' => 'it-IT',
                'keys' => ['k1'],
                'id_project' => $idProject,
                'context_list_before' => [],
                'context_list_after' => [],
            ]);
        } finally {
            // Keep project 1 metadata clean so sibling suites are unaffected.
            $metadataDao->delete($idProject, $glossaryKey);
        }

        self::assertInstanceOf(GetMemoryResponse::class, $response);
        self::assertSame(200, $response->responseStatus);
        self::assertCount(1, $response->matches);
        self::assertSame('glossary translation', $response->matches[0]->raw_translation);
    }
    /**
     * Builds a LaraClient mock that captures the TranslateOptions handed to translate(),
     * so a test can assert on what was actually sent to Lara.
     *
     * @param TranslateOptions|null $captured Filled in with the options of the single translate() call.
     */
    private function mockClientCapturingOptions(?TranslateOptions &$captured, string $translation): LaraClient
    {
        $client = $this->createMock(LaraClient::class);
        $client->method('getHttpClient')->willReturn(new TestHttpClient());
        $client->expects(self::once())
            ->method('translate')
            ->willReturnCallback(
                function ($text, $source, $target, $options) use (&$captured, $translation): TextResult {
                    $captured = $options;

                    return new TextResult('application/xliff+xml', 'en-US', [
                        new TextBlock($translation, true),
                    ]);
                }
            );

        return $client;
    }
    /**
     * Runs get() against a project whose segmentation_rule metadata is $segmentationRule
     * (null means: no metadata row at all) and returns the multiline flag actually sent to Lara.
     *
     * @throws LaraException
     * @throws Exception
     */
    private function multilineSentForSegmentationRule(?string $segmentationRule, bool $withIdProject = true): ?bool
    {
        $idProject = 1;
        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;

        $metadataDao = new MetadataDao(obtainTestDatabase());
        // set()/delete() both destroy the metadata cache, so the setCacheTTL(86400) read
        // inside get() cannot serve a value seeded by a sibling test.
        $metadataDao->delete($idProject, $key);
        if ($segmentationRule !== null) {
            $metadataDao->set($idProject, $key, $segmentationRule);
            self::assertSame($segmentationRule, $metadataDao->getValue($idProject, $key));
        }

        $captured = null;
        $this->engine->setMockClient($this->mockClientCapturingOptions($captured, 'translated segment'));

        $config = [
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'keys' => ['k1'],
            'context_list_before' => [],
            'context_list_after' => [],
        ];

        if ($withIdProject) {
            $config['id_project'] = $idProject;
        }

        try {
            $response = $this->engine->get($config);
        } finally {
            // Keep project 1 metadata clean so sibling suites are unaffected.
            $metadataDao->delete($idProject, $key);
        }

        self::assertSame(200, $response->responseStatus);
        self::assertSame('translated segment', $response->matches[0]->raw_translation);
        self::assertInstanceOf(TranslateOptions::class, $captured);

        return $captured->isMultiline();
    }
    /**
     * Paragraph segmentation produces one segment per paragraph, so Lara receives large
     * multi-sentence blocks. Lara is not trained to split such a block itself, and quality
     * drops when it is asked to: multiline must be enabled for these projects.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSendsMultilineTrueWhenProjectSegmentationRuleIsParagraph(): void
    {
        self::assertTrue($this->multilineSentForSegmentationRule(Constants::SEG_RULE_PARAGRAPH));
    }
    /**
     * Only 'paragraph' flips the flag: 'patent' still segments by sentence.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSendsMultilineFalseWhenProjectSegmentationRuleIsPatent(): void
    {
        self::assertFalse($this->multilineSentForSegmentationRule(Constants::SEG_RULE_PATENT));
    }
    /**
     * 'standard'/'General' is normalized to null by Constants::validateSegmentationRules() and
     * therefore never stored, exactly like every project created before this feature existed.
     * No row must mean multiline = false.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSendsMultilineFalseWhenProjectHasNoSegmentationRuleMetadata(): void
    {
        self::assertFalse($this->multilineSentForSegmentationRule(null));
    }
    /**
     * Callers that do not provide id_project (no project context) cannot be resolved to a
     * segmentation rule and must default to false rather than reading metadata for project 0.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSendsMultilineFalseWhenIdProjectIsMissing(): void
    {
        self::assertFalse(
            $this->multilineSentForSegmentationRule(Constants::SEG_RULE_PARAGRAPH, false)
        );
    }
    /**
     * Regression test: $multiline used to be computed inside the non-Think branch only, while the
     * "Lara Think" branch (translation already produced by the browser) logs it too. That raised
     * "Warning: Undefined variable $multiline" on every Think contribution. phpunit.xml does not
     * enable failOnWarning, so this test installs its own handler to turn the warning into a failure.
     *
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getLaraThinkRequestDoesNotEmitUndefinedVariableWarning(): void
    {
        $idProject = 1;
        $key = ProjectsMetadataMarshaller::SEGMENTATION_RULE->value;

        $metadataDao = new MetadataDao(obtainTestDatabase());
        $metadataDao->delete($idProject, $key);
        $metadataDao->set($idProject, $key, Constants::SEG_RULE_PARAGRAPH);

        set_error_handler(static function (int $severity, string $message): bool {
            throw new RuntimeException($message);
        }, E_WARNING);

        try {
            $response = $this->engine->get([
                'segment' => 'source segment',
                'source' => 'en-US',
                'target' => 'it-IT',
                'id_project' => $idProject,
                'translation' => 'already translated',
                'reasoning' => false,
                'lara_model' => 'think',
            ]);
        } finally {
            restore_error_handler();
            $metadataDao->delete($idProject, $key);
        }

        self::assertSame(200, $response->responseStatus);
        self::assertSame('already translated', $response->matches[0]->raw_translation);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getSuccessWithTuidStyleContextAndScoreCoversAdvancedPath(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createMock(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->expects(self::once())
            ->method('translate')
            ->willReturn(new TextResult('application/xliff+xml', 'en-US', [
                new TextBlock('<b>locked</b>', false),
                new TextBlock('advanced translation', true),
            ]));
        $this->engine->setMockClient($client);
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->with('en-US', 'it-IT', 'source segment', 'advanced translation', '2')
            ->willReturn(0.88);
        $this->engine->qualityEstimationEngine = $mmt;
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'keys' => ['k1'],
            'context_list_before' => ['before context'],
            'context_list_after' => ['after context'],
            'include_score' => true,
            'mt_qe_engine_id' => '2',
            'tuid' => 'tuid-advanced',
            'lara_style' => 'fluid',
        ]);
        self::assertSame(200, $response->responseStatus);
        self::assertSame('advanced translation', $response->matches[0]->raw_translation);
        self::assertSame(0.88, $response->matches[0]->score);
        self::assertSame('ext_my_k1', $httpClient->capturedHeaders[Headers::LARA_MEMORIES_IDS] ?? null);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getInAnalysisModeUsesIdUserKeysForContribution(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createMock(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->expects(self::once())
            ->method('translate')
            ->willReturn(new TextResult('application/xliff+xml', 'en-US', [
                new TextBlock('analysis translation', true),
            ]));
        $this->engine->setMockClient($client);
        $this->engine->setAnalysis(true)->setSkipAnalysis(false);
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'id_user' => ['u1', 'u2'],
            'context_list_before' => [],
            'context_list_after' => [],
        ]);
        self::assertSame(200, $response->responseStatus);
        self::assertSame('analysis translation', $response->matches[0]->raw_translation);
        self::assertSame('ext_my_u1,ext_my_u2', $httpClient->capturedHeaders[Headers::LARA_MEMORIES_IDS] ?? null);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithAnalysisAndSkipAnalysisReturnsEmptyResponse(): void
    {
        $response = $this->engine
            ->setAnalysis()
            ->setSkipAnalysis()
            ->get([
                'segment' => 'source segment',
                'source' => 'en-US',
                'target' => 'it-IT',
            ]);
        self::assertInstanceOf(GetMemoryResponse::class, $response);
        self::assertSame(200, $response->responseStatus);
        self::assertSame([], $response->matches);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithUrLatnPkTargetReturnsEmptyResponse(): void
    {
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'ur-Latn-PK',
        ]);
        self::assertInstanceOf(GetMemoryResponse::class, $response);
        self::assertSame(200, $response->responseStatus);
        self::assertSame([], $response->matches);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getErrorFromLaraFallsBackToGoogleTranslate(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->method('translate')->willThrowException(new LaraException('failure', 500));
        $this->engine->setMockClient($client);
        $this->engine->googleFallbackResponse = new GetMemoryResponse([
            'responseStatus' => 500,
            'responseDetails' => 'fallback failed',
            'matches' => [],
        ]);
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'job_id' => 1,
            'keys' => ['k1'],
            'context_list_before' => [],
            'context_list_after' => [],
        ]);
        self::assertSame(500, $response->responseStatus);
        self::assertCount(1, $this->engine->googleFallbackConfigs);
        self::assertSame('source segment', $this->engine->googleFallbackConfigs[0]['segment']);
        self::assertSame('en-US', $this->engine->googleFallbackConfigs[0]['source']);
        self::assertSame('it-IT', $this->engine->googleFallbackConfigs[0]['target']);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function get429WithMalformedUtf8MessageReturnsEmptyResponseWithoutFallback(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->method('translate')->willThrowException(new LaraException("\xB1\x31", 429));
        $this->engine->setMockClient($client);
        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'job_id' => 1,
            'keys' => ['k1'],
            'context_list_before' => [],
            'context_list_after' => [],
        ]);
        self::assertInstanceOf(GetMemoryResponse::class, $response);
        self::assertSame(200, $response->responseStatus);
        self::assertSame([], $response->matches);
        self::assertSame([], $this->engine->googleFallbackConfigs);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithProvidedTranslationBuildsThinkMatchWithoutCallingClient(): void
    {
        $response = $this->engine->get([
            'segment' => 'source segment',
            'translation' => 'browser translation',
            'reasoning' => false,
            'source' => 'en-US',
            'target' => 'it-IT',
        ]);
        self::assertSame(200, $response->responseStatus);
        self::assertCount(1, $response->matches);
        self::assertSame('browser translation', $response->matches[0]->raw_translation);
        self::assertSame('MT-Lara', $response->matches[0]->created_by);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithProvidedTranslationUsesThinkSuffixWhenReasoningIsNonBoolean(): void
    {
        $response = $this->engine->get([
            'segment' => 'source segment',
            'translation' => 'browser translation',
            'source' => 'en-US',
            'target' => 'it-IT',
            'reasoning' => 'yes',
            'lara_style' => 'creative',
        ]);
        self::assertSame(200, $response->responseStatus);
        self::assertSame('MT-Lara', $response->matches[0]->created_by);
        self::assertSame('creative', $response->matches[0]->style);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getWithInvalidCredentialsExceptionCodeReThrowsDomainMessage(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->method('translate')->willThrowException(new LaraException('auth failed', 401));
        $this->engine->setMockClient($client);
        try {
            $this->engine->get([
                'segment' => 'source segment',
                'source' => 'en-US',
                'target' => 'it-IT',
                'keys' => ['k1'],
                'context_list_before' => [],
                'context_list_after' => [],
            ]);
            self::fail('A 401 from Lara must be re-thrown');
        } catch (LaraException $exception) {
            self::assertStringContainsString('Lara credentials not valid', $exception->getMessage());
        }
        self::assertSame([], $this->engine->googleFallbackConfigs);
    }
    #[Test]
    public function reMapKeyListPrefixesKeysWithExtMy(): void
    {
        self::assertSame(['ext_my_a', 'ext_my_b'], $this->engine->reMapKeyList(['a', 'b']));
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function memoryExistsDelegatesToClientMemoriesGet(): void
    {
        $memory = new Memory('id1', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext1', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $memories->expects(self::once())
            ->method('get')
            ->with('ext_my_abc123')
            ->willReturn($memory);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $memoryKey = new MemoryKeyStruct();
        $memoryKey->tm_key = new TmKeyStruct(['key' => 'abc123']);
        $result = $this->engine->memoryExists($memoryKey);
        self::assertIsArray($result);
        self::assertSame('id1', $result['id']);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function memoryExistsReturnsNullWhenClientReturnsNull(): void
    {
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $memories->expects(self::once())
            ->method('get')
            ->with('ext_my_missing')
            ->willReturn(null);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $memoryKey = new MemoryKeyStruct();
        $memoryKey->tm_key = new TmKeyStruct(['key' => 'missing']);
        self::assertNull($this->engine->memoryExists($memoryKey));
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function memoryExistsUsesEmptyExternalSuffixWhenTmKeyIsMissing(): void
    {
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $memories->expects(self::once())
            ->method('get')
            ->with('ext_my_')
            ->willReturn(null);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $memoryKey = new MemoryKeyStruct();
        self::assertNull($this->engine->memoryExists($memoryKey));
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getAvailableLanguagesDelegatesToClientAndNormalizesCodes(): void
    {
        try {
            (new RedisHandler())->getConnection()->del('lara_languages');
        } catch (Throwable) {
        }
        $client = $this->createMock(LaraClient::class);
        $client->expects(self::once())
            ->method('getLanguages')
            ->willReturn(['en-US', 'it-IT', 'en-GB']);
        $this->engine->setMockClient($client);
        $languages = $this->engine->getAvailableLanguages();
        self::assertContains('en', $languages);
        self::assertContains('it', $languages);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getAvailableLanguagesReturnsCachedValueWithoutCallingClient(): void
    {
        try {
            (new RedisHandler())->getConnection()->setex('lara_languages', 60, serialize(['fr', 'de']));
        } catch (Throwable) {
            self::markTestSkipped('Redis not available for cache-path test');
        }
        $client = $this->createMock(LaraClient::class);
        $client->expects(self::never())->method('getLanguages');
        $this->engine->setMockClient($client);
        self::assertSame(['fr', 'de'], $this->engine->getAvailableLanguages());
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getAvailableLanguagesReturnsEmptyArrayWhenClientHasNoLanguages(): void
    {
        try {
            (new RedisHandler())->getConnection()->del('lara_languages');
        } catch (Throwable) {
        }
        $client = $this->createMock(LaraClient::class);
        $client->expects(self::once())
            ->method('getLanguages')
            ->willReturn([]);
        $this->engine->setMockClient($client);
        self::assertSame([], $this->engine->getAvailableLanguages());
    }

    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getAvailableLanguagesLogsAndFallsBackWhenCacheReadThrows(): void
    {
        try {
            (new RedisHandler())->getConnection()->setex('lara_languages', 60, serialize(['fr', 'de']));
        } catch (Throwable) {
            self::markTestSkipped('Redis not available for cache-path test');
        }

        // Force the cache read to throw: it must be swallowed+logged and the live client used,
        // ignoring the cached ['fr','de'].
        $this->engine->failCacheRead = true;

        $client = $this->createMock(LaraClient::class);
        $client->expects(self::once())
            ->method('getLanguages')
            ->willReturn(['en-US', 'it-IT']);
        $this->engine->setMockClient($client);

        $languages = $this->engine->getAvailableLanguages();

        self::assertContains('en', $languages);
        self::assertContains('it', $languages);
        self::assertNotContains('fr', $languages);
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function getInternalClientReturnsInjectedHttpClient(): void
    {
        $httpClient = new TestHttpClient();
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $this->engine->setMockClient($client);
        self::assertSame($httpClient, $this->engine->getInternalClient());
    }

    #[Test]
    public function getLaraClientReturnsTheClientTheEngineTranslatesWith(): void
    {
        $client = $this->createStub(LaraClient::class);
        $this->engine->setMockClient($client);

        self::assertSame($client, $this->engine->getLaraClient());
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateReturnsTrueWhenNoKeysProvided(): void
    {
        $this->engine->setMockClient($this->createStub(LaraClient::class));
        self::assertTrue($this->engine->update([
            'keys' => [],
        ]));
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateReturnsTrueForUrLatnPkGuard(): void
    {
        $this->engine->setMockClient($this->createStub(LaraClient::class));
        self::assertTrue($this->engine->update([
            'keys' => ['k1'],
            'target' => 'ur-Latn-PK',
        ]));
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateSuccessDelegatesToLaraAndPrivateMmt(): void
    {
        $httpClient = new TestHttpClient();
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTranslation'])
            ->getMock();
        $memories->expects(self::once())
            ->method('addTranslation')
            ->with(
                ['ext_my_k1'],
                'en-US',
                'it-IT',
                'source segment',
                'translated segment',
                'tuid-1',
                'before',
                'after',
                [
                    Headers::LARA_TUID_HEADER => 'tuid-1',
                    Headers::LARA_TRANSLATION_ORIGIN_HEADER => 'matecat',
                ]
            );
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $privateMmt = $this->createMock(MMT::class);
        $privateMmt->expects(self::once())->method('update')->willReturn(true);
        $this->engine->setMmtPrivateLicense($privateMmt);
        $result = $this->engine->update([
            'keys' => ['k1'],
            'source' => 'en-US',
            'target' => 'it-IT',
            'segment' => 'source segment',
            'translation' => 'translated segment',
            'tuid' => 'tuid-1',
            'context_before' => 'before',
            'context_after' => 'after',
            'translation_origin' => 'matecat',
        ]);
        self::assertTrue($result);
        self::assertSame('ext_my_k1', $httpClient->capturedHeaders[Headers::LARA_MEMORIES_IDS] ?? null);
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateSuccessWithoutPrivateMmtReturnsTrue(): void
    {
        $httpClient = new TestHttpClient();
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTranslation'])
            ->getMock();
        $memories->expects(self::once())->method('addTranslation');
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $result = $this->engine->update([
            'keys' => ['k1'],
            'source' => 'en-US',
            'target' => 'it-IT',
            'segment' => 'source segment',
            'translation' => 'translated segment',
            'tuid' => 'tuid-1',
            'context_before' => 'before',
            'context_after' => 'after',
            'translation_origin' => 'matecat',
        ]);
        self::assertTrue($result);
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateReturnsFalseWhenPrivateMmtReturnsFalse(): void
    {
        $httpClient = new TestHttpClient();
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTranslation'])
            ->getMock();
        $memories->expects(self::once())->method('addTranslation');
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $privateMmt = $this->createMock(MMT::class);
        $privateMmt->expects(self::once())->method('update')->willReturn(false);
        $this->engine->setMmtPrivateLicense($privateMmt);
        $result = $this->engine->update([
            'keys' => ['k1'],
            'source' => 'en-US',
            'target' => 'it-IT',
            'segment' => 'source segment',
            'translation' => 'translated segment',
            'tuid' => 'tuid-1',
            'context_before' => 'before',
            'context_after' => 'after',
            'translation_origin' => 'matecat',
        ]);
        self::assertFalse($result);
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function updateReturnsFalseWhenLaraAddTranslationThrows(): void
    {
        $httpClient = new TestHttpClient();
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTranslation'])
            ->getMock();
        $memories->expects(self::once())
            ->method('addTranslation')
            ->willThrowException(new Exception('network failure'));
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn($httpClient);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $result = $this->engine->update([
            'keys' => ['k1'],
            'source' => 'en-US',
            'target' => 'it-IT',
            'segment' => 'source segment',
            'translation' => 'translated segment',
            'tuid' => 'tuid-1',
            'context_before' => 'before',
            'context_after' => 'after',
            'translation_origin' => 'matecat',
        ]);
        self::assertFalse($result);
    }
    #[Test]
    public function headersAndHeaderFieldExposeExpectedValues(): void
    {
        $field = new HeaderField('X-Test', 'value');
        self::assertSame('X-Test', $field->getKey());
        self::assertSame('value', $field->getValue());
        self::assertSame(['X-Test' => 'value'], $field->getArrayCopy());
        $headers = new Headers('tuid-1', 'origin-1');
        self::assertSame('tuid-1', $headers->getTuid()?->getValue());
        self::assertSame('origin-1', $headers->getTranslationOrigin()?->getValue());
        $headers->setTuid('tuid-2')->setTranslationOrigin('origin-2');
        self::assertSame([
            Headers::LARA_TUID_HEADER => 'tuid-2',
            Headers::LARA_TRANSLATION_ORIGIN_HEADER => 'origin-2',
        ], $headers->getArrayCopy());
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getGlossariesReturnsFromClientAndSupportsEmptyList(): void
    {
        $glossaries = $this->getMockBuilder(Glossaries::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAll'])
            ->getMock();
        $glossaries->expects(self::once())->method('getAll')->willReturn([]);
        $client = $this->createStub(LaraClient::class);
        $client->glossaries = $glossaries;
        $this->engine->setMockClient($client);
        self::assertSame([], $this->engine->getGlossaries());
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getGlossariesReturnsNonEmptyListFromClient(): void
    {
        $item = new stdClass();
        $item->id = 'g1';
        $glossaries = $this->getMockBuilder(Glossaries::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAll'])
            ->getMock();
        $glossaries->expects(self::once())->method('getAll')->willReturn([$item]);
        $client = $this->createStub(LaraClient::class);
        $client->glossaries = $glossaries;
        $this->engine->setMockClient($client);
        $result = $this->engine->getGlossaries();
        self::assertCount(1, $result);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getGlossariesReturnsEmptyWhenClientGlossariesIsEmpty(): void
    {
        $client = $this->createStub(LaraClient::class);
        $client->glossaries = null;
        $this->engine->setMockClient($client);
        self::assertSame([], $this->engine->getGlossaries());
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function deleteMemoryReturnsSerializedResponse(): void
    {
        $deleted = new Memory('id-del', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete'])
            ->getMock();
        $memories->expects(self::once())->method('delete')->with('mem-1')->willReturn($deleted);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $result = $this->engine->deleteMemory(['id' => 'mem-1', 'externalId' => 'ext_my_abc']);
        self::assertSame('id-del', $result['id'] ?? null);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function deleteMemoryReturnsEmptyArrayOnNotFound(): void
    {
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete'])
            ->getMock();
        $memories->expects(self::once())
            ->method('delete')
            ->willThrowException(new LaraApiException(404, 'NotFound', 'no memory'));
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        self::assertSame([], $this->engine->deleteMemory(['id' => 'missing', 'externalId' => 'ext_my_missing']));
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function deleteMemoryRethrowsNon404ApiException(): void
    {
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete'])
            ->getMock();
        $memories->expects(self::once())
            ->method('delete')
            ->willThrowException(new LaraApiException(500, 'ServerError', 'boom'));
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $this->expectException(LaraApiException::class);
        $this->engine->deleteMemory(['id' => 'fail', 'externalId' => 'ext_my_fail']);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function deleteMemoryWithPrivateMmtDeletesBothSides(): void
    {
        $deleted = new Memory('id-del', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete'])
            ->getMock();
        $memories->expects(self::once())->method('delete')->willReturn($deleted);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $privateMmt = $this->createMock(MMT::class);
        $privateMmt->expects(self::once())->method('getMemoryIfMine')->willReturn(['id' => 1]);
        $privateMmt->expects(self::once())->method('deleteMemory');
        $this->engine->setMmtPrivateLicense($privateMmt);
        $this->engine->deleteMemory(['id' => 'mem-1', 'externalId' => 'ext_my_abc']);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function deleteMemoryWithPrivateMmtSkipsDeleteWhenMemoryIsMissingInMmt(): void
    {
        $deleted = new Memory('id-del', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['delete'])
            ->getMock();
        $memories->expects(self::once())->method('delete')->willReturn($deleted);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $privateMmt = $this->createMock(MMT::class);
        $privateMmt->expects(self::once())->method('getMemoryIfMine')->willReturn([]);
        $privateMmt->expects(self::never())->method('deleteMemory');
        $this->engine->setMmtPrivateLicense($privateMmt);
        $this->engine->deleteMemory(['id' => 'mem-1', 'externalId' => 'ext_my_abc']);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function getMemoryIfMineAliasesMemoryExists(): void
    {
        $memory = new Memory('id1', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext1', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $memories->expects(self::once())->method('get')->willReturn($memory);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $memoryKey = new MemoryKeyStruct();
        $memoryKey->tm_key = new TmKeyStruct(['key' => 'abc123']);
        $result = $this->engine->getMemoryIfMine($memoryKey);
        self::assertSame('id1', $result['id'] ?? null);
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function importMemoryImportsToLaraAndPrivateMmt(): void
    {
        $memory = new Memory('id1', '2026-01-01', '2026-01-01', '2026-01-01', 'name', 'owner', 1, 'ext1', 'sec');
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get', 'importTmx'])
            ->getMock();
        $memories->expects(self::once())->method('get')->with('ext_my_key1')->willReturn($memory);
        $memories->expects(self::once())->method('importTmx')
            ->with(
                'ext_my_key1',
                self::callback(static fn (string $path): bool => str_ends_with($path, '.gz') && is_file($path)),
                true
            )
            ->willReturn(new stdClass());
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $privateMmt = $this->createMock(MMT::class);
        $privateMmt->expects(self::once())->method('importMemory');
        $this->engine->setMmtPrivateLicense($privateMmt);
        $tmp = tempnam(sys_get_temp_dir(), 'lara_');
        self::assertIsString($tmp);
        file_put_contents($tmp, "<tmx>test</tmx>\n");
        $user = UserStruct::getStruct();
        $this->engine->importMemory($tmp, 'key1', $user);
        @unlink($tmp);
        @unlink($tmp . '.gz');
    }
    /**
     * @throws LaraException
     * @throws Exception
     */
    #[Test]
    public function importMemoryThrowsWhenLaraMemoryDoesNotExist(): void
    {
        $memories = $this->getMockBuilder(Memories::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['get'])
            ->getMock();
        $memories->expects(self::once())->method('get')->willReturn(null);
        $client = $this->createStub(LaraClient::class);
        $client->memories = $memories;
        $this->engine->setMockClient($client);
        $tmp = tempnam(sys_get_temp_dir(), 'lara_');
        self::assertIsString($tmp);
        file_put_contents($tmp, "<tmx>test</tmx>\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('404 not found');
        try {
            $this->engine->importMemory($tmp, 'missing', UserStruct::getStruct());
        } finally {
            @unlink($tmp);
            @unlink($tmp . '.gz');
        }
    }
    #[Test]
    public function deleteAlwaysReturnsTrue(): void
    {
        self::assertTrue($this->engine->delete([]));
    }
    #[Test]
    public function setIsNoOpAndReturnsNull(): void
    {
        self::assertNull($this->engine->set([]));
    }
    #[Test]
    public function decodeWrapperReturnsEmptyArray(): void
    {
        self::assertSame([], $this->engine->decodeForTest('raw'));
    }
    #[Test]
    public function reMapKeyListReturnsEmptyArrayWhenInputIsEmpty(): void
    {
        self::assertSame([], $this->engine->reMapKeyList());
    }
    #[Test]
    public function syncMemoriesHandlesMissingProjectGracefully(): void
    {
        $this->engine->syncMemories([
            'id' => -1,
            'id_customer' => 'nobody@example.invalid',
        ]);
        self::assertTrue(true);
    }
    /**
     * @throws Exception
     */
    #[Test]
    public function staticConfigurationMethodsBehaveAsExpected(): void
    {
        self::assertSame(['enable_mt_analysis', 'lara_style', 'lara_style_guideline_id', 'lara_glossaries'], Lara::getConfigurationParameters());
        self::assertSame('faithful', Lara::validateLaraStyle('faithful'));
        $this->expectException(InvalidArgumentException::class);
        Lara::validateLaraStyle('invalid-style');
    }

    #[Test]
    public function hasBuiltInQualityEstimationIsTrue(): void
    {
        self::assertTrue($this->engine->hasBuiltInQualityEstimation());
    }

    #[Test]
    public function getQualityEstimationSuccessReturnsFloat(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->with('en-US', 'it-IT', 'source', 'translation', '2')
            ->willReturn(0.91);
        $this->engine->qualityEstimationEngine = $mmt;

        self::assertSame(0.91, $this->engine->getQualityEstimation('en-US', 'it-IT', 'source', 'translation'));
    }

    #[Test]
    public function getQualityEstimationErrorReturnsNull(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->willThrowException(new MMTServiceApiException('Error', 500, 'failed'));
        $this->engine->qualityEstimationEngine = $mmt;

        self::assertNull($this->engine->getQualityEstimation('en-US', 'it-IT', 'source', 'translation'));
    }

    #[Test]
    public function getQualityEstimationWithoutModernMtLicenseReturnsNull(): void
    {
        $this->engine->qualityEstimationEngine = null;

        self::assertNull($this->engine->getQualityEstimation('en-US', 'it-IT', 'source', 'translation'));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function getWithProvidedTranslationAndScoreUsesTheRequestedPurfectModel(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->with('en-US', 'it-IT', 'source segment', 'browser translation', '3')
            ->willReturn(0.77);
        $this->engine->qualityEstimationEngine = $mmt;

        $response = $this->engine->get([
            'segment' => 'source segment',
            'translation' => 'browser translation',
            'reasoning' => false,
            'source' => 'en-US',
            'target' => 'it-IT',
            'include_score' => true,
            'mt_qe_engine_id' => 3,
        ]);

        self::assertSame(0.77, $response->matches[0]->score);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function getWithProvidedTranslationAndScoreUsesDefaultPurfectModelWhenMissing(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->with('en-US', 'it-IT', 'source segment', 'browser translation', '2')
            ->willReturn(0.66);
        $this->engine->qualityEstimationEngine = $mmt;

        $response = $this->engine->get([
            'segment' => 'source segment',
            'translation' => 'browser translation',
            'reasoning' => false,
            'source' => 'en-US',
            'target' => 'it-IT',
            'include_score' => true,
        ]);

        self::assertSame(0.66, $response->matches[0]->score);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function getWithoutIncludeScoreDoesNotCallQualityEstimation(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::never())->method('getQualityEstimation');
        $this->engine->qualityEstimationEngine = $mmt;

        $response = $this->engine->get([
            'segment' => 'source segment',
            'translation' => 'browser translation',
            'reasoning' => false,
            'source' => 'en-US',
            'target' => 'it-IT',
            'mt_qe_engine_id' => 3,
        ]);

        self::assertNull($response->matches[0]->score);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function getScoresTheGoogleFallbackTranslationWhenLaraFails(): void
    {
        $client = $this->createStub(LaraClient::class);
        $client->method('getHttpClient')->willReturn(new TestHttpClient());
        $client->method('translate')->willThrowException(new LaraException('failure', 500));
        $this->engine->setMockClient($client);
        $this->engine->googleFallbackResponse = new GetMemoryResponse(null);
        $this->engine->googleFallbackResponse->matches = [
            new Matches([
                'source' => 'en-US',
                'target' => 'it-IT',
                'raw_segment' => 'source segment',
                'raw_translation' => 'google translation',
            ]),
        ];

        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::once())
            ->method('getQualityEstimation')
            ->with('en-US', 'it-IT', 'source segment', 'google translation', '3')
            ->willReturn(0.55);
        $this->engine->qualityEstimationEngine = $mmt;

        $response = $this->engine->get([
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'job_id' => 1,
            'keys' => ['k1'],
            'include_score' => true,
            'mt_qe_engine_id' => 3,
        ]);

        self::assertSame(0.55, $response->matches[0]->score);
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function getDoesNotScoreAFailedGoogleFallbackOrAQuotaError(): void
    {
        $mmt = $this->createMock(MMT::class);
        $mmt->expects(self::never())->method('getQualityEstimation');
        $this->engine->qualityEstimationEngine = $mmt;

        $config = [
            'segment' => 'source segment',
            'source' => 'en-US',
            'target' => 'it-IT',
            'job_id' => 1,
            'keys' => ['k1'],
            'include_score' => true,
            'mt_qe_engine_id' => 3,
        ];

        $failing = $this->createStub(LaraClient::class);
        $failing->method('getHttpClient')->willReturn(new TestHttpClient());
        $failing->method('translate')->willThrowException(new LaraException('failure', 500));
        $this->engine->setMockClient($failing);
        $this->engine->googleFallbackResponse = new GetMemoryResponse([
            'responseStatus' => 500,
            'responseDetails' => 'fallback failed',
            'matches' => [],
        ]);
        self::assertSame(500, $this->engine->get($config)->responseStatus);

        $quota = $this->createStub(LaraClient::class);
        $quota->method('getHttpClient')->willReturn(new TestHttpClient());
        $quota->method('translate')->willThrowException(new LaraException("\xB1\x31", 429));
        $this->engine->setMockClient($quota);
        self::assertSame([], $this->engine->get($config)->matches);
    }

    #[Test]
    public function getQualityEstimationLogsTheMissingLicenseOnce(): void
    {
        $logger = $this->createMock(MatecatLogger::class);
        $logger->expects(self::once())->method('warning');
        $prop = new ReflectionProperty(AbstractEngine::class, 'logger');
        $prop->setValue($this->engine, $logger);
        $this->engine->qualityEstimationEngine = null;

        self::assertNull($this->engine->getQualityEstimation('en-US', 'it-IT', 'a', 'b'));
        self::assertNull($this->engine->getQualityEstimation('en-US', 'it-IT', 'c', 'd'));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function qualityEstimationEngineUsesTheLaraRecordLicenseOrTheDefaultKey(): void
    {
        $this->engine->useRealQualityEstimationEngine = true;
        $method = new ReflectionMethod(Lara::class, 'getQualityEstimationEngine');

        $engine = $method->invoke($this->engine);
        self::assertInstanceOf(MMT::class, $engine);
        self::assertSame('license', $engine->getEngineRecord()->getExtraParamsAsArray()['MMT-License']);
        self::assertSame($engine, $method->invoke($this->engine), 'the engine is built once');

        $struct = EngineStruct::getStruct();
        $struct->class_load = Lara::class;
        $struct->name = 'Lara';
        $struct->type = EngineConstants::MT;
        $struct->extra_parameters = ['Lara-AccessKeyId' => 'id', 'Lara-AccessKeySecret' => 'secret'];

        $previousDefault = AppConfig::$DEFAULT_MMT_KEY;
        try {
            AppConfig::$DEFAULT_MMT_KEY = '';
            $withoutLicense = new TestLara($struct, obtainTestDatabase());
            $withoutLicense->useRealQualityEstimationEngine = true;
            self::assertNull($method->invoke($withoutLicense));

            AppConfig::$DEFAULT_MMT_KEY = 'default-license';
            $withDefault = new TestLara($struct, obtainTestDatabase());
            $withDefault->useRealQualityEstimationEngine = true;
            $defaultEngine = $method->invoke($withDefault);
            self::assertInstanceOf(MMT::class, $defaultEngine);
            self::assertSame('default-license', $defaultEngine->getEngineRecord()->getExtraParamsAsArray()['MMT-License']);
        } finally {
            AppConfig::$DEFAULT_MMT_KEY = $previousDefault;
        }
    }
}
class TestHttpClient extends HttpClient implements HttpClientInterface
{
    /** @var array<string, string> */
    public array $capturedHeaders = [];
    public function __construct()
    {
        parent::__construct('https://example.test', new AccessKey('id', 'secret'));
    }
    public function authenticate(): string
    {
        return 'token';
    }
    public function setExtraHeader($name, $value): void
    {
        $this->capturedHeaders[(string)$name] = (string)$value;
    }
}
class TestLara extends Lara
{
    private LaraClient $mockClient;
    public function setMockClient(LaraClient $mockClient): void
    {
        $this->mockClient = $mockClient;
    }

    /** @var list<array<string, mixed>> */
    public array $googleFallbackConfigs = [];
    public ?GetMemoryResponse $googleFallbackResponse = null;

    protected function GoogleTranslateFallback(array $_config): GetMemoryResponse
    {
        $this->googleFallbackConfigs[] = $_config;

        return $this->googleFallbackResponse ?? new GetMemoryResponse(null);
    }

    public function setMmtPrivateLicense(MMT $private): void
    {
        $prop = new ReflectionProperty(Lara::class, 'mmt_SET_PrivateLicense');
        $prop->setValue($this, $private);
    }

    /**
     * The ModernMT engine that scores translations; null means no license, so no network call is made.
     */
    public ?MMT $qualityEstimationEngine = null;
    public bool $useRealQualityEstimationEngine = false;

    protected function getQualityEstimationEngine(): ?MMT
    {
        if ($this->useRealQualityEstimationEngine) {
            return parent::getQualityEstimationEngine();
        }

        return $this->qualityEstimationEngine;
    }
    protected function _getClient(): LaraClient
    {
        return $this->mockClient;
    }

    public bool $failCacheRead = false;

    protected function readLanguagesCache(): array
    {
        if ($this->failCacheRead) {
            throw new RuntimeException('simulated cache read failure');
        }

        return parent::readLanguagesCache();
    }
    /**
     * @return array<string, mixed>
     */
    public function decodeForTest(mixed $rawValue): array
    {
        return $this->_decode($rawValue);
    }
}
