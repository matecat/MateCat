<?php
/**
 * Created by PhpStorm.
 * User: fregini
 * Date: 13/02/2017
 * Time: 10:06
 */

namespace Controller\API\V2;


use Controller\Abstracts\KleinController;
use Controller\API\Commons\Exceptions\AuthorizationError;
use Controller\API\Commons\Exceptions\NotFoundException;
use Controller\API\Commons\Validators\LoginValidator;
use Controller\API\Commons\Validators\ProjectExistsInTeamValidator;
use Controller\API\Commons\Validators\TeamAccessValidator;
use Controller\API\Commons\Validators\TeamProjectValidator;
use Exception;
use Model\Exceptions\ValidationError;
use Model\Projects\ManageModel;
use Model\Projects\ProjectDao;
use Model\Projects\ProjectModel;
use Model\Projects\ProjectStruct;
use Model\Teams\TeamStruct;
use PDOException;
use ReflectionException;
use Throwable;
use TypeError;
use View\API\V2\Json\Project;

class TeamsProjectsController extends KleinController
{

    /**
     * @var ProjectStruct
     */
    protected ProjectStruct $project;

    /** @var TeamStruct */
    protected TeamStruct $team;

    /**
     * @throws AuthorizationError
     * @throws ReflectionException
     * @throws ValidationError
     * @throws Throwable
     */
    public function update(): void
    {
        $this->_appendSingleProjectTeamValidators($this->request->param('id_project'))->validateRequest();

        $acceptedFields = ['id_assignee', 'name', 'id_team'];

        $projectModel = new ProjectModel($this->getDatabase(), $this->project);
        $projectModel->setUser($this->user);

        foreach ($acceptedFields as $field) {
            if (array_key_exists($field, $this->params)) {
                $projectModel->prepareUpdate($field, $this->params[$field]);
            }
        }

        $updatedStruct = $projectModel->update();
        $formatted = new Project($this->getDatabase());
        $formatted->setUser($this->user);

        $this->response->json(['project' => $formatted->renderItem($updatedStruct)]);
    }

    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
        $this->appendValidator(new TeamAccessValidator($this));
    }

    /**
     * @param mixed $idProject the project id from the request
     *
     * @return $this
     * @throws ReflectionException
     * @throws Exception
     * @throws TypeError
     */
    protected function _appendSingleProjectTeamValidators(mixed $idProject): TeamsProjectsController
    {
        $this->project = (new ProjectDao($this->getDatabase()))->findById($idProject) ?? throw new NotFoundException(); //check login and auth before request the project info
        $this->appendValidator((new TeamProjectValidator($this))->setProject($this->project));
        $this->appendValidator((new ProjectExistsInTeamValidator($this))->setProject($this->project));

        return $this;
    }

    /**
     * GET /teams/[i:id_team]/projects/[:project]: one route for both lookups, so that no request
     * matches two routes. A value made of digits only is a project id, any other value a project name.
     *
     * @throws ReflectionException
     * @throws Throwable
     */
    public function getByIdOrName(): void
    {
        $project = (string)$this->request->param('project');

        if (!ctype_digit($project)) {
            $this->getByName($project);

            return;
        }

        $this->_appendSingleProjectTeamValidators($project)->validateRequest();
        $formatted = new Project($this->getDatabase());
        $this->response->json(['project' => $formatted->renderItem($this->project)]);
    }

    /**
     * @throws NotFoundException
     * @throws ReflectionException
     * @throws PDOException
     * @throws Exception
     * @throws TypeError
     */
    private function getByName(string $search_in_pname): void
    {
        $start = 0;
        $step = 25;
        $search_source = null;
        $search_target = null;
        $search_status = "active";
        $search_only_completed = null;
        $project_id = null;
        $assignee = null;
        $no_assignee = null;

        $projects = ManageModel::getProjects(
            $this->user,
            $this->getDatabase(),
            $start,
            $step,
            $search_in_pname,
            $search_source,
            $search_target,
            $search_status,
            $search_only_completed,
            $project_id,
            $this->team,
            $assignee,
            $no_assignee
        );

        if (empty($projects)) {
            throw new NotFoundException("Project not found", 404);
        }

        $this->response->json(['projects' => $projects]);
    }

    public function setTeam(TeamStruct $team): void
    {
        $this->team = $team;
    }

}