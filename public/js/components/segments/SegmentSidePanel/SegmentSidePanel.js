import React from 'react'
import PropTypes from 'prop-types'
import {
  Button,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
} from '../../common/Button/Button'
import IconClose from '../../../../img/icons/IconClose'
import styles from './SegmentSidePanel.module.scss'

export const SIDE_PANEL_ACCENT = {
  DEFAULT: 'default',
  ERROR: 'error',
  WARNING: 'warning',
}

const ACCENT_CLASS = {
  [SIDE_PANEL_ACCENT.ERROR]: styles.accentError,
  [SIDE_PANEL_ACCENT.WARNING]: styles.accentWarning,
}

/**
 * The balloon next to a segment that holds one of its side panels (issues,
 * comments): a card with an arrow pointing at the segment, a title, an
 * optional count and a close button.
 *
 * Plain divs on purpose: the cattool styles the header and section tags
 * globally (the nav bar and the segments), and those rules would leak in.
 */
export const SegmentSidePanel = ({
  title,
  count = 0,
  onClose,
  accent = SIDE_PANEL_ACCENT.DEFAULT,
  className = '',
  children,
}) => (
  <div
    role="complementary"
    className={[styles.panel, ACCENT_CLASS[accent], className]
      .filter(Boolean)
      .join(' ')}
  >
    <div className={styles.header}>
      <h4 className={styles.title}>
        {title}
        {count > 0 && <span className={styles.count}>{count}</span>}
      </h4>
      <Button
        type={BUTTON_TYPE.ICON}
        mode={BUTTON_MODE.BASIC}
        size={BUTTON_SIZE.ICON_XSMALL}
        onClick={onClose}
        title="Close"
      >
        <IconClose />
      </Button>
    </div>
    {children}
  </div>
)

SegmentSidePanel.propTypes = {
  title: PropTypes.node.isRequired,
  count: PropTypes.number,
  onClose: PropTypes.func.isRequired,
  accent: PropTypes.oneOf(Object.values(SIDE_PANEL_ACCENT)),
  className: PropTypes.string,
  children: PropTypes.node,
}

/**
 * A titled block of a side panel: the form for a new issue, the box to write a
 * comment. `divider` draws a line under the title; `label` shows the title as
 * a small grey label instead, so it does not compete with the panel title.
 */
export const SidePanelSection = ({
  id,
  title,
  divider = true,
  label = false,
  children,
}) => (
  <div
    role="region"
    aria-labelledby={id}
    className={[styles.section, label && styles.sectionLabelled]
      .filter(Boolean)
      .join(' ')}
  >
    <h5
      id={id}
      className={[
        styles.sectionTitle,
        label && styles.sectionTitleLabel,
        divider && !label && styles.sectionTitleDivider,
      ]
        .filter(Boolean)
        .join(' ')}
    >
      {title}
    </h5>
    {children}
  </div>
)

SidePanelSection.propTypes = {
  id: PropTypes.string.isRequired,
  title: PropTypes.node.isRequired,
  divider: PropTypes.bool,
  label: PropTypes.bool,
  children: PropTypes.node,
}
