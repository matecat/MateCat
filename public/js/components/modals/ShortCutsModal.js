import React, {useEffect, useRef} from 'react'
import PropTypes from 'prop-types'

import {Shortcuts} from '../../utils/shortcuts'
import {isMacOS} from '../../utils/Utils'

// What each key of a keystroke shows; any other single letter is uppercased
const KEY_LABELS = {
  ctrl: 'Ctrl',
  meta: 'Cmd',
  cmd: 'Cmd',
  shift: 'Shift',
  return: 'Enter',
  alt: 'Alt',
  option: 'Option',
  space: 'Space',
  up: 'Arrow up',
  down: 'Arrow down',
  left: 'Arrow left',
  right: 'Arrow right',
  pageup: 'Page up',
  pagedown: 'Page down',
  home: 'Home',
  previous: '<',
  next: '>',
  arrows: 'Arrows',
  'arrows-enter': 'Arrows/Enter',
  bracketleft: '[',
  bracketright: ']',
}

export const getKeyLabel = (key) => {
  const trimmed = key.trim()
  return (
    KEY_LABELS[trimmed.toLowerCase()] ??
    (trimmed.length === 1 ? trimmed.toUpperCase() : trimmed)
  )
}

const ShortCutsModal = ({onClose}) => {
  const listRef = useRef(null)

  // Take the focus so the list scrolls without a click first. Deferred: the
  // modal container blurs on mount and the menu that opened us gives focus
  // back to its trigger as it closes
  useEffect(() => {
    const timeout = setTimeout(() =>
      listRef.current?.focus({preventScroll: true}),
    )
    return () => clearTimeout(timeout)
  }, [])

  useEffect(() => {
    const handleKeyupFunction = (event) => {
      if (event.key === 'Escape') {
        onClose()
      }
    }
    document.addEventListener('keyup', handleKeyupFunction)
    return () => {
      document.removeEventListener('keyup', handleKeyupFunction)
    }
  }, [onClose])

  const platform = isMacOS() ? 'mac' : 'standard'

  const groups = Object.entries(Shortcuts).filter(
    ([, group]) => group?.label && group.events,
  )

  return (
    <div className="shortcuts-modal">
      <p className="matecat-modal-supporting">
        Keyboard shortcuts you can use in the editor.
      </p>
      {/* Scrolls inside the padding, so the space below stays as wide as the one above */}
      <div
        className="shortcuts-modal-groups"
        data-testid="shortcuts-groups"
        ref={listRef}
        tabIndex={-1}
      >
        {groups.map(([groupKey, group]) => (
          <div key={groupKey} className="shortcut-list">
            <h4>{group.label}</h4>
            {Object.entries(group.events).map(([eventKey, event]) => (
              <div key={eventKey} className="shortcut-item">
                <span className="shortcut-title">{event.label}</span>
                <span className="shortcut-keys">
                  {event.keystrokes[platform].split('+').map((key, index) => (
                    <kbd key={index} className="shortcut-key">
                      {getKeyLabel(key)}
                    </kbd>
                  ))}
                </span>
              </div>
            ))}
          </div>
        ))}
      </div>
    </div>
  )
}

ShortCutsModal.propTypes = {
  onClose: PropTypes.func.isRequired,
}

export default ShortCutsModal
