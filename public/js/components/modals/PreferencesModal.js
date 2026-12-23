import React, {useState, useEffect, useRef, useContext} from 'react'

import Switch from '../common/Switch'
import {getUserApiKey} from '../../api/getUserApiKey'
import {createUserApiKey} from '../../api/createUserApiKey'
import {connectedServicesGDrive} from '../../api/connectedServicesGDrive'
import {deleteUserApiKey} from '../../api/deleteUserApiKey'
import IconEdit from '../../../img/icons/IconEdit'
import {modifyUserInfo} from '../../api/modifyUserInfo/modifyUser'
import UserActions from '../../actions/UserActions'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../common/Button/Button'
import IconClose from '../../../img/icons/IconClose'
import Copy from '../../../img/icons/Copy'
import IconInfo from '../../../img/icons/IconInfo'
import UserStore from '../../stores/UserStore'
import {getUserData} from '../../api/getUserData'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import ModalsActions from '../../actions/ModalsActions'
import CommonUtils from '../../utils/commonUtils'
import {ThemeControl} from '../common/ThemeControl/ThemeControl'

const PreferencesModal = (props) => {
  const {userInfo, setUserInfo, logout} = useContext(ApplicationWrapperContext)

  const {user, metadata} = userInfo
  const serviceInfo = UserStore.getDefaultConnectedService()

  const [service, setService] = useState(serviceInfo)
  const [credentials, setCredentials] = useState(null)
  const [driveActive, setDriveActive] = useState(
    service && (!service.disabled_at || !service.expired_at),
  )
  const [credentialsCreated, setCredentialsCreated] = useState(false)
  const [credentialsCopied, setCredentialsCopied] = useState(false)
  const [confirmDelete, setConfirmDelete] = useState(false)
  const [modifyUser, setModifyUser] = useState(false)
  const [firstName, setFirstName] = useState(user.first_name)
  const [lastName, setLastName] = useState(user.last_name)

  const inputName = useRef()

  useEffect(() => {
    getUserApiKey()
      .then((response) => {
        setCredentials(response)
      })
      .catch(() => {
        setCredentials(null)
      })
  }, [])

  const openResetPassword = () => {
    ModalsActions.openResetPassword()
  }

  const checkboxChange = (selected) => {
    if (selected) {
      setDriveActive(true)

      const url = config.gdriveAuthURL
      const newWindow = window.open(url, 'name', 'height=600,width=900')

      if (window.focus) {
        newWindow.focus()
      }

      let interval = setInterval(() => {
        if (newWindow.closed) {
          getUserData().then((data) => {
            UserActions.updateUser(data)
            const updatedService = UserStore.getDefaultConnectedService()
            if (updatedService) {
              setService(updatedService)
              setDriveActive(true)
            } else {
              setDriveActive(false)
            }
          })
          clearInterval(interval)
        }
      }, 600)
    } else {
      setDriveActive(false)

      if (userInfo.connected_services.length) {
        disableGDrive().then((data) => {
          const connectedServices = UserStore.updateConnectedService(
            data.connected_service,
          )
          const defaultService = connectedServices.find((item) => {
            return item.is_default
          })
          setService(defaultService)
        })
      }
    }
  }

  const disableGDrive = () => {
    return connectedServicesGDrive(service.id)
  }

  const logoutFn = () => {
    logout()
  }

  const generateKey = () => {
    createUserApiKey().then((response) => {
      setCredentials(response)
      setCredentialsCreated(true)
    })
  }

  const confirmDeleteHandler = () => {
    setConfirmDelete(true)
  }

  const deleteKey = () => {
    deleteUserApiKey().then(() => {
      setCredentials(null)
      setCredentialsCreated(false)
      setConfirmDelete(false)
    })
  }

  const undoDelete = () => {
    setConfirmDelete(false)
  }

  const copyToClipboard = (e) => {
    e.stopPropagation()
    navigator.clipboard.writeText(
      `${credentials.api_key}-${credentials.api_secret}`,
    )
    setCredentialsCopied(true)
  }

  const modifyUserDetails = () => {
    modifyUserInfo(firstName, lastName).then(() => {
      console.log('saved')
    })
    setModifyUser(false)
    setUserInfo((prevState) => ({
      ...prevState,
      user: {...prevState.user, first_name: firstName, last_name: lastName},
    }))
  }

  const getApiKeyHtml = () => {
    return (
      <div className="profile-section" data-testid="preferences-modal">
        <h4 className="profile-label">API key</h4>
        {credentials ? (
          confirmDelete ? (
            <div className="profile-api-row">
              <div className="profile-api-confirm">
                <span>Are you sure you want to delete the token?</span>
                <span>This action cannot be undone.</span>
              </div>
              <div className="profile-api-buttons">
                <Button
                  mode={BUTTON_MODE.GHOST}
                  size={BUTTON_SIZE.STANDARD}
                  onClick={(e) => undoDelete(e)}
                  tabIndex="0"
                >
                  Cancel
                </Button>
                <Button
                  type={BUTTON_TYPE.CRITICAL}
                  size={BUTTON_SIZE.STANDARD}
                  onClick={() => deleteKey()}
                  tabIndex="0"
                >
                  Delete
                </Button>
              </div>
            </div>
          ) : credentialsCreated ? (
            <>
              <div className="profile-api-row">
                <div className="profile-api-fields">
                  <div className="profile-field">
                    <label htmlFor="profile-api-key">API key</label>
                    <input
                      id="profile-api-key"
                      type="text"
                      readOnly
                      value={credentials.api_key}
                      onFocus={(e) => e.target.select()}
                    />
                  </div>
                  <div className="profile-field">
                    <label htmlFor="profile-api-secret">API secret</label>
                    <input
                      id="profile-api-secret"
                      type="text"
                      readOnly
                      value={credentials.api_secret}
                      onFocus={(e) => e.target.select()}
                    />
                  </div>
                </div>
                <div className="profile-api-buttons">
                  <Button
                    mode={BUTTON_MODE.OUTLINE}
                    size={BUTTON_SIZE.STANDARD}
                    onClick={(e) => copyToClipboard(e)}
                    tabIndex="0"
                  >
                    <Copy />
                    {credentialsCopied ? 'Copied' : 'Copy'}
                  </Button>
                  <Button
                    type={BUTTON_TYPE.CRITICAL}
                    mode={BUTTON_MODE.OUTLINE}
                    size={BUTTON_SIZE.STANDARD}
                    onClick={() => confirmDeleteHandler()}
                    tabIndex="0"
                  >
                    Delete
                  </Button>
                </div>
              </div>
              <div className="profile-message">
                <IconInfo />
                <span>
                  This is the only time that the secret access key can be viewed
                  or copied. You cannot recover it later. However, you can
                  delete and create new access keys at any time.
                </span>
              </div>
            </>
          ) : (
            <>
              <div className="profile-api-row">
                <input
                  className="profile-api-value"
                  type="text"
                  readOnly={true}
                  tabIndex={-1}
                  value={credentials.api_key + '-' + credentials.api_secret}
                />
                {config.isAnInternalUser && (
                  <div className="profile-api-buttons">
                    <Button
                      type={BUTTON_TYPE.CRITICAL}
                      mode={BUTTON_MODE.OUTLINE}
                      size={BUTTON_SIZE.STANDARD}
                      onClick={() => confirmDeleteHandler()}
                      tabIndex="0"
                    >
                      Delete
                    </Button>
                  </div>
                )}
              </div>
              {!config.isAnInternalUser && (
                <p className="profile-text">
                  An API key associated to your account is already existing. If
                  you need a new one, please{' '}
                  <a
                    href="mailto:support@matecat.com"
                    className="email-link"
                    rel="noreferrer"
                    target="_blank"
                  >
                    contact us
                  </a>
                  .
                </p>
              )}
            </>
          )
        ) : (
          <div className="profile-api-row">
            {config.isAnInternalUser ? (
              <p className="profile-text">
                No API Key associated to your account
              </p>
            ) : (
              <p className="profile-text">
                There is no API key associated to your account. If you need one,
                please{' '}
                <a
                  href="mailto:support@matecat.com"
                  className="email-link"
                  rel="noreferrer"
                  target="_blank"
                >
                  contact us
                </a>
                .
              </p>
            )}
            {config.isAnInternalUser ? (
              <div className="profile-api-buttons">
                <Button
                  type={BUTTON_TYPE.PRIMARY}
                  size={BUTTON_SIZE.STANDARD}
                  onClick={() => generateKey()}
                  tabIndex="0"
                >
                  Generate
                </Button>
              </div>
            ) : null}
          </div>
        )}
      </div>
    )
  }

  let gdriveMessage = null
  if (props.showGDriveMessage) {
    gdriveMessage = (
      <div className="profile-message profile-message-gdrive">
        Connect your Google account to translate files in your Drive
      </div>
    )
  }

  let services_label = 'Allow Matecat to access your files on Google Drive'
  if (service && !service.disabled_at && !service.expired_at) {
    services_label = `Connected to Google Drive (${service.email})`
  }

  let avatar = (
    <span className="profile-avatar">{CommonUtils.getUserShortName(user)}</span>
  )
  if (metadata && metadata[`${metadata.oauth_provider}_picture`]) {
    avatar = (
      <span className="profile-avatar">
        <img src={metadata[`${metadata.oauth_provider}_picture`]} />
      </span>
    )
  }

  let googleDrive = null
  if (config.googleDriveEnabled) {
    googleDrive = (
      <div className="profile-section">
        <h4 className="profile-title">Google Drive</h4>
        <div className="profile-gdrive">
          <Switch
            name="onoffswitch"
            showText={false}
            onChange={(selected) => {
              checkboxChange(selected)
            }}
            active={driveActive}
          />
          <span>{services_label}</span>
        </div>
      </div>
    )
  }
  useEffect(() => {
    modifyUser && inputName.current.focus()
  }, [modifyUser])
  return (
    <div className="preferences-modal">
      <div className="profile-user">
        {avatar}
        <div className="profile-user-info">
          {modifyUser ? (
            <div className="profile-user-modify">
              <input
                ref={inputName}
                value={firstName}
                onKeyUp={(e) => e.key === 'Enter' && modifyUserDetails()}
                onChange={(e) => setFirstName(e.target.value)}
              />
              <input
                value={lastName}
                onKeyUp={(e) => e.key === 'Enter' && modifyUserDetails()}
                onChange={(e) => setLastName(e.target.value)}
              />
              <Button
                type={BUTTON_TYPE.PRIMARY}
                size={BUTTON_SIZE.STANDARD}
                onClick={modifyUserDetails}
                tabIndex={0}
                disabled={!firstName || !lastName}
              >
                Confirm
              </Button>
              <Button
                type={BUTTON_TYPE.ICON}
                mode={BUTTON_MODE.GHOST}
                size={BUTTON_SIZE.ICON_STANDARD}
                testId="cancel-edit-name"
                tabIndex="0"
                onClick={() => {
                  setFirstName(user.first_name)
                  setLastName(user.last_name)
                  setModifyUser(false)
                }}
              >
                <IconClose size={20} />
              </Button>
            </div>
          ) : (
            <div className="profile-user-name">
              <strong>
                {firstName} {lastName}
              </strong>
              <button
                type="button"
                className="profile-user-edit"
                data-testid="edit-user-name"
                onClick={() => {
                  setModifyUser(true)
                }}
              >
                <IconEdit size={20} />
                <span className="visually-hidden">Edit name</span>
              </button>
            </div>
          )}
          <span className="profile-user-email">{user.email}</span>
        </div>
        <div className="profile-user-links">
          {user.has_password && (
            <Button
              mode={BUTTON_MODE.GHOST}
              size={BUTTON_SIZE.SMALL}
              onClick={openResetPassword}
            >
              Reset password
            </Button>
          )}
          <Button
            id="logoutlink"
            mode={BUTTON_MODE.GHOST}
            size={BUTTON_SIZE.SMALL}
            onClick={logoutFn}
          >
            Log out
          </Button>
        </div>
      </div>
      {gdriveMessage}
      {getApiKeyHtml()}
      {googleDrive}
      <div className="profile-section">
        <h4 className="profile-title" id="user-theme-heading">
          Theme
        </h4>
        <ThemeControl
          name="theme"
          labelledBy="user-theme-heading"
          showHint
          className="user-theme"
          switchClassName="user-theme-control"
          hintClassName="user-theme-hint"
        />
      </div>
    </div>
  )
}

export default PreferencesModal
