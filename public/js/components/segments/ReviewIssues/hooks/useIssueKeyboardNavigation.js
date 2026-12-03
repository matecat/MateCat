import {useEffect, useRef, useState} from 'react'
import SegmentActions from '../../../../actions/SegmentActions'
import {cycleIndex} from '../issueUtils'

const INITIAL_POSITION = {categoryIndex: 0, severityIndex: 0}
const FOCUS_EDIT_AREA_DELAY = 1000

/**
 * Picks a category and a severity from the keyboard: hold Ctrl+Alt, move with
 * the arrows (up/down: category, left/right: severity), file with Enter.
 *
 * Only one form may listen at a time, or a single Enter files the issue once
 * per form on screen: the caller passes `enabled` accordingly.
 *
 * @param {object} options
 * @param {Array} options.categories rows of the form, in render order
 * @param {(category: object, severityLabel: string) => void} options.onSubmit
 * @param {boolean} options.enabled
 * @returns {{active: boolean, categoryId: string|null, severityIndex: number}}
 */
export const useIssueKeyboardNavigation = ({categories, onSubmit, enabled}) => {
  const [active, setActive] = useState(false)
  const [position, setPosition] = useState(INITIAL_POSITION)

  const latestRef = useRef()
  latestRef.current = {categories, onSubmit, active, position}

  useEffect(() => {
    if (!enabled) return

    const onKeyDown = (event) => {
      const {categories, onSubmit, active, position} = latestRef.current
      if (categories.length === 0) return

      if (event.ctrlKey && event.altKey && !active) {
        setActive(true)
        return
      }
      if (!active) return

      const category = categories[position.categoryIndex]
      const severities = category?.severities ?? []

      switch (event.code) {
        case 'ArrowDown':
        case 'ArrowUp':
          event.preventDefault()
          setPosition({
            categoryIndex: cycleIndex(
              position.categoryIndex,
              event.code === 'ArrowDown' ? 1 : -1,
              categories.length,
            ),
            severityIndex: 0,
          })
          break
        case 'ArrowLeft':
        case 'ArrowRight':
          event.preventDefault()
          setPosition({
            ...position,
            severityIndex: cycleIndex(
              position.severityIndex,
              event.code === 'ArrowRight' ? 1 : -1,
              severities.length,
            ),
          })
          break
        case 'Enter': {
          // Enter that confirms an IME composition is not a submit
          if (event.isComposing) return
          const severity = severities[position.severityIndex]
          if (!severity) return
          event.preventDefault()
          onSubmit(category, severity.label)
          setTimeout(
            () => SegmentActions.setFocusOnEditArea(),
            FOCUS_EDIT_AREA_DELAY,
          )
          break
        }
      }
    }

    const onKeyUp = (event) => {
      if (latestRef.current.active && (!event.ctrlKey || !event.altKey)) {
        setActive(false)
        setPosition(INITIAL_POSITION)
      }
    }

    document.addEventListener('keydown', onKeyDown)
    document.addEventListener('keyup', onKeyUp)
    return () => {
      document.removeEventListener('keydown', onKeyDown)
      document.removeEventListener('keyup', onKeyUp)
      setActive(false)
      setPosition(INITIAL_POSITION)
    }
  }, [enabled])

  return {
    active,
    categoryId: active
      ? String(categories[position.categoryIndex]?.id ?? '')
      : null,
    severityIndex: position.severityIndex,
  }
}
