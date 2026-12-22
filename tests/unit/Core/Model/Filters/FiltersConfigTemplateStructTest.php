<?php

namespace Matecat\Core\Model\Filters;

use DomainException;
use Matecat\TestHelpers\AbstractTest;
use Model\Filters\DTO\Dita;
use Model\Filters\DTO\Json;
use Model\Filters\DTO\Markdown;
use Model\Filters\DTO\MSExcel;
use Model\Filters\DTO\MSPowerpoint;
use Model\Filters\DTO\MSWord;
use Model\Filters\DTO\Xml;
use Model\Filters\DTO\Yaml;
use Model\Filters\FiltersConfigTemplateStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Utils\Validator\JSONSchema\Errors\JSONValidatorException;
use Utils\Validator\JSONSchema\JSONValidator;
use Utils\Validator\JSONSchema\JSONValidatorObject;

class FiltersConfigTemplateStructTest extends AbstractTest
{
    #[Test]
    public function constructor_sets_defaults(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $this->assertNull($struct->id);
        $this->assertNull($struct->name);
        $this->assertNull($struct->uid);
        $this->assertNull($struct->yaml);
        $this->assertNull($struct->xml);
        $this->assertNull($struct->json);
        $this->assertNull($struct->ms_word);
        $this->assertNull($struct->ms_excel);
        $this->assertNull($struct->ms_powerpoint);
        $this->assertNull($struct->dita);
        $this->assertNull($struct->markdown);
    }

    #[Test]
    public function getters_and_setters_for_all_dtos(): void
    {
        $struct = new FiltersConfigTemplateStruct();

        $yaml = new Yaml();
        $struct->setYaml($yaml);
        $this->assertSame($yaml, $struct->getYaml());

        $xml = new Xml();
        $struct->setXml($xml);
        $this->assertSame($xml, $struct->getXml());

        $json = new Json();
        $struct->setJson($json);
        $this->assertSame($json, $struct->getJson());

        $word = new MSWord();
        $struct->setMsWord($word);
        $this->assertSame($word, $struct->getMsWord());

        $excel = new MSExcel();
        $struct->setMsExcel($excel);
        $this->assertSame($excel, $struct->getMsExcel());

        $ppt = new MSPowerpoint();
        $struct->setMsPowerpoint($ppt);
        $this->assertSame($ppt, $struct->getMsPowerpoint());

        $dita = new Dita();
        $struct->setDita($dita);
        $this->assertSame($dita, $struct->getDita());

        $markdown = new Markdown();
        $struct->setMarkdown($markdown);
        $this->assertSame($markdown, $struct->getMarkdown());
    }

    #[Test]
    public function setters_accept_null(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->setJson(new Json());
        $struct->setJson(null);
        $this->assertNull($struct->getJson());
    }

    #[Test]
    public function hydrateDtoFromArray_hydrates_all_dto_types(): void
    {
        $struct = new TestableFiltersConfigTemplateStruct();

        $struct->callHydrateDtoFromArray(Json::class, []);
        $this->assertInstanceOf(Json::class, $struct->getJson());

        $struct->callHydrateDtoFromArray(Xml::class, []);
        $this->assertInstanceOf(Xml::class, $struct->getXml());

        $struct->callHydrateDtoFromArray(Yaml::class, []);
        $this->assertInstanceOf(Yaml::class, $struct->getYaml());

        $struct->callHydrateDtoFromArray(MSExcel::class, []);
        $this->assertInstanceOf(MSExcel::class, $struct->getMsExcel());

        $struct->callHydrateDtoFromArray(MSWord::class, []);
        $this->assertInstanceOf(MSWord::class, $struct->getMsWord());

        $struct->callHydrateDtoFromArray(MSPowerpoint::class, []);
        $this->assertInstanceOf(MSPowerpoint::class, $struct->getMsPowerpoint());

        $struct->callHydrateDtoFromArray(Dita::class, []);
        $this->assertInstanceOf(Dita::class, $struct->getDita());

        $struct->callHydrateDtoFromArray(Markdown::class, []);
        $this->assertInstanceOf(Markdown::class, $struct->getMarkdown());
    }

    #[Test]
    public function hydrateAllDto_from_arrays(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => [],
            'xml'  => [],
            'yaml' => [],
            'ms_excel' => [],
            'ms_word' => [],
            'ms_powerpoint' => [],
            'dita' => [],
            'markdown' => [],
        ]);

        $this->assertInstanceOf(Json::class, $struct->getJson());
        $this->assertInstanceOf(Xml::class, $struct->getXml());
        $this->assertInstanceOf(Yaml::class, $struct->getYaml());
        $this->assertInstanceOf(MSExcel::class, $struct->getMsExcel());
        $this->assertInstanceOf(MSWord::class, $struct->getMsWord());
        $this->assertInstanceOf(MSPowerpoint::class, $struct->getMsPowerpoint());
        $this->assertInstanceOf(Dita::class, $struct->getDita());
        $this->assertInstanceOf(Markdown::class, $struct->getMarkdown());
    }

    #[Test]
    public function hydrateAllDto_from_json_strings(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => '{}',
            'xml'  => '{}',
            'yaml' => '{}',
            'ms_excel' => '{}',
            'ms_word' => '{}',
            'ms_powerpoint' => '{}',
            'dita' => '{}',
            'markdown' => '{}',
        ]);

        $this->assertInstanceOf(Json::class, $struct->getJson());
        $this->assertInstanceOf(Xml::class, $struct->getXml());
        $this->assertInstanceOf(Yaml::class, $struct->getYaml());
        $this->assertInstanceOf(MSExcel::class, $struct->getMsExcel());
        $this->assertInstanceOf(MSWord::class, $struct->getMsWord());
        $this->assertInstanceOf(MSPowerpoint::class, $struct->getMsPowerpoint());
        $this->assertInstanceOf(Dita::class, $struct->getDita());
        $this->assertInstanceOf(Markdown::class, $struct->getMarkdown());
    }

    #[Test]
    public function hydrateAllDto_normalizes_the_names_that_cannot_carry_padding(): void
    {
        // hydrateAllDto() runs on the read path too (FiltersConfigTemplateDao::hydrateTemplateStruct),
        // so a row stored with padding before the names were normalized comes back clean
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'xml'           => ['translate_elements' => [' div ', '  ']],
            'ms_word'       => ['exclude_styles' => [' Heading 1 ']],
            'ms_excel'      => ['exclude_columns' => [' A ']],
            'dita'          => ['do_not_translate_elements' => [' topic ']],
        ]);

        $this->assertSame(['div'], $struct->getXml()->jsonSerialize()['translate_elements']);
        $this->assertSame(['Heading 1'], $struct->getMsWord()->jsonSerialize()['exclude_styles']);
        $this->assertSame(['A'], $struct->getMsExcel()->jsonSerialize()['exclude_columns']);
        $this->assertSame(['topic'], $struct->getDita()->jsonSerialize()['do_not_translate_elements']);
    }

    #[Test]
    public function hydrateAllDto_preserves_json_and_yaml_key_padding(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => '{"translate_keys":[" label "]}',
            'yaml' => ['context_keys' => ['  note']],
            'markdown' => '{"translate_frontmatter_keys":[" title "]}',
        ]);

        $this->assertSame([' label '], $struct->getJson()->jsonSerialize()['translate_keys']);
        $this->assertSame(['  note'], $struct->getYaml()->jsonSerialize()['context_keys']);
        $this->assertSame([' title '], $struct->getMarkdown()->jsonSerialize()['translate_frontmatter_keys']);
    }

    #[Test]
    public function the_whole_write_path_normalizes_the_names_and_keeps_the_keys(): void
    {
        // the payload a client POSTs to /api/v3/filters-config-template: the schema declares the
        // lists without an `items` constraint, so the padding passes validation and the DTOs are
        // the only place that can strip it
        $payload = json_encode([
            'name'     => 'padded',
            'xml'      => ['translate_elements' => [' div ', '  ']],
            'ms_word'  => ['exclude_styles' => [' Heading 1 ']],
            'ms_excel' => ['exclude_columns' => [' A ']],
            'dita'     => ['do_not_translate_elements' => [' topic ']],
            'json'     => ['translate_keys' => [' label ']],
            'yaml'     => ['context_keys' => ['  note']],
        ], JSON_THROW_ON_ERROR);

        $validatorObject = new JSONValidatorObject($payload);
        (new JSONValidator('filters_extraction_parameters.json', true))->validate($validatorObject);

        $struct = (new FiltersConfigTemplateStruct())->hydrateFromJSON($payload, 1);
        $serialized = $struct->jsonSerialize();

        $this->assertSame(['div'], $serialized['xml']->jsonSerialize()['translate_elements']);
        $this->assertSame(['Heading 1'], $serialized['ms_word']->jsonSerialize()['exclude_styles']);
        $this->assertSame(['A'], $serialized['ms_excel']->jsonSerialize()['exclude_columns']);
        $this->assertSame(
            ['topic'],
            $serialized['dita']->jsonSerialize()['do_not_translate_elements']
        );
        // JSON and YAML keys are arbitrary strings: the padding is part of the identifier
        $this->assertSame([' label '], $serialized['json']->jsonSerialize()['translate_keys']);
        $this->assertSame(['  note'], $serialized['yaml']->jsonSerialize()['context_keys']);
    }

    #[Test]
    public function hydrateAllDto_skips_unset_keys(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([]);

        $this->assertNull($struct->getJson());
        $this->assertNull($struct->getXml());
        // a row saved before the markdown column existed reads back as NULL
        $this->assertNull($struct->getMarkdown());
    }

    #[Test]
    public function hydrateFromJSON_sets_basic_fields(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $input = json_encode([
            'name' => 'my-template',
            'id'   => 10,
            'created_at' => '2026-01-01',
            'modified_at' => '2026-01-02',
            'deleted_at' => '2026-01-03',
        ]);

        $result = $struct->hydrateFromJSON($input, 42);

        $this->assertSame($struct, $result);
        $this->assertSame('my-template', $struct->name);
        $this->assertSame(42, $struct->uid);
        $this->assertSame(10, $struct->id);
        $this->assertSame('2026-01-01', $struct->created_at);
        $this->assertSame('2026-01-02', $struct->modified_at);
        $this->assertSame('2026-01-03', $struct->deleted_at);
    }

    #[Test]
    public function hydrateFromJSON_takes_the_owner_from_the_argument(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $input = json_encode(['name' => 'test']);

        $struct->hydrateFromJSON($input, 99);
        $this->assertSame(99, $struct->uid);
    }

    /**
     * Asana 1219924446372808: a `uid` in the body used to win over the authenticated user, so a
     * POST created the template on another profile and a PUT moved it there.
     */
    #[Test]
    public function hydrateFromJSON_never_reads_the_payload_uid(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $input = json_encode(['name' => 'test', 'uid' => 56]);

        $struct->hydrateFromJSON($input, 99);
        $this->assertSame(99, $struct->uid);
    }

    #[Test]
    public function hydrateFromJSON_sets_default_dtos(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $input = json_encode(['name' => 'test']);

        $struct->hydrateFromJSON($input, 1);

        $this->assertInstanceOf(Json::class, $struct->getJson());
        $this->assertInstanceOf(Xml::class, $struct->getXml());
        $this->assertInstanceOf(Yaml::class, $struct->getYaml());
        $this->assertInstanceOf(MSExcel::class, $struct->getMsExcel());
        $this->assertInstanceOf(MSWord::class, $struct->getMsWord());
        $this->assertInstanceOf(MSPowerpoint::class, $struct->getMsPowerpoint());
        $this->assertInstanceOf(Dita::class, $struct->getDita());
        $this->assertInstanceOf(Markdown::class, $struct->getMarkdown());
    }

    #[Test]
    public function hydrateFromJSON_throws_when_name_missing(): void
    {
        $struct = new FiltersConfigTemplateStruct();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Invalid data provided');
        $struct->hydrateFromJSON('{}', 1);
    }

    #[Test]
    public function hydrateFromJSON_throws_when_the_owner_is_missing_even_with_a_payload_uid(): void
    {
        $struct = new FiltersConfigTemplateStruct();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Invalid user id');
        $struct->hydrateFromJSON('{"name": "test", "uid": 56}', 0);
    }

    #[Test]
    public function jsonSerialize_returns_expected_shape(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateFromJSON(json_encode([
            'name' => 'test',
        ]), 1);

        $result = $struct->jsonSerialize();

        $this->assertSame('test', $result['name']);
        $this->assertSame(1, $result['uid']);
        $this->assertArrayHasKey('json', $result);
        $this->assertArrayHasKey('xml', $result);
        $this->assertArrayHasKey('yaml', $result);
        $this->assertArrayHasKey('ms_word', $result);
        $this->assertArrayHasKey('ms_excel', $result);
        $this->assertArrayHasKey('ms_powerpoint', $result);
        $this->assertArrayHasKey('dita', $result);
        $this->assertArrayHasKey('markdown', $result);
        $this->assertArrayHasKey('created_at', $result);
        $this->assertArrayHasKey('modified_at', $result);
    }

    #[Test]
    public function hydrateAllDto_hydrates_json_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => ['inner_content_type' => 'text/html'],
        ]);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertSame('text/html', $json->jsonSerialize()['inner_content_type']);
    }

    #[Test]
    public function hydrateAllDto_hydrates_json_inner_content_type_from_json_string(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => '{"inner_content_type":"text/html"}',
        ]);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertSame('text/html', $json->jsonSerialize()['inner_content_type']);
    }

    /**
     * Omitting the parameter is how the caller asks for the extracted text to be treated as plain text.
     */
    #[Test]
    public function hydrateAllDto_json_inner_content_type_defaults_to_null(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => [],
        ]);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertNull($json->jsonSerialize()['inner_content_type']);
    }

    /**
     * An explicit null is allowed by the JSON schema and is skipped by the isset() guard in
     * Json::fromArray(), leaving the plain text default in place.
     */
    #[Test]
    public function hydrateAllDto_json_accepts_explicit_null_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => ['inner_content_type' => null],
        ]);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertNull($json->jsonSerialize()['inner_content_type']);
    }

    #[Test]
    public function hydrateAllDto_hydrates_json_text_plain_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'json' => ['inner_content_type' => 'text/plain'],
        ]);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertSame('text/plain', $json->jsonSerialize()['inner_content_type']);
    }

    #[Test]
    public function hydrateAllDto_throws_on_invalid_json_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('JSON Inner content type not valid');
        $struct->hydrateAllDto([
            'json' => ['inner_content_type' => 'application/pdf'],
        ]);
    }

    /**
     * text/html and text/plain are the only values the JSON filter accepts, unlike the wider
     * YAML allow-list.
     */
    #[Test]
    public function hydrateAllDto_throws_on_yaml_only_json_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();

        $this->expectException(DomainException::class);
        $struct->hydrateAllDto([
            'json' => ['inner_content_type' => 'text/markdown'],
        ]);
    }

    #[Test]
    public function hydrateFromJSON_hydrates_json_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateFromJSON(json_encode([
            'name' => 'test',
            'json' => [
                'extract_arrays'     => true,
                'inner_content_type' => 'text/html',
            ],
        ]), 1);

        $json = $struct->getJson();
        $this->assertInstanceOf(Json::class, $json);
        $this->assertSame('text/html', $json->jsonSerialize()['inner_content_type']);
    }

    #[Test]
    public function jsonSerialize_exposes_json_inner_content_type(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateFromJSON(json_encode([
            'name' => 'test',
            'json' => ['inner_content_type' => 'text/html'],
            'yaml' => ['inner_content_type' => 'text/markdown'],
        ]), 1);

        $serialized = json_decode(json_encode($struct->jsonSerialize()), true);

        $this->assertSame('text/html', $serialized['json']['inner_content_type']);
        $this->assertSame('text/markdown', $serialized['yaml']['inner_content_type']);
    }

    #[Test]
    public function hydrateAllDto_hydrates_yaml_force_double_quoting(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'yaml' => ['force_double_quoting' => true],
        ]);

        $yaml = $struct->getYaml();
        $this->assertInstanceOf(Yaml::class, $yaml);
        $this->assertTrue($yaml->jsonSerialize()['force_double_quoting']);
    }

    #[Test]
    public function hydrateAllDto_hydrates_yaml_force_double_quoting_from_json_string(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'yaml' => '{"force_double_quoting":true}',
        ]);

        $yaml = $struct->getYaml();
        $this->assertInstanceOf(Yaml::class, $yaml);
        $this->assertTrue($yaml->jsonSerialize()['force_double_quoting']);
    }

    /**
     * Omitting the parameter is how the caller asks for the source quoting style to be kept.
     */
    #[Test]
    public function hydrateAllDto_yaml_force_double_quoting_defaults_to_false(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'yaml' => [],
        ]);

        $yaml = $struct->getYaml();
        $this->assertInstanceOf(Yaml::class, $yaml);
        $this->assertFalse($yaml->jsonSerialize()['force_double_quoting']);
    }

    /**
     * The yaml block is additionalProperties:false, so the schema is what decides whether an
     * API client may send the parameter at all.
     */
    #[Test]
    public function schema_accepts_yaml_force_double_quoting(): void
    {
        $payload = json_encode([
            'name' => 'test',
            'yaml' => ['force_double_quoting' => true],
        ], JSON_THROW_ON_ERROR);

        // throwExceptions is on, so an unknown key under additionalProperties:false fails here
        $validatorObject = new JSONValidatorObject($payload);
        (new JSONValidator('filters_extraction_parameters.json', true))->validate($validatorObject);

        $struct = (new FiltersConfigTemplateStruct())->hydrateFromJSON($payload, 1);
        $this->assertTrue($struct->jsonSerialize()['yaml']->jsonSerialize()['force_double_quoting']);
    }

    #[Test]
    public function jsonSerialize_exposes_yaml_force_double_quoting(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateFromJSON(json_encode([
            'name' => 'test',
            'yaml' => ['force_double_quoting' => true],
        ]), 1);

        $serialized = json_decode(json_encode($struct->jsonSerialize()), true);

        $this->assertTrue($serialized['yaml']['force_double_quoting']);
    }

    /**
     * A row read back from the DAO carries each format as a JSON string column; a NULL column
     * (a template saved before the markdown column existed) leaves the DTO unset.
     */
    #[Test]
    public function hydrateAllDto_hydrates_markdown_from_a_db_row(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'markdown' => '{"extract_frontmatter":true,"do_not_translate_frontmatter_keys":["slug"]}',
        ]);

        $this->assertSame(
            ['extract_frontmatter' => true, 'do_not_translate_frontmatter_keys' => ['slug']],
            $struct->getMarkdown()->jsonSerialize()
        );

        $old = new FiltersConfigTemplateStruct();
        $old->hydrateAllDto(['markdown' => null]);
        $this->assertNull($old->getMarkdown());
    }

    #[Test]
    public function schema_accepts_markdown_and_the_struct_serializes_it(): void
    {
        $payload = json_encode([
            'name'     => 'test',
            'markdown' => [
                'extract_frontmatter'        => true,
                'translate_frontmatter_keys' => ['title', 'description'],
            ],
        ], JSON_THROW_ON_ERROR);

        $validatorObject = new JSONValidatorObject($payload);
        (new JSONValidator('filters_extraction_parameters.json', true))->validate($validatorObject);

        $struct = (new FiltersConfigTemplateStruct())->hydrateFromJSON($payload, 1);
        $serialized = json_decode(json_encode($struct->jsonSerialize()), true);

        $this->assertSame(
            ['extract_frontmatter' => true, 'translate_frontmatter_keys' => ['title', 'description']],
            $serialized['markdown']
        );
    }

    #[Test]
    public function hydrateFromJSON_defaults_markdown_to_extraction_off(): void
    {
        $struct = (new FiltersConfigTemplateStruct())->hydrateFromJSON(json_encode(['name' => 'test']), 1);
        $serialized = json_decode(json_encode($struct->jsonSerialize()), true);

        $this->assertSame(
            ['extract_frontmatter' => false, 'translate_frontmatter_keys' => []],
            $serialized['markdown']
        );
    }

    /**
     * The two key lists are mutually exclusive: the schema rejects a payload carrying both,
     * even when both are empty, exactly as it does for the YAML and JSON key lists.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidMarkdownProvider(): array
    {
        return [
            'both key lists'           => [['translate_frontmatter_keys' => ['title'], 'do_not_translate_frontmatter_keys' => ['slug']]],
            'both key lists empty'     => [['translate_frontmatter_keys' => [], 'do_not_translate_frontmatter_keys' => []]],
            'unknown property'         => [['translate_keys' => ['title']]],
            'non-boolean toggle'       => [['extract_frontmatter' => 'yes']],
            'non-array key list'       => [['translate_frontmatter_keys' => 'title']],
        ];
    }

    /**
     * @param array<string, mixed> $markdown
     */
    #[Test]
    #[DataProvider('invalidMarkdownProvider')]
    public function schema_rejects_invalid_markdown(array $markdown): void
    {
        // same envelope as schema_accepts_markdown_and_the_struct_serializes_it, so only the markdown block can fail
        $payload = json_encode(['name' => 'test', 'markdown' => $markdown], JSON_THROW_ON_ERROR);

        $this->expectException(JSONValidatorException::class);
        (new JSONValidator('filters_extraction_parameters.json', true))->validate(new JSONValidatorObject($payload));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function validMsExcelInnerContentTypeProvider(): array
    {
        return [
            'plain text' => ['text/plain'],
            'html'       => ['text/html'],
            'null'       => [null],
        ];
    }

    /**
     * The ms_excel block is additionalProperties:false, so the schema decides whether an API client
     * may send inner_content_type at all; the struct then carries it through unchanged.
     */
    #[Test]
    #[DataProvider('validMsExcelInnerContentTypeProvider')]
    public function schema_accepts_ms_excel_inner_content_type_and_the_struct_serializes_it(?string $value): void
    {
        $payload = json_encode([
            'name'     => 'test',
            'ms_excel' => ['extract_hidden_cells' => true, 'inner_content_type' => $value],
        ], JSON_THROW_ON_ERROR);

        (new JSONValidator('filters_extraction_parameters.json', true))->validate(new JSONValidatorObject($payload));

        $struct = (new FiltersConfigTemplateStruct())->hydrateFromJSON($payload, 1);
        $serialized = json_decode(json_encode($struct->jsonSerialize(), JSON_THROW_ON_ERROR), true);

        $this->assertArrayHasKey('inner_content_type', $serialized['ms_excel']);
        $this->assertSame($value, $serialized['ms_excel']['inner_content_type']);
        $this->assertTrue($serialized['ms_excel']['extract_hidden_cells']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidMsExcelInnerContentTypeProvider(): array
    {
        return [
            'unknown mime type'   => ['application/pdf'],
            'yaml-only mime type' => ['text/markdown'],
            'wrong case'          => ['TEXT/HTML'],
            'non-string'          => [true],
        ];
    }

    #[Test]
    #[DataProvider('invalidMsExcelInnerContentTypeProvider')]
    public function schema_rejects_invalid_ms_excel_inner_content_type(mixed $value): void
    {
        $payload = json_encode(['name' => 'test', 'ms_excel' => ['inner_content_type' => $value]], JSON_THROW_ON_ERROR);

        $this->expectException(JSONValidatorException::class);
        (new JSONValidator('filters_extraction_parameters.json', true))->validate(new JSONValidatorObject($payload));
    }

    #[Test]
    public function hydrateAllDto_hydrates_ms_excel_inner_content_type_from_a_db_row(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'ms_excel' => '{"extract_sheet_names":true,"inner_content_type":"text/html"}',
        ]);

        $msExcel = $struct->getMsExcel();
        $this->assertInstanceOf(MSExcel::class, $msExcel);
        $this->assertSame('text/html', $msExcel->jsonSerialize()['inner_content_type']);
        $this->assertTrue($msExcel->jsonSerialize()['extract_sheet_names']);
    }

    /**
     * Rows saved before the parameter existed carry no key: they come back as null, which the
     * settings panel shows as Plain text.
     */
    #[Test]
    public function hydrateAllDto_ms_excel_inner_content_type_defaults_to_null_for_older_rows(): void
    {
        $struct = new FiltersConfigTemplateStruct();
        $struct->hydrateAllDto([
            'ms_excel' => '{"extract_sheet_names":false,"exclude_columns":[]}',
        ]);

        $msExcel = $struct->getMsExcel();
        $this->assertInstanceOf(MSExcel::class, $msExcel);
        $this->assertNull($msExcel->jsonSerialize()['inner_content_type']);
    }

    /**
     * The DTO is the second line of defence: an invalid value that bypasses the schema (a stored row,
     * an internal caller) still cannot reach Filters.
     */
    #[Test]
    public function hydrateAllDto_throws_on_invalid_ms_excel_inner_content_type(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Excel inner content type not valid');
        (new FiltersConfigTemplateStruct())->hydrateAllDto([
            'ms_excel' => ['inner_content_type' => 'application/json'],
        ]);
    }
}

class TestableFiltersConfigTemplateStruct extends FiltersConfigTemplateStruct
{
    /**
     * @param class-string<\Model\Filters\DTO\IDto> $dtoClass
     * @param array<string, mixed> $data
     */
    public function callHydrateDtoFromArray(string $dtoClass, array $data): void
    {
        $this->hydrateDtoFromArray($dtoClass, $data);
    }
}
