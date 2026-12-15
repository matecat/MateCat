import React from 'react'
import {mergeJobChunks} from '../api/mergeJobChunks'
import {getApiErrorMessage} from '../utils/getApiErrorMessage'
import AppDispatcher from '../stores/AppDispatcher'
import ModalsConstants from '../constants/ModalsConstants'
import {MODAL_KEY} from '../constants/ModalKeys'
import {ONBOARDING_STEP} from '../constants/OnBoardingConstants'

let ModalsActions = {
  showModalComponent: (
    component,
    props,
    title,
    style,
    onCloseCallback,
    showHeader = true,
    styleBody,
    isCloseButtonDisabled,
  ) => {
    AppDispatcher.dispatch({
      actionType: ModalsConstants.SHOW_MODAL,
      component,
      props,
      title,
      style,
      onCloseCallback,
      showHeader,
      styleBody,
      isCloseButtonDisabled,
    })
  },
  openLoginModal: function () {
    ModalsActions.showModalComponent(
      MODAL_KEY.ONBOARDING,
      {isCloseButtonEnabled: true},
      null,
      {maxWidth: 'unset', width: 'auto'},
      null,
      false,
      {borderRadius: 'unset', backgroundColor: 'unset'},
    )
  },
  openRegisterModal: () => {
    ModalsActions.showModalComponent(
      MODAL_KEY.ONBOARDING,
      {
        step: ONBOARDING_STEP.REGISTER,
        isCloseButtonEnabled: true,
      },
      null,
      {maxWidth: 'unset', width: 'auto'},
      null,
      false,
      {borderRadius: 'unset', backgroundColor: 'unset'},
    )
  },
  openPreferencesModal: ({showGDriveMessage = false} = {}) => {
    const style = {
      width: '560px',
      maxWidth: '560px',
    }
    ModalsActions.showModalComponent(
      MODAL_KEY.PREFERENCES,
      {showGDriveMessage},
      'Profile',
      style,
    )
  },
  openSuccessModal: (props) => {
    ModalsActions.showModalComponent(
      MODAL_KEY.SUCCESS,
      props,
      props.title,
      {width: '560px'},
      null,
      false,
    )
  },
  openResetPassword: ({setNewPassword = false} = {}) => {
    ModalsActions.showModalComponent(
      MODAL_KEY.ONBOARDING,
      {
        step: setNewPassword
          ? ONBOARDING_STEP.SET_NEW_PASSWORD
          : ONBOARDING_STEP.PASSWORD_RESET,
        isCloseButtonEnabled: true,
      },
      null,
      {maxWidth: 'unset', width: 'auto'},
      null,
      false,
      {borderRadius: 'unset', backgroundColor: 'unset'},
    )
  },
  onCloseModal: function () {
    AppDispatcher.dispatch({
      actionType: ModalsConstants.CLOSE_MODAL,
    })
  },
  openCreateTeamModal: function () {
    this.showModalComponent(MODAL_KEY.CREATE_TEAM, {}, 'Create new team', {
      width: '560px',
    })
  },
  openModifyTeamModal: function (team, hideChangeName) {
    const props = {
      team: team,
      hideChangeName: hideChangeName,
    }
    this.showModalComponent(MODAL_KEY.MODIFY_TEAM, props, 'Manage team', {
      width: '560px',
    })
  },

  openSplitJobModal: function (job, project, callback) {
    const props = {
      job: job,
      project: project,
      callback: callback,
    }
    const style = {width: '90%', maxWidth: '560px'}
    this.showModalComponent(MODAL_KEY.SPLIT_JOB, props, 'Split job', style)
  },
  openMergeModal: function (project, job, successCallback) {
    const props = {
      text:
        'This will cause the merging of all chunks in only one job. ' +
        'This operation cannot be canceled.',
      successText: 'Continue',
      successCallback: () => {
        // Two-argument then: an error thrown by successCallback must not be reported as a failed merge.
        mergeJobChunks(project, job).then(
          () => {
            if (successCallback) {
              successCallback.call()
            }
          },
          // The confirm modal is already closed, so the failure opens an alert, for example a 409 when
          // another request is changing this job. An alert, not a notification: the analyze page has no
          // notification box. The text is a node, so the server message is not rendered as HTML.
          // Closing the alert runs the caller's refresh, so the user sees what another request changed.
          (rejection) => {
            this.showModalComponent(
              MODAL_KEY.ALERT,
              {
                text: <span>{getApiErrorMessage(rejection)}</span>,
                onCloseCallback: successCallback,
              },
              'Merge failed',
            )
          },
        )
        this.onCloseModal()
      },
      cancelText: 'Cancel',
      cancelCallback: () => {
        this.onCloseModal()
      },
    }
    this.showModalComponent(
      MODAL_KEY.CONFIRM_MESSAGE,
      props,
      'Confirmation required',
    )
  },

  showDownloadWarningsModal: function (
    successCallback,
    successCallbackWithoutErrors,
    cancelCallback,
  ) {
    ModalsActions.showModalComponent(
      MODAL_KEY.DOWNLOAD_ALERT,
      {successCallback, successCallbackWithoutErrors, cancelCallback},
      'Unresolved Major Issues',
    )
  },
}

export default ModalsActions
