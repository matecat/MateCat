import React from 'react'
import {fireEvent, render, screen} from '@testing-library/react'
import {
  SegmentSidePanel,
  SIDE_PANEL_ACCENT,
  SidePanelSection,
} from './SegmentSidePanel'

test('shows the title, the count and closes', () => {
  const onClose = jest.fn()
  render(
    <SegmentSidePanel title="Issues" count={3} onClose={onClose}>
      <p>content</p>
    </SegmentSidePanel>,
  )
  expect(screen.getByRole('heading', {name: 'Issues 3'})).toBeInTheDocument()
  expect(screen.getByText('content')).toBeInTheDocument()

  fireEvent.click(screen.getByTitle('Close'))
  expect(onClose).toHaveBeenCalled()
})

test('hides a zero count', () => {
  render(<SegmentSidePanel title="Comments" onClose={() => {}} />)
  expect(screen.getByRole('heading', {name: 'Comments'})).toBeInTheDocument()
})

test('colours the arrow by accent', () => {
  render(
    <SegmentSidePanel
      title="Issues"
      onClose={() => {}}
      accent={SIDE_PANEL_ACCENT.ERROR}
    />,
  )
  expect(screen.getByRole('complementary')).toHaveClass('panel', 'accentError')
})

test('names a section after its title', () => {
  render(
    <SidePanelSection id="section-1" title="New issue">
      <p>form</p>
    </SidePanelSection>,
  )
  expect(screen.getByRole('region', {name: 'New issue'})).toHaveTextContent(
    'form',
  )
  expect(screen.getByRole('heading', {name: 'New issue'})).toHaveClass(
    'sectionTitleDivider',
  )
})

test('can show the title as a label, without the line under it', () => {
  render(<SidePanelSection id="section-3" title="Add an issue" label />)
  const heading = screen.getByRole('heading', {name: 'Add an issue'})
  expect(heading).toHaveClass('sectionTitleLabel')
  expect(heading).not.toHaveClass('sectionTitleDivider')
  expect(screen.getByRole('region', {name: 'Add an issue'})).toHaveClass(
    'sectionLabelled',
  )
})

test('can leave out the line under the title', () => {
  render(<SidePanelSection id="section-2" title="Jane Doe" divider={false} />)
  expect(screen.getByRole('heading', {name: 'Jane Doe'})).not.toHaveClass(
    'sectionTitleDivider',
  )
})
