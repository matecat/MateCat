import React, {
  useCallback,
  useContext,
  useEffect,
  useRef,
  useState,
} from 'react'
import PropTypes from 'prop-types'
import CommonUtils from '../../utils/commonUtils'
import TEXT_UTILS from '../../utils/textUtils'
import {
  EmailsBadge,
  SPECIALS_SEPARATORS,
} from '../common/EmailsBadge/EmailsBadge'
import IconSearch from '../../../img/icons/IconSearch'
import IconClose from '../../../img/icons/IconClose'
import IconEdit from '../../../img/icons/IconEdit'
import Checkmark from '../../../img/icons/Checkmark'
import ManageActions from '../../actions/ManageActions'
import {getApiErrorMessage} from '../../utils/getApiErrorMessage'
import ModalsActions from '../../actions/ModalsActions'
import {EMAIL_PATTERN} from '../../constants/Constants'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import UserConstants from '../../constants/UserConstants'
import UserStore from '../../stores/UserStore'
import {
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
  Button,
} from '../common/Button/Button'

export const ModifyTeam = ({team}) => {
  const {userInfo} = useContext(ApplicationWrapperContext)

  const [teamState, setTeamState] = useState(team)
  const [teamName, setTeamName] = useState(teamState.get('name'))
  const [isModifyingName, setIsModifyingName] = useState(false)
  const editNameButtonRef = useRef()
  const wasModifyingNameRef = useRef(false)
  const [nameError, setNameError] = useState(null)
  const [emailsCollection, setEmailsCollection] = useState([])
  const [searchMember, setSearchMember] = useState('')
  const [removeUserId, setRemoveUserId] = useState()
  const [resendInvitesCollection, setResendInvitesCollection] = useState([])
  const [inviteError, setInviteError] = useState(null)

  useEffect(() => {
    const updateTeam = (teamUpdated) => {
      if (teamState.get('id') == teamUpdated.get('id'))
        setTeamState(teamUpdated)
    }

    UserStore.addListener(UserConstants.UPDATE_TEAM, updateTeam)

    return () => UserStore.removeListener(UserConstants.UPDATE_TEAM, updateTeam)
  }, [teamState])

  const confirmRemoveMember = (userId) => {
    setRemoveUserId(userId)
  }

  const removeUser = (user) => {
    ManageActions.removeUserFromTeam(teamState, user)
    if (user.get('uid') === userInfo.user.uid) {
      ModalsActions.onCloseModal()
    }
    setRemoveUserId()
  }

  const getUserList = () => {
    const teamMembers = teamState.get('members')
    const filteredMembers = teamMembers.filter((member) => {
      const user = member.get('user')
      const fullName = `${user.get('first_name')} ${user.get('last_name')}`
      const regex = new RegExp(TEXT_UTILS.escapeRegExp(searchMember), 'i')
      if (!searchMember) return true
      else return regex.test(fullName) || regex.test(user.get('email'))
    })

    if (!filteredMembers.size)
      return <span className="no-result">No results</span>

    return (
      <ul className="team-members-list">
        {filteredMembers.map((member, index) => {
          const user = member.get('user')
          const userMetadata = member.get('user_metadata')

          const isRemovingMe =
            user.get('uid') == userInfo.user.uid &&
            removeUserId == user.get('uid')
          const messageRemovingMe =
            isRemovingMe &&
            (teamState.get('members').size > 1
              ? 'Are you sure you want to leave this team?'
              : 'By removing the last member the team will be deleted. All projects will be moved to your Personal area.')

          const messageRemovingUser =
            !isRemovingMe &&
            removeUserId === user.get('uid') &&
            'Are you sure you want to remove this user?'

          const shouldShowMessage = messageRemovingMe || messageRemovingUser

          return (
            <li className="team-form-member" key={index}>
              {shouldShowMessage ? (
                <span className="removing-user-message">
                  {shouldShowMessage}
                </span>
              ) : (
                <>
                  {userMetadata?.get('gplus_picture') ? (
                    <img
                      className="team-form-avatar"
                      src={userMetadata.get('gplus_picture')}
                    />
                  ) : (
                    <span className="team-form-avatar">
                      {CommonUtils.getUserShortName(user.toJS())}
                    </span>
                  )}
                  <div className="team-form-member-info">
                    {(user.get('first_name') || user.get('last_name')) && (
                      <span>{`${user.get('first_name')} ${user.get('last_name')}`}</span>
                    )}
                    <span>{user.get('email')}</span>
                  </div>
                </>
              )}

              {removeUserId === user.get('uid') ? (
                <div className="team-member-actions">
                  <Button
                    type={BUTTON_TYPE.DEFAULT}
                    mode={BUTTON_MODE.GHOST}
                    size={BUTTON_SIZE.SMALL}
                    onClick={() => setRemoveUserId()}
                  >
                    Cancel
                  </Button>
                  <Button
                    type={BUTTON_TYPE.PRIMARY}
                    size={BUTTON_SIZE.SMALL}
                    onClick={() => removeUser(user)}
                  >
                    Confirm
                  </Button>
                </div>
              ) : (
                <Button
                  type={BUTTON_TYPE.DEFAULT}
                  mode={BUTTON_MODE.OUTLINE}
                  size={BUTTON_SIZE.SMALL}
                  onClick={() => confirmRemoveMember(user.get('uid'))}
                >
                  Remove
                </Button>
              )}
            </li>
          )
        })}
      </ul>
    )
  }

  const getPendingInvitations = () => {
    if (
      !teamState.get('pending_invitations') ||
      !teamState.get('pending_invitations').size > 0
    )
      return

    return (
      <ul className="team-members-list">
        {teamState.get('pending_invitations').map((email, index) => {
          const isAlreadyResendInvite = resendInvitesCollection.some(
            (resendEmail) => resendEmail === email,
          )

          return (
            <li className="team-form-member" key={index}>
              <span className="team-form-avatar">
                {email.substring(0, 1).toUpperCase()}
              </span>
              <div className="team-form-member-info">
                <span>{email}</span>
              </div>
              <div className="team-member-actions">
                {isAlreadyResendInvite ? (
                  <span className="team-member-status">Invite sent</span>
                ) : (
                  <>
                    <span className="team-member-status">Pending user</span>
                    <Button
                      type={BUTTON_TYPE.DEFAULT}
                      mode={BUTTON_MODE.OUTLINE}
                      size={BUTTON_SIZE.SMALL}
                      onClick={() => resendInvite(email)}
                    >
                      Resend invite
                    </Button>
                  </>
                )}
              </div>
            </li>
          )
        })}
      </ul>
    )
  }

  const saveTeamName = () => {
    if (teamName && teamName !== teamState.get('name')) {
      setNameError(null)
      // The server refuses names that read as a link, because the name is quoted back in the
      // invitation email. Keep the editor open on a rejection so the reason is visible next to
      // the value that caused it and can be corrected in place.
      ManageActions.changeTeamName(teamState.toJS(), teamName)
        .then(() => setIsModifyingName(false))
        .catch((rejection) => setNameError(getApiErrorMessage(rejection)))
      return
    }
    setIsModifyingName(false)
  }

  // Closing the editor unmounts the focused control: give focus back to the pencil, unless the
  // user has already moved it somewhere else
  useEffect(() => {
    if (
      wasModifyingNameRef.current &&
      !isModifyingName &&
      (!document.activeElement || document.activeElement === document.body)
    ) {
      editNameButtonRef.current?.focus()
    }
    wasModifyingNameRef.current = isModifyingName
  }, [isModifyingName])

  const cancelTeamName = () => {
    setIsModifyingName(false)
    setNameError(null)
    setTeamName(teamState.get('name'))
  }

  const onChangeSearchMember = (event) => {
    setSearchMember(event.target.value)
  }

  const onChangeAddMembers = useCallback((emails) => {
    setInviteError(null)
    setEmailsCollection(emails)
  }, [])

  // The server refuses the whole request when one address is not a plain email address. Keep
  // the addresses on a rejection so the reason shows next to them and the wrong one can be
  // removed, instead of the field emptying as if the invitations had gone out.
  const inviteMembers = () => {
    setInviteError(null)
    ManageActions.addUserToTeam(teamState, emailsCollection)
      .then(() => setEmailsCollection([]))
      .catch((rejection) => setInviteError(getApiErrorMessage(rejection)))
  }

  const resendInvite = (email) => {
    setInviteError(null)
    setResendInvitesCollection((prevState) => [...prevState, email])
    ManageActions.addUserToTeam(teamState, email).catch((rejection) => {
      setResendInvitesCollection((prevState) =>
        prevState.filter((resendEmail) => resendEmail !== email),
      )
      setInviteError(getApiErrorMessage(rejection))
    })
  }

  const userlist = getUserList()
  const pendingUsers = getPendingInvitations()

  const isValidEmails =
    emailsCollection.length &&
    emailsCollection.every((email) => EMAIL_PATTERN.test(email))

  // Enter on a button runs that button (Done or Clear search must not send the invitations)
  // Closing the modal drops invitations that Enter queued but did not send yet
  const enterTimeoutRef = useRef()
  useEffect(() => () => clearTimeout(enterTimeoutRef.current), [])

  const handleEnterKey = ({key, target}) => {
    if (key === 'Enter' && isValidEmails && !target.closest?.('button')) {
      clearTimeout(enterTimeoutRef.current)
      enterTimeoutRef.current = setTimeout(() => inviteMembers(), 100)
    }
  }

  const handleNameKeyDown = (e) => {
    if (e.key === 'Enter') {
      e.stopPropagation()
      saveTeamName()
    } else if (e.key === 'Escape') {
      // Escape drops the unsaved name instead of closing the modal
      e.stopPropagation()
      cancelTeamName()
    }
  }

  return (
    <div
      className="message-modal team-modal-manage"
      tabIndex={1}
      onKeyDown={handleEnterKey}
    >
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <div className="team-form-field">
              <label htmlFor="team-name">Team name</label>
              {/* Distinct keys: otherwise React turns the blue Confirm button into the pencil
                  and its background transition shows the blue fading out */}
              {isModifyingName ? (
                <div key="edit" className="team-name-edit">
                  <input
                    id="team-name"
                    className="team-form-input"
                    type="text"
                    value={teamName}
                    onChange={(e) => {
                      setNameError(null)
                      setTeamName(e.currentTarget.value)
                    }}
                    autoFocus
                    onKeyDown={handleNameKeyDown}
                  />
                  <Button
                    type={BUTTON_TYPE.PRIMARY}
                    size={BUTTON_SIZE.STANDARD}
                    tabIndex={0}
                    onClick={saveTeamName}
                  >
                    <Checkmark size={18} />
                    Confirm
                  </Button>
                  <Button
                    type={BUTTON_TYPE.WARNING}
                    size={BUTTON_SIZE.ICON_STANDARD}
                    tabIndex={0}
                    onClick={cancelTeamName}
                  >
                    <IconClose size={18} />
                    <span className="visually-hidden">Cancel name change</span>
                  </Button>
                </div>
              ) : (
                <div key="view" className="team-name-view">
                  <span className="team-name-value">{teamName}</span>
                  <Button
                    ref={editNameButtonRef}
                    className="team-name-edit-button"
                    mode={BUTTON_MODE.GHOST}
                    size={BUTTON_SIZE.ICON_XSMALL}
                    tabIndex={0}
                    onClick={() => setIsModifyingName(true)}
                  >
                    <IconEdit size={18} />
                    <span className="visually-hidden">Edit team name</span>
                  </Button>
                </div>
              )}
              {nameError && (
                <p className="team-name-error" role="alert">
                  {nameError}
                </p>
              )}
            </div>
            {teamState.get('type') !== 'personal' && (
              <div className="team-form-field">
                <label>Add members</label>
                <div className="team-form-members">
                  <EmailsBadge
                    name="team"
                    value={emailsCollection}
                    separators={[',', ' ', SPECIALS_SEPARATORS.EnterKey]}
                    onChange={onChangeAddMembers}
                    placeholder="Enter emails separated by commas"
                  />
                </div>
                {inviteError && (
                  <p className="team-name-error" role="alert">
                    {inviteError}
                  </p>
                )}
                <div className="team-invite">
                  <Button
                    type={BUTTON_TYPE.DEFAULT}
                    mode={BUTTON_MODE.OUTLINE}
                    size={BUTTON_SIZE.STANDARD}
                    onClick={inviteMembers}
                    disabled={!isValidEmails}
                  >
                    Invite members
                  </Button>
                </div>
              </div>
            )}
            <div className="team-members">
              <h4 className="team-members-title">
                Members ({teamState.get('members').size})
              </h4>
              <div className="team-search">
                <IconSearch />
                <input
                  type="text"
                  name="search_member"
                  placeholder="Search members"
                  value={searchMember}
                  onChange={onChangeSearchMember}
                />
                {searchMember && (
                  <Button
                    className="team-search-reset"
                    tabIndex={0}
                    mode={BUTTON_MODE.GHOST}
                    size={BUTTON_SIZE.ICON_XSMALL}
                    onClick={() => setSearchMember('')}
                  >
                    <IconClose size={16} />
                    <span className="visually-hidden">Clear member search</span>
                  </Button>
                )}
              </div>
              <div className="team-members-scroll">
                {pendingUsers}
                {userlist}
              </div>
            </div>
          </div>
          <div className="modal-grid__footer">
            <Button
              type={BUTTON_TYPE.PRIMARY}
              size={BUTTON_SIZE.STANDARD}
              tabIndex={0}
              onClick={() => ModalsActions.onCloseModal()}
            >
              Done
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

ModifyTeam.propTypes = {
  team: PropTypes.object.isRequired,
}
