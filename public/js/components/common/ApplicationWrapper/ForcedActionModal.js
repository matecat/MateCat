import {Button, BUTTON_TYPE} from '../Button/Button'
import React from 'react'
import AlertIcon from '../../../../img/icons/AlertIcon'
export const FORCE_ACTIONS = {
  DISCONNECT: 'disconnect',
  RELOAD: 'reload',
}
export const ForcedActionModal = ({action = FORCE_ACTIONS.RELOAD}) => {
  const reload = () => window.location.reload()
  const isDisconnect = action === FORCE_ACTIONS.DISCONNECT

  if (!isDisconnect && action !== FORCE_ACTIONS.RELOAD) return null

  return (
    <div className="user-disconnect-box">
      <div className="user-disconnect-box_content">
        <div className="user-disconnect-box_header">
          <div className="user-disconnect-box_title">
            <span className="user-disconnect-box_icon">
              <AlertIcon size={24} />
            </span>
            <h2>{isDisconnect ? 'Please sign in again' : 'Update required'}</h2>
          </div>
          {isDisconnect ? (
            <p>Your session has expired. Sign in again to keep working.</p>
          ) : (
            <>
              <p>
                An important update has been released to improve the app&apos;s
                performance and security. To continue using the app, please
                refresh the page.
              </p>
              <p>
                Click <strong>Refresh</strong> or press <strong>Ctrl+R</strong>{' '}
                (Windows) / <strong>Cmd+R</strong> (Mac) to apply the latest
                changes.
              </p>
              <p>Thank you for your cooperation!</p>
            </>
          )}
        </div>
        <div className="user-disconnect-box_footer">
          <Button type={BUTTON_TYPE.PRIMARY} onClick={reload}>
            {isDisconnect ? 'Sign in' : 'Refresh page'}
          </Button>
        </div>
      </div>
    </div>
  )
}
