<?php

namespace Controller\API\App;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Validators\ChunkPasswordValidator;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\Traits\ChunkNotFoundHandlerTrait;
use Exception;
use InvalidArgumentException;
use Matecat\SubFiltering\MateCatFilter;
use Model\Translations\SegmentTranslationDao;
use ReflectionException;
use TypeError;
use Utils\Constants\SourcePages;
use Utils\Engines\AbstractEngine;
use Utils\Engines\EnginesFactory;
use Model\Projects\ProjectDao;
use Utils\Registry\AppConfig;
use Utils\TmKeyManagement\Filter;
use Utils\TmKeyManagement\TmKeyManager;

class DeleteContributionController extends JaguaController
{

    use ChunkNotFoundHandlerTrait;

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));

        // Resolve the job and its revision phase from the presented credential (password),
        // not from a client-declared revision_number. ChunkPasswordValidator stamps
        // source_page onto the chunk from whichever password matched.
        $chunkValidator = new ChunkPasswordValidator($this);
        $chunkValidator->onSuccess(function () use ($chunkValidator): void {
            $this->chunk = $chunkValidator->getChunk();
        });
        $this->appendValidator($chunkValidator);
    }

    /**
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws \Model\Exceptions\NotFoundException
     * @throws Exception
     * @throws TypeError
     */
    public function delete(): void
    {
        $request = $this->validateTheRequest();
        $id_segment = $request['id_segment'];
        $source_lang = $request['source_lang'];
        $target_lang = $request['target_lang'];
        $source = $request['source'];
        $target = $request['target'];
        $id_job = $request['id_job'];
//        $id_translator     = $request[ 'id_translator' ];
        $id_match = $request['id_match'];

        // The job and its revision phase were already resolved by ChunkPasswordValidator from the
        // presented credential; reuse that chunk instead of re-fetching by a client-declared password.
        $jobStruct = $this->chunk;
        $this->featureSet->loadForProject($jobStruct->getProject(new ProjectDao($this->getDatabase())));

        $tm_keys = $jobStruct['tm_keys'];

        $tms = $this->createTmsEngine($jobStruct['id_tms']);
        $config = $tms->getConfigStruct();

        /** @var MateCatFilter $Filter */
        $Filter = MateCatFilter::getInstance($this->getFeatureSet(), $source_lang, $target_lang);
        $config['segment'] = $Filter->fromLayer2ToLayer0($source);
        $config['translation'] = $Filter->fromLayer2ToLayer0($target);
        $config['source'] = $source_lang;
        $config['target'] = $target_lang;
        $config['email'] = AppConfig::$MYMEMORY_API_KEY;
        $config['id_user'] = [];
        $config['id_match'] = $id_match;

        //get job's TM keys
        try {
            $sourcePage = $this->chunk->getSourcePage() ?: SourcePages::SOURCE_PAGE_TRANSLATE;
            $userRole = ($sourcePage !== SourcePages::SOURCE_PAGE_TRANSLATE) ? Filter::ROLE_REVISOR : Filter::ROLE_TRANSLATOR;

            //get TM keys with read grants
            $tm_keys = TmKeyManager::getJobTmKeys($tm_keys, 'w', 'tm', $this->user->uid, $userRole);
            $tm_keys = TmKeyManager::filterOutByOwnership($tm_keys, $this->user->email, $jobStruct['owner']);
        } catch (Exception $e) {
            throw new NotFoundException("Cannot retrieve TM keys info.", -11, $e);
        }

        //prepare the errors report
        $set_code = [];

        //if there's no key
        if (empty($tm_keys)) {
            //try deleting anyway, it may be a public segment and it may work
            $TMS_RESULT = $tms->delete($config);

            if ($TMS_RESULT) {
                $this->updateSuggestionsArray($id_segment, $id_job, $id_match);
            }

            $set_code[] = $TMS_RESULT;
        } else {
            //loop over the list of keys
            foreach ($tm_keys as $tm_key) {
                //issue a separate call for each key
                $config['id_user'] = $tm_key->key;
                $TMS_RESULT = $tms->delete($config);

                if ($TMS_RESULT) {
                    $this->updateSuggestionsArray($id_segment, $id_job, $id_match);
                }

                $set_code[] = $TMS_RESULT;
            }
        }

        // in_array() (not array_search()) so a failed delete at index 0 is not
        // mistaken for "not found": array_search returns the falsy index 0.
        $set_successful = !in_array(false, $set_code, true);

        $this->response->json([
            'data' => ($set_successful ? "OK" : null),
            'code' => $set_successful,
        ]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     * @throws TypeError
     */
    private function validateTheRequest(): array
    {
        $id_segment = filter_var($this->request->param('id_segment'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $source_lang = filter_var($this->request->param('source_lang'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $target_lang = filter_var($this->request->param('target_lang'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW]);
        $source = (string)filter_var($this->request->param('seg'), FILTER_UNSAFE_RAW);
        $target = (string)filter_var($this->request->param('tra'), FILTER_UNSAFE_RAW);
        $id_job = filter_var($this->request->param('id_job'), FILTER_SANITIZE_NUMBER_INT);
        $id_translator = !empty($this->request->param('id_translator')) ? filter_var($this->request->param('id_translator'), FILTER_SANITIZE_NUMBER_INT) : null;
        $id_match = filter_var($this->request->param('id_match'), FILTER_SANITIZE_NUMBER_INT);

        $source = trim($source);
        $target = trim($target);

        if (empty($source_lang)) {
            throw new InvalidArgumentException("Missing source_lang", -1);
        }

        if (empty($target_lang)) {
            throw new InvalidArgumentException("Missing target_lang", -2);
        }

        if (empty($source) and !is_numeric($source)) {
            throw new InvalidArgumentException("Missing source", -3);
        }

        if (empty($target) and !is_numeric($source)) {
            throw new InvalidArgumentException("Missing target", -4);
        }

        if (empty($id_job)) {
            throw new InvalidArgumentException("Missing id job", -5);
        }

        return [
            'id_segment' => $id_segment,
            'source_lang' => $source_lang,
            'target_lang' => $target_lang,
            'source' => $source,
            'target' => $target,
            'id_job' => (int)$id_job,
            'id_translator' => $id_translator,
            'id_match' => $id_match,
        ];
    }

    /**
     * Update suggestions array
     *
     * @throws Exception
     */
    private function updateSuggestionsArray(mixed $id_segment, int $id_job, mixed $id_match): void
    {
        $segmentTranslationDao = new SegmentTranslationDao($this->getDatabase());
        $segmentTranslation = $segmentTranslationDao->findBySegmentAndJob($id_segment, $id_job);

        if ($segmentTranslation === null) {
            return;
        }

        $oldSuggestionsArray = json_decode($segmentTranslation->suggestions_array ?? '', false);

        if (!empty($oldSuggestionsArray)) {
            $newSuggestionsArray = [];
            foreach ($oldSuggestionsArray as $suggestion) {
                if ($suggestion->id != $id_match) {
                    $newSuggestionsArray[] = $suggestion;
                }
            }

            $segmentTranslationDao->updateSuggestionsArray($id_segment, $newSuggestionsArray);
        }
    }

    /**
     * @throws Exception
     */
    protected function createTmsEngine(mixed $id_tms): AbstractEngine
    {
        return EnginesFactory::getInstance($id_tms, $this->getDatabase(), AbstractEngine::class);
    }
}