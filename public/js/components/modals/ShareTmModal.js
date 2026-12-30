import PropTypes from 'prop-types'
import React, {useCallback, useRef, useState} from 'react'
import {EMAIL_PATTERN} from '../../constants/Constants'
import {shareTmKey} from '../../api/shareTmKey'
import CatToolActions from '../../actions/CatToolActions'
import {Button, BUTTON_MODE, BUTTON_TYPE} from '../common/Button/Button'
import CopyButton from '../common/CopyButton/CopyButton'
import {
  EmailsBadge,
  SPECIALS_SEPARATORS,
} from '../common/EmailsBadge/EmailsBadge'

const ShareTmModal = ({description, tmKey, user, users, callback, onClose}) => {
  const [emails, setEmails] = useState([])
  const [errorApiCallMessage, setErrorApiCallMessage] = useState(null)

  const onChangeEmails = useCallback((emails) => {
    setEmails(emails)
    setErrorApiCallMessage(null)
  }, [])

  // An invalid email shows as a red pill: Share waits until every pill is valid
  const isShareDisabled =
    !emails.length || emails.some((email) => !EMAIL_PATTERN.test(email))

  // One request at a time: Enter held on Share clicks it at every repeat
  const sharingRef = useRef(false)

  const shareTmKeyByEmail = () => {
    if (sharingRef.current) return
    sharingRef.current = true
    shareTmKey({
      key: tmKey,
      description: description,
      emails: emails.join(','),
    })
      .then(() => {
        CatToolActions.addNotification({
          title: 'Resource shared',
          type: 'success',
          text: `The resource has been shared.`,
          position: 'br',
          timer: 5000,
        })
        callback.call()
        onClose()
      })
      .catch((errors) => {
        sharingRef.current = false
        if (errors && errors.length > 0) {
          setErrorApiCallMessage(errors[0].message)
        }
      })
  }

  // EmailsBadge keeps the Enter that turns the typed text into a pill; an Enter
  // that reaches the modal shares. Enter on a button runs that button.
  // Held down, Enter shares once
  const onKeyDown = ({key, repeat, target}) => {
    if (key !== 'Enter' || repeat || isShareDisabled) return
    if (target.closest?.('button')) return
    // In the emails field only the empty input shares: from the box around it,
    // the text typed and not yet a pill would be left out
    if (
      target.closest?.('.share-tm-emails') &&
      !(target.tagName === 'INPUT' && target.value === '')
    )
      return
    shareTmKeyByEmail()
  }

  const copyKey = () => navigator.clipboard.writeText(tmKey)

  const owners = [{...user, isCurrentUser: true}, ...users]

  return (
    <div className="message-modal share-tm-modal" onKeyDown={onKeyDown}>
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Share ownership of <b>{description}</b> with other Matecat users.
              This can&apos;t be undone.
            </p>
            <div className="share-tm-field">
              <label htmlFor="share-tm-key">Resource key</label>
              <div className="share-tm-key">
                <input
                  id="share-tm-key"
                  type="text"
                  readOnly
                  value={tmKey}
                  onFocus={(e) => e.target.select()}
                />
                <div className="share-tm-copy">
                  <CopyButton onCopy={copyKey} tabIndex={0} />
                </div>
              </div>
            </div>
            <div className="share-tm-field share-tm-emails">
              <label>Share with</label>
              <EmailsBadge
                name="share-tm-emails"
                value={emails}
                separators={[',', ' ', SPECIALS_SEPARATORS.EnterKey]}
                onChange={onChangeEmails}
                placeholder="Enter emails separated by commas"
                error={
                  errorApiCallMessage
                    ? {message: errorApiCallMessage}
                    : undefined
                }
              />
            </div>
            {/* Not in the layout: the owners were listed here before the restyle */}
            <div className="share-tm-field">
              <span className="share-tm-field-label">
                Who owns the resource
              </span>
              <ul className="share-tm-owners">
                {owners.map((owner) => (
                  <li key={owner.uid}>
                    <span className="share-tm-owner-name">
                      {owner.first_name} {owner.last_name}
                      {owner.isCurrentUser && ' (you)'}
                    </span>
                    <span className="share-tm-owner-email">{owner.email}</span>
                  </li>
                ))}
              </ul>
            </div>
          </div>
          <div className="modal-grid__footer">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.GHOST}
              tabIndex={0}
              onClick={onClose}
            >
              Cancel
            </Button>
            <Button
              type={BUTTON_TYPE.PRIMARY}
              disabled={isShareDisabled}
              tabIndex={0}
              onClick={() => shareTmKeyByEmail()}
            >
              Share
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}
ShareTmModal.propTypes = {
  description: PropTypes.string,
  tmKey: PropTypes.string,
  user: PropTypes.object,
  users: PropTypes.array,
  callback: PropTypes.func,
  onClose: PropTypes.func,
}

export default ShareTmModal
