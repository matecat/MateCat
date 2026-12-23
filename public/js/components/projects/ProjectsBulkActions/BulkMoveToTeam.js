import React, {useEffect, useState} from 'react'
import PropTypes from 'prop-types'
import {Select} from '../../common/Select'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../common/Button/Button'
import ModalsActions from '../../../actions/ModalsActions'
import {SELECT_HEIGHT} from '../../../constants/Constants'

const BulkMoveToTeam = ({teams, projects, successCallback}) => {
  const [teamSelected, setTeamSelected] = useState()

  useEffect(() => {
    const teamId = projects[0].id_team
    if (projects.every((project) => project.id_team === teamId)) {
      const team = teams.find((team) => team.id === teamId)
      setTeamSelected({id: team.id.toString(), name: team.name})
    }
  }, [projects, teams])

  const options = teams.map((team) => ({
    id: team.id.toString(),
    name: team.name,
  }))

  const onSelect = (option) => setTeamSelected(option)

  return (
    <div className="message-modal bulk-select-modal">
      <div className="matecat-modal-middle">
        <div className="modal-grid">
          <div className="modal-grid__body">
            <p className="matecat-modal-supporting">
              Move the selected projects to another team.
            </p>
            <Select
              name="teams"
              label="Team"
              placeholder="Select team"
              isPortalDropdown={true}
              options={options}
              activeOption={teamSelected}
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
              disabled={typeof teamSelected === 'undefined'}
              onClick={() =>
                successCallback({id_team: parseInt(teamSelected?.id)})
              }
            >
              Move
            </Button>
          </div>
        </div>
      </div>
    </div>
  )
}

BulkMoveToTeam.propTypes = {
  teams: PropTypes.array.isRequired,
  projects: PropTypes.array.isRequired,
  successCallback: PropTypes.func.isRequired,
}

export default BulkMoveToTeam
