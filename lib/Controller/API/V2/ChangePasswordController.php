<?php

namespace Controller\API\V2;

use Controller\Abstracts\KleinController;
use Controller\API\Commons\Exceptions\ConflictError;
use Controller\API\Commons\JobRestructureLock;
use Controller\API\Commons\Validators\LoginValidator;
use Exception;
use InvalidArgumentException;
use Model\FeaturesBase\FeatureSet;
use Model\FeaturesBase\Hook\Event\Run\JobPasswordChangedEvent;
use Model\FeaturesBase\Hook\Event\Run\ReviewPasswordChangedEvent;
use Model\Jobs\JobCredentialCacheInvalidator;
use Model\Jobs\JobDao;
use Model\Jobs\MetadataDao as JobsMetadataDao;
use Model\LQA\ChunkReviewDao;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectStruct;
use Model\Teams\MembershipDao;
use Model\Teams\TeamDao;
use Model\Users\UserStruct;
use Plugins\Features\ReviewExtended\ReviewUtils;
use Throwable;
use Utils\ActiveMQ\JobRoomRevoker;
use Utils\Tools\Utils;

class ChangePasswordController extends KleinController
{
    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    /**
     * @throws Exception
     * @throws Throwable
     */
    public function changePassword(): void
    {
        $res = filter_var($this->request->param('res'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $id = filter_var($this->request->param('id'), FILTER_SANITIZE_NUMBER_INT);
        $password = filter_var($this->request->param('password'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $new_password = filter_var($this->request->param('new_password'), FILTER_SANITIZE_SPECIAL_CHARS, ['flags' => FILTER_FLAG_STRIP_LOW | FILTER_FLAG_STRIP_HIGH]);
        $undo = filter_var($this->request->param('undo'), FILTER_VALIDATE_BOOLEAN);

        if (empty($id) || empty($password)) {
            throw new InvalidArgumentException('Missing required parameters [`id `, `password`]');
        }

        if ($undo) {
            // in this case new_password is mandatory
            if (empty($new_password)) {
                throw new InvalidArgumentException('Missing required parameters [`new_password`]');
            }

            $new_pwd = $new_password;
            $actual_pwd = $password;
        } else {
            $new_pwd = Utils::randomString();
            $actual_pwd = $password;
        }

        $res = (!empty($res)) ? $res : 'job';

        if (!in_array($res, ['prj', 'job'])) {
            throw new InvalidArgumentException('Invalid value for parameter `res`. Allowed values [`prj`, `job`]');
        }

        $user = $this->getUser();
        $this->changeThePassword($user, (string)$res, (int)$id, (string)$actual_pwd, (string)$new_pwd);

        $this->response->status()->setCode(200);
        $this->response->json([
            'id' => $id,
            'new_pwd' => $new_pwd,
            'old_pwd' => $actual_pwd,
        ]);
    }

    /**
     * @param UserStruct $user
     * @param string $res
     * @param int $id
     * @param string $actual_pwd The current password of the resource being changed. For a job it may
     *                           be either the translate password or the review password of one
     *                           phase, and that choice — not a client-declared revision_number —
     *                           decides which password is rotated (GHSA-7q94-2fmr-3p42).
     * @param string $new_password
     *
     * @throws ConflictError when a split, merge or another password change holds the job
     * @throws Exception
     * @throws Throwable
     */
    private function changeThePassword(UserStruct $user, string $res, int $id, string $actual_pwd, string $new_password): void
    {
        // change project password
        if ($res == "prj") {
            $pStruct = (new ProjectDao($this->getDatabase()))->findByIdAndPassword($id, $actual_pwd);

            $this->checkUserPermissions($pStruct, $user);

            // changePassword() owns the eviction of every read the rotated credential reaches, under
            // both the old and the new password.
            (new ProjectDao($this->getDatabase()))->changePassword($pStruct, $new_password);
        } else { // change job passwords

            $this->rotateJobPassword($user, $id, $actual_pwd, $new_password);
        }
    }

    /**
     * The per-job lock split, merge and change-password share. A seam, so tests run without Redis.
     *
     * @throws Exception
     */
    protected function restructureLock(): JobRestructureLock
    {
        return JobRestructureLock::forDefaultConnection();
    }

    /**
     * @throws ConflictError when a split, merge or another password change holds the job
     * @throws Exception
     */
    private function acquireJob(int $id): JobRestructureLock
    {
        $lock = $this->restructureLock();
        $lock->acquire($id);

        return $lock;
    }

    /**
     * The job is taken once the caller is authorized, so nobody without standing over it can hold it,
     * and before the rotation: a merge running meanwhile would otherwise sweep the credentials of the
     * chunk passwords it had read, and miss the one renamed here. Released after the sweep, whether the
     * rotation committed or not.
     *
     * @throws ConflictError when a split, merge or another password change holds the job
     * @throws Exception
     * @throws Throwable
     */
    private function rotateJobPassword(UserStruct $user, int $id, string $actual_pwd, string $new_password): void
    {
        // Set only once acquired, so a refused or unauthorized request never deletes another holder's
        // key, and created only then, so Redis is not reached before the caller is authorized.
        $lock = null;

        try {
            [$jDao, $jStruct, $rotatedReviewSourcePage] = $this->getDatabase()->transaction(function () use (&$lock, $user, $id, $actual_pwd, $new_password): array {
                $jDao = new JobDao($this->getDatabase());
                $jStruct = $jDao->getByIdAndPassword($id, $actual_pwd);

                // Null when the job password itself was rotated: which phase a review password belongs to
                // decides how far the eviction below has to reach.
                $rotatedReviewSourcePage = null;

                if ($jStruct !== null) { // the translate password was presented: change the job password

                    $pDao = new ProjectDao($this->getDatabase());
                    $this->checkUserPermissions($jStruct->getProject($pDao), $user);
                    $lock = $this->acquireJob($id);

                    $jDao->changePassword($jStruct, $new_password);
                    FeatureSet::forProject($jStruct->getProject($pDao), $this->getDatabase())
                        ->dispatch(new JobPasswordChangedEvent($jStruct, $actual_pwd));
                } else { // a review password was presented: rotate the phase that password belongs to

                    // The phase is read from the review row the password matched, never from a
                    // client-declared revision_number: the caller must present the current password of
                    // the resource being changed (GHSA-7q94-2fmr-3p42). This also removes a silent
                    // no-op, since updateReviewPassword() already filtered on review_password and
                    // matched nothing when the declared phase disagreed with the credential.
                    $dao = new ChunkReviewDao($this->getDatabase());
                    $chunkReview = $dao->findByReviewPasswordAndJobId($actual_pwd, $id);

                    if ($chunkReview === null) {
                        throw new Exception('Job not found');
                    }

                    $jStruct = $chunkReview->getChunk($jDao);
                    $pDao = new ProjectDao($this->getDatabase());
                    $this->checkUserPermissions($jStruct->getProject($pDao), $user);
                    $lock = $this->acquireJob($id);

                    $source_page = $chunkReview->source_page;
                    $revision_number = ReviewUtils::sourcePageToRevisionNumber($source_page)
                        ?? throw new Exception('The matched review row does not belong to a revision phase');
                    $rotatedReviewSourcePage = (int)$source_page;

                    // The review row was read before the job was held: a merge or another rotation
                    // committing in between leaves nothing with the old password to rename.
                    if ($dao->updateReviewPassword($id, $actual_pwd, $new_password, $source_page) === 0 && $new_password !== $actual_pwd) {
                        throw new ConflictError('This job was changed by another request, reload it and try again');
                    }
                    FeatureSet::forProject($jStruct->getProject($pDao), $this->getDatabase())
                        ->dispatch(new ReviewPasswordChangedEvent($id, $actual_pwd, $new_password, $revision_number));
                }

                return [$jDao, $jStruct, $rotatedReviewSourcePage];
            });

            // Every read the rotated credential reaches is evicted only now: changing a password has
            // to shut the editor on the previous link straight away, and an eviction run before the
            // commit would be undone by any concurrent request still resolving against the old row.
            $invalidator = new JobCredentialCacheInvalidator(
                $jDao,
                new ChunkReviewDao($this->getDatabase()),
                new ProjectDao($this->getDatabase()),
                new JobsMetadataDao($this->getDatabase()),
                $this->jobRoomRevoker(),
            );

            if ($rotatedReviewSourcePage === null) {
                $invalidator->sweepAfterJobPasswordRotation($jStruct, $actual_pwd, $new_password);
            } else {
                $invalidator->sweepAfterReviewPasswordRotation(
                    $jStruct,
                    $rotatedReviewSourcePage,
                    $actual_pwd,
                    $new_password
                );
            }
        } finally {
            $lock?->release($id);
        }
    }

    /**
     * Test seam: a Testable subclass records the revocations instead of reaching the broker.
     *
     * @infection-ignore ProtectedVisibility
     */
    protected function jobRoomRevoker(): JobRoomRevoker
    {
        return JobRoomRevoker::onSocketQueue();
    }

    /**
     * Check if the logged user has the permissions to change the password
     *
     * @param ProjectStruct $project
     * @param UserStruct $user
     *
     * @throws Exception
     */
    private function checkUserPermissions(ProjectStruct $project, UserStruct $user): void
    {
        // check if user is belongs to the project team
        $team = $project->id_team !== null ? (new TeamDao($this->getDatabase()))->findById($project->id_team) : null;
        if ($team === null) {
            throw new Exception('Project has no team', 403);
        }
        $teamId = $team->id ?? throw new Exception('Project has no team', 403);
        $check = (new MembershipDao($this->getDatabase()))->findTeamByIdAndUser($teamId, $user);

        if ($check === null) {
            throw new Exception('The logged user does not belong to the right team', 403);
        }
    }
}
