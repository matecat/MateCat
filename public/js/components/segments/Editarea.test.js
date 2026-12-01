import React from 'react'
import {render, act, fireEvent, screen} from '@testing-library/react'

// ---------------------------------------------------------------------------
// Mocks: only side-effecting collaborators (stores, flux actions, broadcast
// channel, lexiqa engine). draft-js and DraftMatecatUtils are used for real so
// the editor state transitions under test are the production ones.
// ---------------------------------------------------------------------------

const segmentStoreListeners = {}

// Holds the props object the tag decorator was built with. That object is
// seeded once behind a lazy-init guard, so it is the same object production
// keeps calling for the life of the component — which is what makes calling it
// again, after the segment has changed, a meaningful staleness check.
// The stand-in keeps the `tag-container` class so the tests that count rendered
// tag entities are unaffected.
let mockTagProps = null

jest.mock('./TagEntity/TagEntity.component', () => ({
  __esModule: true,
  default: (props) => {
    mockTagProps = props
    return <span className="tag-container">{props.children}</span>
  },
}))

jest.mock('../../stores/SegmentStore', () => ({
  __esModule: true,
  default: {
    addListener: jest.fn(),
    removeListener: jest.fn(),
  },
}))

jest.mock('../../actions/SegmentActions', () => ({
  __esModule: true,
  default: {
    updateTranslation: jest.fn(),
    startSegmentQACheck: jest.fn(),
    focusTags: jest.fn(),
    highlightTags: jest.fn(),
    editAreaChanged: jest.fn(),
    getSegmentsQa: jest.fn(),
  },
}))

jest.mock('../../stores/CatToolStore', () => ({
  __esModule: true,
  default: {
    getCurrentProjectTemplate: jest.fn(() => ({
      characterCounterCountTags: false,
    })),
    getHaveKeysGlossary: jest.fn(() => false),
    isTagsCompressed: jest.fn(() => false),
    addListener: jest.fn(),
    removeListener: jest.fn(),
    getJobFilesInfo: jest.fn(() => ({})),
    getJobMetadata: jest.fn(() => ({})),
    getJobTmKeys: jest.fn(() => []),
    getProgress: jest.fn(() => ({})),
    setCurrentProjectTemplate: jest.fn(),
  },
}))

jest.mock('../../utils/lxq.main', () => ({
  __esModule: true,
  default: {
    getRanges: jest.fn(() => []),
  },
}))

jest.mock('../../utils/contextPreviewChannel', () => ({
  __esModule: true,
  default: {
    sendMessage: jest.fn(),
  },
}))

jest.mock('../../utils/segmentUtils', () => ({
  __esModule: true,
  default: {
    checkCurrentSegmentTPEnabled: jest.fn(() => false),
  },
}))

jest.mock('../../utils/commonUtils', () => ({
  __esModule: true,
  default: {
    DetectTripleClick: jest.fn(function DetectTripleClick(element, callback) {
      this.element = element
      this.callback = callback
    }),
  },
}))

import Editarea from './Editarea'
import SegmentStore from '../../stores/SegmentStore'
import SegmentActions from '../../actions/SegmentActions'
import CatToolStore from '../../stores/CatToolStore'
import LexiqaUtils from '../../utils/lxq.main'
import ContextPreviewChannel from '../../utils/contextPreviewChannel'
import SegmentUtils from '../../utils/segmentUtils'
import {SegmentContext} from './SegmentContext'
import {setTagSignatureMiddleware} from './utils/DraftMatecatUtils/tagModel'
import DraftMatecatUtils from './utils/DraftMatecatUtils'
import {
  readSegmentClipboard,
  segmentClipboardHtml,
} from '../segmentView/segmentModel'
import SegmentConstants from '../../constants/SegmentConstants'
import EditAreaConstants from '../../constants/EditAreaConstants'

const ZWSP = String.fromCharCode(parseInt('200B', 16))

// ---------------------------------------------------------------------------
// Fixtures / helpers
// ---------------------------------------------------------------------------

/**
 * The editor encodes every literal space as a `space` tag entity rendered as
 * `ZWSP + middot + ZWSP`, so the rendered text never matches the source string
 * verbatim. This turns the rendered text back into readable plain text.
 */
const normalize = (text) => text.split(ZWSP).join('').split('·').join(' ')

/** Builds a Selection stub complete enough for draft-js internals. */
/** A blacklist entry shaped the way QaCheckBlacklistHighlight expects. */
function makeSegment(overrides = {}) {
  return {
    sid: '12-1',
    icu: false,
    opened: true,
    muted: false,
    inSearch: false,
    currentInSearch: false,
    currentInSearchIndex: 0,
    searchParams: {},
    occurrencesInSearch: {occurrences: []},
    qaBlacklistGlossary: undefined,
    lexiqa: undefined,
    lxqDecodedTranslation: '',
    sourceTagMap: [],
    targetTagMap: [],
    missingTagsInTarget: [],
    warnings: {},
    tagMismatch: {},
    openSplit: false,
    translation: 'Ciao mondo',
    decodedTranslation: 'Ciao mondo',
    ...overrides,
  }
}

function renderEditarea({
  segment = makeSegment(),
  translation = segment.translation,
  context = {readonly: false, locked: false},
  updateCounter = jest.fn(),
  toggleFormatMenu = jest.fn(),
} = {}) {
  const ref = React.createRef()
  const tree = (seg, trans) => (
    <SegmentContext.Provider value={context}>
      <Editarea
        ref={ref}
        segment={seg}
        translation={trans}
        updateCounter={updateCounter}
        toggleFormatMenu={toggleFormatMenu}
      />
    </SegmentContext.Provider>
  )
  const utils = render(tree(segment, translation))
  return {
    ...utils,
    instance: ref.current,
    updateCounter,
    toggleFormatMenu,
    /** Re-renders with a different segment, then drains deferred work. */
    update: (nextSegment, nextTranslation = nextSegment.translation) => {
      utils.rerender(tree(nextSegment, nextTranslation))
      flush()
    },
  }
}

/** Runs every pending timer + microtask inside act(). */
function flush(ms = 1500) {
  act(() => {
    jest.advanceTimersByTime(ms)
  })
}

/** Mounts and drains the deferred componentDidMount work. */
function mountEditarea(options) {
  const view = renderEditarea(options)
  flush()
  return view
}

/** Minimal synthetic keyboard event accepted by KeyBindingUtil. */
/** Replaces window.getSelection with a controllable stub. */
let restoreSelection

beforeEach(() => {
  jest.useFakeTimers()
  jest.clearAllMocks()
  Object.keys(segmentStoreListeners).forEach(
    (k) => delete segmentStoreListeners[k],
  )
  global.config = {
    id_job: 2,
    target_code: 'it-IT',
    source_code: 'en-US',
    isTargetRTL: false,
    isSourceRTL: false,
  }
  CatToolStore.getCurrentProjectTemplate.mockReturnValue({
    characterCounterCountTags: false,
  })
  CatToolStore.getHaveKeysGlossary.mockReturnValue(false)
  SegmentUtils.checkCurrentSegmentTPEnabled.mockReturnValue(false)
  LexiqaUtils.getRanges.mockReturnValue([])
  jest.spyOn(console, 'log').mockImplementation(() => {})
})

afterEach(() => {
  if (restoreSelection) {
    restoreSelection()
    restoreSelection = undefined
  }
  setTagSignatureMiddleware('space', undefined)
  jest.runOnlyPendingTimers()
  jest.useRealTimers()
  jest.restoreAllMocks()
})

// ---------------------------------------------------------------------------
// Mount / render
// ---------------------------------------------------------------------------

describe('Editarea rendering', () => {
  test('renders the edit area wrapper with sid based identifiers', () => {
    const {container} = mountEditarea()

    const wrapper = editAreaWrapper(container, '12-1')
    expect(wrapper).not.toBeNull()
    expect(wrapper).toHaveAttribute('data-sid', '12-1')
    expect(wrapper.className).toBe('targetarea editarea')
    expect(wrapper).toHaveAttribute('lang', 'it-IT')
  })

  test('uses the "area" class instead of "editarea" when locked', () => {
    const {container} = mountEditarea({
      context: {readonly: false, locked: true},
    })

    expect(targetArea(container).className).toBe('targetarea area')
  })

  test('uses the "area" class when the context is readonly', () => {
    const {container} = mountEditarea({
      context: {readonly: true, locked: false},
    })

    expect(targetArea(container).className).toBe('targetarea area')
  })

  test('renders the translation text inside the draft editor', () => {
    const {container} = mountEditarea({translation: 'Ciao mondo'})

    expect(normalize(container.textContent)).toContain('Ciao mondo')
  })

  test('marks the draft editor readonly when the segment is not opened', () => {
    const {container} = mountEditarea({
      segment: makeSegment({opened: false}),
    })

    expect(editableNode(container)).toHaveAttribute('contenteditable', 'false')
  })

  test('marks the draft editor readonly when the segment is muted', () => {
    const {container} = mountEditarea({
      segment: makeSegment({muted: true}),
    })

    expect(editableNode(container)).toHaveAttribute('contenteditable', 'false')
  })

  test('renders RTL alignment when the target language is RTL', () => {
    global.config.isTargetRTL = true

    const {container} = mountEditarea()

    expect(editorNode(container)).not.toBeNull()
  })
})

describe('Editarea character counter on mount', () => {
  test('counts the translation without tags by default', () => {
    const {updateCounter} = mountEditarea({translation: 'Ciao mondo'})

    expect(updateCounter).toHaveBeenCalledWith(10)
  })

  test('counts tags as characters when the template asks for it', () => {
    CatToolStore.getCurrentProjectTemplate.mockReturnValue({
      characterCounterCountTags: true,
    })

    const {updateCounter} = mountEditarea({
      translation: 'Ciao <g id="1">mondo</g>',
    })

    expect(updateCounter).toHaveBeenCalled()
    expect(updateCounter.mock.calls[0][0]).toBeGreaterThan(0)
  })

  test('strips tags from the initial translation when tag projection is enabled', () => {
    SegmentUtils.checkCurrentSegmentTPEnabled.mockReturnValue(true)

    const {container} = mountEditarea({
      translation: 'Ciao <g id="1">mondo</g>',
    })

    expect(SegmentUtils.checkCurrentSegmentTPEnabled).toHaveBeenCalled()
    expect(container).toHaveTextContent(/Ciao/)
  })
})

// ---------------------------------------------------------------------------
// Lifecycle
// ---------------------------------------------------------------------------

describe('Editarea lifecycle', () => {
  const EDITAREA_EVENTS = [
    SegmentConstants.REPLACE_TRANSLATION,
    EditAreaConstants.REPLACE_SEARCH_RESULTS,
    EditAreaConstants.COPY_GLOSSARY_IN_EDIT_AREA,
    SegmentConstants.REFRESH_TAG_MAP,
    SegmentConstants.CHANGE_CHARACTERS_COUNTER_RULES,
  ]

  test('removes its five store listeners on unmount', () => {
    const {unmount} = mountEditarea()

    unmount()

    const own = SegmentStore.removeListener.mock.calls.filter(([event]) =>
      EDITAREA_EVENTS.includes(event),
    )
    expect(own.map(([event]) => event)).toEqual(EDITAREA_EVENTS)
  })

  test('pushes the translation to the store on mount', () => {
    mountEditarea({translation: 'Ciao mondo'})

    expect(SegmentActions.updateTranslation).toHaveBeenCalled()
    expect(SegmentActions.startSegmentQACheck).toHaveBeenCalled()
    expect(ContextPreviewChannel.sendMessage).toHaveBeenCalledWith(
      expect.objectContaining({type: 'updateTranslation', sid: '12-1'}),
    )
  })

  test('reports a zero counter when the editor is empty', () => {
    const {updateCounter} = mountEditarea({translation: ''})

    expect(updateCounter).toHaveBeenCalledWith(0)
  })

  test('does not push an empty translation to the store on mount', () => {
    mountEditarea({
      segment: makeSegment({translation: '', decodedTranslation: ''}),
    })

    expect(SegmentActions.updateTranslation).not.toHaveBeenCalled()
  })

  test('pushes an emptied target to the store', () => {
    mountEditarea({
      segment: makeSegment({translation: 'a', decodedTranslation: 'a'}),
    })
    SegmentActions.updateTranslation.mockClear()
    const [, replaceTranslation] = SegmentStore.addListener.mock.calls.find(
      ([event]) => event === SegmentConstants.REPLACE_TRANSLATION,
    )

    act(() => {
      replaceTranslation('12-1', '')
    })
    flush()

    // Left out, the store kept the last character: the confirm buttons stayed enabled and
    // confirming saved that character
    expect(SegmentActions.updateTranslation).toHaveBeenLastCalledWith(
      '12-1',
      '',
      '',
      expect.anything(),
      expect.anything(),
      expect.anything(),
    )
  })
})

// ---------------------------------------------------------------------------
// getSearchParams
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Translation replacement
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Decorators
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// myKeyBindingFn
// ---------------------------------------------------------------------------

// A source tag map with one entry, so the tag menu has something to suggest —
// `toggle-tag-menu` is a no-op when the segment has no source tags.
const SOURCE_TAG_MAP = [
  {
    type: 'g',
    data: {id: '1', name: 'g', encodedText: '&lt;g id="1"&gt;'},
    offset: 0,
    length: 1,
  },
]

function mountWithSourceTags(segmentOverrides = {}) {
  return mountEditarea({
    segment: makeSegment({sourceTagMap: SOURCE_TAG_MAP, ...segmentOverrides}),
  })
}

// DraftJS renders a bare contenteditable with no accessible role, and its tags
// are decorator spans, so the editor's internals can only be reached by
// selector. Every such lookup lives here, which keeps the rule exemption in one
// place instead of scattered across the tests.
/* eslint-disable testing-library/no-node-access */
const editorNode = (container) =>
  container.querySelector('.public-DraftEditor-content')
const tagBox = (container) => container.querySelector('.tag-box')
const editAreaWrapper = (container, sid) =>
  container.querySelector(`#segment-${sid}-editarea`)
const targetArea = (container) => container.querySelector('.targetarea')
const editableNode = (container) => container.querySelector('[contenteditable]')
// TagBox renders its own .tag-container heading, so scope the lookup to the
// draft content itself.
const tagEntities = (container) =>
  container.querySelectorAll('.public-DraftEditor-content .tag-container')
/* eslint-enable testing-library/no-node-access */

/**
 * Presses a key on the editor the way a user does, so the event travels through
 * DraftJS's own keyBindingFn/handleKeyCommand wiring rather than being invoked
 * directly on the component.
 */
function pressKey(container, key) {
  // fireEvent already wraps in act, and flush() wraps the timer advance.
  fireEvent.keyDown(editorNode(container), key)
  flush()
}

/**
 * jsdom implements Range but not `Range.prototype.getBoundingClientRect`, which
 * Editarea calls to position the tag menu. Without it every tag-menu path
 * throws before the menu can open — which is why reaching those behaviours used
 * to require calling methods on the instance. Patching the gap is test-side
 * setup; the component is untouched.
 */
function useRangeRectPolyfill() {
  let original
  beforeAll(() => {
    original = Range.prototype.getBoundingClientRect
    Range.prototype.getBoundingClientRect = () => ({
      x: 0,
      y: 0,
      left: 0,
      right: 0,
      top: 0,
      bottom: 0,
      width: 0,
      height: 0,
    })
  })
  afterAll(() => {
    Range.prototype.getBoundingClientRect = original
  })
}

describe('tag menu keyboard shortcuts', () => {
  useRangeRectPolyfill()

  test('alt + t opens the tag menu', () => {
    const {container} = mountWithSourceTags()
    expect(tagBox(container)).not.toBeVisible()

    pressKey(container, {keyCode: 84, key: 't', altKey: true})

    expect(tagBox(container)).toBeVisible()
  })

  test('the mac option-t glyph also opens the tag menu', () => {
    const {container} = mountWithSourceTags()

    pressKey(container, {key: '™', altKey: true})

    expect(tagBox(container)).toBeVisible()
  })

  test('alt + shift + t does not open the tag menu', () => {
    const {container} = mountWithSourceTags()

    pressKey(container, {keyCode: 84, key: 'T', altKey: true, shiftKey: true})

    expect(tagBox(container)).not.toBeVisible()
  })

  test('typing "<" opens the tag menu', () => {
    const {container} = mountWithSourceTags()

    pressKey(container, {key: '<'})

    expect(tagBox(container)).toBeVisible()
  })

  test('escape closes an open tag menu', () => {
    const {container} = mountWithSourceTags()
    pressKey(container, {keyCode: 84, key: 't', altKey: true})
    expect(tagBox(container)).toBeVisible()

    pressKey(container, {key: 'Escape', keyCode: 27})

    expect(tagBox(container)).not.toBeVisible()
  })

  test('the tag menu stays closed when the segment has no source tags', () => {
    const {container} = mountEditarea({
      segment: makeSegment({sourceTagMap: []}),
    })

    pressKey(container, {keyCode: 84, key: 't', altKey: true})

    expect(tagBox(container)).not.toBeVisible()
  })
})

describe('tag insertion keyboard shortcuts', () => {
  const tagCount = (container) => tagEntities(container).length

  test('tab inserts a tab tag and shift + tab does not', () => {
    const {container} = mountEditarea({translation: 'ciao'})
    expect(tagCount(container)).toBe(0)

    pressKey(container, {key: 'Tab'})
    expect(tagCount(container)).toBe(1)

    pressKey(container, {key: 'Tab', shiftKey: true})
    expect(tagCount(container)).toBe(1)
  })

  test('space inserts a space tag when the space signature is enabled', () => {
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {code: 'Space', key: ' '})

    expect(tagCount(container)).toBe(1)
  })

  test('space does not insert a space tag when the signature is disabled', () => {
    setTagSignatureMiddleware('space', () => false)
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {code: 'Space', key: ' '})

    expect(tagCount(container)).toBe(0)
  })

  test('ctrl + shift + space inserts a nbsp tag', () => {
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {key: ' ', ctrlKey: true, shiftKey: true})

    expect(tagCount(container)).toBe(1)
  })

  test('alt + space on a chromebook inserts a nbsp tag', () => {
    const userAgent = jest
      .spyOn(window.navigator, 'userAgent', 'get')
      .mockReturnValue('Mozilla/5.0 (X11; CrOS x86_64)')
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {key: ' ', altKey: true})

    expect(tagCount(container)).toBe(1)
    userAgent.mockRestore()
  })

  test('alt + space off a chromebook does not insert a nbsp tag', () => {
    const userAgent = jest
      .spyOn(window.navigator, 'userAgent', 'get')
      .mockReturnValue('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)')
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {key: ' ', altKey: true})

    expect(tagCount(container)).toBe(0)
    userAgent.mockRestore()
  })

  test('ctrl + alt + space inserts a word joiner tag', () => {
    const {container} = mountEditarea({translation: 'ciao'})

    pressKey(container, {key: ' ', ctrlKey: true, altKey: true})

    expect(tagCount(container)).toBe(1)
  })
})

// Caret navigation around tag entities is deliberately not covered here.
//
// The behaviour only exists relative to a caret sitting next to an entity, and
// jsdom cannot produce one: DraftJS derives its selection in `editOnSelect` by
// reading `window.getSelection()` and mapping the DOM nodes back through their
// `data-offset-key` attributes, and a synthetic Range + `select` event does not
// survive that mapping — the editor's selection is left untouched (verified).
//
// The tests that used to live here worked around it by calling
// `instance.setState({editorState: EditorState.forceSelection(...)})` to place
// the caret, which is the component carrying a `setState` escape hatch purely
// so its own tests can drive it. What they bought was thin: of their three
// assertions, two accepted either outcome (`expect(['right-nav', undefined])
// .toContain(command)`, and a `typeof command === 'string' || command ===
// undefined` tautology) and only the backspace-on-an-entity one could fail at
// all — `myKeyBindingFn` never returns 'right-nav'/'left-nav' in the first
// place; those are handleKeyCommand cases.
//
// Covering this properly needs a real browser (Playwright), not a stronger
// mock.

// ---------------------------------------------------------------------------
// handleKeyCommand
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Tag menu
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// onChange
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// DOM event handlers
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Clipboard
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Drag and drop
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Entity interaction
// ---------------------------------------------------------------------------

// ---------------------------------------------------------------------------
// Formatting and missing tags
// ---------------------------------------------------------------------------

describe('formatSelection', () => {
  test('does nothing when the selection is collapsed', () => {
    const {instance} = mountEditarea()
    const before = instance.state.editorState

    act(() => {
      instance.formatSelection('uppercase')
    })

    expect(instance.state.editorState).toBe(before)
  })
})

describe('addMissingSourceTagsToTarget', () => {
  test('appends every missing tag and refreshes the qa checks', () => {
    const sourceTag = {
      type: 'g',
      data: {
        id: '1',
        name: 'g',
        encodedText: '&lt;g id="1"&gt;',
        placeholder: '<g id="1">',
      },
      offset: 0,
      length: 1,
    }
    const {instance} = mountEditarea({
      segment: makeSegment({
        missingTagsInTarget: [sourceTag],
        targetTagMap: [],
      }),
    })
    SegmentActions.updateTranslation.mockClear()

    act(() => {
      instance.addMissingSourceTagsToTarget()
    })
    flush()

    expect(SegmentActions.updateTranslation).toHaveBeenCalled()
    expect(SegmentActions.getSegmentsQa).toHaveBeenCalled()
  })
})

// ---------------------------------------------------------------------------
// componentDidUpdate
// ---------------------------------------------------------------------------

describe('componentDidUpdate', () => {
  test('moves the focus to the end when the segment gets opened', () => {
    const closed = makeSegment({opened: false})
    const ref = React.createRef()
    const {rerender} = render(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={closed}
          translation={closed.translation}
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    rerender(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={makeSegment({opened: true})}
          translation={closed.translation}
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    expect(ref.current.state.editorState.getSelection().getHasFocus()).toBe(
      true,
    )
  })

  test('collapses the selection to the end when the segment gets closed', () => {
    const ref = React.createRef()
    const {rerender} = render(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={makeSegment({opened: true})}
          translation="Ciao mondo"
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    rerender(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={makeSegment({opened: false})}
          translation="Ciao mondo"
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    expect(ref.current.state.editorState.getSelection().isCollapsed()).toBe(
      true,
    )
  })

  test('re-encodes the translation when the source tag map arrives', () => {
    const ref = React.createRef()
    const {rerender} = render(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={makeSegment()}
          translation='Ciao <g id="1">mondo</g>'
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    const sourceTagMap = [
      {
        type: 'g',
        data: {id: '1', name: 'g', encodedText: '&lt;g id="1"&gt;'},
        offset: 0,
        length: 1,
      },
    ]
    rerender(
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <Editarea
          ref={ref}
          segment={makeSegment({sourceTagMap})}
          translation='Ciao <g id="1">mondo</g>'
          updateCounter={jest.fn()}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>,
    )
    flush()

    expect(ref.current.state.previousSourceTagMap).toEqual(sourceTagMap)
  })
})

// ---------------------------------------------------------------------------
// Entity decorator strategy
// ---------------------------------------------------------------------------

describe('tag entity decoration', () => {
  const entities = tagEntities

  test('renders a tag entity component for encoded tags', () => {
    const {container} = mountEditarea({
      translation: 'Ciao <g id="1">mondo</g>',
    })

    expect(entities(container).length).toBeGreaterThan(0)
  })

  test('leaves untagged text undecorated', () => {
    // no spaces: every literal space is itself encoded as a space tag entity
    const {container} = mountEditarea({translation: 'Ciao'})

    expect(entities(container)).toHaveLength(0)
  })
})

// The ref Editarea exposes is production API, not test scaffolding: three
// components reach through it, and each of their own test suites passes a
// hand-made `editArea` stub instead of a real instance. Nothing else checks
// that the real handle still satisfies them, so this does — and it is the
// contract that has to survive any narrowing of the exposed surface.
//
//   SegmentTarget.js          editArea.addMissingSourceTagsToTarget
//   SegmentTargetToolbar.js   editArea.formatSelection('uppercase' | ...)
//   AiAlternatives.js         editArea?.state?.editorState
//   AiAlternatives.js         editArea?.editAreaRef.contains(...)
//
// Note the last two: neither `editAreaRef` nor `formatSelection` is reached
// through optional chaining at the call site, so they must always be present
// on a mounted instance, not merely usually.
describe('Editarea production ref surface', () => {
  test('exposes addMissingSourceTagsToTarget for SegmentTarget', () => {
    const {instance} = mountEditarea({translation: 'Ciao'})

    expect(typeof instance.addMissingSourceTagsToTarget).toBe('function')
  })

  test('exposes formatSelection for SegmentTargetToolbar', () => {
    const {instance} = mountEditarea({translation: 'Ciao'})

    expect(typeof instance.formatSelection).toBe('function')
  })

  test('exposes state.editorState for AiAlternatives', () => {
    const {instance} = mountEditarea({translation: 'Ciao'})

    expect(instance.state).toBeDefined()
    expect(typeof instance.state.editorState.getSelection).toBe('function')
    expect(typeof instance.state.editorState.getCurrentContent).toBe('function')
  })

  test('exposes editAreaRef as a live DOM node for AiAlternatives', () => {
    const {instance} = mountEditarea({translation: 'Ciao'})

    expect(instance.editAreaRef).toBeInstanceOf(HTMLElement)
    // AiAlternatives uses this to decide whether focus sits inside the editor,
    // so the call has to work on a real node rather than return a useful value
    // here — the editor holds focus once mounted.
    expect(instance.editAreaRef.contains(document.body)).toBe(false)
    // The point of this assertion is that the exposed ref is a real DOM node,
    // which cannot be checked without touching one.
    // eslint-disable-next-line testing-library/no-node-access
    expect(typeof instance.editAreaRef.contains(document.activeElement)).toBe(
      'boolean',
    )
  })
})

// ---------------------------------------------------------------------------
// Stale-closure guards
// ---------------------------------------------------------------------------
//
// The handlers below are registered with the store ONCE, in a mount-only
// effect, so whatever function object is read at mount is kept for the life of
// the component. They must still see the CURRENT props when they fire later.
//
// Each guard re-renders with a different segment first, then fires the handler
// that was registered at mount. If a handler closed over the props it was
// created with, it compares against the old sid and silently does nothing —
// which is the defect that shipped in 71cd271, where a once-built callback kept
// returning first-render data.
//
// These are the safety net for converting the remaining useRef-wrapped methods
// into plain per-render closures: a conversion that freezes one of these paths
// fails here instead of in production.
describe('frozen call sites see the current props', () => {
  const OTHER = '12-2'

  /** The handler the component registered for `event` at mount. */
  const listenerFor = (event) => {
    const call = SegmentStore.addListener.mock.calls.find(
      ([registered]) => registered === event,
    )
    if (!call) throw new Error(`no listener registered for ${event}`)
    return call[1]
  }

  function renderThenSwapSegment(overrides = {}) {
    const first = makeSegment({sid: '12-1', translation: 'uno'})
    const view = renderEditarea({segment: first, translation: 'uno'})
    flush()
    const second = makeSegment({sid: OTHER, translation: 'due', ...overrides})
    view.update(second, 'due')
    return view
  }

  test('REPLACE_TRANSLATION applies to the segment rendered now', () => {
    const {container} = renderThenSwapSegment()

    act(() => {
      listenerFor(SegmentConstants.REPLACE_TRANSLATION)(OTHER, 'tre')
    })
    flush()

    expect(container).toHaveTextContent(/tre/)
  })

  test('REPLACE_TRANSLATION ignores the segment that was mounted first', () => {
    const {container} = renderThenSwapSegment()

    act(() => {
      listenerFor(SegmentConstants.REPLACE_TRANSLATION)('12-1', 'stale')
    })
    flush()

    expect(container).not.toHaveTextContent(/stale/)
  })

  test('REFRESH_TAG_MAP re-encodes against the segment rendered now', () => {
    const {container} = renderThenSwapSegment({
      translation: 'due <g id="1">tag</g>',
      sourceTagMap: [
        {
          type: 'g',
          data: {id: '1', name: 'g', encodedText: '&lt;g id="1"&gt;'},
          offset: 0,
          length: 1,
        },
      ],
    })

    act(() => {
      listenerFor(SegmentConstants.REFRESH_TAG_MAP)()
    })
    flush()

    expect(container).toHaveTextContent(/tag/)
  })

  test('CHANGE_CHARACTERS_COUNTER_RULES recounts the segment rendered now', () => {
    const {updateCounter} = renderThenSwapSegment()
    updateCounter.mockClear()

    act(() => {
      listenerFor(SegmentConstants.CHANGE_CHARACTERS_COUNTER_RULES)()
    })
    flush()

    expect(updateCounter).toHaveBeenCalled()
  })
})

// The tag decorator's props object is seeded once, behind a lazy-init guard, so
// every callback on it is frozen relative to render while TagEntity keeps
// calling them for the life of the segment. This is the same site whose stale
// closure stopped missing tags turning red in SegmentSource (fixed in
// 71cd271), and it is why getSearchParams and onEntityClick are still stable
// closures rather than plain per-render ones.
describe('the tag decorator sees the current segment', () => {
  const TAG_MAP = [
    {
      type: 'g',
      data: {id: '1', name: 'g', encodedText: '&lt;g id="1"&gt;'},
      offset: 0,
      length: 1,
    },
  ]

  function renderWithTag() {
    const first = makeSegment({
      sid: '12-1',
      translation: 'uno <g id="1">tag</g>',
      sourceTagMap: TAG_MAP,
    })
    const view = renderEditarea({
      segment: first,
      translation: first.translation,
    })
    flush()
    return view
  }

  test('getSearchParams follows the segment rendered now', () => {
    const view = renderWithTag()
    expect(mockTagProps).not.toBeNull()
    expect(mockTagProps.getSearchParams()).toMatchObject({active: false})

    view.update(
      makeSegment({
        sid: '12-1',
        translation: 'uno <g id="1">tag</g>',
        sourceTagMap: TAG_MAP,
        inSearch: true,
        searchParams: {target: 'uno'},
        occurrencesInSearch: {occurrences: [{}]},
        currentInSearch: true,
      }),
    )

    expect(mockTagProps.getSearchParams()).toMatchObject({active: true})
  })

  test('getUpdatedSegmentInfo follows the segment rendered now', () => {
    const view = renderWithTag()
    expect(mockTagProps.getUpdatedSegmentInfo()).toMatchObject({sid: '12-1'})

    view.update(
      makeSegment({
        sid: '12-9',
        translation: 'uno <g id="1">tag</g>',
        sourceTagMap: TAG_MAP,
      }),
    )

    expect(mockTagProps.getUpdatedSegmentInfo()).toMatchObject({sid: '12-9'})
  })
})

// Editarea takes four props from SegmentTarget, and toggleFormatMenu is the one
// it never reads as `props.toggleFormatMenu` — it pulls it out of
// liveRef.current.props by destructuring, which is why a sweep looking for
// dot-access missed it and the destructured signature dropped it in 3c8aa2849c.
//
// With the prop missing, every mouse-up in the target threw before it could
// report the selection, so the format menu never appeared and the AI
// alternatives button never activated. The whole suite passed regardless: the
// old tests never fired a mouse-up at the editor.
// jsdom gives Draft no real selection, so the slice of it is stubbed: what is
// checked here is that copy, cut and drag all put it on the event the same way.
describe('copy, cut and drag carry the raw segment slice', () => {
  const slice = {raw: 'Ciao <x id="1"/>', text: 'Ciao 1x'}

  const fakeDataTransfer = () => {
    const data = {}
    return {
      data,
      clearData: jest.fn(),
      setData: jest.fn((type, value) => (data[type] = value)),
    }
  }

  test.each([
    ['copy', 'clipboardData'],
    ['cut', 'clipboardData'],
    ['dragStart', 'dataTransfer'],
  ])('%s writes the slice and its plain text', (event, field) => {
    jest.spyOn(DraftMatecatUtils, 'getSegmentSlice').mockReturnValue(slice)
    const {container} = mountEditarea({translation: 'Ciao'})
    const transfer = fakeDataTransfer()

    fireEvent[event](editorNode(container), {[field]: transfer})

    expect(transfer.data['text/plain']).toBe('Ciao 1x')
    expect(readSegmentClipboard(transfer.data['text/html'])).toBe(
      'Ciao <x id="1"/>',
    )
  })

  test('a copy of nothing writes nothing', () => {
    jest.spyOn(DraftMatecatUtils, 'getSegmentSlice').mockReturnValue(null)
    const {container} = mountEditarea({translation: 'Ciao'})
    const clipboardData = fakeDataTransfer()

    fireEvent.copy(editorNode(container), {clipboardData})

    expect(clipboardData.setData).not.toHaveBeenCalled()
  })
})

describe('the format menu follows the selection', () => {
  test('mouse up reports whether anything is selected', () => {
    const {container, toggleFormatMenu} = mountEditarea({translation: 'ciao'})

    fireEvent.mouseUp(editorNode(container))

    expect(toggleFormatMenu).toHaveBeenCalledWith(expect.any(Boolean))
  })

  test('blurring the editor closes the format menu', () => {
    const {container, toggleFormatMenu} = mountEditarea({translation: 'ciao'})
    toggleFormatMenu.mockClear()

    fireEvent.blur(editorNode(container))

    expect(toggleFormatMenu).toHaveBeenCalledWith(false)
  })
})

// ---------------------------------------------------------------------------
// Which interactions schedule a store sync
//
// The handlers are deliberately split. Some pass `setState` a callback that
// runs `updateTranslationDebounced()`; others replace `editorState` with no
// callback at all. That split is behaviour, not an oversight: moving the caret
// must not push a translation to the store, or every arrow key would queue a
// save and a QA check.
//
// Note the two routes to the tag menu disagree, and correctly so. `<` types a
// character before opening the menu, so it syncs; `Alt+T` opens the same menu
// without touching the content, so it does not.
//
// Decomposing this component replaces the `setState(partial, callback)` shim
// with a reducer plus effects. An effect keyed on `editorState` alone would
// fire for every case below, including the ones that must stay silent, so the
// split is pinned here before that change lands.
// ---------------------------------------------------------------------------
describe('store sync scheduling', () => {
  useRangeRectPolyfill()

  const syncCount = () => SegmentActions.updateTranslation.mock.calls.length

  /** Mounts, then discards the sync the mount effect performs on its own. */
  const settled = (mount) => {
    const view = mount()
    flush()
    SegmentActions.updateTranslation.mockClear()
    return view
  }

  // `SOURCE_TAG_MAP` carries no `data.placeholder`, which `insertTag` needs for
  // its offset arithmetic. Tests that only open the menu never reach that line;
  // accepting a suggestion does.
  const ACCEPTABLE_TAG = [
    {
      type: 'g',
      data: {
        id: '1',
        name: 'g',
        encodedText: '&lt;g id="1"&gt;',
        placeholder: '<g id="1">',
      },
      offset: 0,
      length: 1,
    },
  ]

  /** Mounts with source tags and the menu already open, via the silent route. */
  const withMenuOpen = () => {
    const view = settled(() =>
      mountWithSourceTags({sourceTagMap: ACCEPTABLE_TAG}),
    )
    pressKey(view.container, {key: 't', altKey: true})
    flush()
    expect(tagBox(view.container)).toBeVisible()
    SegmentActions.updateTranslation.mockClear()
    return view
  }

  describe('stays silent', () => {
    test('moving the caret left', () => {
      const {container} = settled(() =>
        mountEditarea({translation: 'ciao mondo'}),
      )

      pressKey(container, {key: 'ArrowLeft'})
      flush()

      expect(syncCount()).toBe(0)
    })

    test('moving the caret right', () => {
      const {container} = settled(() =>
        mountEditarea({translation: 'ciao mondo'}),
      )

      pressKey(container, {key: 'ArrowRight'})
      flush()

      expect(syncCount()).toBe(0)
    })

    test('opening the tag menu without typing', () => {
      const {container} = settled(() => mountWithSourceTags())

      pressKey(container, {key: 't', altKey: true})
      flush()

      expect(tagBox(container)).toBeVisible()
      expect(syncCount()).toBe(0)
    })

    test('closing the tag menu', () => {
      const {container} = withMenuOpen()

      pressKey(container, {key: 'Escape'})
      flush()

      expect(tagBox(container)).not.toBeVisible()
      expect(syncCount()).toBe(0)
    })

    test('moving the tag menu selection', () => {
      const {container} = withMenuOpen()

      pressKey(container, {key: 'ArrowDown'})
      flush()

      expect(syncCount()).toBe(0)
    })
  })

  describe('schedules a sync', () => {
    test('opening the tag menu by typing the trigger character', () => {
      const {container} = settled(() => mountWithSourceTags())

      pressKey(container, {key: '<'})
      flush()

      expect(syncCount()).toBeGreaterThan(0)
    })

    test('inserting a tab tag', () => {
      const {container} = settled(() => mountEditarea({translation: 'ciao'}))

      pressKey(container, {key: 'Tab'})
      flush()

      expect(syncCount()).toBeGreaterThan(0)
    })

    test('accepting a tag from the menu', () => {
      const {container} = withMenuOpen()

      pressKey(container, {key: 'Enter'})
      flush()

      expect(syncCount()).toBeGreaterThan(0)
    })
  })
})

// ---------------------------------------------------------------------------
// Editarea must not update its parent while it renders
//
// The class constructor called props.updateCounter, and the port kept that as a
// guarded statement in the render body. A constructor runs in the render phase,
// so this has always been a parent update from a child's render; React reports
// it as "Cannot update a component while rendering a different component".
//
// The other tests pass updateCounter as a bare jest.fn(), which cannot trigger
// the warning. It takes a real parent whose state setter is handed down.
// ---------------------------------------------------------------------------
describe('rendering does not update the parent', () => {
  const CounterParent = ({segment}) => {
    const [counter, setCounter] = React.useState(null)
    return (
      <SegmentContext.Provider value={{readonly: false, locked: false}}>
        <span data-testid="counter">{String(counter)}</span>
        <Editarea
          segment={segment}
          translation={segment.translation}
          updateCounter={setCounter}
          toggleFormatMenu={jest.fn()}
        />
      </SegmentContext.Provider>
    )
  }

  test('mounting does not warn about updating a component while rendering', () => {
    const errors = []
    const spy = jest
      .spyOn(console, 'error')
      .mockImplementation((...args) => errors.push(String(args[0])))

    render(<CounterParent segment={makeSegment({translation: 'ciao mondo'})} />)
    flush()

    spy.mockRestore()
    expect(
      errors.filter((e) => e.includes('while rendering a different component')),
    ).toEqual([])
  })

  test('the counter still reaches the parent', () => {
    render(<CounterParent segment={makeSegment({translation: 'ciao mondo'})} />)
    flush()

    // 'null' is the parent's initial state, before Editarea reports anything
    expect(screen.getByTestId('counter')).not.toHaveTextContent('null')
  })
})

// A lexiqa suggestion replaces the word its warning covers. The warning's
// offsets are relative to its own block, so the replacement must land in that
// block even when the caret sits in another one.
describe('replacing a word from a lexiqa suggestion', () => {
  const mountWithLexiqaWarning = (translation) => {
    LexiqaUtils.getRanges.mockReturnValue([{start: 0, end: 4}])
    const activateLexiqa = jest.spyOn(DraftMatecatUtils, 'activateLexiqa')
    const view = mountEditarea({
      translation,
      segment: makeSegment({translation, lexiqa: {target: [{}]}}),
    })
    const [editorState, , , , , replaceWordAt] = activateLexiqa.mock.calls[0]
    const blockKeys = editorState
      .getCurrentContent()
      .getBlocksAsArray()
      .map((block) => block.getKey())
    return {...view, replaceWordAt, blockKeys}
  }

  const lastTranslationSent = () =>
    SegmentActions.updateTranslation.mock.calls.at(-1)[1]

  test('replaces the word in the block of the warning, not in the caret block', () => {
    // The caret is at the end, in the second block
    const {replaceWordAt, blockKeys} = mountWithLexiqaWarning('Ciao\nmondo')
    expect(blockKeys).toHaveLength(2)

    act(() =>
      replaceWordAt({
        newWord: 'Salve',
        start: 0,
        end: 4,
        blockKey: blockKeys[0],
      }),
    )
    flush()

    expect(lastTranslationSent()).toMatch(/^Salve.*mondo$/s)
  })

  test('replaces the word in the caret block when no block is given', () => {
    const {replaceWordAt} = mountWithLexiqaWarning('Ciao')

    act(() => replaceWordAt({newWord: 'Salve', start: 0, end: 4}))
    flush()

    expect(lastTranslationSent()).toBe('Salve')
  })
})

describe('pasting a segment copy', () => {
  const clipboardWith = (data) => ({
    types: Object.keys(data),
    getData: (type) => data[type] ?? '',
    items: [],
  })

  test('inserts the copied tags as tags, not as their text', () => {
    const {container} = mountEditarea({translation: 'Ciao'})
    const raw = 'mondo <x id="1"/>'
    const clipboardData = clipboardWith({
      'text/plain': 'mondo 1x',
      'text/html': segmentClipboardHtml({raw, text: 'mondo 1x'}),
    })

    fireEvent.paste(editorNode(container), {clipboardData})
    flush()

    const translation = SegmentActions.updateTranslation.mock.calls.at(-1)[1]
    expect(translation).toContain('<x id="1"/>')
    expect(translation).not.toContain('1x')
  })
})
