<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 20/04/16
 * Time: 17.59
 *
 */

namespace Utils\Contribution;

use Model\Analysis\Constants\InternalMatchesConstants;
use Model\DataAccess\AbstractDaoObjectStruct;
use Model\DataAccess\IDaoStruct;
use Model\Jobs\JobStruct;
use Model\Projects\ProjectDao;
use ReflectionException;
use Stringable;
use Utils\Constants\TranslationStatus;

/**
 * Class SetContributionRequest
 * @package Contribution
 */
class SetContributionRequest extends AbstractDaoObjectStruct implements IDaoStruct, Stringable
{

    protected array $cached_results = [];

    /**
     * @var int
     */
    public int $id_file;

    /**
     * @var int
     */
    public int $id_segment;

    /**
     * @var bool
     */
    public bool $fromRevision = false;

    /**
     * @var string
     */
    public string $segment = "";

    /**
     * @var string
     */
    public string $translation = "";

    /**
     * @var string
     */
    public string $oldSegment = "";

    /**
     * @var string
     */
    public string $oldTranslation = "";

    /**
     * @var string
     */
    public string $context_before = "";

    /**
     * @var string
     */
    public string $context_after = "";

    /**
     * \AppConfig::$MYMEMORY_API_KEY
     * @var string
     */
    public string $api_key = "";

    /**
     * @var int
     */
    public int $id_job;

    /**
     * @var string
     */
    public string $job_password = "";

    /**
     * The job owner's uid, sent to the TM engine as `client_id`.
     * It never decides which of the job's keys receive the contribution: see $actingUid.
     * @var int
     */
    public int $uid = 0;

    /**
     * The uid of the user who saved the translation.
     * Selects the job's keys that user linked as translator or revisor, so their writes reach those keys.
     * 0 (anonymous, or a queue element enqueued before this field existed) matches no user who linked a key, so
     * the owner's keys receive the write, plus any key a user linked anonymously with write grants.
     * @var int
     */
    public int $actingUid = 0;

    /**
     * @var string
     */
    public string $oldTranslationStatus = TranslationStatus::STATUS_NEW;

    /**
     * @var bool
     */
    public bool $propagationRequest = true;

    /**
     * @var array<string, mixed>|string
     */
    public string|array $props = [];

    /**
     * @var integer
     */
    public int $id_mt;

    public bool $contextIsSpice = false;

    /**
     * @var string
     */
    public string $translation_origin = InternalMatchesConstants::TM;

    /**
     * The original suggestion (draft translation) that was presented to the user
     * before they edited it. Used to send the X-Lara-Engine-Draft-Translation header.
     *
     * @var string
     */
    public string $draftTranslation = "";

    /**
     * @var JobStruct
     */
    public JobStruct $jobStruct;

    /**
     * Retrieves the `JobStruct` object associated with this instance.
     *
     * This method provides access to the `JobStruct` object, which contains
     * detailed information about the job related to this contribution request.
     *
     * @return JobStruct The `JobStruct` instance associated with this object.
     */
    public function getJobStruct(): JobStruct
    {
        return $this->jobStruct;
    }

    /**
     * @param ProjectDao $projectDao
     *
     * @return array<string, mixed>
     * @throws ReflectionException
     */
    public function getProp(ProjectDao $projectDao): array
    {
        $jobStruct = $this->getJobStruct();
        $props = $this->props;
        if (!is_array($props)) {
            $decoded = json_decode($props, true);
            $props = is_array($decoded) ? $decoded : [];
        }

        return array_merge($jobStruct->getTMProps($projectDao), $props);
    }

    /**
     * @return string
     */
    public function getSessionId(): string
    {
        return md5($this->id_file . '-' . $this->id_job . '-' . $this->job_password);
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return json_encode($this->toArray()) ?: '{}';
    }

}