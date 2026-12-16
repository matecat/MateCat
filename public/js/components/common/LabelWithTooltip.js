import React, {useLayoutEffect, useState} from 'react'
import {useRef} from 'react'
import PropTypes from 'prop-types'
import usePortal from '../../hooks/usePortal'
import TEXT_UTILS from '../../utils/textUtils'
import styles from './LabelWithTooltip.module.scss'

// Space kept between a tooltip and the edge of the viewport
const VIEWPORT_MARGIN = 8
// Gap between the label and a tooltip shown above or below it
const GAP_ABOVE = 10
const GAP_BELOW = 8

const LabelWithTooltip = ({
  children,
  className,
  tooltipTarget,
  isPositionBottom = false,
}) => {
  const TooltipPortal = usePortal(tooltipTarget ? tooltipTarget : document.body)

  const [tooltipCoords, setTooltipCoords] = useState()
  const [isFlippedBelow, setIsFlippedBelow] = useState(false)
  const isBelow = isPositionBottom || isFlippedBelow

  const ref = useRef()
  const tooltipRef = useRef()
  const tooltipDelayRef = useRef()

  const getContentText = () => {
    let textContent = children
    while (typeof textContent !== 'string' && textContent) {
      const next = textContent?.props?.children

      if (typeof next === 'string') {
        return next
      }
      if (textContent.type === 'input') {
        return textContent.props.value
      }
      if (next?.type === 'input') {
        return next.props.value
      }
      textContent = next
    }
    return textContent
  }

  const getOverflowChildren = () => {
    let element = ref?.current
    while (
      element &&
      element.nodeName !== '#text' &&
      window.getComputedStyle(element)?.textOverflow !== 'ellipsis'
    ) {
      const next = element.firstChild
      if (
        next &&
        next.nodeName !== '#text' &&
        window.getComputedStyle(next)?.textOverflow === 'ellipsis'
      ) {
        return next
      }
      element = next
    }
    return element
  }

  const overflowChildren = getOverflowChildren()
  const shouldShowTooltip =
    overflowChildren && TEXT_UTILS.isContentTextEllipsis(overflowChildren)

  const mouseEnter = () => {
    const rect = ref.current.getBoundingClientRect()
    // The rect is in viewport coordinates, but a tooltip portalled into the body is
    // positioned in document coordinates: add the page scroll, or it drifts away
    // from the label once the page is scrolled
    const scrollX = tooltipTarget ? 0 : window.scrollX
    const scrollY = tooltipTarget ? 0 : window.scrollY
    const centerX = rect.left + rect.width / 2
    // The tooltip is centred on the label: keep it no wider than twice the space
    // between the label's centre and the nearer edge of the viewport, so a long
    // email or file name wraps instead of being cut off on either side
    const maxWidth = tooltipTarget
      ? undefined
      : Math.max(
          0,
          2 *
            Math.min(centerX, document.documentElement.clientWidth - centerX) -
            2 * VIEWPORT_MARGIN,
        )
    tooltipDelayRef.current = setTimeout(() => {
      setTooltipCoords({
        left: centerX + scrollX,
        // A tooltip above is anchored by its bottom edge and one below by its top
        // edge, so a wrapped tooltip grows away from the label, never over it
        topAbove: rect.y - GAP_ABOVE + scrollY,
        topBelow: rect.y + rect.height + GAP_BELOW + scrollY,
        maxWidth,
      })
    }, 200)
  }

  // A tooltip above the label grows upward as it wraps: if it would cross the
  // top of the viewport, show it below the label instead. Measured before paint,
  // so the tooltip never shows in the wrong place
  useLayoutEffect(() => {
    if (!tooltipCoords || isBelow || !tooltipRef.current) return
    if (tooltipRef.current.getBoundingClientRect().top < VIEWPORT_MARGIN) {
      setIsFlippedBelow(true)
    }
  }, [tooltipCoords, isBelow])

  const mouseLeave = () => {
    setTooltipCoords(undefined)
    setIsFlippedBelow(false)
    clearTimeout(tooltipDelayRef.current)
  }

  return (
    <div
      ref={ref}
      {...(className && {className})}
      onMouseEnter={mouseEnter}
      onMouseLeave={mouseLeave}
    >
      {children}
      {shouldShowTooltip && tooltipCoords && (
        <TooltipPortal>
          <div
            ref={tooltipRef}
            role="tooltip"
            className={[
              styles['label-with-tooltip'],
              isBelow && styles['label-with-tooltip-bottom'],
            ]
              .filter(Boolean)
              .join(' ')}
            style={{
              left: tooltipCoords.left,
              top: isBelow ? tooltipCoords.topBelow : tooltipCoords.topAbove,
              maxWidth: tooltipCoords.maxWidth,
            }}
          >
            <p className={styles['label-with-tooltip-content']}>
              {getContentText()}
            </p>
          </div>
        </TooltipPortal>
      )}
    </div>
  )
}

LabelWithTooltip.propTypes = {
  children: PropTypes.node.isRequired,
  className: PropTypes.string,
  tooltipTarget: PropTypes.object,
  isPositionBottom: PropTypes.bool,
}

export default LabelWithTooltip
