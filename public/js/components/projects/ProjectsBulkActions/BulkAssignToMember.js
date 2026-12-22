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
import CommonUtils from '../../../utils/commonUtils'
import {SELECT_HEIGHT} from '../../../constants/Constants'

const getImgUser = (userData) => {
  const {user_metadata: metadata, user} = userData

  return metadata ? (
    <img className="ui-user-dropdown-image" src={metadata.gplus_picture} />
  ) : (
    <a className="user-initials">{CommonUtils.getUserShortName(user)}</a>
  )
}

export const BulkAssignToMember = ({teams, projects, successCallback}) => {
  const {id_team, id_assignee} = projects[0]
  const projectTeam = teams.find((team) => team.id === id_team)
  const memberActuallySelected = projectTeam.members.find(
    ({user}) => user.uid === id_assignee,
  )

  const [memberSelected, setMemberSelected] = useState({
    id: memberActuallySelected.id.toString(),
    name: (
      <span className="option-assign-member">
        {getImgUser(memberActuallySelected)}{' '}
        {`${memberActuallySelected.user.first_name} ${memberActuallySelected.user.last_name}`}
      </span>
    ),
  })

  const options = projectTeam.members.map((member) => ({
    id: member.id.toString(),
    name: (
      <span className="option-assign-member">
        {getImgUser(member)}{' '}
        {`${member.user.first_name} ${member.user.last_name}`}
      </span>
    ),
  }))

  const onSelect = (option) => setMemberSelected(option)

  return (
    <div className="message-modal bulk-select-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Choose who will work on the selected jobs.
            </p>
            <Select
              name="assignee"
              label="Member"
              placeholder="Select a member"
              isPortalDropdown={true}
              options={options}
              activeOption={memberSelected}
              checkSpaceToReverse={false}
              onSelect={onSelect}
              maxHeightDroplist={SELECT_HEIGHT}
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
              disabled={typeof memberSelected === 'undefined'}
              onClick={() =>
                successCallback({id_assignee: parseInt(memberSelected?.id)})
              }
            >
              Assign
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

BulkAssignToMember.propTypes = {
  teams: PropTypes.array.isRequired,
  projects: PropTypes.array.isRequired,
  successCallback: PropTypes.func.isRequired,
}
