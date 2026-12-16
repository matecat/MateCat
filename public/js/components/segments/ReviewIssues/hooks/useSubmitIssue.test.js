import {act, renderHook} from '@testing-library/react'
import {useSubmitIssue} from './useSubmitIssue'
import SegmentActions from '../../../../actions/SegmentActions'
import CatToolActions from '../../../../actions/CatToolActions'
import CommonUtils from '../../../../utils/commonUtils'
import SegmentUtils from '../../../../utils/segmentUtils'
import {setTranslation} from '../../../../api/setTranslation'
import {editSegmentIssue} from '../../../../api/editSegmentIssue/editSegmentIssue'
import {sendSegmentVersionIssue} from '../../../../api/sendSegmentVersionIssue'

jest.mock('../../../../actions/SegmentActions', () => ({
  setStatus: jest.fn(),
  addClassToSegment: jest.fn(),
  getSegmentVersionsIssues: jest.fn(),
}))
jest.mock('../../../../actions/CatToolActions', () => ({
  reloadQualityReport: jest.fn(),
  processErrors: jest.fn(),
}))
jest.mock('../../../../utils/commonUtils', () => ({
  genericErrorAlertMessage: jest.fn(),
}))
jest.mock('../../../../utils/segmentUtils', () => ({
  createSetTranslationRequest: jest.fn((segment) => ({status: segment.status})),
}))
jest.mock('../../../../api/setTranslation', () => ({setTranslation: jest.fn()}))
jest.mock('../../../../api/editSegmentIssue/editSegmentIssue', () => ({
  editSegmentIssue: jest.fn(),
}))
jest.mock('../../../../api/sendSegmentVersionIssue', () => ({
  sendSegmentVersionIssue: jest.fn(),
}))

const category = {id: '10'}
const approvedSegment = {
  sid: '100',
  id_file: '7',
  status: 'APPROVED',
  revision_number: 1,
}

const setup = (options = {}) => {
  const onSuccess = jest.fn()
  const view = renderHook(() =>
    useSubmitIssue({
      segment: approvedSegment,
      version: 3,
      selection: null,
      editingIssue: undefined,
      onSuccess,
      ...options,
    }),
  )
  return {...view, onSuccess}
}

beforeEach(() => {
  global.config = {revisionNumber: 1}
  sendSegmentVersionIssue.mockResolvedValue({issue: {id: 55}})
  editSegmentIssue.mockResolvedValue({issue: {id: 9}})
})

test('files an issue on an approved segment without approving it again', async () => {
  const {result, onSuccess} = setup()

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(setTranslation).not.toHaveBeenCalled()
  expect(sendSegmentVersionIssue).toHaveBeenCalledWith({
    idSegment: '100',
    issueId: undefined,
    issueDetails: expect.objectContaining({
      id_category: '10',
      severity: 'Minor',
      version: 3,
    }),
  })
  expect(SegmentActions.getSegmentVersionsIssues).toHaveBeenCalledWith('100')
  expect(CatToolActions.reloadQualityReport).toHaveBeenCalled()
  expect(onSuccess).toHaveBeenCalledWith(55)
  expect(result.current.isSubmitting).toBe(false)
})

test('approves the segment first, without mutating it, and files on the new version', async () => {
  setTranslation.mockResolvedValue({translation: {version_number: 8}})
  const segment = {...approvedSegment, status: 'TRANSLATED'}
  const {result} = setup({segment})

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(SegmentUtils.createSetTranslationRequest).toHaveBeenCalledWith(
    expect.objectContaining({status: 'APPROVED'}),
  )
  expect(segment.status).toBe('TRANSLATED')
  expect(SegmentActions.setStatus).toHaveBeenCalledWith('100', '7', 'APPROVED')
  expect(SegmentActions.addClassToSegment).toHaveBeenCalledWith(
    '100',
    'modified',
  )
  expect(sendSegmentVersionIssue.mock.calls[0][0].issueDetails.version).toBe(8)
})

test('approves as R2 in the second revision', async () => {
  global.config.revisionNumber = 2
  setTranslation.mockResolvedValue({translation: {version_number: 8}})
  const {result} = setup()

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(SegmentUtils.createSetTranslationRequest).toHaveBeenCalledWith(
    expect.objectContaining({status: 'APPROVED2'}),
  )
})

test('files the issue of a split part on the original segment', async () => {
  const {result} = setup({
    segment: {
      ...approvedSegment,
      sid: '100-2',
      original_sid: '100',
      splitted: true,
    },
  })

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(sendSegmentVersionIssue.mock.calls[0][0].idSegment).toBe('100')
})

test('saves an edit through the edit endpoint', async () => {
  const {result, onSuccess} = setup({editingIssue: {id: 9}})

  await act(() => result.current.submitIssue(category, 'Major'))

  expect(sendSegmentVersionIssue).not.toHaveBeenCalled()
  expect(editSegmentIssue).toHaveBeenCalledWith(
    expect.objectContaining({issueId: 9}),
  )
  expect(onSuccess).toHaveBeenCalledWith(9)
})

test('ignores a second submit while the first is running', async () => {
  let resolve
  sendSegmentVersionIssue.mockReturnValue(new Promise((r) => (resolve = r)))
  const {result} = setup()

  let first
  act(() => {
    first = result.current.submitIssue(category, 'Minor')
    result.current.submitIssue(category, 'Minor')
  })
  expect(result.current.isSubmitting).toBe(true)
  await act(async () => {
    resolve({issue: {id: 1}})
    await first
  })

  expect(sendSegmentVersionIssue).toHaveBeenCalledTimes(1)
})

test('reports the issue limit error through processErrors', async () => {
  const errors = [{code: -2000, message: 'limit'}]
  sendSegmentVersionIssue.mockRejectedValue({errors})
  const {result, onSuccess} = setup()

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(CatToolActions.processErrors).toHaveBeenCalledWith(
    errors,
    'createIssue',
  )
  expect(CommonUtils.genericErrorAlertMessage).not.toHaveBeenCalled()
  expect(onSuccess).not.toHaveBeenCalled()
  expect(result.current.isSubmitting).toBe(false)
})

test('shows the generic error on any other failure', async () => {
  setTranslation.mockRejectedValue(new Error('down'))
  const {result} = setup({segment: {...approvedSegment, status: 'TRANSLATED'}})

  await act(() => result.current.submitIssue(category, 'Minor'))

  expect(CommonUtils.genericErrorAlertMessage).toHaveBeenCalled()
  expect(sendSegmentVersionIssue).not.toHaveBeenCalled()
})
