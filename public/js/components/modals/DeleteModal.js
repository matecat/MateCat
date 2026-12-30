import React from 'react'
import PropTypes from 'prop-types'
import AlertModal from './AlertModal'
import {BUTTON_TYPE} from '../common/Button/Button'
import Trash from '../../../img/icons/Trash'

// Confirms a deletion: AlertModal with a trash icon, Cancel and a red Delete button.
// It closes after the deletion by default.
const DeleteModal = ({
  successText = 'Delete',
  cancelText = 'Cancel',
  closeOnSuccess = true,
  ...props
}) => (
  <AlertModal
    {...props}
    successText={successText}
    cancelText={cancelText}
    closeOnSuccess={closeOnSuccess}
    successType={BUTTON_TYPE.CRITICAL}
  />
)

DeleteModal.propTypes = {
  text: PropTypes.node,
  successCallback: PropTypes.func,
  closeOnSuccess: PropTypes.bool,
  onClose: PropTypes.func,
  successText: PropTypes.string,
  cancelText: PropTypes.string,
  cancelCallback: PropTypes.func,
}

// Shown by ModalContainer next to the title
DeleteModal.headerIcon = (
  <span
    className="matecat-modal-icon matecat-modal-icon-critical"
    data-testid="modal-header-icon"
  >
    <Trash size={24} />
  </span>
)

export default DeleteModal
