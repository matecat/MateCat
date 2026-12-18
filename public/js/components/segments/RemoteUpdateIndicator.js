import React, {useEffect, useId, useRef, useState} from 'react'
import ReactDOM from 'react-dom'
import PropTypes from 'prop-types'
import Users from '../../../img/icons/Users'
import Tooltip, {TOOLTIP_MODE, TOOLTIP_POSITION} from '../common/Tooltip'
import styles from './RemoteUpdateIndicator.module.scss'

const STATUS_LABELS = {
  NEW: 'New',
  DRAFT: 'Draft',
  TRANSLATED: 'Translated',
  APPROVED: 'Approved',
  APPROVED2: 'Approved 2',
  REJECTED: 'Rejected',
}

const statusLabel = (status) => {
  const key = String(status ?? '').toUpperCase()
  if (STATUS_LABELS[key]) return STATUS_LABELS[key]
  return key.charAt(0) + key.slice(1).toLowerCase()
}

const MINUTE = 60 * 1000
const HOUR = 60 * MINUTE
const DAY = 24 * HOUR

const plural = (count, unit) => `${count} ${unit}${count === 1 ? '' : 's'} ago`

export const relativeTime = (at, now = Date.now()) => {
  const elapsed = Math.max(0, now - at)
  if (elapsed < MINUTE) return 'Just now'
  if (elapsed < HOUR) return plural(Math.floor(elapsed / MINUTE), 'minute')
  if (elapsed < DAY) return plural(Math.floor(elapsed / HOUR), 'hour')
  return plural(Math.floor(elapsed / DAY), 'day')
}

const TITLES = {
  self: 'Updated by you in another tab',
  other: 'Updated by another user',
  offline: 'Updated while you were offline',
}

const title = ({by, name, action}) => {
  const text = by === 'user' ? `Updated by ${name}` : TITLES[by]
  return action === 'replace_all' ? `${text} with replace all` : text
}

const Status = ({status}) => (
  <span className={styles.status}>
    <span
      className={`${styles.square} ${styles[String(status ?? '').toLowerCase()] ?? ''}`}
      aria-hidden="true"
    />
    {statusLabel(status)}
  </span>
)

Status.propTypes = {
  status: PropTypes.string,
}

const RemoteUpdateContent = ({update: {change, earlier}}) => (
  <div className={styles.content}>
    <div className={styles.header}>
      <strong>{title(change)}</strong>
      {change.by !== 'offline' && (
        <span className={styles.time}>{relativeTime(change.at)}</span>
      )}
    </div>
    {change.status && (
      <div className={`${styles.line} ${styles.statusLine}`}>
        Status: <Status status={change.status.from} /> →{' '}
        <Status status={change.status.to} />
      </div>
    )}
    {change.translationChanged && (
      <div className={styles.line}>Translation changed</div>
    )}
    {change.notes.map((note, i) => (
      <div key={i} className={styles.line}>
        {note}
      </div>
    ))}
    {earlier > 0 && (
      <div className={styles.footer}>
        {earlier === 1
          ? '1 more change since you last opened it'
          : `${earlier} more changes since you last opened it`}
      </div>
    )}
  </div>
)

const updateShape = PropTypes.shape({
  change: PropTypes.shape({
    by: PropTypes.oneOf(['user', 'self', 'other', 'offline']).isRequired,
    name: PropTypes.string,
    action: PropTypes.string,
    at: PropTypes.number.isRequired,
    status: PropTypes.shape({from: PropTypes.string, to: PropTypes.string}),
    translationChanged: PropTypes.bool,
    notes: PropTypes.arrayOf(PropTypes.string).isRequired,
  }).isRequired,
  earlier: PropTypes.number.isRequired,
})

RemoteUpdateContent.propTypes = {
  update: updateShape.isRequired,
}

/**
 * The mark on a closed segment changed by someone else since the user last opened it. The tooltip
 * opens on hover and focus, and stays open after a click until the button loses focus.
 */
const RemoteUpdateIndicator = ({update}) => {
  const [hovered, setHovered] = useState(false)
  const [focused, setFocused] = useState(false)
  const [pinned, setPinned] = useState(false)
  const [coords, setCoords] = useState()
  const buttonRef = useRef()
  const tooltipId = useId()
  const labelId = useId()
  const visible = hovered || focused || pinned

  useEffect(() => {
    if (!visible) return
    const rect = buttonRef.current.getBoundingClientRect()
    setCoords({
      top: rect.top + window.scrollY + rect.height / 2,
      // 7 = tooltip arrow width
      left: rect.left + window.scrollX - 7,
    })
    // The segments scroll under a tooltip placed on the page: close it instead
    const close = () => {
      setHovered(false)
      setFocused(false)
      setPinned(false)
    }
    window.addEventListener('scroll', close, true)
    return () => window.removeEventListener('scroll', close, true)
  }, [visible])

  const onClick = (event) => {
    // The click must not open the segment
    event.stopPropagation()
    setPinned((value) => !value)
  }

  const onKeyDown = (event) => {
    if (event.key !== 'Escape') return
    event.stopPropagation()
    setHovered(false)
    setFocused(false)
    setPinned(false)
  }

  const onBlur = () => {
    setFocused(false)
    setPinned(false)
  }

  return (
    <>
      <button
        ref={buttonRef}
        type="button"
        className={styles.button}
        // Not aria-label: a global rule turns every [aria-label] into a CSS tooltip and makes it
        // position: relative, which would show a second tooltip and break the placement
        aria-labelledby={labelId}
        aria-expanded={visible}
        aria-describedby={visible ? tooltipId : undefined}
        onClick={onClick}
        onMouseDown={(event) => event.stopPropagation()}
        onPointerEnter={() => setHovered(true)}
        onPointerLeave={() => setHovered(false)}
        onFocus={() => setFocused(true)}
        onBlur={onBlur}
        onKeyDown={onKeyDown}
      >
        <Users size={16} />
        <span id={labelId} hidden>
          Updated from another tab or user
        </span>
      </button>
      {visible &&
        coords &&
        ReactDOM.createPortal(
          <Tooltip
            mode={TOOLTIP_MODE.STATIC}
            position={TOOLTIP_POSITION.LEFT}
            className={styles.tooltip}
            style={coords}
            content={
              <div id={tooltipId} role="tooltip">
                <RemoteUpdateContent update={update} />
              </div>
            }
          />,
          document.body,
        )}
    </>
  )
}

RemoteUpdateIndicator.propTypes = {
  update: updateShape.isRequired,
}

export default RemoteUpdateIndicator
