<?php


namespace Matecat\Core\TestContribution;

use Exception;
use LogicException;
use Matecat\SubFiltering\MateCatFilter;
use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\InvocationInspector;
use Model\DataAccess\Database;
use Model\Engines\Structs\EngineStruct;
use Model\FeaturesBase\FeatureSet;
use Model\Jobs\JobStruct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Utils\ActiveMQ\AMQHandler;
use Utils\AsyncTasks\Workers\SetContributionWorker;
use Utils\Constants\EngineConstants;
use Utils\Contribution\SetContributionRequest;
use Utils\Engines\EngineInterface;
use Utils\Engines\EnginesFactory;
use Utils\Engines\MyMemory;
use Utils\Engines\NONE;
use Utils\Engines\Results\MyMemory\UpdateContributionResponse;
use Utils\Registry\AppConfig;
use Utils\TaskRunner\Commons\AbstractElement;
use Utils\TaskRunner\Commons\ContextList;
use Utils\TaskRunner\Commons\Params;
use Utils\TaskRunner\Commons\QueueElement;
use Utils\TaskRunner\Exceptions\EndQueueException;
use Utils\TaskRunner\Exceptions\ReQueueException;


/**
 * Created by PhpStorm.
 * User: Hashashiyyin
 * Date: 07/05/16
 * Time: 23:42
 */
class SetContributionWorkerTest extends AbstractTest
{

    protected $featureSet;
    /**
     * @var MateCatFilter
     */
    protected $filter;

    /**
     * @var SetContributionRequest
     */
    protected $contributionStruct;

    /**
     * @var QueueElement
     */
    protected $queueElement;

    /**
     * @var ContextList
     */
    protected $contextList;

    /**
     * @return void
     * @throws Exception
     */
    public function setUp(): void
    {
        parent::setUp();
        obtainTestDatabase(AppConfig::$DB_SERVER, AppConfig::$DB_USER, AppConfig::$DB_PASS, AppConfig::$DB_DATABASE);

        $this->featureSet = new FeatureSet($this->createStub(\Model\DataAccess\IDatabase::class));
        $this->featureSet->loadFromString("translation_versions,review_extended,mmt,airbnb");
        //$featureSet->loadFromString( "project_completion,translation_versions,qa_check_glossary,microsoft" );

        $this->filter = MateCatFilter::getInstance($this->featureSet, 'en-US', 'it-IT', []);

        //Reference Queue object
        $this->contributionStruct = new SetContributionRequest();
        $this->contributionStruct->jobStruct = new JobStruct();
        $this->contributionStruct->fromRevision = true;
        $this->contributionStruct->id_job = 1999999;
        $this->contributionStruct->id_file = 1999999;
        $this->contributionStruct->id_segment = 1999999;
        $this->contributionStruct->id_mt = 1999999;
        $this->contributionStruct->job_password = "1d7903464318";
        $this->contributionStruct->segment = $this->filter->fromLayer2ToLayer0(
            '<g id="pt2">WASHINGTON </g><g id="pt3">— The Treasury Department and Internal Revenue Service today requested public comment on issues relating to the shared responsibility provisions included in the Affordable Care Act that will apply to certain employers starting in 2014.</g>'
        );
        $this->contributionStruct->translation = $this->filter->fromLayer2ToLayer0(
            '<g id="pt2">WASHINGTON </g><g id="pt3">- Il Dipartimento del Tesoro e Agenzia delle Entrate oggi ha chiesto un commento pubblico su questioni relative alle disposizioni di responsabilità condivise incluse nel Affordable Care Act che si applicheranno a certi datori di lavoro a partire dal 2014.</g>'
        );
        $this->contributionStruct->api_key = 'demo@matecat.com';
        $this->contributionStruct->uid = 1234;
        $this->contributionStruct->oldTranslationStatus = 'NEW';
        $this->contributionStruct->oldSegment = $this->contributionStruct->segment; //we do not change the segment source
        $this->contributionStruct->oldTranslation = $this->contributionStruct->translation . " TEST";

        $this->queueElement = new QueueElement();
        $this->queueElement->params = new Params($this->contributionStruct->getArrayCopy());
        $this->queueElement->classLoad = SetContributionWorker::class;

        $this->contextList = ContextList::get(AppConfig::$TASK_RUNNER_CONFIG['context_definitions']);
    }

    public function tearDown(): void
    {
        parent::tearDown();
    }


    /**
     * @test
     * @throws Exception
     */
    #[Test]
    public function test_ExecContribution_WillCall_MemoryEngine_With_single_tm_key()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        //create a stub EnginesFactory Matches
        $stubEngine = $this
            ->getMockBuilder(MyMemory::class)
            ->onlyMethods(['update'])
            ->disableOriginalConstructor()
            ->getMock();

        $stubEngine->expects($stubEngineParameterSpy = $this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(
                UpdateContributionResponse::getInstance(
                    json_decode('{"responseData":"OK","responseStatus":200,"responseDetails":[545482283]}', true),
                    $this->featureSet
                )
            );

        $engineStruct = new EngineStruct();
        $engineStruct->id = 1;
        $engineStruct->type = EngineConstants::TM;
        $_worker->setEngine($stubEngine);

        /**
         * @var $queueElement SetContributionRequest
         */
        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contributionMockQueueObject->expects($this->once())->method('getProp');
        $contributionMockQueueObject->expects($this->once())
            ->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'en-US',
                        'target' => 'it-IT',
                        'id_tms' => 1,
                        'tm_keys' => '[{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"","key":"XXXXXXXXXXXXXXXX","r":true,"w":true,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null}]'
                    ]
                )
            );

        $contributionMockQueueObject->fromRevision = $this->contributionStruct->fromRevision;
        $contributionMockQueueObject->id_job = $this->contributionStruct->id_job;
        $contributionMockQueueObject->job_password = $this->contributionStruct->job_password;
        $contributionMockQueueObject->segment = $this->contributionStruct->segment;
        $contributionMockQueueObject->id_segment = $this->contributionStruct->id_segment;
        $contributionMockQueueObject->translation = $this->contributionStruct->translation;
        $contributionMockQueueObject->api_key = $this->contributionStruct->api_key;
        $contributionMockQueueObject->uid = $this->contributionStruct->uid;
        $contributionMockQueueObject->oldTranslationStatus = $this->contributionStruct->oldTranslationStatus;
        $contributionMockQueueObject->oldSegment = $this->contributionStruct->oldSegment;
        $contributionMockQueueObject->oldTranslation = $this->contributionStruct->oldTranslation;


        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);

        $inspector = new InvocationInspector($stubEngineParameterSpy);
        $invocations = $inspector->getInvocations();
        $this->assertEquals($this->contributionStruct->segment, $invocations[0]->parameters()[0]['segment']);
        $this->assertEquals(['XXXXXXXXXXXXXXXX'], $invocations[0]->parameters()[0]['id_user']);
    }

    /**
     * @test
     * @throws Exception
     */
    #[Test]
    public function test_ExecContribution_WillCall_MemoryEngine_With_multiple_tm_keys()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        //create a stub EnginesFactory Matches
        $stubEngine = $this
            ->getMockBuilder(MyMemory::class)
            ->onlyMethods(['update'])
            ->disableOriginalConstructor()
            ->getMock();

        $stubEngine->expects($stubEngineParameterSpy = $this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(
                UpdateContributionResponse::getInstance(
                    json_decode('{"responseData":"OK","responseStatus":200,"responseDetails":[545518095,545518096]}', true),
                    $this->featureSet
                )
            );

        $engineStruct = new EngineStruct();
        $engineStruct->id = 1;
        $engineStruct->type = EngineConstants::TM;
        $_worker->setEngine($stubEngine);

        /**
         * @var $queueElement SetContributionRequest
         */
        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();

        $contributionMockQueueObject->expects($this->once())->method('getProp');
        $contributionMockQueueObject->expects($this->once())
            ->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'en-US',
                        'target' => 'it-IT',
                        'id_tms' => 1,
                        'tm_keys' => '[{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"Test","key":"XXXXXXXXXXXXXXXXXXX","r":true,"w":true,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null},{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"E tre","key":"YYYYYYYYYYYYYYYYYYYY","r":true,"w":true,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null}]'
                    ]
                )
            );

        $contributionMockQueueObject->fromRevision = $this->contributionStruct->fromRevision;
        $contributionMockQueueObject->id_job = $this->contributionStruct->id_job;
        $contributionMockQueueObject->job_password = $this->contributionStruct->job_password;
        $contributionMockQueueObject->id_segment = $this->contributionStruct->id_segment;
        $contributionMockQueueObject->segment = $this->contributionStruct->segment;
        $contributionMockQueueObject->translation = $this->contributionStruct->translation;
        $contributionMockQueueObject->api_key = $this->contributionStruct->api_key;
        $contributionMockQueueObject->uid = $this->contributionStruct->uid;
        $contributionMockQueueObject->oldTranslationStatus = $this->contributionStruct->oldTranslationStatus;
        $contributionMockQueueObject->oldSegment = $this->contributionStruct->oldSegment;
        $contributionMockQueueObject->oldTranslation = $this->contributionStruct->oldTranslation;

        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);

        $inspector = new InvocationInspector($stubEngineParameterSpy);

        $invocations = $inspector->getInvocations();
        $this->assertEquals($this->contributionStruct->segment, $invocations[0]->parameters()[0]['segment']);
        $this->assertEquals(['XXXXXXXXXXXXXXXXXXX', 'YYYYYYYYYYYYYYYYYYYY'], $invocations[0]->parameters()[0]['id_user']);
    }

    #[Test]
    public function execContribution_sends_only_the_owner_keys_as_mt_key()
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this
            ->getMockBuilder(MyMemory::class)
            ->onlyMethods(['update'])
            ->disableOriginalConstructor()
            ->getMock();

        $stubEngine->expects($stubEngineParameterSpy = $this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(
                UpdateContributionResponse::getInstance(
                    json_decode('{"responseData":"OK","responseStatus":200,"responseDetails":[545482283]}', true),
                    $this->featureSet
                )
            );

        $_worker->setEngine($stubEngine);

        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contributionMockQueueObject->expects($this->once())->method('getProp');
        $contributionMockQueueObject->expects($this->once())
            ->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'en-US',
                        'target' => 'it-IT',
                        'id_tms' => 1,
                        // an owner key, an owner key without write grant, and the revisor's own key
                        'tm_keys' => '[{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"","key":"OWNERKEY","r":true,"w":true,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null},'
                            . '{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"","key":"OWNERREADONLY","r":true,"w":false,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null},'
                            . '{"tm":true,"glos":true,"owner":false,"uid_transl":null,"uid_rev":1234,"name":"","key":"REVISORKEY","r":false,"w":false,"r_transl":null,"w_transl":null,"r_rev":true,"w_rev":true,"source":null,"target":null}]'
                    ]
                )
            );

        $contributionMockQueueObject->fromRevision = true;
        $contributionMockQueueObject->id_job = $this->contributionStruct->id_job;
        $contributionMockQueueObject->job_password = $this->contributionStruct->job_password;
        $contributionMockQueueObject->segment = $this->contributionStruct->segment;
        $contributionMockQueueObject->id_segment = $this->contributionStruct->id_segment;
        $contributionMockQueueObject->translation = $this->contributionStruct->translation;
        $contributionMockQueueObject->api_key = $this->contributionStruct->api_key;
        $contributionMockQueueObject->uid = $this->contributionStruct->uid;
        $contributionMockQueueObject->actingUid = 1234; // the revisor who owns REVISORKEY
        $contributionMockQueueObject->oldTranslationStatus = $this->contributionStruct->oldTranslationStatus;
        $contributionMockQueueObject->oldSegment = $this->contributionStruct->oldSegment;
        $contributionMockQueueObject->oldTranslation = $this->contributionStruct->oldTranslation;

        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);

        $inspector = new InvocationInspector($stubEngineParameterSpy);
        $config = $inspector->getInvocations()[0]->parameters()[0];
        $this->assertEquals(['OWNERKEY', 'REVISORKEY'], $config['id_user']);
        $this->assertEquals(['OWNERKEY'], $config['mt_key']);
    }

    /**
     * @return array<string, array{bool, int, list<string>}>
     */
    public static function actingUserKeysProvider(): array
    {
        return [
            // The card's case: a non-owner translator linked a key from the editor.
            'translator who is not the owner writes to their own key' => [false, 200, ['OWNERKEY', 'TRANSLATORKEY']],
            'revisor who is not the owner writes to their own key' => [true, 300, ['OWNERKEY', 'REVISORKEY']],
            // Another user's key never receives the write.
            'a different translator does not write to that key' => [false, 999, ['OWNERKEY']],
            // A queue element enqueued before actingUid existed: owner keys only, as before the fix.
            'no acting user keeps only the owner keys' => [false, 0, ['OWNERKEY']],
        ];
    }

    /**
     * The key selection is an extension point: SetContributionMTWorker overrides it, so a subclass must be able
     * to call the parent's version.
     *
     * @throws Exception
     */
    #[Test]
    public function extractAvailableKeysForUser_is_reachable_from_a_subclass(): void
    {
        $worker = new class($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase()) extends SetContributionWorker {
            /**
             * @return array<string, mixed>
             * @throws Exception
             */
            public function keysFor(SetContributionRequest $request, JobStruct $job): array
            {
                return $this->_extractAvailableKeysForUser($request, $job);
            }
        };

        $request = new SetContributionRequest();
        $request->fromRevision = false;
        $request->actingUid = 200;

        $config = $worker->keysFor($request, new JobStruct([
            'tm_keys' => '[{"tm":true,"glos":true,"owner":false,"uid_transl":200,"uid_rev":null,"name":"","key":"TRANSLATORKEY","r":null,"w":null,"r_transl":true,"w_transl":true,"r_rev":null,"w_rev":null}]',
        ]));

        $this->assertSame(['TRANSLATORKEY'], $config['id_user']);
    }

    /**
     * The contribution's uid is the job owner (sent as client_id). The keys a non-owner linked to the job
     * must be selected by the user who saved, or that user's writes never reach their own key.
     *
     * @param list<string> $expectedKeys
     *
     * @throws Exception
     */
    #[Test]
    #[DataProvider('actingUserKeysProvider')]
    public function execContribution_writes_to_the_keys_of_the_user_who_saved_not_of_the_owner(bool $fromRevision, int $actingUid, array $expectedKeys): void
    {
        $ownerUid = 100;

        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this
            ->getMockBuilder(MyMemory::class)
            ->onlyMethods(['update'])
            ->disableOriginalConstructor()
            ->getMock();

        $stubEngine->expects($stubEngineParameterSpy = $this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(
                UpdateContributionResponse::getInstance(
                    json_decode('{"responseData":"OK","responseStatus":200,"responseDetails":[545482283]}', true),
                    $this->featureSet
                )
            );

        $_worker->setEngine($stubEngine);

        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contributionMockQueueObject->expects($this->once())->method('getProp')->willReturn([]);
        $contributionMockQueueObject->expects($this->atLeastOnce())->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'it-IT',
                        'target' => 'es-ES',
                        'id_tms' => 1,
                        // the owner's key, a key translator 200 linked in the editor, a key revisor 300 linked
                        'tm_keys' => '[{"tm":true,"glos":true,"owner":true,"uid_transl":null,"uid_rev":null,"name":"","key":"OWNERKEY","r":true,"w":true,"r_transl":null,"w_transl":null,"r_rev":null,"w_rev":null,"source":null,"target":null},'
                            . '{"tm":true,"glos":true,"owner":false,"uid_transl":200,"uid_rev":null,"name":"test aggiunta TM","key":"TRANSLATORKEY","r":null,"w":null,"r_transl":true,"w_transl":true,"r_rev":null,"w_rev":null,"source":null,"target":null},'
                            . '{"tm":true,"glos":true,"owner":false,"uid_transl":null,"uid_rev":300,"name":"","key":"REVISORKEY","r":null,"w":null,"r_transl":null,"w_transl":null,"r_rev":true,"w_rev":true,"source":null,"target":null}]'
                    ]
                )
            );

        $contributionMockQueueObject->fromRevision = $fromRevision;
        $contributionMockQueueObject->id_job = $this->contributionStruct->id_job;
        $contributionMockQueueObject->job_password = $this->contributionStruct->job_password;
        $contributionMockQueueObject->segment = $this->contributionStruct->segment;
        $contributionMockQueueObject->id_segment = $this->contributionStruct->id_segment;
        $contributionMockQueueObject->translation = $this->contributionStruct->translation;
        $contributionMockQueueObject->api_key = $this->contributionStruct->api_key;
        $contributionMockQueueObject->uid = $ownerUid;
        $contributionMockQueueObject->actingUid = $actingUid;
        $contributionMockQueueObject->oldTranslationStatus = $this->contributionStruct->oldTranslationStatus;
        $contributionMockQueueObject->oldSegment = $this->contributionStruct->oldSegment;
        $contributionMockQueueObject->oldTranslation = $this->contributionStruct->oldTranslation;

        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);

        $config = (new InvocationInspector($stubEngineParameterSpy))->getInvocations()[0]->parameters()[0];
        $this->assertEquals($expectedKeys, $config['id_user']);
        $this->assertSame($ownerUid, $config['uid'], 'client_id must stay the job owner');
        $this->assertEquals(['OWNERKEY'], $config['mt_key']);
    }

    /**
     * @test
     * @throws ReflectionException
     */
    #[Test]
    public function testWorker_WillCall_Engine_NONE_With_No_TM_Engine_Configured()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $reflectedMethod = new ReflectionMethod($_worker, '_loadEngine');
        $engineLoaded = $reflectedMethod->invokeArgs($_worker, [
            new JobStruct(
                [
                    'id' => $this->contributionStruct->id_job,
                    'password' => $this->contributionStruct->job_password,
                    'source' => 'en-US',
                    'target' => 'it-IT',
                    'id_tms' => 0,
                    'tm_keys' => '[]'
                ]
            )
        ]);

        $this->assertInstanceOf(NONE::class, $engineLoaded);
    }

    /**
     * @test
     * @throws ReflectionException
     */
    #[Test]
    public function testExceptionForMyMemorySetFailure()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        //create a stub EnginesFactory Matches
        $stubEngine = $this
            ->getMockBuilder(MyMemory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['update'])
            ->getMock();

        $stubEngine->expects($this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(new UpdateContributionResponse(['responseStatus' => 500, 'responseData' => []]));

        $engineStruct = new EngineStruct();
        $engineStruct->id = 1;
        $engineStruct->type = EngineConstants::TM;
        $_worker->setEngine($stubEngine);

        /**
         * @var $queueElement SetContributionRequest
         */
        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();

        // "Typed property Utils\Contribution\SetContributionRequest::$id_job must not be accessed before initialization"
        $contributionMockQueueObject->id_job = $this->contributionStruct->id_job;

        // "Typed property Utils\Contribution\SetContributionRequest::$id_segment must not be accessed before initialization"
        $contributionMockQueueObject->id_segment = $this->contributionStruct->id_segment;

        $contributionMockQueueObject->expects($this->once())->method('getProp');
        $contributionMockQueueObject->expects($this->once())
            ->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'en-US',
                        'target' => 'it-IT',
                        'id_tms' => 1,
                        'tm_keys' => '[]'
                    ]
                )
            );

        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');

        $this->expectException(ReQueueException::class);
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);
    }

    /**
     * @test
     * @throws ReflectionException
     */
    #[Test]
    public function should_load_the_correct_engine()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $reflectedMethod = new ReflectionMethod($_worker, '_loadEngine');
        $engineLoaded = $reflectedMethod->invokeArgs($_worker, [
            new JobStruct(
                [
                    'id_tms' => 1,
                    'id_mt_engine' => 2,
                ]
            )
        ]);

        $this->assertInstanceOf(MyMemory::class, $engineLoaded);
    }

    /**
     * @test
     * @return void
     * @throws ReflectionException
     * @throws Exception
     */
    #[Test]
    public function should_change_the_engine_from_none_to_the_right_MyMemory()
    {
        /**
         * @var $_worker SetContributionWorker
         */
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        //create an empty engine
        $_worker->setEngine(EnginesFactory::getInstance(0, obtainTestDatabase()));


        $reflectedMethod = new ReflectionMethod($_worker, '_loadEngine');
        $engineLoaded = $reflectedMethod->invokeArgs($_worker, [
            new JobStruct(
                [
                    'id_tms' => 1
                ]
            )
        ]);

        $this->assertInstanceOf(MyMemory::class, $engineLoaded);
    }

    #[Test]
    public function process_throws_end_queue_exception_for_non_queue_element(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $invalidQueueElement = new class extends AbstractElement {
        };

        $this->expectException(EndQueueException::class);
        $_worker->process($invalidQueueElement);
    }

    #[Test]
    public function execContribution_throws_logic_exception_when_engine_is_not_set(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $contributionMockQueueObject = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getJobStruct'])
            ->getMock();

        $contributionMockQueueObject->expects($this->once())
            ->method('getJobStruct')
            ->willReturn(
                new JobStruct(
                    [
                        'id' => $this->contributionStruct->id_job,
                        'password' => $this->contributionStruct->job_password,
                        'source' => 'en-US',
                        'target' => 'it-IT',
                        'id_tms' => 1,
                        'id_mt_engine' => 1,
                        'tm_keys' => '[]'
                    ]
                )
            );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('TM engine is not initialized');

        $reflectedMethod = new ReflectionMethod($_worker, '_execContribution');
        $reflectedMethod->invokeArgs($_worker, [$contributionMockQueueObject]);
    }

    #[Test]
    public function raiseReQueueException_handles_missing_engine_name(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $this->expectException(ReQueueException::class);
        $this->expectExceptionMessage('Set failed on unknown');

        $reflectedMethod = new ReflectionMethod($_worker, '_raiseReQueueException');
        $reflectedMethod->invokeArgs($_worker, ['Set', ['k' => 'v']]);
    }

    #[Test]
    public function raiseEndQueueException_handles_missing_engine_name(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $this->expectException(EndQueueException::class);
        $this->expectExceptionMessage('Update failed on unknown');

        $reflectedMethod = new ReflectionMethod($_worker, '_raiseEndQueueException');
        $reflectedMethod->invokeArgs($_worker, ['Update', ['k' => 'v']]);
    }

    #[Test]
    public function set_handles_success_response_status(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this->getMockBuilder(EngineInterface::class)->getMock();

        $successResponse = new \stdClass();
        $successResponse->responseStatus = 201;

        $stubEngine->expects($this->once())
            ->method('set')
            ->with($this->anything())
            ->willReturn($successResponse);

        $_worker->setEngine($stubEngine);

        $contribution = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contribution->expects($this->once())->method('getProp')->willReturn([]);
        $contribution->expects($this->once())->method('getJobStruct')->willReturn(new JobStruct(['id_mt_engine' => 1]));
        $contribution->uid = $this->contributionStruct->uid;
        $contribution->segment = $this->contributionStruct->segment;
        $contribution->translation = $this->contributionStruct->translation;
        $contribution->context_before = $this->contributionStruct->context_before;
        $contribution->context_after = $this->contributionStruct->context_after;

        $reflectedMethod = new ReflectionMethod($_worker, '_set');
        $reflectedMethod->invokeArgs($_worker, [[], $contribution]);

        $this->assertTrue(true);
    }

    #[Test]
    public function set_handles_client_error_response_status_with_end_queue_exception(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this->getMockBuilder(EngineInterface::class)->getMock();

        $errorResponse = new \stdClass();
        $errorResponse->responseStatus = 404;

        $stubEngine->expects($this->once())
            ->method('set')
            ->with($this->anything())
            ->willReturn($errorResponse);

        $_worker->setEngine($stubEngine);

        $contribution = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contribution->expects($this->once())->method('getProp')->willReturn([]);
        $contribution->expects($this->once())->method('getJobStruct')->willReturn(new JobStruct(['id_mt_engine' => 1]));
        $contribution->uid = $this->contributionStruct->uid;
        $contribution->segment = $this->contributionStruct->segment;
        $contribution->translation = $this->contributionStruct->translation;
        $contribution->context_before = $this->contributionStruct->context_before;
        $contribution->context_after = $this->contributionStruct->context_after;

        $this->expectException(EndQueueException::class);

        $reflectedMethod = new ReflectionMethod($_worker, '_set');
        $reflectedMethod->invokeArgs($_worker, [[], $contribution]);
    }

    #[Test]
    public function set_handles_non_object_response_with_requeue_exception(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this->getMockBuilder(EngineInterface::class)->getMock();

        $stubEngine->expects($this->once())
            ->method('set')
            ->with($this->anything())
            ->willReturn('OK');

        $_worker->setEngine($stubEngine);

        $contribution = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp', 'getJobStruct'])
            ->getMock();
        $contribution->expects($this->once())->method('getProp')->willReturn([]);
        $contribution->expects($this->once())->method('getJobStruct')->willReturn(new JobStruct(['id_mt_engine' => 1]));
        $contribution->uid = $this->contributionStruct->uid;
        $contribution->segment = $this->contributionStruct->segment;
        $contribution->translation = $this->contributionStruct->translation;
        $contribution->context_before = $this->contributionStruct->context_before;
        $contribution->context_after = $this->contributionStruct->context_after;

        $this->expectException(ReQueueException::class);

        $reflectedMethod = new ReflectionMethod($_worker, '_set');
        $reflectedMethod->invokeArgs($_worker, [[], $contribution]);
    }

    #[Test]
    public function update_handles_client_error_response_status_with_end_queue_exception(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this->getMockBuilder(EngineInterface::class)->getMock();

        $errorResponse = new \stdClass();
        $errorResponse->responseStatus = 429;

        $stubEngine->expects($this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn($errorResponse);

        $_worker->setEngine($stubEngine);

        $contribution = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp'])
            ->getMock();
        $contribution->expects($this->once())->method('getProp')->willReturn([]);
        $contribution->id_job = $this->contributionStruct->id_job;
        $contribution->id_segment = $this->contributionStruct->id_segment;
        $contribution->translation_origin = $this->contributionStruct->translation_origin;
        $contribution->uid = $this->contributionStruct->uid;
        $contribution->oldSegment = $this->contributionStruct->oldSegment;
        $contribution->oldTranslation = $this->contributionStruct->oldTranslation;
        $contribution->segment = $this->contributionStruct->segment;
        $contribution->translation = $this->contributionStruct->translation;
        $contribution->context_before = $this->contributionStruct->context_before;
        $contribution->context_after = $this->contributionStruct->context_after;

        $this->expectException(EndQueueException::class);

        $reflectedMethod = new ReflectionMethod($_worker, '_update');
        $reflectedMethod->invokeArgs($_worker, [[], $contribution, 1]);
    }

    #[Test]
    public function update_handles_non_object_response_with_requeue_exception(): void
    {
        $_worker = new $this->queueElement->classLoad($this->getStubBuilder(AMQHandler::class)->getStub(), obtainTestDatabase());

        $stubEngine = $this->getMockBuilder(EngineInterface::class)->getMock();

        $stubEngine->expects($this->once())
            ->method('update')
            ->with($this->anything())
            ->willReturn(true);

        $_worker->setEngine($stubEngine);

        $contribution = $this
            ->getMockBuilder(SetContributionRequest::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getProp'])
            ->getMock();
        $contribution->expects($this->once())->method('getProp')->willReturn([]);
        $contribution->id_job = $this->contributionStruct->id_job;
        $contribution->id_segment = $this->contributionStruct->id_segment;
        $contribution->translation_origin = $this->contributionStruct->translation_origin;
        $contribution->uid = $this->contributionStruct->uid;
        $contribution->oldSegment = $this->contributionStruct->oldSegment;
        $contribution->oldTranslation = $this->contributionStruct->oldTranslation;
        $contribution->segment = $this->contributionStruct->segment;
        $contribution->translation = $this->contributionStruct->translation;
        $contribution->context_before = $this->contributionStruct->context_before;
        $contribution->context_after = $this->contributionStruct->context_after;

        $this->expectException(ReQueueException::class);

        $reflectedMethod = new ReflectionMethod($_worker, '_update');
        $reflectedMethod->invokeArgs($_worker, [[], $contribution, 1]);
    }

}
