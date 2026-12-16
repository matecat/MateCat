import {act, renderHook} from '@testing-library/react'
import {useIssueKeyboardNavigation} from './useIssueKeyboardNavigation'
import SegmentActions from '../../../../actions/SegmentActions'

jest.mock('../../../../actions/SegmentActions', () => ({
  setFocusOnEditArea: jest.fn(),
}))

const categories = [
  {id: '1', severities: [{label: 'Minor'}, {label: 'Major'}]},
  {
    id: '2',
    severities: [{label: 'Minor'}, {label: 'Major'}, {label: 'Critical'}],
  },
]

const press = (code, modifiers = {ctrlKey: true, altKey: true}) =>
  act(() => {
    document.dispatchEvent(new KeyboardEvent('keydown', {code, ...modifiers}))
  })
const release = () =>
  act(() => {
    document.dispatchEvent(
      new KeyboardEvent('keyup', {ctrlKey: false, altKey: false}),
    )
  })

const setup = (enabled = true) => {
  const onSubmit = jest.fn()
  const view = renderHook(
    ({enabled}) => useIssueKeyboardNavigation({categories, onSubmit, enabled}),
    {initialProps: {enabled}},
  )
  return {...view, onSubmit}
}

test('is inactive until Ctrl+Alt is held', () => {
  const {result} = setup()
  expect(result.current.active).toBe(false)
  expect(result.current.categoryId).toBeNull()

  press('ControlLeft')
  expect(result.current).toEqual({
    active: true,
    categoryId: '1',
    severityIndex: 0,
  })
})

test('moves through categories and severities, wrapping around', () => {
  const {result} = setup()
  press('ControlLeft')

  press('ArrowUp')
  expect(result.current.categoryId).toBe('2')
  press('ArrowLeft')
  expect(result.current.severityIndex).toBe(2)
  press('ArrowRight')
  expect(result.current.severityIndex).toBe(0)
  press('ArrowDown')
  expect(result.current.categoryId).toBe('1')
})

test('files the picked severity with Enter and gives focus back to the editor', () => {
  jest.useFakeTimers()
  const {onSubmit} = setup()
  press('ControlLeft')
  press('ArrowDown')
  press('ArrowRight')
  press('Enter')

  expect(onSubmit).toHaveBeenCalledWith(categories[1], 'Major')
  act(() => jest.runAllTimers())
  expect(SegmentActions.setFocusOnEditArea).toHaveBeenCalled()
  jest.useRealTimers()
})

test('ignores the Enter that confirms an IME composition', () => {
  const {onSubmit} = setup()
  press('ControlLeft')
  press('Enter', {ctrlKey: true, altKey: true, isComposing: true})
  expect(onSubmit).not.toHaveBeenCalled()
})

test('resets when Ctrl or Alt is released', () => {
  const {result} = setup()
  press('ControlLeft')
  press('ArrowDown')
  release()
  expect(result.current).toEqual({
    active: false,
    categoryId: null,
    severityIndex: 0,
  })
})

test('does not listen while disabled', () => {
  const {result, onSubmit, rerender} = setup(false)
  press('ControlLeft')
  press('Enter')
  expect(result.current.active).toBe(false)
  expect(onSubmit).not.toHaveBeenCalled()

  rerender({enabled: true})
  press('ControlLeft')
  expect(result.current.active).toBe(true)
})
