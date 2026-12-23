import React, {
  useCallback,
  useContext,
  useEffect,
  useRef,
  useState,
} from 'react'
import {
  EmailsBadge,
  SPECIALS_SEPARATORS,
} from '../common/EmailsBadge/EmailsBadge'
import CommonUtils from '../../utils/commonUtils'
import {EMAIL_PATTERN} from '../../constants/Constants'
import ManageActions from '../../actions/ManageActions'
import ModalsActions from '../../actions/ModalsActions'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../common/Button/Button'
import {getApiErrorMessage} from '../../utils/getApiErrorMessage'

export const CreateTeam = () => {
  const {userInfo} = useContext(ApplicationWrapperContext)

  const [teamName, setTeamName] = useState('')
  const [emailsCollection, setEmailsCollection] = useState([])
  const [nameError, setNameError] = useState(null)

  const onChangeAddMembers = useCallback(
    (emails) => setEmailsCollection(emails),
    [],
  )

  const sendCreate = () => {
    setNameError(null)
    // The modal used to close before the request settled, so a name the server refuses — it
    // rejects names that read as a link — looked like a successful creation. Close only on
    // success, and keep the reason next to the field otherwise.
    ManageActions.createTeam(teamName, emailsCollection)
      .then(() => ModalsActions.onCloseModal())
      .catch((rejection) => setNameError(getApiErrorMessage(rejection)))
  }

  const {user, metadata} = userInfo

  const isDisabledCreation =
    !teamName ||
    !emailsCollection.length ||
    emailsCollection.some((email) => !EMAIL_PATTERN.test(email))

  // Enter on a button runs that button (Cancel must not create the team)
  // Closing the modal drops a creation that Enter queued but did not start yet
  const enterTimeoutRef = useRef()
  useEffect(() => () => clearTimeout(enterTimeoutRef.current), [])

  const handleEnterKey = ({key, target}) => {
    if (key === 'Enter' && !isDisabledCreation && !target.closest?.('button')) {
      clearTimeout(enterTimeoutRef.current)
      enterTimeoutRef.current = setTimeout(() => sendCreate(), 100)
    }
  }

  return (
    <div
      className="message-modal team-modal-create"
      tabIndex={1}
      onKeyDown={handleEnterKey}
    >
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Create a team and invite your colleagues to share and manage
              projects.
            </p>
            <div className="team-form-field">
              <label htmlFor="team-name">Team name</label>
              <input
                id="team-name"
                className="team-form-input"
                placeholder="Enter a team name"
                type="text"
                value={teamName}
                onChange={(e) => {
                  setNameError(null)
                  setTeamName(e.currentTarget.value)
                }}
              />
              {nameError && (
                <p className="team-name-error" role="alert">
                  {nameError}
                </p>
              )}
            </div>
            <div className="team-form-field team-form-members">
              <label>Add members</label>
              <EmailsBadge
                name="team"
                value={emailsCollection}
                separators={[',', ' ', SPECIALS_SEPARATORS.EnterKey]}
                onChange={onChangeAddMembers}
                placeholder="Enter one or more emails, separated by commas"
              />
            </div>
            <div className="team-form-member">
              {metadata?.gplus_picture ? (
                <img
                  className="team-form-avatar"
                  src={metadata.gplus_picture}
                />
              ) : (
                <span className="team-form-avatar">
                  {CommonUtils.getUserShortName(user)}
                </span>
              )}
              <div className="team-form-member-info">
                {(user.first_name || user.last_name) && (
                  <span>{`${user.first_name} ${user.last_name}`}</span>
                )}
                <span>{user.email}</span>
              </div>
            </div>
          </div>
          <div className="modal-grid__footer">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.GHOST}
              size={BUTTON_SIZE.STANDARD}
              tabIndex={0}
              onClick={() => ModalsActions.onCloseModal()}
            >
              Cancel
            </Button>
            <Button
              type={BUTTON_TYPE.PRIMARY}
              size={BUTTON_SIZE.STANDARD}
              disabled={isDisabledCreation}
              onClick={sendCreate}
            >
              Create team
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}
