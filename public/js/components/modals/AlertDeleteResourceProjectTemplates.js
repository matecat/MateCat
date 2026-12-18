import React from 'react'
import PropTypes from 'prop-types'
import WarningModal from './WarningModal'

export const AlertDeleteResourceProjectTemplates = ({
  projectTemplatesInvolved,
  content,
  ...rest
}) => {
  const props = {
    ...rest,
    text: (
      <div className="confirm-delete-resource-project-templates">
        {content}
        {projectTemplatesInvolved.length > 0 && (
          <ul>
            {projectTemplatesInvolved.map(({name}, index) => (
              <li key={index}>{name}</li>
            ))}
          </ul>
        )}
        All deleted glossaries have been removed from the template(s)
      </div>
    ),
  }

  return <WarningModal {...props} />
}

AlertDeleteResourceProjectTemplates.propTypes = {
  projectTemplatesInvolved: PropTypes.array.isRequired,
  content: PropTypes.string.isRequired,
}

// Wraps WarningModal, so it shows the same icon next to the title
AlertDeleteResourceProjectTemplates.headerIcon = WarningModal.headerIcon
