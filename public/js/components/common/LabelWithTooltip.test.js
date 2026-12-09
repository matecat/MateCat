import React from 'react'
import {fireEvent, render, screen, within} from '@testing-library/react'

import LabelWithTooltip from './LabelWithTooltip'
import TEXT_UTILS from '../../utils/textUtils'

const LABEL = 'a-very-long-label@example.com'

const renderLabel = (props = {}) =>
  render(
    <LabelWithTooltip {...props}>
      <div>{LABEL}</div>
    </LabelWithTooltip>,
  )

const hoverLabel = () => {
  fireEvent.mouseEnter(screen.getByText(LABEL))
  return screen.findByRole('tooltip')
}

beforeEach(() => {
  jest.spyOn(TEXT_UTILS, 'isContentTextEllipsis').mockReturnValue(true)
  jest.spyOn(Element.prototype, 'getBoundingClientRect').mockReturnValue({
    left: 100,
    width: 200,
    y: 50,
    height: 20,
  })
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

  expect(tooltip).toHaveStyle({left: '230px', top: '505px'})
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
