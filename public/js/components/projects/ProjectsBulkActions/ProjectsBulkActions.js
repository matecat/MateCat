import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react'
import PropTypes from 'prop-types'
import {ProjectsBulkActionsContext} from './ProjectsBulkActionsContext'
import {Button, BUTTON_MODE, BUTTON_SIZE} from '../../common/Button/Button'
import useEvent from '../../../hooks/useEvent'
import ModalsActions from '../../../actions/ModalsActions'
import ProjectsStore from '../../../stores/ProjectsStore'
import ManageConstants from '../../../constants/ManageConstants'
import {BulkChangePassword} from './BulkChangePassword'
import ConfirmMessageModal from '../../modals/ConfirmMessageModal'
import {MODAL_KEY} from '../../../constants/ModalKeys'
import BulkMoveToTeam from './BulkMoveToTeam'
import CatToolActions from '../../../actions/CatToolActions'
import ManageActions from '../../../actions/ManageActions'
import {fromJS} from 'immutable'
import UserStore from '../../../stores/UserStore'
import UserConstants from '../../../constants/UserConstants'
import {changeJobPassword} from '../../../api/changeJobPassword'
import {BulkAssignToMember} from './BulkAssignToMember'
import {TOOLTIP_POSITION} from '../../common/Tooltip'
import SwitchHorizontal from '../../../../img/icons/SwitchHorizontal'
import AssignToMember from '../../../../img/icons/AssignToMember'
import Archive from '../../../../img/icons/Archive'
import Trash from '../../../../img/icons/Trash'
import ChangePassword from '../../../../img/icons/ChangePassword'
import Revise from '../../../../img/icons/Revise'
import IconCloseCircle from '../../../../img/icons/IconCloseCircle'
import CheckDone from '../../../../img/icons/CheckDone'
import FlipBackward from '../../../../img/icons/FlipBackward'

const MAX_JOBS_SELECTABLE = 100

const JOBS_ACTIONS = {
  ACTIVE: {id: 'active', label: 'Active'},
  CANCEL: {id: 'cancel', label: 'Cancel'},
  DELETE: {id: 'delete', label: 'Delete'},
  DELETE_PERMANENTLY: {id: 'delete', label: 'Delete permanently'},
  ARCHIVE: {id: 'archive', label: 'Archive'},
  UNARCHIVE: {id: 'unarchive', label: 'Unarchive'},
  RESUME: {id: 'resume', label: 'Resume'},
  CHANGE_PASSWORD: {id: 'change_password', label: 'Change password'},
  GENERATE_REVISE_2: {
    id: 'generate_second_pass',
    label: 'Generate revise 2',
  },
  ASSIGN_TO_MEMBER: {id: 'assign_to_member', label: 'Assign to member'},
  ASSIGN_TO_TEAM: {id: 'assign_to_team', label: 'Move to team'},
}

const ACTIONS_BY_FILTER = {
  active: [
    JOBS_ACTIONS.CHANGE_PASSWORD,
    JOBS_ACTIONS.GENERATE_REVISE_2,
    JOBS_ACTIONS.ARCHIVE,
    JOBS_ACTIONS.CANCEL,
    JOBS_ACTIONS.ASSIGN_TO_TEAM,
    JOBS_ACTIONS.ASSIGN_TO_MEMBER,
  ],
  archived: [
    JOBS_ACTIONS.UNARCHIVE,
    JOBS_ACTIONS.CANCEL,
    JOBS_ACTIONS.ASSIGN_TO_TEAM,
    JOBS_ACTIONS.ASSIGN_TO_MEMBER,
  ],
  cancelled: [
    JOBS_ACTIONS.ARCHIVE,
    JOBS_ACTIONS.RESUME,
    JOBS_ACTIONS.DELETE_PERMANENTLY,
    JOBS_ACTIONS.ASSIGN_TO_TEAM,
    JOBS_ACTIONS.ASSIGN_TO_MEMBER,
  ],
}

// changeJobPassword() rejects with the errors the server declared, or with the raw Response when it
// answered nothing usable.
const describePasswordFailure = (reason) => {
  if (Array.isArray(reason))
    return reason.map(({message}) => message).join(', ')
  if (reason?.status) return `server answered ${reason.status}`
  return 'request failed'
}

export const ProjectsBulkActions = ({
  projects,
  teams,
  isSelectedTeamPersonal,
  children,
}) => {
  const [jobsBulk, setJobsBulk] = useState([])
  const [filterStatusApplied, setFilterStatusApplied] = useState('active')

  const shiftKeyRef = useRef({
    isPressed: false,
    startJob: undefined,
  })

  const isReachedLimitJobsSelected = jobsBulk.length >= MAX_JOBS_SELECTABLE

  useEffect(() => {
    const onChangeProjectStatus = (userUid, name, status) => {
      setFilterStatusApplied(status)
      setJobsBulk([])
    }

    const onTeamChange = () => setJobsBulk([])

    ProjectsStore.addListener(
      ManageConstants.FILTER_PROJECTS,
      onChangeProjectStatus,
    )

    UserStore.addListener(UserConstants.CHOOSE_TEAM, onTeamChange)

    return () => {
      ProjectsStore.removeListener(
        ManageConstants.FILTER_PROJECTS,
        onChangeProjectStatus,
      )

      UserStore.removeListener(UserConstants.CHOOSE_TEAM, onTeamChange)
    }
  }, [])

  const allJobs = useMemo(
    () => projects.reduce((acc, cur) => [...acc, ...cur.jobs], []),
    [projects],
  )

  const isSelectedAllJobsByProjects = useMemo(() => {
    const projectsInvolved = projects.filter((project) =>
      project.jobs.some((job) => jobsBulk.some((value) => value === job.id)),
    )

    return (
      projectsInvolved.length > 0 &&
      projectsInvolved.every((project) => {
        const filteredLength = project.jobs.filter((job) =>
          jobsBulk.some((value) => value === job.id),
        ).length

        return filteredLength === project.jobs.length
      })
    )
  }, [jobsBulk, projects])

  const projectsSelected = useMemo(() => {
    const jobsSelected = allJobs.filter(({id}) =>
      jobsBulk.some((value) => value === id),
    )

    return projects.filter((project) =>
      project.jobs.some((job) =>
        jobsSelected.some((jobSelected) => jobSelected.id === job.id),
      ),
    )
  }, [projects, allJobs, jobsBulk])

  const onCheckedJob = useCallback(
    (jobId) => {
      const currentJob = allJobs.find(({id}) => id === jobId)

      let jobsInvolved = []

      // A shift-click with no previous click has no range start: treat it as
      // a plain click
      if (!shiftKeyRef.current.isPressed || !shiftKeyRef.current.startJob) {
        jobsInvolved = [currentJob]
      } else {
        const startIndexJob = allJobs.findIndex(
          ({id}) => id === shiftKeyRef.current.startJob.id,
        )
        const indexCurrentJob = allJobs.findIndex(
          ({id}) => id === currentJob.id,
        )

        const start =
          startIndexJob < indexCurrentJob ? startIndexJob : indexCurrentJob
        const end =
          startIndexJob < indexCurrentJob ? indexCurrentJob : startIndexJob

        jobsInvolved = allJobs.filter(
          (item, index) => index >= start && index <= end,
        )
      }

      setJobsBulk((prevState) => {
        const isJobsInvolvedChecked = jobsInvolved.every(({id}) =>
          prevState.some((value) => value === id),
        )

        if (
          !isJobsInvolvedChecked &&
          prevState.length + jobsInvolved.length > MAX_JOBS_SELECTABLE
        ) {
          if (shiftKeyRef.current.isPressed) {
            const diff = MAX_JOBS_SELECTABLE - prevState.length
            jobsInvolved = jobsInvolved.filter((item, index) => index <= diff)
          } else {
            return prevState
          }
        }

        return jobsInvolved.reduce((acc, cur) => {
          if (shiftKeyRef.current.isPressed) {
            return isJobsInvolvedChecked
              ? acc.filter((value) => value !== cur.id)
              : !acc.some((value) => value === cur.id)
                ? [...acc, cur.id]
                : acc
          }
          return acc.some((value) => value === cur.id)
            ? acc.filter((value) => value !== cur.id)
            : [...acc, cur.id]
        }, prevState)
      })

      shiftKeyRef.current.startJob = currentJob
    },
    [allJobs],
  )

  const onCheckedProject = useCallback(
    (projectId) => {
      const currentProject = projects.find(({id}) => id === projectId)

      const currentProjectJobs = currentProject.jobs.reduce(
        (acc, cur) => (acc.some(({id}) => id === cur.id) ? acc : [...acc, cur]),
        [],
      )

      if (shiftKeyRef.current.isPressed && shiftKeyRef.current.startJob) {
        const lastJobIdProject =
          currentProjectJobs[currentProjectJobs.length - 1].id

        onCheckedJob(
          shiftKeyRef.current.startJob.id > lastJobIdProject
            ? lastJobIdProject
            : currentProjectJobs[0].id,
        )
      } else {
        setJobsBulk((prevState) => {
          const jobsBulkForCurrentProject = currentProjectJobs.filter(({id}) =>
            prevState.some((value) => value === id),
          )

          const isCheckedAllJobs =
            jobsBulkForCurrentProject.length === currentProjectJobs.length

          if (
            !isCheckedAllJobs &&
            prevState.length + currentProjectJobs.length > MAX_JOBS_SELECTABLE
          )
            return prevState

          return isCheckedAllJobs
            ? prevState.filter(
                (value) =>
                  !jobsBulkForCurrentProject.some(({id}) => id === value),
              )
            : [
                ...prevState.filter(
                  (value) =>
                    !jobsBulkForCurrentProject.some(({id}) => id === value),
                ),
                ...currentProjectJobs.map(({id}) => id),
              ]
        })
      }

      shiftKeyRef.current.startJob = currentProjectJobs[0]
    },
    [projects, onCheckedJob],
  )

  useEvent(document, 'keydown', ({key}) => {
    shiftKeyRef.current.isPressed = key === 'Shift'
  })
  useEvent(document, 'keyup', () => {
    shiftKeyRef.current.isPressed = false
  })

  const selectAll = () => {
    const all = projects.reduce(
      (acc, {jobs}) => [
        ...acc,
        ...(acc.length < MAX_JOBS_SELECTABLE ? jobs.map(({id}) => id) : []),
      ],
      [],
    )
    setJobsBulk(all)
  }

  const clearAll = () => setJobsBulk([])

  // Change password, move to team and assign to member share the same layout
  const openModal = (props) =>
    ModalsActions.showModalComponent(props.component, props, props.title, {
      width: '560px',
    })

  const onClickAction = ({id, label}) => {
    const modalComponent =
      id === JOBS_ACTIONS.CHANGE_PASSWORD.id
        ? BulkChangePassword
        : id == JOBS_ACTIONS.ASSIGN_TO_TEAM.id
          ? BulkMoveToTeam
          : BulkAssignToMember

    const jobsSelected = allJobs.filter(({id}) =>
      jobsBulk.some((value) => value === id),
    )

    switch (id) {
      case JOBS_ACTIONS.ARCHIVE.id:
      case JOBS_ACTIONS.UNARCHIVE.id:
      case JOBS_ACTIONS.RESUME.id:
      case JOBS_ACTIONS.CANCEL.id:
      case JOBS_ACTIONS.GENERATE_REVISE_2.id:
        if (jobsBulk.length >= 10) {
          const count = jobsBulk.length
          const {title, text, successText, cancelText} = {
            [JOBS_ACTIONS.ARCHIVE.id]: {
              title: `Archive ${count} jobs?`,
              text: `These ${count} jobs will be moved to the archive. You can unarchive them at any time.`,
              successText: 'Archive',
            },
            [JOBS_ACTIONS.UNARCHIVE.id]: {
              title: `Unarchive ${count} jobs?`,
              text: `These ${count} jobs will be moved back to the active jobs.`,
              successText: 'Unarchive',
            },
            [JOBS_ACTIONS.RESUME.id]: {
              title: `Resume ${count} jobs?`,
              text: `These ${count} jobs will be active again.`,
              successText: 'Resume',
            },
            [JOBS_ACTIONS.CANCEL.id]: {
              title: `Cancel ${count} jobs?`,
              text: `These ${count} jobs will be moved to the cancelled jobs. You can resume them at any time.`,
              successText: 'Cancel jobs',
              // "Cancel" next to "Cancel jobs" would read as the same action
              cancelText: 'Go back',
            },
            [JOBS_ACTIONS.GENERATE_REVISE_2.id]: {
              title: `Generate revise 2 links for ${count} jobs?`,
              text: `A second revision link will be created for each of these ${count} jobs.`,
              successText: 'Generate',
            },
          }[id]

          ModalsActions.showModalComponent(
            MODAL_KEY.WARNING,
            {
              text,
              successText,
              cancelText: cancelText ?? 'Cancel',
              closeOnSuccess: true,
              successCallback: () => submit({id}),
            },
            title,
          )
        } else {
          submit({id})
        }
        break
      // Deleting can't be undone: always ask, whatever the number of jobs
      case JOBS_ACTIONS.DELETE_PERMANENTLY.id: {
        const isSingleJob = jobsBulk.length === 1
        ModalsActions.showModalComponent(
          MODAL_KEY.DELETE,
          {
            text: isSingleJob
              ? "This job will be deleted permanently. You won't be able to recover it."
              : `These ${jobsBulk.length} jobs will be deleted permanently. You won't be able to recover them.`,
            successCallback: () => submit({id}),
          },
          isSingleJob
            ? 'Delete job permanently?'
            : `Delete ${jobsBulk.length} jobs permanently?`,
        )
        break
      }
      case JOBS_ACTIONS.CHANGE_PASSWORD.id:
      case JOBS_ACTIONS.ASSIGN_TO_TEAM.id:
      case JOBS_ACTIONS.ASSIGN_TO_MEMBER.id:
        openModal({
          title: label,
          component: modalComponent,
          jobs: jobsSelected,
          projects: projectsSelected,
          ...((JOBS_ACTIONS.ASSIGN_TO_TEAM ||
            JOBS_ACTIONS.ASSIGN_TO_MEMBER) && {teams}),
          successCallback: (props) => {
            submit({id, ...props})
            ModalsActions.onCloseModal()
          },
        })
        break
      default:
        submit({id})
    }
  }

  const submit = ({id, ...rest}) => {
    const jobs = allJobs.filter(({id}) =>
      jobsBulk.some((value) => value === id),
    )

    let promises

    switch (id) {
      case JOBS_ACTIONS.ARCHIVE.id:
      case JOBS_ACTIONS.UNARCHIVE.id:
      case JOBS_ACTIONS.CANCEL.id:
      case JOBS_ACTIONS.RESUME.id:
      case JOBS_ACTIONS.DELETE_PERMANENTLY.id:
        jobs.forEach((job) => {
          const project = projects.find((project) =>
            project.jobs.some((jobItem) => jobItem.id === job.id),
          )
          ManageActions.changeJobStatus(
            fromJS(project),
            fromJS(job),
            id === JOBS_ACTIONS.UNARCHIVE.id || id === JOBS_ACTIONS.RESUME.id
              ? JOBS_ACTIONS.ACTIVE.id
              : id,
          )
        })

        CatToolActions.addNotification({
          title: `Jobs ${id === JOBS_ACTIONS.ARCHIVE.id ? 'archived' : id === JOBS_ACTIONS.UNARCHIVE.id ? 'unarchived' : id === JOBS_ACTIONS.CANCEL.id ? 'canceled' : id === JOBS_ACTIONS.RESUME.id ? 'resumed' : 'deleted permanently'}`,
          text: `The selected jobs have been successfully ${id === JOBS_ACTIONS.ARCHIVE.id ? 'archived' : id === JOBS_ACTIONS.UNARCHIVE.id ? 'unarchived' : id === JOBS_ACTIONS.CANCEL.id ? 'canceled' : id === JOBS_ACTIONS.RESUME.id ? 'resumed' : 'deleted permanently'}.`,
          type: 'warning',
          position: 'bl',
          timer: 10000,
        })
        break
      case JOBS_ACTIONS.GENERATE_REVISE_2.id: {
        const requests = jobs
          .filter(
            (job) => !(job.revise_passwords && job.revise_passwords.length > 1),
          )
          .map((job) => {
            const {id: idProject, password: passwordProject} = projects.find(
              (project) =>
                project.jobs.some((jobItem) => jobItem.id === job.id),
            )
            return ManageActions.getSecondPassReview(
              idProject,
              passwordProject,
              job.id,
              job.password,
              {notify: false},
            )
          })

        // getSecondPassReview resolves without a password when the request fails
        Promise.all(requests).then((reviewPasswords) => {
          const failed = reviewPasswords.filter((password) => !password).length

          if (failed > 0) {
            CatToolActions.addNotification({
              title: 'Generate revise 2',
              text:
                requests.length === 1
                  ? 'The Revise 2 link could not be generated. Please try again.'
                  : `The Revise 2 link could not be generated for ${failed} of ${requests.length} jobs. Please try again.`,
              type: 'error',
              position: 'bl',
              timer: 10000,
            })
            return
          }

          CatToolActions.addNotification({
            title: 'Revise 2 links generated',
            text: 'The Revise 2 links for the selected jobs have been generated successfully.',
            type: 'warning',
            position: 'bl',
            timer: 10000,
          })
        })
        break
      }
      case JOBS_ACTIONS.CHANGE_PASSWORD.id: {
        // The password sent is the current one of the resource being changed: the server rotates
        // the password that was presented, so a revision step needs its own current password and a
        // job without that step has nothing to change.
        const requested = jobs.map((job) => ({
          job,
          currentPassword: rest.revision_number
            ? (job.revise_passwords ?? []).find(
                ({revision_number}) =>
                  Number(revision_number) === Number(rest.revision_number),
              )?.password
            : job.password,
        }))
        // A job we never asked about still holds its old password, so it has to be reported as
        // unchanged: a revocation that silently skips jobs is worse than one that fails loudly.
        const changeable = requested.filter(({currentPassword}) =>
          Boolean(currentPassword),
        )
        const projectNameOfJob = (job) =>
          projects.find((project) =>
            project.jobs.some((jobItem) => jobItem.id === job.id),
          )?.name ?? 'unknown project'

        promises = changeable.map(({job, currentPassword}) =>
          changeJobPassword(job, currentPassword),
        )

        Promise.allSettled(promises).then((result) => {
          const fulfilledPromises = result
            .filter(({status}) => status === 'fulfilled')
            .map(({value}) => value)

          fulfilledPromises.forEach((value) => {
            const job = allJobs.find(({id}) => id === parseInt(value.id))

            const project = projects.find((project) =>
              project.jobs.some((jobItem) => jobItem.id === job.id),
            )

            ManageActions.changeJobPassword(
              fromJS(project),
              fromJS(job),
              value.new_pwd,
              value.old_pwd,
              rest.revision_number,
            )
          })
          if (fulfilledPromises.length) {
            const notification = {
              title: rest.revision_number
                ? `${rest.revision_number === 1 ? 'Revise' : 'Revise 2'} passwords changed`
                : 'Translate passwords changed',
              text: rest.revision_number
                ? `The ${rest.revision_number === 1 ? 'Revise' : 'Revise 2'} passwords for the selected jobs have been changed successfully.`
                : 'The Translate passwords for the selected jobs have been changed successfully',
              type: 'warning',
              position: 'bl',
              timer: 10000,
            }
            CatToolActions.addNotification(notification)
          }
          // Named one by one: a bulk revocation that only says how many jobs failed leaves the user
          // guessing which link is still live, and the toast stays up until it is read away.
          const unchanged = [
            ...requested
              .filter(({currentPassword}) => !currentPassword)
              .map(({job}) => ({
                job,
                reason: rest.revision_number
                  ? `no Revise ${rest.revision_number} phase on this job`
                  : 'no Translate password on this job',
              })),
            ...result
              .map((outcome, index) => ({outcome, job: changeable[index].job}))
              .filter(({outcome}) => outcome.status === 'rejected')
              .map(({job, outcome}) => ({
                job,
                reason: describePasswordFailure(outcome.reason),
              })),
          ]

          if (unchanged.length) {
            CatToolActions.addNotification({
              title: 'Error change jobs password',
              text: (
                <>
                  <p>
                    {unchanged.length} of {requested.length} jobs kept the old
                    password:
                  </p>
                  <ul>
                    {unchanged.map(({job, reason}) => (
                      <li key={`${job.id}-${job.password}`}>
                        {projectNameOfJob(job)} — job {job.id} ({job.source}{' '}
                        {'>'} {job.target}): {reason}
                      </li>
                    ))}
                  </ul>
                </>
              ),
              type: 'error',
              position: 'bl',
              autoDismiss: false,
            })
          }
        })
        break
      }
      case JOBS_ACTIONS.ASSIGN_TO_TEAM.id:
        ManageActions.changeProjectsTeamBulk(rest.id_team, projectsSelected)
        break

      case JOBS_ACTIONS.ASSIGN_TO_MEMBER.id:
        ManageActions.changeProjectAssigneeBulk(
          rest.id_assignee,
          projectsSelected,
          teams,
        )
        break
    }

    clearAll()
  }

  const buttonProps = {
    mode: BUTTON_MODE.GHOST,
    size: BUTTON_SIZE.ICON_STANDARD,
    tooltipPosition: TOOLTIP_POSITION.RIGHT,
    className: 'bulk-actions-circle-button',
  }
  const buttonActionsProps = {disabled: !jobsBulk.length}

  const actions = (
    <>
      {ACTIONS_BY_FILTER[filterStatusApplied].map((action, index) => {
        const disabled =
          action.id === JOBS_ACTIONS.ASSIGN_TO_TEAM.id
            ? !jobsBulk.length || !isSelectedAllJobsByProjects
            : action.id === JOBS_ACTIONS.ASSIGN_TO_MEMBER.id
              ? !jobsBulk.length ||
                !isSelectedAllJobsByProjects ||
                projectsSelected.some(
                  (project) =>
                    teams.find(({id}) => id === project.id_team).type ===
                    'personal',
                ) ||
                !projectsSelected.every(
                  ({id_team}) => id_team === projectsSelected[0].id_team,
                )
              : false

        const tooltip =
          'Some projects are only partially selected. Select all jobs to enable this action.'

        const icon =
          action.id === JOBS_ACTIONS.ASSIGN_TO_TEAM.id ? (
            <SwitchHorizontal size={20} />
          ) : action.id === JOBS_ACTIONS.ASSIGN_TO_MEMBER.id ? (
            <AssignToMember size={20} />
          ) : action.id === JOBS_ACTIONS.ARCHIVE.id ? (
            <Archive size={20} />
          ) : action.id === JOBS_ACTIONS.UNARCHIVE.id ||
            action.id === JOBS_ACTIONS.RESUME.id ? (
            <FlipBackward size={20} />
          ) : action.id === JOBS_ACTIONS.CANCEL.id ||
            action.id === JOBS_ACTIONS.DELETE.id ||
            action.id === JOBS_ACTIONS.DELETE_PERMANENTLY.id ? (
            <Trash size={20} />
          ) : action.id === JOBS_ACTIONS.CHANGE_PASSWORD.id ? (
            <ChangePassword size={20} />
          ) : (
            action.id === JOBS_ACTIONS.GENERATE_REVISE_2.id && (
              <Revise size={20} />
            )
          )

        return (
          <div key={index}>
            <Button
              {...{
                ...buttonProps,
                ...buttonActionsProps,
                tooltip: action.label,
                ...(action.id === JOBS_ACTIONS.ASSIGN_TO_TEAM.id && {
                  disabled,
                  ...(disabled && {
                    tooltip: `${action.label} - ${tooltip}`,
                  }),
                }),
                ...(action.id === JOBS_ACTIONS.ASSIGN_TO_MEMBER.id && {
                  disabled: disabled || isSelectedTeamPersonal,
                  ...((disabled || isSelectedTeamPersonal) && {
                    tooltip: isSelectedTeamPersonal
                      ? 'Assign to member - Open a different team to enable this action.'
                      : `${action.label} - ${tooltip}`,
                  }),
                }),
                onClick: () => onClickAction(action),
              }}
            >
              {icon}
            </Button>
          </div>
        )
      })}
    </>
  )

  return (
    <ProjectsBulkActionsContext.Provider
      value={{jobsBulk, onCheckedProject, onCheckedJob}}
    >
      <div
        className={`project-bulk-actions-background ${!jobsBulk.length ? 'project-bulk-actions-background-hidden' : ''}`}
      >
        <div className="project-bulk-actions-container">
          <div className="project-bulk-actions-buttons">
            <span
              className={`jobs-selected ${isReachedLimitJobsSelected ? 'jobs-selected-reached-limit' : ''}`}
              aria-label={
                isReachedLimitJobsSelected
                  ? 'Maximum number of selected jobs reached'
                  : `${jobsBulk.length} ${jobsBulk.length > 1 ? 'jobs' : 'job'} selected`
              }
              data-tooltip-position="right"
            >
              <span>{jobsBulk.length}</span>
            </span>
            <Button
              {...buttonProps}
              tooltip="Select all visible jobs"
              onClick={selectAll}
              disabled={!projects.length}
            >
              <CheckDone size={20} />
            </Button>
            <Button
              {...buttonProps}
              tooltip="Clear selection"
              onClick={clearAll}
              disabled={!projects.length}
            >
              <IconCloseCircle size={20} />
            </Button>
            <span className="project-bulk-spacer"></span>
            {actions}
          </div>
        </div>
      </div>
      {children}
    </ProjectsBulkActionsContext.Provider>
  )
}

ProjectsBulkActions.propTypes = {
  projects: PropTypes.array.isRequired,
  teams: PropTypes.array.isRequired,
  isSelectedTeamPersonal: PropTypes.bool.isRequired,
  children: PropTypes.node,
}
