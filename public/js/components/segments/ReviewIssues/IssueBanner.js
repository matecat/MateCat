import React from 'react'
import PropTypes from 'prop-types'
import ModalsActions from '../../../actions/ModalsActions'
import ShortCutsModal from '../../modals/ShortCutsModal'
import {Shortcuts} from '../../../utils/shortcuts'
import {ISSUE_MESSAGE} from './hooks/useIssueMessage'
import styles from './ReviewIssuesPanel.module.scss'

const openShortcutsModal = (event) => {
  event.preventDefault()
  ModalsActions.showModalComponent(ShortCutsModal, null, 'Shortcuts')
}

export const IssueBanner = ({message}) => {
  if (message === ISSUE_MESSAGE.MANDATORY) {
    return (
      <div className={`${styles.banner} ${styles.bannerError}`} role="alert">
        <p>
          You must add an issue from the list below before approving this
          segment.
        </p>
        <p>
          <a href="#" onClick={openShortcutsModal}>
            {'Shortcut: ' +
              Shortcuts.cattol.events.navigateIssues.equivalent[
                Shortcuts.shortCutsKeyType
              ]}
          </a>
        </p>
        <p className={styles.bannerNote}>
          Note: the job owner and workspace members can disable this requirement
          from settings.
        </p>
      </div>
    )
  }

  if (message === ISSUE_MESSAGE.SELECTION) {
    return (
      <div className={`${styles.banner} ${styles.bannerWarning}`} role="status">
        <p>
          Select an issue from the list below to associate it to the selected
          text.
        </p>
      </div>
    )
  }

  return null
}

IssueBanner.propTypes = {
  message: PropTypes.oneOf([...Object.values(ISSUE_MESSAGE), null]),
}
