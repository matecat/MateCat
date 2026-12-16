import React, {useEffect, useState} from 'react'
import PropTypes from 'prop-types'
import {SegmentedControl} from '../SegmentedControl'
import {
  THEME_STORAGE_KEY,
  getThemePreference,
  setThemePreference,
} from '../../../utils/theme'

const PREFERENCES = [
  {value: 'light', label: 'Light'},
  {value: 'dark', label: 'Dark'},
  {value: 'system', label: 'System'},
]

const HINTS = {
  light: 'Matecat stays light.',
  dark: 'Matecat stays dark.',
  system: 'Matecat follows the light or dark setting of your device.',
}

// Light / Dark / System switch of the profile modal. SegmentedControl uses the
// option id as the input id, so the ids carry `name` to stay unique in the
// page.
export const ThemeControl = ({
  name,
  labelledBy,
  showHint = false,
  className = '',
  switchClassName = '',
  hintClassName = '',
}) => {
  const [theme, setTheme] = useState(getThemePreference)

  // follow a choice made in another tab
  useEffect(() => {
    const onStorage = (event) => {
      if (event.key !== THEME_STORAGE_KEY && event.key !== null) return
      setTheme(getThemePreference())
    }
    window.addEventListener('storage', onStorage)
    return () => window.removeEventListener('storage', onStorage)
  }, [])
  const prefix = `${name}-`
  const options = PREFERENCES.map(({value, label}) => ({
    id: `${prefix}${value}`,
    name: label,
  }))

  const onChange = (id) => {
    const preference = id.slice(prefix.length)
    setThemePreference(preference)
    setTheme(preference)
  }

  return (
    <div className={className} role="radiogroup" aria-labelledby={labelledBy}>
      <SegmentedControl
        name={name}
        options={options}
        selectedId={`${prefix}${theme}`}
        onChange={onChange}
        className={switchClassName}
        compact
      />
      {showHint && (
        <span className={hintClassName} aria-live="polite">
          {HINTS[theme]}
        </span>
      )}
    </div>
  )
}

ThemeControl.propTypes = {
  name: PropTypes.string.isRequired,
  labelledBy: PropTypes.string.isRequired,
  showHint: PropTypes.bool,
  className: PropTypes.string,
  switchClassName: PropTypes.string,
  hintClassName: PropTypes.string,
}
