import React from 'react'
import PropTypes from 'prop-types'
import {
  DROPDOWN_MENU_ALIGN,
  DropdownMenu,
} from '../../../common/DropdownMenu/DropdownMenu'
import {BUTTON_MODE, BUTTON_SIZE} from '../../../common/Button/Button'
import IconDown from '../../../../../img/icons/IconDown'
import {getSeverityShortLabel} from '../issueUtils'
import styles from './IssueForm.module.scss'

// Beyond this many severities the buttons no longer fit the row
const MAX_SEVERITY_BUTTONS = 7

export const CategoryRow = ({
  category,
  onSelectSeverity,
  highlightedSeverityIndex = null,
  disabled = false,
}) => {
  const severities = category.severities ?? []
  const isHighlighted = highlightedSeverityIndex !== null

  return (
    <div
      className={[styles.row, isHighlighted && styles.rowHighlighted]
        .filter(Boolean)
        .join(' ')}
      data-testid={`category-row-${category.id}`}
    >
      <span className={styles.rowLabel} title={category.label}>
        {category.label}
      </span>
      {severities.length > MAX_SEVERITY_BUTTONS ? (
        <DropdownMenu
          align={DROPDOWN_MENU_ALIGN.RIGHT}
          toggleButtonProps={{
            mode: BUTTON_MODE.OUTLINE,
            size: BUTTON_SIZE.ICON_XSMALL,
            disabled,
            children: <IconDown />,
            title: 'Select severity',
          }}
          items={severities.map((severity) => ({
            label: severity.label,
            onClick: () => onSelectSeverity(category, severity.label),
          }))}
        />
      ) : (
        <div className={styles.severities} role="group">
          {severities.map((severity, index) => (
            <button
              key={severity.label}
              type="button"
              className={[
                styles.severity,
                index === highlightedSeverityIndex && styles.severityActive,
              ]
                .filter(Boolean)
                .join(' ')}
              title={severity.label}
              disabled={disabled}
              onClick={() => onSelectSeverity(category, severity.label)}
            >
              {severities.length === 1
                ? severity.code || severity.label
                : getSeverityShortLabel(severity)}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

CategoryRow.propTypes = {
  category: PropTypes.shape({
    id: PropTypes.oneOfType([PropTypes.string, PropTypes.number]).isRequired,
    label: PropTypes.string.isRequired,
    severities: PropTypes.arrayOf(
      PropTypes.shape({
        label: PropTypes.string.isRequired,
        code: PropTypes.string,
      }),
    ),
  }).isRequired,
  onSelectSeverity: PropTypes.func.isRequired,
  highlightedSeverityIndex: PropTypes.number,
  disabled: PropTypes.bool,
}
