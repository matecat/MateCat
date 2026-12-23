import React from 'react'
import {
  act,
  fireEvent,
  render,
  screen,
  waitFor,
} from '@testing-library/react'

const mockIsReadonlySegment = jest.fn()

// Captures listener callbacks registered via addListener so tests can invoke
// them directly, the same convention used in SegmentsContainer.test.js.
const mockSegmentStoreListeners = {}
const mockCatToolStoreListeners = {}

jest.mock('../../stores/SegmentStore', () => ({
  getCurrentSegmentId: jest.fn(),
  getSegmentByIdToJS: jest.fn(),
  addListener: jest.fn((event, cb) => {
    mockSegmentStoreListeners[event] = cb
  }),
  removeListener: jest.fn(),
  segmentHasIssues: jest.fn(() => false),
}))

jest.mock('../../actions/SegmentActions', () => ({
  saveSegmentBeforeClose: jest.fn(),
  localStorageCommentsClosed: 'comments_closed',
  localStorageReviewPanelClosed: 'review_panel_closed',
  setCurrentSegmentId: jest.fn(),
  setCurrentSegment: jest.fn(),
  getSegmentsQa: jest.fn(),
  openSegmentComment: jest.fn(),
  scrollToSegment: jest.fn(),
  gotoNextTranslatedSegment: jest.fn(),
  openIssuesPanel: jest.fn(),
  getSegmentVersionsIssues: jest.fn(),
  getGlossaryForSegment: jest.fn(),
  closeSegment: jest.fn(),
  closeSplitSegment: jest.fn(),
  closeSegmentComment: jest.fn(),
  closeIssuesPanel: jest.fn(),
  getContributions: jest.fn(),
  closeSegmentIssuePanel: jest.fn(),
  setSegmentLocked: jest.fn(),
  toggleSegmentOnBulk: jest.fn(),
  handleClickOnReadOnly: jest.fn(),
  setOpenSegment: jest.fn(),
  openSplitSegment: jest.fn(),
}))

jest.mock('../../stores/CatToolStore', () => ({
  addListener: jest.fn((event, cb) => {
    mockCatToolStoreListeners[event] = cb
  }),
  removeListener: jest.fn(),
  getProgress: jest.fn(() => ({raw: {translated: 1}})),
}))

jest.mock('../../stores/CommentsStore', () => ({
  db: {},
  addListener: jest.fn(),
  removeListener: jest.fn(),
}))

jest.mock('../../constants/SegmentConstants', () => ({
  ADD_SEGMENT_CLASS: 'ADD_SEGMENT_CLASS',
  REMOVE_SEGMENT_CLASS: 'REMOVE_SEGMENT_CLASS',
  SET_SEGMENT_PROPAGATION: 'SET_SEGMENT_PROPAGATION',
  SET_SEGMENT_STATUS: 'SET_SEGMENT_STATUS',
  OPEN_SEGMENT: 'OPEN_SEGMENT',
  FORCE_UPDATE_SEGMENT: 'FORCE_UPDATE_SEGMENT',
  OPEN_ISSUES_PANEL: 'OPEN_ISSUES_PANEL',
}))
jest.mock('../../constants/CatToolConstants', () => ({
  CLIENT_RECONNECTION: 'CLIENT_RECONNECTION',
}))
jest.mock('../../constants/Constants', () => ({
  SEGMENTS_STATUS: {NEW: 'NEW', DRAFT: 'DRAFT'},
}))

jest.mock('../../actions/ModalsActions', () => ({
  showModalComponent: jest.fn(),
  onCloseModal: jest.fn(),
}))

jest.mock('../../utils/segmentUtils', () => ({
  __esModule: true,
  default: {
    isReadonlySegment: (...args) => mockIsReadonlySegment(...args),
    isSecondPassLockedSegment: jest.fn(() => false),
    isUnlockedSegment: jest.fn(() => false),
    isLockedSegment: jest.fn(() => false),
  },
}))

jest.mock('../../utils/speech2text', () => ({
  __esModule: true,
  default: {enabled: jest.fn(() => false)},
}))

jest.mock('../../utils/shortcuts', () => ({
  Shortcuts: {
    shortCutsKeyType: 'win',
    cattol: {
      events: {
        splitSegment: {keystrokes: {win: 'ctrl+s', mac: 'cmd+s'}},
      },
    },
  },
}))

jest.mock('./SegmentContext', () => {
  const ReactLib = require('react')
  return {SegmentContext: ReactLib.createContext({})}
})

jest.mock('../common/ApplicationWrapper/ApplicationWrapperContext', () => {
  const ReactLib = require('react')
  return {ApplicationWrapperContext: ReactLib.createContext({})}
})

jest.mock('./SegmentHeader', () => () => null)
jest.mock('./SegmentFooter', () => () => null)
// Forwards onClick so onClickEvent/openSegment can be exercised via user interaction.
jest.mock('./SegmentBody', () => (props) => (
  <div data-testid="segment-body" onClick={props.onClick} />
))
jest.mock('./SegmentsCommentsIcon', () => () => (
  <div data-testid="segments-comments-icon" />
))
jest.mock('./SegmentCommentsContainer', () => () => null)
// Captures the props it receives so openRevisionPanel's effect on selectedTextObj
// can be verified without asserting on ReviewIssuesPanel's own internals.
const mockReviewIssuesPanel = jest.fn(() => null)
jest.mock('./ReviewIssues', () => ({
  ReviewIssuesPanel: (props) => mockReviewIssuesPanel(props),
}))
jest.mock('../review/TranslationIssuesSideButton', () => () => (
  <div data-testid="translation-issues-side-button" />
))
jest.mock('./SegmentQAIcon', () => ({SegmentQAIcon: () => null}))

jest.mock('../header/cattol/segment_filter/segment_filter', () => ({
  __esModule: true,
  default: {enabled: jest.fn(() => false), setStoredState: jest.fn()},
}))
jest.mock('../header/cattol/search/searchUtils', () => ({
  __esModule: true,
  default: {getHighlightedElementData: jest.fn(() => null), searchOpen: false},
}))

jest.mock('../../utils/segmentText/segmentStringUtils', () => ({
  __esModule: true,
  default: {
    checkXliffTagsInText: jest.fn(() => false),
    removeTagsFromText: jest.fn(() => 'text'),
  },
}))

jest.mock('immutable', () => {
  const createImmutable = (value) => ({
    value,
    equals: (other) =>
      JSON.stringify(value) === JSON.stringify(other?.value ?? other),
    toJS: () => value,
  })
  return {
    __esModule: true,
    fromJS: jest.fn((v) => createImmutable(v)),
  }
})

jest.mock('../modals/ConfirmMessageModal', () => 'ConfirmMessageModal')

import Segment from './Segment'
import {fromJS} from 'immutable'
import ModalsActions from '../../actions/ModalsActions'
import CatToolStore from '../../stores/CatToolStore'
import SegmentActions from '../../actions/SegmentActions'
import WarningModal from '../modals/WarningModal'
import {
  getRemoteUpdate,
  markRemoteUpdate,
  resetRemoteUpdates,
} from '../../sse/remoteUpdates'

function makeSegment(overrides = {}) {
  return {
    sid: '10',
    original_sid: '10',
    segment: 'Source segment',
    translation: 'Translated segment',
    status: 'NEW',
    warnings: {},
    metadata: [],
    match_type: 'NO_MATCH',
    autopropagated_from: 0,
    repetitions_in_chunk: 1,
    split_group: [],
    opened: false,
    unlocked: false,
    readonly: false,
    locked: false,
    tagged: false,
    ...overrides,
  }
}

function renderSegment(segment, extraProps = {}) {
  return render(
    <Segment
      segment={segment}
      segImmutable={fromJS(segment)}
      isReview={false}
      guessTagActive={false}
      speechToTextActive={false}
      files={{}}
      {...extraProps}
    />,
  )
}

describe('Segment readonly re-evaluation', () => {
  beforeEach(() => {
    window.React = React
    window.config = {
      id_job: 2,
      basepath: '/',
      password: 'test',
      isReview: false,
      project_completion_feature_enabled: false,
      segmentFilterEnabled: false,
      source_code: 'en-US',
      target_code: 'it-IT',
      isSourceRTL: false,
      isTargetRTL: false,
      tag_projection_languages: '{}',
    }

    mockIsReadonlySegment.mockReset()
  })

  test('renders with readonly class when segment is disabled', () => {
    const segment = makeSegment({
      metadata: [{meta_key: 'translation_disabled', meta_value: true}],
    })
    mockIsReadonlySegment.mockReturnValue(true)

    const {container} = renderSegment(segment)

    expect(mockIsReadonlySegment).toHaveBeenCalledWith(segment)
    const section = container.querySelector('section')
    expect(section.className).toContain('readonly')
  })

  test('renders without readonly class when segment is enabled', () => {
    const segment = makeSegment()
    mockIsReadonlySegment.mockReturnValue(false)

    const {container} = renderSegment(segment)

    expect(mockIsReadonlySegment).toHaveBeenCalledWith(segment)
    const section = container.querySelector('section')
    expect(section.className).not.toContain('readonly')
  })

  test('updates readonly class when segment prop changes', () => {
    const segment = makeSegment()
    mockIsReadonlySegment.mockReturnValue(false)

    const {container, rerender} = renderSegment(segment)
    const section = container.querySelector('section')
    expect(section.className).not.toContain('readonly')

    const disabledSegment = makeSegment({
      metadata: [{meta_key: 'translation_disabled', meta_value: true}],
    })
    mockIsReadonlySegment.mockReturnValue(true)

    rerender(
      <Segment
        segment={disabledSegment}
        segImmutable={fromJS(disabledSegment)}
        isReview={false}
        guessTagActive={false}
        speechToTextActive={false}
        files={{}}
      />,
    )

    expect(section.className).toContain('readonly')
  })

  test('does not add readonly class when segment changes but readonly stays false', () => {
    const segment = makeSegment()
    mockIsReadonlySegment.mockReturnValue(false)

    const {container, rerender} = renderSegment(segment)
    const section = container.querySelector('section')
    expect(section.className).not.toContain('readonly')

    const updatedSegment = makeSegment({translation: 'Different translation'})
    mockIsReadonlySegment.mockReturnValue(false)

    rerender(
      <Segment
        segment={updatedSegment}
        segImmutable={fromJS(updatedSegment)}
        isReview={false}
        guessTagActive={false}
        speechToTextActive={false}
        files={{}}
      />,
    )

    expect(mockIsReadonlySegment).toHaveBeenCalledWith(updatedSegment)
    expect(section.className).not.toContain('readonly')
  })
})

// The side panels open beside the buttons, so both buttons stay in place and
// the other panel can still be reached while one is open.
describe('Segment side buttons', () => {
  // An unsplit segment has no split_group; the fixture default marks it split.
  beforeEach(() => {
    window.React = React
    window.config = {
      id_job: 2,
      basepath: '/',
      password: 'test',
      isReview: true,
      comments_enabled: true,
      project_completion_feature_enabled: false,
      segmentFilterEnabled: false,
      source_code: 'en-US',
      target_code: 'it-IT',
      isSourceRTL: false,
      isTargetRTL: false,
      tag_projection_languages: '{}',
    }

    mockIsReadonlySegment.mockReset()
    mockIsReadonlySegment.mockReturnValue(false)
  })

  test('keeps the comments button while the comments panel is open', () => {
    const segment = makeSegment({
      opened: true,
      openComments: true,
      split_group: undefined,
    })

    renderSegment(segment, {
      isReview: true,
      sideOpen: true,
    })

    expect(screen.getByTestId('segments-comments-icon')).toBeInTheDocument()
    expect(
      screen.getByTestId('translation-issues-side-button'),
    ).toBeInTheDocument()
  })

  test('keeps the issues button while the issues panel is open', () => {
    const segment = makeSegment({
      opened: true,
      openIssues: true,
      split_group: undefined,
    })

    renderSegment(segment, {
      isReview: true,
      sideOpen: true,
    })

    expect(
      screen.getByTestId('translation-issues-side-button'),
    ).toBeInTheDocument()
    expect(screen.getByTestId('segments-comments-icon')).toBeInTheDocument()
  })
})

describe('Segment remote update mark', () => {
  beforeEach(() => {
    window.config = {
      id_job: 2,
      basepath: '/',
      password: 'test',
      isReview: false,
      project_completion_feature_enabled: false,
      segmentFilterEnabled: false,
      source_code: 'en-US',
      target_code: 'it-IT',
      isSourceRTL: false,
      isTargetRTL: false,
      tag_projection_languages: '{}',
    }
    mockIsReadonlySegment.mockReturnValue(false)
    resetRemoteUpdates()
  })

  const markButton = () =>
    screen.queryByRole('button', {name: 'Updated from another tab or user'})

  test('shows the mark on a closed segment changed elsewhere, without opening it on click', () => {
    renderSegment(makeSegment())
    expect(markButton()).not.toBeInTheDocument()

    act(() =>
      markRemoteUpdate('10', {
        by: 'user',
        name: 'Ann',
        translationChanged: true,
      }),
    )
    fireEvent.click(markButton())

    expect(screen.getByRole('tooltip')).toHaveTextContent('Updated by Ann')
    expect(SegmentActions.setOpenSegment).not.toHaveBeenCalled()
  })

  test('clears the mark when the segment is opened', () => {
    markRemoteUpdate('10', {by: 'other'})
    const {rerender} = renderSegment(makeSegment())
    expect(markButton()).toBeInTheDocument()

    const opened = makeSegment({opened: true})
    rerender(
      <Segment
        segment={opened}
        segImmutable={fromJS(opened)}
        isReview={false}
        guessTagActive={false}
        speechToTextActive={false}
        files={{}}
      />,
    )

    expect(markButton()).not.toBeInTheDocument()
    expect(getRemoteUpdate('10')).toBeUndefined()
  })
})

describe('Segment opened in revision before it is translated', () => {
  beforeEach(() => {
    window.React = React
    window.config = {
      id_job: 2,
      basepath: '/',
      password: 'test',
      isReview: true,
      project_completion_feature_enabled: false,
      segmentFilterEnabled: false,
      source_code: 'en-US',
      target_code: 'it-IT',
      isSourceRTL: false,
      isTargetRTL: false,
      tag_projection_languages: '{}',
    }
    mockIsReadonlySegment.mockReset()
    ModalsActions.showModalComponent.mockClear()
    ModalsActions.onCloseModal.mockClear()
  })

  test('offers to open the next translated segment', async () => {
    renderSegment(makeSegment({status: 'NEW'}), {isReview: true})

    act(() => mockSegmentStoreListeners.OPEN_SEGMENT('10'))

    await waitFor(() =>
      expect(ModalsActions.showModalComponent).toHaveBeenCalledWith(
        'ConfirmMessageModal',
        expect.objectContaining({
          cancelText: 'Close',
          successText: 'Open next translated segment',
        }),
        'Segment not translated yet',
      ),
    )

    const [, props] = ModalsActions.showModalComponent.mock.calls[0]
    props.successCallback()
    expect(SegmentActions.gotoNextTranslatedSegment).toHaveBeenCalledWith('10')
  })

  test('warns that there is nothing to revise when no segment is translated', async () => {
    CatToolStore.getProgress.mockReturnValueOnce({raw: {translated: 0}})
    renderSegment(makeSegment({status: 'NEW'}), {isReview: true})

    act(() => mockSegmentStoreListeners.OPEN_SEGMENT('10'))

    await waitFor(() =>
      expect(ModalsActions.showModalComponent).toHaveBeenCalledWith(
        WarningModal,
        expect.objectContaining({
          text: 'There are no translated segments to revise in this job.',
          successText: 'Ok',
        }),
        'No segments to revise',
      ),
    )

    const [, props] = ModalsActions.showModalComponent.mock.calls[0]
    props.successCallback()
    expect(ModalsActions.onCloseModal).toHaveBeenCalledTimes(1)
  })
})
