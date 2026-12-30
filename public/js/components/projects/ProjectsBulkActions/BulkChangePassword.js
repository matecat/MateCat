import React, {useState} from 'react'
import PropTypes from 'prop-types'
import {Select} from '../../common/Select'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../common/Button/Button'
import ModalsActions from '../../../actions/ModalsActions'

export const BulkChangePassword = ({jobs, successCallback}) => {
  const [typeSelected, setTypeSelected] = useState()

  const jobsWithRevisePassword = jobs.filter(
    ({revise_passwords}) => revise_passwords && revise_passwords.length > 1,
  )

  const options = [
    {id: '0', name: 'Translate'},
    {id: '1', name: 'Revise'},
    ...(jobsWithRevisePassword.length ? [{id: '2', name: 'Revise 2'}] : []),
  ]

  const onSelect = (option) => setTypeSelected(option)

  return (
    <div className="message-modal bulk-select-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Generate a new password for the selected jobs. Links shared with
              the old password will stop working.
            </p>
            <Select
              name="teams"
              label="Change password for"
              placeholder="Select"
              isPortalDropdown={true}
              options={options}
              activeOption={typeSelected}
              checkSpaceToReverse={false}
              onSelect={onSelect}
            />
          </div>
          <div className="modal-grid__footer">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.GHOST}
              size={BUTTON_SIZE.STANDARD}
              onClick={() => ModalsActions.onCloseModal()}
            >
              Cancel
            </Button>
            <Button
              type={BUTTON_TYPE.PRIMARY}
              size={BUTTON_SIZE.STANDARD}
              disabled={typeof typeSelected === 'undefined'}
              onClick={() =>
                successCallback({
                  revision_number:
                    typeSelected?.id !== '0'
                      ? parseInt(typeSelected?.id)
                      : null,
                })
              }
            >
              Continue
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

BulkChangePassword.propTypes = {
  jobs: PropTypes.array.isRequired,
  successCallback: PropTypes.func.isRequired,
}
