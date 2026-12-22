<?php

namespace Matecat\Core\Controllers;

/**
 * Real-DB suite for {@see \Controller\API\V3\MetaDataController}.
 *
 * Reserved ID block (Playbook §4): base = 9052000.
 *   base+1 (9052001) project, base+2 (9052002) job, base+3 (9052003) segment,
 *   base+4 (9052004) file. Per-suite owner email: ctrltest_9052000@example.org.
 * Clean ONLY by reserved id; never by shared keys.
 */

use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\V3\MetaDataController;
use Matecat\Jagua\Request;
use Matecat\Jagua\Response;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\ControllerSeedFragments;
use Model\DataAccess\Database;
use Model\FeaturesBase\FeatureSet;
use Model\Files\MetadataDao as FileMetadataDao;
use Model\Jobs\JobStruct;
use Model\Jobs\MetadataDao as JobMetadataDao;
use Model\Jobs\MetadataStruct as JobMetadataStruct;
use Model\Projects\ProjectDao;
use Model\Projects\MetadataDao as ProjectMetadataDao;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionException;
use stdClass;
use Utils\Logger\MatecatLogger;

class TestableMetaDataController extends MetaDataController
{
    public function __construct()
    {
    }

    protected function registerValidators(): void
    {
    }
}

#[AllowMockObjectsWithoutExpectations]
class MetaDataControllerTest extends AbstractTest
{
    use ControllerSeedFragments;

    private const int BASE = 9052000;
    private const string JOB_PASSWORD = 'jobpw';

    /** @var ReflectionClass<MetaDataController> */
    private ReflectionClass $reflector;
    private TestableMetaDataController $controller;
    private Request $requestStub;
    private Response&MockObject $responseMock;

    /**
     * @throws \Throwable
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanTestData();
        $this->seedTestData();

        $this->controller = new TestableMetaDataController();
        $this->reflector  = new ReflectionClass(MetaDataController::class);

        $this->requestStub  = new Request();
        $this->responseMock = $this->createMock(Response::class);

        $this->setProp('request', $this->requestStub);
        $this->setProp('response', $this->responseMock);

        $user            = new UserStruct();
        $user->uid       = 1;
        $user->email     = $this->ownerEmail(self::BASE);
        $user->first_name = 'Ctrl';
        $user->last_name  = 'Tester';
        $this->setProp('user', $user);

        // index() authorizes through ProjectAccessValidator, which reads this typed property before it
        // reaches the authorization decision. Left unset, a controller built here errors on the
        // uninitialized property instead. The seeded user owns the project, so it takes the owner
        // branch; the refusal case below supplies a user who owns nothing.
        $this->setProp('userIsLogged', true);

        $this->setProp('logger', $this->createMock(MatecatLogger::class));
        $this->setProp('featureSet', new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class)));
        $this->setProp('database', obtainTestDatabase());
    }

    /**
     * @throws \PDOException
     */
    protected function tearDown(): void
    {
        $this->cleanTestData();
        parent::tearDown();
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
     * @throws \PDOException
     * @throws ReflectionException
     */
    private function seedTestData(): void
    {
        $owner = $this->ownerEmail(self::BASE);

        $this->seedProject(self::BASE, $owner);
        $this->seedJob(self::BASE, $owner, self::JOB_PASSWORD);
        $this->seedSegment(self::BASE);

        $conn      = $this->seedConnection();
        $projectId = $this->projectId(self::BASE);
        $jobId     = $this->jobId(self::BASE);
        $fileId    = $this->fileId(self::BASE);

        // file row (FileStruct requires non-null sha1_original_file)
        $conn->exec("INSERT IGNORE INTO files (id, id_project, filename, source_language, mime_type, sha1_original_file, is_converted) "
            . "VALUES ($fileId, $projectId, 'ctrltest_" . self::BASE . ".xliff', 'en-US', 'application/xliff+xml', 'ctrlsha_" . self::BASE . "', 0)");

        // link file <-> job so JobStruct::getFiles() resolves it
        $conn->exec("INSERT IGNORE INTO files_job (id_job, id_file) VALUES ($jobId, $fileId)");

        // project_metadata: one engine config key (-> mt_extra) + one plain key
        $conn->exec("INSERT IGNORE INTO project_metadata (id_project, `key`, value) VALUES ($projectId, 'lara_glossaries', '[\"g101\"]')");
        $conn->exec("INSERT IGNORE INTO project_metadata (id_project, `key`, value) VALUES ($projectId, 'ctrl_plain_key', 'plain_value')");

        // job_metadata keyed by (id_job, password)
        $conn->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES ($jobId, '" . self::JOB_PASSWORD . "', 'tag_projection', 'enabled')");
        // An MT setting that IS an engine configuration parameter (-> job.mt_extra) and one that is
        // not, so it stays flat on job the way the project scope reports it (-> job.<key>).
        $conn->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES ($jobId, '" . self::JOB_PASSWORD . "', 'deepl_formality', 'prefer_more')");
        $conn->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES ($jobId, '" . self::JOB_PASSWORD . "', 'mt_quality_value_in_editor', '90')");

        // file_metadata keyed by (id_project, id_file)
        $conn->exec("INSERT IGNORE INTO file_metadata (id_project, id_file, `key`, value) VALUES ($projectId, $fileId, 'original_filename', 'real_name.docx')");

        // metadata DAOs are Redis-cached (TTL); drop any stale cache for the seeded ids
        (new ProjectMetadataDao(obtainTestDatabase()))->destroyMetadataCache($projectId);
        (new JobMetadataDao(obtainTestDatabase()))->destroyCache(new JobMetadataStruct([
            'id_job'   => $jobId,
            'password' => self::JOB_PASSWORD,
            'key'      => 'tag_projection',
        ]));
        (new FileMetadataDao(obtainTestDatabase()))->destroyCacheByJobIdProjectAndIdFile($projectId, $fileId);
    }

    /**
     * @throws \PDOException
     */
    private function cleanTestData(): void
    {
        $conn      = $this->seedConnection();
        $projectId = $this->projectId(self::BASE);
        $jobId     = $this->jobId(self::BASE);
        $fileId    = $this->fileId(self::BASE);

        $conn->exec("DELETE FROM file_metadata WHERE id_project = $projectId");
        $conn->exec("DELETE FROM job_metadata WHERE id_job = $jobId");
        $conn->exec("DELETE FROM project_metadata WHERE id_project = $projectId");
        $conn->exec("DELETE FROM files_job WHERE id_job = $jobId");
        $this->cleanFragments(self::BASE);
    }

    /**
     * @param array<string,mixed> $params
     *
     * @throws ReflectionException
     */
    private function setRequestParams(array $params): void
    {
        $serverParams      = ['REQUEST_URI' => '/api/v3/jobs/metadata', 'REQUEST_METHOD' => 'GET'];
        $this->requestStub = new Request($params, [], [], $serverParams);
        $this->setProp('request', $this->requestStub);
    }

    /**
     * @param array<int,mixed> $args
     *
     * @throws ReflectionException
     */
    private function invokePrivate(string $method, array $args = []): mixed
    {
        return $this->reflector->getMethod($method)->invoke($this->controller, ...$args);
    }

    /**
     * @throws ReflectionException
     */
    private function loadSeededJob(): JobStruct
    {
        return $this->invokePrivate('getJob', [$this->jobId(self::BASE), self::JOB_PASSWORD]);
    }

    /**
     * Removes `deepl_formality`, the one engine configuration parameter the fixture writes to
     * job_metadata, leaving the job with only keys that are reported flat. The DAO read is
     * Redis-cached with a five-minute TTL, so the credential-wide eviction is part of the delete.
     *
     * @throws \PDOException
     */
    private function dropTheOnlyJobScopedEngineSetting(): void
    {
        $conn  = $this->seedConnection();
        $jobId = $this->jobId(self::BASE);

        $conn->exec("DELETE FROM job_metadata WHERE id_job = $jobId AND `key` = 'deepl_formality'");
        (new JobMetadataDao(obtainTestDatabase()))->destroyCacheForCredential($jobId, self::JOB_PASSWORD);
    }

    // ─── index() happy path ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function index_returns_metadata_with_project_job_and_files_for_valid_job(): void
    {
        $this->setRequestParams([
            'id_job'   => (string) $this->jobId(self::BASE),
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (stdClass $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->index();

        $this->assertInstanceOf(stdClass::class, $captured);
        $this->assertObjectHasProperty('project', $captured);
        $this->assertObjectHasProperty('job', $captured);
        $this->assertObjectHasProperty('files', $captured);

        // project: engine-config key routed to mt_extra, plain key stays top-level
        $this->assertObjectHasProperty('mt_extra', $captured->project);
        $this->assertSame(['g101'], $captured->project->mt_extra->lara_glossaries);
        $this->assertSame('plain_value', $captured->project->ctrl_plain_key);

        // job metadata key present + marshaller default subfiltering_handlers
        $this->assertSame('enabled', $captured->job->tag_projection);
        $this->assertObjectHasProperty('subfiltering_handlers', $captured->job);
        $this->assertSame([], $captured->job->subfiltering_handlers);

        // files: one seeded file with its file_metadata
        $this->assertIsArray($captured->files);
        $this->assertCount(1, $captured->files);
        $this->assertSame($this->fileId(self::BASE), $captured->files[0]->id);
        $this->assertSame('real_name.docx', $captured->files[0]->data->original_filename);
    }

    // ─── the two entry points differ only in authorization ───

    /**
     * The editor's read. It carries no membership check on purpose: the caller is a translator working
     * the job on its password, routinely outside the team that owns the project, and the settings this
     * returns are what the editor needs to open at all. The same user is refused by index() below.
     *
     * @throws \Throwable
     */
    #[Test]
    public function indexForUi_serves_a_caller_who_holds_only_the_job_password(): void
    {
        $outsider = new UserStruct();
        $outsider->uid = 9052950;
        $this->setProp('user', $outsider);

        $this->setRequestParams([
            'id_job' => (string)$this->jobId(self::BASE),
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with(
                $this->callback(function (stdClass $data) use (&$captured): bool {
                    $captured = $data;
                    return true;
                })
            );

        $this->controller->indexForUi();

        $this->assertInstanceOf(stdClass::class, $captured);
        $this->assertObjectHasProperty('project', $captured);
        $this->assertObjectHasProperty('job', $captured);
        $this->assertObjectHasProperty('files', $captured);
    }

    /**
     * The public API read. The job password alone used to be enough on this route too; it now demands
     * the project's owner or a member of its team, which is why the editor was moved onto the /api/app
     * route rather than this one.
     *
     * @throws \Throwable
     */
    #[Test]
    public function index_denies_a_caller_who_holds_only_the_job_password(): void
    {
        $outsider = new UserStruct();
        $outsider->uid = 9052950;
        $this->setProp('user', $outsider);

        $this->setRequestParams([
            'id_job' => (string)$this->jobId(self::BASE),
            'password' => self::JOB_PASSWORD,
        ]);

        $this->responseMock->expects($this->never())->method('json');

        $this->expectException(AuthorizationError::class);
        $this->expectExceptionCode(401);

        $this->controller->index();
    }

    // ─── index() failure path ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function index_throws_not_found_for_wrong_password(): void
    {
        $this->setRequestParams([
            'id_job'   => (string) $this->jobId(self::BASE),
            'password' => 'wrong_password_zzz',
        ]);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('Job not found.');

        $this->controller->index();
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function index_throws_not_found_for_nonexistent_job(): void
    {
        $this->setRequestParams([
            'id_job'   => '88888888',
            'password' => 'any_password_here',
        ]);

        $this->expectException(NotFoundException::class);

        $this->controller->index();
    }

    // ─── getProjectInfo() ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getProjectInfo_routes_engine_keys_to_mt_extra_and_keeps_other_keys_top_level(): void
    {
        $job     = $this->loadSeededJob();
        $project = $job->getProject(new ProjectDao(obtainTestDatabase()));

        /** @var stdClass $result */
        $result = $this->invokePrivate('getProjectInfo', [$project]);

        $this->assertObjectHasProperty('mt_extra', $result);
        $this->assertSame(['g101'], $result->mt_extra->lara_glossaries);
        $this->assertSame('plain_value', $result->ctrl_plain_key);
        $this->assertObjectNotHasProperty('lara_glossaries', $result);
    }

    /**
     * A project created with ModernMT Full keeps its `mmt_*` rows. No engine declares them any more,
     * so without the skip they would surface flat, outside `mt_extra`.
     *
     * @throws \Throwable
     */
    #[Test]
    public function getProjectInfo_omits_the_keys_of_the_retired_modernmt_engine(): void
    {
        $projectId = $this->projectId(self::BASE);
        $this->seedConnection()->exec("INSERT IGNORE INTO project_metadata (id_project, `key`, value) VALUES ($projectId, 'mmt_glossaries', '[1]')");
        (new ProjectMetadataDao(obtainTestDatabase()))->destroyMetadataCache($projectId);

        $job     = $this->loadSeededJob();
        $project = $job->getProject(new ProjectDao(obtainTestDatabase()));

        /** @var stdClass $result */
        $result = $this->invokePrivate('getProjectInfo', [$project]);

        $this->assertObjectNotHasProperty('mmt_glossaries', $result);
        $this->assertObjectNotHasProperty('mmt_glossaries', $result->mt_extra);
        $this->assertSame(['g101'], $result->mt_extra->lara_glossaries);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_omits_the_keys_of_the_retired_modernmt_engine(): void
    {
        $jobId = $this->jobId(self::BASE);
        $this->seedConnection()->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES ($jobId, '" . self::JOB_PASSWORD . "', 'mmt_ignore_glossary_case', '1')");
        (new JobMetadataDao(obtainTestDatabase()))->destroyCacheForCredential($jobId, self::JOB_PASSWORD);

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$this->loadSeededJob()]);

        $this->assertObjectNotHasProperty('mmt_ignore_glossary_case', $result);
        $this->assertObjectNotHasProperty('mmt_ignore_glossary_case', $result->mt_extra);
        $this->assertSame('prefer_more', $result->mt_extra->deepl_formality);
    }

    /**
     * A job whose only engine rows are retired ones overrides nothing, so it answers like a job with
     * no engine settings at all: no `mt_extra`, which tells the client to read `project.mt_extra`.
     *
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_omits_mt_extra_when_the_only_engine_keys_are_retired(): void
    {
        $this->dropTheOnlyJobScopedEngineSetting();

        $jobId = $this->jobId(self::BASE);
        $this->seedConnection()->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES ($jobId, '" . self::JOB_PASSWORD . "', 'mmt_ignore_glossary_case', '1')");
        (new JobMetadataDao(obtainTestDatabase()))->destroyCacheForCredential($jobId, self::JOB_PASSWORD);

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$this->loadSeededJob()]);

        $this->assertObjectNotHasProperty('mt_extra', $result);
        $this->assertObjectNotHasProperty('mmt_ignore_glossary_case', $result);
    }

    // ─── getJobMetaData() ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_returns_seeded_keys_and_default_subfiltering_handlers(): void
    {
        $job = $this->loadSeededJob();

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$job]);

        $this->assertSame('enabled', $result->tag_projection);
        $this->assertObjectHasProperty('subfiltering_handlers', $result);
        $this->assertSame([], $result->subfiltering_handlers);
    }

    /**
     * The two scopes report the MT settings the same way, so a client resolves one key in one place
     * whichever scope answered: engine parameters under `mt_extra`, everything else flat.
     *
     * A project created before those settings moved to the job answers from `project` alone and
     * cannot be migrated — production holds billions of project_metadata rows — so a client has to
     * read `job` first and fall back to `project`.
     *
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_routes_engine_keys_to_mt_extra_and_keeps_other_keys_top_level(): void
    {
        $job = $this->loadSeededJob();

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$job]);

        $this->assertObjectHasProperty('mt_extra', $result);
        $this->assertSame('prefer_more', $result->mt_extra->deepl_formality);
        $this->assertObjectNotHasProperty('deepl_formality', $result);

        // The MT application threshold is not an engine configuration parameter, so no engine
        // declares it and it is reported flat — exactly where the project scope reports it.
        $this->assertSame(90, $result->mt_quality_value_in_editor);
        $this->assertObjectNotHasProperty('mt_quality_value_in_editor', $result->mt_extra);

        // Job-only keys are untouched by the split.
        $this->assertSame('enabled', $result->tag_projection);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_omits_mt_extra_when_the_job_has_no_engine_setting(): void
    {
        $this->dropTheOnlyJobScopedEngineSetting();

        $job = $this->loadSeededJob();

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$job]);

        // Absent rather than present and empty: the container is the signal. A client that finds no
        // `mt_extra` on the job knows the job overrides nothing and reads `project.mt_extra`; an
        // empty object would have forced it to inspect the contents to learn the same thing.
        $this->assertObjectNotHasProperty('mt_extra', $result);

        // Only the container went away. Everything the job scope reports flat still answers, so a
        // job with no engine override is not a job with no metadata.
        $this->assertSame('enabled', $result->tag_projection);
        $this->assertSame(90, $result->mt_quality_value_in_editor);
        $this->assertSame([], $result->subfiltering_handlers);
    }

    /**
     * The `??=` that creates the container must fire once. Recreating it on each engine key would
     * drop every key but the last, and a single-key fixture cannot tell the two apart.
     *
     * @throws \Throwable
     */
    #[Test]
    public function getJobMetaData_collects_every_engine_key_into_one_mt_extra(): void
    {
        $conn  = $this->seedConnection();
        $jobId = $this->jobId(self::BASE);
        $conn->exec("INSERT IGNORE INTO job_metadata (id_job, password, `key`, value) VALUES "
            . "($jobId, '" . self::JOB_PASSWORD . "', 'lara_style', 'faithful')");
        (new JobMetadataDao(obtainTestDatabase()))->destroyCacheForCredential($jobId, self::JOB_PASSWORD);

        $job = $this->loadSeededJob();

        /** @var stdClass $result */
        $result = $this->invokePrivate('getJobMetaData', [$job]);

        $this->assertSame('prefer_more', $result->mt_extra->deepl_formality);
        $this->assertSame('faithful', $result->mt_extra->lara_style);
    }

    /**
     * The precedence the editor actually consumes, end to end: the job answers with no `mt_extra` at
     * all and the project still carries the creation-time value the client falls back to. The
     * side-by-side case below covers the other half, where both scopes answer.
     *
     * @throws \Throwable
     */
    #[Test]
    public function index_omits_job_mt_extra_and_keeps_the_project_one_when_the_job_has_no_override(): void
    {
        $this->dropTheOnlyJobScopedEngineSetting();

        $this->setRequestParams([
            'id_job'   => (string) $this->jobId(self::BASE),
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (stdClass $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->index();

        $this->assertInstanceOf(stdClass::class, $captured);
        $this->assertObjectNotHasProperty('mt_extra', $captured->job);
        $this->assertSame(['g101'], $captured->project->mt_extra->lara_glossaries);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function index_reports_the_mt_settings_of_both_scopes_side_by_side(): void
    {
        $this->setRequestParams([
            'id_job'   => (string) $this->jobId(self::BASE),
            'password' => self::JOB_PASSWORD,
        ]);

        $captured = null;
        $this->responseMock->expects($this->once())
            ->method('json')
            ->with($this->callback(function (stdClass $data) use (&$captured): bool {
                $captured = $data;
                return true;
            }));

        $this->controller->index();

        $this->assertInstanceOf(stdClass::class, $captured);

        // The job answers for the setting it owns...
        $this->assertSame('prefer_more', $captured->job->mt_extra->deepl_formality);
        $this->assertSame(90, $captured->job->mt_quality_value_in_editor);

        // ...and the project keeps answering for the one only it has, the way it did before the move.
        $this->assertSame(['g101'], $captured->project->mt_extra->lara_glossaries);
        $this->assertObjectNotHasProperty('lara_glossaries', $captured->job->mt_extra);
    }

    // ─── getJobFilesMetaData() ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJobFilesMetaData_returns_file_entries_with_metadata(): void
    {
        $job = $this->loadSeededJob();

        /** @var array<int,stdClass> $result */
        $result = $this->invokePrivate('getJobFilesMetaData', [$job]);

        $this->assertCount(1, $result);
        $this->assertSame($this->fileId(self::BASE), $result[0]->id);
        $this->assertSame('ctrltest_' . self::BASE . '.xliff', $result[0]->filename);
        $this->assertSame('real_name.docx', $result[0]->data->original_filename);
    }

    // ─── getJob() ───

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJob_returns_struct_for_valid_credentials(): void
    {
        $job = $this->loadSeededJob();

        $this->assertInstanceOf(JobStruct::class, $job);
        $this->assertSame($this->jobId(self::BASE), $job->id);
    }

    /**
     * @throws \Throwable
     */
    #[Test]
    public function getJob_returns_null_for_unknown_job(): void
    {
        $job = $this->invokePrivate('getJob', [88888888, 'nope']);

        $this->assertNull($job);
    }
}
