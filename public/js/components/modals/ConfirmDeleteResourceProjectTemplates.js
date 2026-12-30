import React from 'react'
import PropTypes from 'prop-types'
import ConfirmMessageModal from './ConfirmMessageModal'
import {BUTTON_TYPE} from '../common/Button/Button'
import Trash from '../../../img/icons/Trash'

export const ConfirmDeleteResourceProjectTemplates = ({
  projectTemplatesInvolved,
  content,
  successCallback,
  footerContent,
  ...rest
}) => {
  const props = {
    ...rest,
    text: (
      <div className="confirm-delete-resource-project-templates">
        <p className="matecat-modal-supporting">{content}</p>
        {projectTemplatesInvolved.length > 0 && (
          <ul>
            {projectTemplatesInvolved.map(({name}, index) => (
              <li key={index}>{name}</li>
            ))}
          </ul>
        )}
        <div className="confirm-delete-resource-project-templates-footer">
          {typeof footerContent !== 'undefined'
            ? footerContent
            : 'If you confirm, it will be removed from the template(s).'}
        </div>
      </div>
    ),
    successText: 'Delete',
    successType: BUTTON_TYPE.CRITICAL,
    cancelText: 'Cancel',
    successCallback,
    closeOnSuccess: true,
  }

  return <ConfirmMessageModal {...props} />
}

ConfirmDeleteResourceProjectTemplates.propTypes = {
  projectTemplatesInvolved: PropTypes.array.isRequired,
  content: PropTypes.string.isRequired,
  successCallback: PropTypes.func.isRequired,
  footerContent: PropTypes.node,
}

// Shown by ModalContainer next to the title
ConfirmDeleteResourceProjectTemplates.headerIcon = (
  <span
    className="matecat-modal-icon matecat-modal-icon-critical"
    data-testid="modal-header-icon"
  >
    <Trash size={24} />
  </span>
)
