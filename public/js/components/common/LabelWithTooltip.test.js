import React from 'react'
import {fireEvent, render, screen, within} from '@testing-library/react'

import LabelWithTooltip from './LabelWithTooltip'
import TEXT_UTILS from '../../utils/textUtils'

const LABEL = 'a-very-long-label@example.com'
const VIEWPORT_WIDTH = 1000

const mockLabelRect = (rect) =>
  jest.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue(rect)

// The label keeps its rect, and the tooltip reports its top edge in the viewport
const mockTooltipTop = (tooltipTop) =>
  jest
    .spyOn(Element.prototype, 'getBoundingClientRect')
    .mockImplementation(function () {
      return this.getAttribute('role') === 'tooltip'
        ? {top: tooltipTop}
        : {left: 100, width: 200, y: 50, height: 20}
    })

const renderLabel = (props = {}) =>
  render(
    <LabelWithTooltip {...props}>
      <div>{LABEL}</div>
    </LabelWithTooltip>,
  )

const hoverLabel = () => {
  fireEvent.mouseEnter(screen.getByText(LABEL, {selector: 'div'}))
  return screen.findByRole('tooltip')
}

beforeEach(() => {
  jest.spyOn(TEXT_UTILS, 'isContentTextEllipsis').mockReturnValue(true)
  mockLabelRect({left: 100, width: 200, y: 50, height: 20})
  jest
    .spyOn(document.documentElement, 'clientWidth', 'get')
    .mockReturnValue(VIEWPORT_WIDTH)
  window.scrollX = 30
  window.scrollY = 400
})

afterEach(() => {
  jest.restoreAllMocks()
  window.scrollX = 0
  window.scrollY = 0
})

test('A tooltip portalled into the body follows the label on a scrolled page', async () => {
  const {container} = renderLabel()

  const tooltip = await hoverLabel()

  expect(container).not.toContainElement(tooltip)
  expect(tooltip).toHaveTextContent(LABEL)
  expect(tooltip).toHaveStyle({left: '230px', top: '440px'})
})

test('A tooltip below the label also follows it on a scrolled page', async () => {
  renderLabel({isPositionBottom: true})

  const tooltip = await hoverLabel()

  // Its top edge 8px below the label: 50 + 20 + 8 + 400 scroll
  expect(tooltip).toHaveStyle({left: '230px', top: '478px'})
})

test('A tooltip in a custom target ignores the page scroll', async () => {
  const target = document.createElement('div')
  document.body.appendChild(target)
  renderLabel({tooltipTarget: target})

  await hoverLabel()
  const tooltip = within(target).getByRole('tooltip')

  expect(tooltip).toHaveStyle({left: '200px', top: '40px'})
  target.remove()
})

test('A tooltip is no wider than the space on its narrower side', async () => {
  renderLabel()

  const tooltip = await hoverLabel()

  // Centre at 200px: 200px on the left, so 2 * 200 - 2 * 8 margin
  expect(tooltip).toHaveStyle({maxWidth: '384px'})
})

test('A tooltip near the right edge narrows to stay inside the viewport', async () => {
  mockLabelRect({left: 900, width: 40, y: 50, height: 20})
  renderLabel()

  const tooltip = await hoverLabel()

  // Centre at 920px: 80px on the right, so 2 * 80 - 2 * 8 margin
  expect(tooltip).toHaveStyle({maxWidth: '144px'})
})

test('A tooltip in a custom target gets no viewport width cap', async () => {
  // Near the right edge, where a tooltip in the body would be capped at 144px
  mockLabelRect({left: 900, width: 40, y: 50, height: 20})
  const target = document.createElement('div')
  document.body.appendChild(target)
  renderLabel({tooltipTarget: target})

  await hoverLabel()

  expect(within(target).getByRole('tooltip')).not.toHaveStyle({
    maxWidth: '144px',
  })
  target.remove()
})

test('A tooltip that would cross the top of the viewport moves below the label', async () => {
  mockTooltipTop(2)
  renderLabel()

  const tooltip = await hoverLabel()

  expect(tooltip).toHaveStyle({top: '478px'})
})

test('A tooltip with room above the label stays above it', async () => {
  mockTooltipTop(8)
  renderLabel()

  const tooltip = await hoverLabel()

  expect(tooltip).toHaveStyle({top: '440px'})
})

test('A tooltip moved below goes back above on the next hover', async () => {
  mockTooltipTop(2)
  renderLabel()
  await hoverLabel()

  fireEvent.mouseLeave(screen.getByText(LABEL, {selector: 'div'}))
  mockTooltipTop(100)

  expect(await hoverLabel()).toHaveStyle({top: '440px'})
})
