<?php

namespace Matecat\Core\Model\Projects;

use ArrayObject;
use DateTime;
use Matecat\TestHelpers\AbstractTest;
use Model\Jobs\JobsMetadataMarshaller;
use Model\Projects\ProjectTemplateStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use stdClass;
use TypeError;

class ProjectTemplateStructTest extends AbstractTest
{
    #[Test]
    public function hydrateFromJSONMapsFieldsAndEncodesStructuredValues(): void
    {
        $input = $this->makeHydrationInput();
        $input->id = 99;
        $input->uid = 77;
        $input->is_default = true;
        $input->public_tm_penalty = 25;
        $input->target_language = ['it-IT', 'fr-FR'];
        $input->mt_quality_value_in_editor = '42';
        $input->icu_enabled = true;

        $struct = new ProjectTemplateStruct();
        $result = $struct->hydrateFromJSON($input, 1, 2);

        $this->assertSame($struct, $result);
        $this->assertSame(99, $struct->id);
        $this->assertSame(77, $struct->uid);
        $this->assertSame('Template Name', $struct->name);
        $this->assertTrue($struct->is_default);
        $this->assertSame(10, $struct->id_team);
        $this->assertSame('{"rules":["split_on_newline"],"version":1}', $struct->segmentation_rule);
        $this->assertTrue($struct->pretranslate_100);
        $this->assertFalse($struct->pretranslate_101);
        $this->assertTrue($struct->tm_prioritization);
        $this->assertFalse($struct->dialect_strict);
        $this->assertTrue($struct->get_public_matches);
        $this->assertSame('{"engine":"deepl","enabled":true}', $struct->mt);
        $this->assertSame('[{"id":11},{"id":22}]', $struct->tm);
        $this->assertSame(25, $struct->public_tm_penalty);
        $this->assertSame(7, $struct->payable_rate_template_id);
        $this->assertSame(8, $struct->qa_model_template_id);
        $this->assertSame(9, $struct->filters_template_id);
        $this->assertSame(10, $struct->xliff_config_template_id);
        $this->assertTrue($struct->character_counter_count_tags);
        $this->assertSame('source', $struct->character_counter_mode);
        $this->assertSame('medical', $struct->subject);
        $this->assertSame('{"html":{"enabled":true}}', $struct->subfiltering_handlers);
        $this->assertSame('en-US', $struct->source_language);
        $this->assertSame(serialize(['it-IT', 'fr-FR']), $struct->target_language);
        $this->assertSame(42, $struct->mt_quality_value_in_editor);
        $this->assertTrue($struct->icu_enabled);
        $this->assertSame('["r1","r2"]', $struct->mandatory_issues);
        $this->assertFalse($struct->pretranslate_101_lock);
        $this->assertTrue($struct->pretranslate_100_lock);
        $this->assertSame('APPROVED2', $struct->pretranslate_101_status);
        $this->assertSame('APPROVED', $struct->pretranslate_100_status);
    }

    #[Test]
    public function hydrateFromJSONUsesFallbacksAndHandlesJsonEncodingFailures(): void
    {
        $input = $this->makeHydrationInput();
        unset($input->id, $input->uid, $input->is_default, $input->public_tm_penalty, $input->icu_enabled);
        unset($input->pretranslate->match_101->lock, $input->pretranslate->match_100->lock);
        unset($input->pretranslate->match_101->status, $input->pretranslate->match_100->status);
        $input->segmentation_rule = null;
        $input->tm = [];
        $input->target_language = [];
        $input->mt = NAN;
        $input->subfiltering_handlers = NAN;
        $input->mt_quality_value_in_editor = 0;
        $input->mandatory_issues = null;

        $struct = new ProjectTemplateStruct();
        $struct->hydrateFromJSON($input, 123, 456);

        $this->assertSame(456, $struct->id);
        $this->assertSame(123, $struct->uid);
        $this->assertFalse($struct->is_default);
        $this->assertSame(0, $struct->public_tm_penalty);
        $this->assertNull($struct->segmentation_rule);
        $this->assertNull($struct->tm);
        $this->assertNull($struct->target_language);
        $this->assertNull($struct->mt);
        $this->assertNull($struct->subfiltering_handlers);
        $this->assertNull($struct->mt_quality_value_in_editor);
        $this->assertTrue($struct->icu_enabled);
        $this->assertNull($struct->mandatory_issues);
        $this->assertTrue($struct->pretranslate_101_lock);
        $this->assertTrue($struct->pretranslate_100_lock);
        $this->assertSame('APPROVED', $struct->pretranslate_101_status);
        $this->assertSame('APPROVED', $struct->pretranslate_100_status);
    }

    #[Test]
    public function hydrateFromJSONEncodesEmptyArrayMandatoryIssuesAsEmptyJsonArrayNotNull(): void
    {
        $input = $this->makeHydrationInput();
        $input->mandatory_issues = [];

        $struct = new ProjectTemplateStruct();
        $struct->hydrateFromJSON($input, 1, 2);

        $this->assertSame(
            '[]',
            $struct->mandatory_issues,
            'an empty mandatory_issues array must be persisted as "[]", not null'
        );
        $this->assertSame([], $struct->getMandatoryIssues());
    }

    #[Test]
    public function getSegmentationRuleAndGetMtDecodeJsonOrReturnEmptyObject(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->segmentation_rule = '{"rule":"srx"}';
        $struct->mt = '{"provider":"deepl"}';

        $segmentationRule = $struct->getSegmentationRule();
        $mt = $struct->getMt();

        $this->assertInstanceOf(stdClass::class, $segmentationRule);
        $this->assertSame('srx', $segmentationRule->rule);
        $this->assertInstanceOf(stdClass::class, $mt);
        $this->assertSame('deepl', $mt->provider);

        $struct->segmentation_rule = '';
        $struct->mt = null;

        $this->assertEquals(new stdClass(), $struct->getSegmentationRule());
        $this->assertEquals(new stdClass(), $struct->getMt());
    }

    #[Test]
    public function getTmDecodesListOrReturnsEmptyArray(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->tm = '[{"id":3},{"id":5}]';

        $decodedTm = $struct->getTm();

        $this->assertCount(2, $decodedTm);
        $this->assertSame(3, $decodedTm[0]->id);
        $this->assertSame(5, $decodedTm[1]->id);

        $struct->tm = null;

        $this->assertSame([], $struct->getTm());
    }

    #[Test]
    #[DataProvider('emptyTargetLanguageProvider')]
    public function getTargetLanguageReturnsEmptyArrayWhenFieldIsEmpty(?string $targetLanguage): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->target_language = $targetLanguage;

        $this->assertSame([], $struct->getTargetLanguage());
    }

    public static function emptyTargetLanguageProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'string zero' => ['0'],
        ];
    }

    #[Test]
    public function getTargetLanguageUnserializesStoredList(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->target_language = serialize(['de-DE', 'es-ES']);

        $this->assertSame(['de-DE', 'es-ES'], $struct->getTargetLanguage());
    }

    #[Test]
    public function getTargetLanguageThrowsTypeErrorWhenUnserializeDoesNotReturnArray(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->target_language = 'b:0;';

        $this->expectException(TypeError::class);

        $struct->getTargetLanguage();
    }

    #[Test]
    public function getTargetLanguageDoesNotInstantiateObjectsFromASerializedPayload(): void
    {
        // an attacker-controlled column value carrying a serialized object must NOT be
        // rehydrated into a live instance (object-injection / gadget-chain surface)
        $struct = new ProjectTemplateStruct();
        $struct->target_language = serialize([new ArrayObject(['injected'])]);

        $result = $struct->getTargetLanguage();

        $this->assertFalse(
            $result[0] instanceof ArrayObject,
            'serialized objects must not be instantiated by getTargetLanguage()'
        );
    }

    #[Test]
    public function getSubfilteringHandlersDecodesToAssociativeArrayOrEmptyArray(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->subfiltering_handlers = '{"xml":{"mode":"strict"}}';

        $this->assertSame(['xml' => ['mode' => 'strict']], $struct->getSubfilteringHandlers());

        $struct->subfiltering_handlers = null;

        $this->assertSame([], $struct->getSubfilteringHandlers());
    }

    #[Test]
    public function getSubfilteringHandlersReturnsNullForInvalidJsonPayload(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->subfiltering_handlers = '{invalid-json';

        $this->assertNull($struct->getSubfilteringHandlers());
    }

    #[Test]
    public function jsonSerializeReturnsNormalizedPayloadWithDecodedValuesAndFormattedDates(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->id = null;
        $struct->name = 'Template A';
        $struct->is_default = true;
        $struct->uid = 55;
        $struct->id_team = 22;
        $struct->segmentation_rule = '{"break":"sentence"}';
        $struct->mt = '{"provider":"deepl"}';
        $struct->tm = '[{"id":1001}]';
        $struct->payable_rate_template_id = 0;
        $struct->qa_model_template_id = 0;
        $struct->filters_template_id = 0;
        $struct->xliff_config_template_id = 0;
        $struct->get_public_matches = true;
        $struct->public_tm_penalty = 0;
        $struct->pretranslate_100 = true;
        $struct->pretranslate_101 = false;
        $struct->tm_prioritization = true;
        $struct->dialect_strict = false;
        $struct->mt_quality_value_in_editor = 88;
        $struct->character_counter_count_tags = true;
        $struct->character_counter_mode = 'target';
        $struct->subject = 'legal';
        $struct->subfiltering_handlers = '{"html":{"enabled":true}}';
        $struct->source_language = 'en-US';
        $struct->target_language = serialize(['it-IT']);
        $struct->created_at = '2026-05-01 10:20:30';
        $struct->modified_at = '2026-05-03 11:22:33';
        $struct->icu_enabled = true;
        $struct->mandatory_issues = '["r1","r2"]';
        $struct->pretranslate_101_lock = false;
        $struct->pretranslate_100_lock = true;
        $struct->pretranslate_101_status = 'APPROVED2';
        $struct->pretranslate_100_status = 'APPROVED';

        $payload = $struct->jsonSerialize();

        $this->assertSame(0, $payload['id']);
        $this->assertSame('Template A', $payload['name']);
        $this->assertTrue($payload['is_default']);
        $this->assertSame(55, $payload['uid']);
        $this->assertSame(22, $payload['id_team']);
        $this->assertSame('sentence', $payload['segmentation_rule']->break);
        $this->assertSame('deepl', $payload['mt']->provider);
        $this->assertCount(1, $payload['tm']);
        $this->assertSame(1001, $payload['tm'][0]->id);
        $this->assertSame(0, $payload['payable_rate_template_id']);
        $this->assertSame(0, $payload['qa_model_template_id']);
        $this->assertSame(0, $payload['filters_template_id']);
        $this->assertSame(0, $payload['xliff_config_template_id']);
        $this->assertSame(0, $payload['public_tm_penalty']);
        $this->assertSame(88, $payload['mt_quality_value_in_editor']);
        $this->assertSame(['html' => ['enabled' => true]], $payload[JobsMetadataMarshaller::SUBFILTERING_HANDLERS->value]);
        $this->assertSame(['it-IT'], $payload['target_language']);
        $this->assertSame((new DateTime('2026-05-01 10:20:30'))->format(DATE_RFC822), $payload['created_at']);
        $this->assertSame((new DateTime('2026-05-03 11:22:33'))->format(DATE_RFC822), $payload['modified_at']);
        $this->assertTrue($payload['icu_enabled']);
        $this->assertSame(['r1', 'r2'], $payload['mandatory_issues']);
        $this->assertSame(
            [
                'match_101' => ['enabled' => false, 'status' => 'APPROVED2', 'lock' => false],
                'match_100' => ['enabled' => true, 'status' => 'APPROVED', 'lock' => true],
            ],
            $payload['pretranslate']
        );
        foreach (['pretranslate_100', 'pretranslate_101', 'pretranslate_101_lock', 'pretranslate_100_lock', 'pretranslate_101_status', 'pretranslate_100_status'] as $flatKey) {
            $this->assertArrayNotHasKey($flatKey, $payload);
        }
    }

    #[Test]
    public function pretranslateObjectRoundTripsThroughHydrationAndSerialization(): void
    {
        $input = $this->makeHydrationInput();

        $struct = new ProjectTemplateStruct();
        $struct->hydrateFromJSON($input, 1, 2);
        $struct->created_at = '2026-05-01 10:20:30';

        $payload = json_decode(json_encode($struct->jsonSerialize(), JSON_THROW_ON_ERROR));

        $this->assertEquals($input->pretranslate, $payload->pretranslate);
    }

    #[Test]
    public function jsonSerializeReturnsNullModifiedAtWhenNotSet(): void
    {
        $struct = new ProjectTemplateStruct();
        $struct->created_at = '2026-05-01 10:20:30';
        $struct->modified_at = null;

        $payload = $struct->jsonSerialize();

        $this->assertNull($payload['modified_at']);
    }

    private function makeHydrationInput(): object
    {
        return (object)[
            'name' => 'Template Name',
            'id_team' => 10,
            'segmentation_rule' => (object)['rules' => ['split_on_newline'], 'version' => 1],
            'pretranslate' => (object)[
                'match_101' => (object)['enabled' => false, 'status' => 'APPROVED2', 'lock' => false],
                'match_100' => (object)['enabled' => true, 'status' => 'APPROVED', 'lock' => true],
            ],
            'tm_prioritization' => true,
            'dialect_strict' => false,
            'get_public_matches' => true,
            'mt' => (object)['engine' => 'deepl', 'enabled' => true],
            'tm' => [(object)['id' => 11], (object)['id' => 22]],
            'payable_rate_template_id' => 7,
            'qa_model_template_id' => 8,
            'filters_template_id' => 9,
            'xliff_config_template_id' => 10,
            'character_counter_count_tags' => true,
            'character_counter_mode' => 'source',
            'subject' => 'medical',
            'subfiltering_handlers' => (object)['html' => (object)['enabled' => true]],
            'source_language' => 'en-US',
            'target_language' => ['it-IT'],
            'mt_quality_value_in_editor' => null,
            'mandatory_issues' => ['r1', 'r2'],
        ];
    }

    /** An empty entry has to stay an object: the schema refuses [] when the client saves it back. */
    #[Test]
    public function dialectVariantsRoundTripWithTheirEmptyEntries(): void
    {
        $json = '{"fr-FR":{"fr-BE":5},"es-ES":{}}';
        $input = $this->makeHydrationInput();
        $input->dialect_variants = json_decode($json);

        $struct = (new ProjectTemplateStruct())->hydrateFromJSON($input, 1, 2);
        $struct->created_at = '2026-05-01 10:20:30';

        $this->assertSame($json, $struct->dialect_variants);
        $this->assertSame($json, json_encode($struct->jsonSerialize()['dialect_variants']));
    }

    #[Test]
    public function dialectVariantsAreNullWhenTheClientSendsNone(): void
    {
        $struct = (new ProjectTemplateStruct())->hydrateFromJSON($this->makeHydrationInput(), 1, 2);
        $struct->created_at = '2026-05-01 10:20:30';

        $this->assertNull($struct->dialect_variants);
        $payload = $struct->jsonSerialize();
        $this->assertArrayHasKey('dialect_variants', $payload);
        $this->assertNull($payload['dialect_variants']);
    }
}
