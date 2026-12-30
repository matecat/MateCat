import React from 'react'
import PropTypes from 'prop-types'
import ConfirmMessageModal from './ConfirmMessageModal'
import AlertIcon from '../../../img/icons/AlertIcon'

// Warning version of ConfirmDeleteResourceProjectTemplates: asks before saving
// settings identical to the ones of existing templates
export const ConfirmIdenticalSettingsProjectTemplates = ({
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
            : 'Do you want to save it anyway?'}
        </div>
      </div>
    ),
    successText: 'Save anyway',
    cancelText: 'Cancel',
    successCallback,
    closeOnSuccess: true,
  }

  return <ConfirmMessageModal {...props} />
}

ConfirmIdenticalSettingsProjectTemplates.propTypes = {
  projectTemplatesInvolved: PropTypes.array.isRequired,
  content: PropTypes.string.isRequired,
  successCallback: PropTypes.func.isRequired,
  footerContent: PropTypes.node,
}

// Shown by ModalContainer next to the title
ConfirmIdenticalSettingsProjectTemplates.headerIcon = (
  <span
    className="matecat-modal-icon matecat-modal-icon-warning"
    data-testid="modal-header-icon"
  >
    <AlertIcon size={24} />
  </span>
)
