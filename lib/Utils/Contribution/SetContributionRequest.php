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

    public int $id_file;

    public int $id_segment;

    public bool $fromRevision = false;

    public string $segment = "";

    public string $translation = "";

    public string $oldSegment = "";

    public string $oldTranslation = "";

    public string $context_before = "";

    public string $context_after = "";

    /**
     * \AppConfig::$MYMEMORY_API_KEY
     */
    public string $api_key = "";

    public int $id_job;

    public string $job_password = "";

    /**
     * User login info needed to get information about the tm keys of the job
     */
    public int $uid = 0;

    public string $oldTranslationStatus = TranslationStatus::STATUS_NEW;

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

    public string $translation_origin = InternalMatchesConstants::TM;

    /**
     * The original suggestion (draft translation) that was presented to the user
     * before they edited it. Used to send the X-Lara-Engine-Draft-Translation header.
     */
    public string $draftTranslation = "";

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

    public function getSessionId(): string
    {
        return md5($this->id_file . '-' . $this->id_job . '-' . $this->job_password);
    }

    public function __toString(): string
    {
        return json_encode($this->toArray()) ?: '{}';
    }

}