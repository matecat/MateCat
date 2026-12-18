import React, {
  createRef,
  useCallback,
  useContext,
  useEffect,
  useLayoutEffect,
  useMemo,
  useRef,
  useState,
} from 'react'
import PropTypes from 'prop-types'
import {fromJS} from 'immutable'
import {flushSync} from 'react-dom'
import {createRoot} from 'react-dom/client'
import {rootErrorOptions} from '../../utils/rootErrorOptions'
import {useHotkeys} from 'react-hotkeys-hook'
import {Shortcuts} from '../../utils/shortcuts'
import VirtualList from '../common/VirtualList/VirtualList'
import RowSegment, {ProjectBar} from '../common/VirtualList/Rows/RowSegment'
import SegmentStore from '../../stores/SegmentStore'
import SegmentConstants from '../../constants/SegmentConstants'
import CatToolConstants from '../../constants/CatToolConstants'
import CatToolStore from '../../stores/CatToolStore'
import Speech2Text from '../../utils/speech2text'
import SegmentActions from '../../actions/SegmentActions'
import {isUndefined} from 'lodash'
import SegmentUtils from '../../utils/segmentUtils'
import SegmentStringUtils from '../../utils/segmentText/segmentStringUtils'
import {ApplicationWrapperContext} from '../common/ApplicationWrapper/ApplicationWrapperContext'
import ContextPreviewChannel from '../../utils/contextPreviewChannel'
import IconSplit from '../../../img/icons/IconSplit'
import SegmentView from '../segmentView/SegmentView'

const ROW_MARGIN = 3
const ROW_HEIGHT = 90
const OVERSCAN = 5
const DEFAULT_STICKY_BAR_HEIGHT = 56

const listRef = createRef()

function SegmentsContainer({isReview, startSegmentId, firstJobSegment}) {
  useHotkeys(
    Shortcuts.cattol.events.copySource.keystrokes[Shortcuts.shortCutsKeyType],
    () => {
      SegmentActions.copySourceToTarget()
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.gotoCurrent.keystrokes[Shortcuts.shortCutsKeyType],
    () => {
      SegmentActions.scrollToCurrentSegment()
      SegmentActions.setFocusOnEditArea()
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.openPrevious.keystrokes[Shortcuts.shortCutsKeyType],
    () => {
      SegmentActions.selectPrevSegmentDebounced()
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.openNext.keystrokes[Shortcuts.shortCutsKeyType],
    (e) => {
      SegmentActions.selectNextSegmentDebounced()
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    'ctrl',
    () => {
      SegmentActions.openSelectedSegment()
    },
    {keyup: true, enableOnContentEditable: true, enableOnFormTags: true},
  )
  useHotkeys(
    'meta',
    () => {
      SegmentActions.openSelectedSegment()
    },
    {keyup: true, enableOnContentEditable: true, enableOnFormTags: true},
  )
  useHotkeys(
    Shortcuts.cattol.events.openIssuesPanel.keystrokes[
      Shortcuts.shortCutsKeyType
    ],
    () => {
      const segment = SegmentStore.getCurrentSegment()
      if (segment && config.isReview) {
        SegmentActions.openIssuesPanel({sid: segment.sid})
        SegmentActions.scrollToSegment(segment.sid)
      }
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.copyContribution1.keystrokes[
      Shortcuts.shortCutsKeyType
    ],
    () => {
      SegmentActions.chooseContributionOnCurrentSegment(1)
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.copyContribution2.keystrokes[
      Shortcuts.shortCutsKeyType
    ],
    () => {
      SegmentActions.chooseContributionOnCurrentSegment(2)
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.copyContribution3.keystrokes[
      Shortcuts.shortCutsKeyType
    ],
    () => {
      SegmentActions.chooseContributionOnCurrentSegment(3)
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.splitSegment.keystrokes[Shortcuts.shortCutsKeyType],
    () => {
      const segment = SegmentStore.getCurrentSegment()
      if (segment) {
        SegmentActions.openSplitSegment(segment.sid)
      }
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )
  useHotkeys(
    Shortcuts.cattol.events.openComments.keystrokes[Shortcuts.shortCutsKeyType],
    (e) => {
      e.stopPropagation()
      e.preventDefault()
      const current = SegmentStore.getCurrentSegmentId()
      if (current) SegmentActions.openSegmentComment(current)
    },
    {
      enableOnContentEditable: true,
      preventDefault: true,
      enableOnFormTags: true,
    },
  )

  const {userInfo} = useContext(ApplicationWrapperContext)

  const [segments, setSegments] = useState(fromJS([]))
  const [rows, setRows] = useState([])
  const [essentialRows, setEssentialRows] = useState([])
  const [hasCachedRows, setHasCachedRows] = useState(false)
  const [onUpdateRow, setOnUpdateRow] = useState(undefined)
  const [heightArea, setHeightArea] = useState(0)
  const [startIndex, setStartIndex] = useState(0)
  const [stopIndex, setStopIndex] = useState(0)
  const [isSideOpen, setIsSideOpen] = useState(false)
  const [scrollToSid, setScrollToSid] = useState(startSegmentId)
  const [scrollToSelected, setScrollToSelected] = useState(false)
  const [lastSelectedSegment, setLastSelectedSegment] = useState(undefined)
  const [files, setFiles] = useState(CatToolStore.getJobFilesInfo())
  const [scrollTopVisible, setScrollTopVisible] = useState(undefined)
  const [clientConnected, setClientConnected] = useState()
  const [clientId, setClientId] = useState()
  const [firstRowIdVisible, setFirstRowIdVisible] = useState()
  const [isSegmentOpenedNotRendered, setIsSegmentOpenedNotRendered] = useState()

  const persistenceVariables = useRef({
    lastScrolled: undefined,
    scrollDirectionTop: false,
    lastScrollTop: 0,
    segmentsWithCollectionType: [],
    haveBeenAddedSegmentsBefore: false,
    isUserDraggingCursor: false,
  })
  const rowsRenderedHeight = useRef(new Map())
  const cachedRowsHeightMap = useRef(new Map())
  const cachedSegmentsToJS = useRef(new Map())
  const previousOpenedFileIdRef = useRef()
  const lastProjectBarPropsRef = useRef()
  const {guess_tags: guessTagActive, dictation: speechToTextActive} =
    userInfo?.metadata ?? {}
  const stickyBarRef = useRef()
  const scrollAnchorShiftRef = useRef(0)

  // return row height and checks if it have margin
  const getRowHeightWithMargin = useCallback(({id, height}) => {
    const {segment, nextSegmentId} = cachedSegmentsToJS.current.get(id)
    const {segment: nextSegment} =
      cachedSegmentsToJS.current.get(nextSegmentId) ?? {}

    return segment.internal_id !== nextSegment?.internal_id
      ? height + ROW_MARGIN
      : height
  }, [])

  const onChangeRowHeight = useCallback(
    (id, newHeight) => {
      rowsRenderedHeight.current.set(
        id,
        getRowHeightWithMargin({
          id,
          height: newHeight,
        }),
      )
      setOnUpdateRow(Symbol())
    },
    [getRowHeightWithMargin],
  )

  const multiMatchLangs = useMemo(
    () => userInfo?.metadata?.cross_language_matches ?? [],
    [userInfo?.metadata],
  )

  const scrollToParams = useMemo(() => {
    const position = scrollToSelected ? 'auto' : 'start'
    const ROWS_LENGTH = rows.length
    if (scrollToSid && ROWS_LENGTH > 0) {
      const index = rows.findIndex(({id}) => {
        if (scrollToSid.toString().indexOf('-') === -1) {
          return parseInt(id) === parseInt(scrollToSid)
        } else {
          return id === scrollToSid
        }
      })

      const {current: persistence} = persistenceVariables
      let scrollTo
      if (scrollToSelected) {
        scrollTo =
          scrollToSid < persistence.lastScrolled ? index - 1 : index + 1
        scrollTo = index > ROWS_LENGTH - 2 || index === 0 ? index : scrollTo
        persistence.lastScrolled = scrollToSid
        return {scrollTo: scrollTo, position: position}
      }
      scrollTo = index >= 2 ? index - 2 : index === 0 ? 0 : index - 1
      scrollTo = index > ROWS_LENGTH - 8 ? index : scrollTo
      if (scrollTo > 0 || scrollTo < ROWS_LENGTH - 8) {
        //if the opened segments is too big for the view dont show the previous
        const scrollToHeight = rows[index]?.height ?? 0
        const segmentBefore1 = rows[index - 1]?.height ?? 0
        const segmentBefore2 = rows[index - 2]?.height ?? 0
        const totalHeight = segmentBefore1 + segmentBefore2 + scrollToHeight
        if (totalHeight > heightArea - 50) {
          if (scrollToHeight + segmentBefore1 < heightArea + 50) {
            return {scrollTo: index - 1, position: position}
          }
          return {scrollTo: index, position: position}
        }
      }
      return {scrollTo: scrollTo, position: position}
    }
    return {scrollTo: null, position: null}
  }, [rows, heightArea, scrollToSelected, scrollToSid])

  const renderedRange = useCallback((range) => {
    setStartIndex(range[0])
    setStopIndex(range[range.length - 1])
  }, [])

  const getSegmentRealHeight = useCallback(
    ({segment, previousSegment, height}) => {
      const getBasicSize = ({segment, previousSegment}) => {
        let basicSize = 0
        // if is the first segment of a file, add the 43px of the file header
        const previousFileId = previousSegment
          ? previousSegment.get('id_file')
          : 0
        const isFirstSegment =
          files?.length &&
          parseInt(SegmentUtils.getSegmentFileId(segment.toJS())) ===
            parseInt(files[0].first_segment)
        const fileDivHeight = isFirstSegment ? 60 : 75
        const collectionDivHeight = isFirstSegment ? 35 : 50
        if (previousFileId !== SegmentUtils.getSegmentFileId(segment.toJS())) {
          basicSize += fileDivHeight
        }
        // if it's collection type add 42px of header
        if (
          persistenceVariables.current.segmentsWithCollectionType.indexOf(
            segment.get('sid'),
          ) !== -1
        ) {
          basicSize += collectionDivHeight
        }
        return basicSize
      }

      const realHeight = height + getBasicSize({segment, previousSegment})
      return realHeight > ROW_HEIGHT ? realHeight : ROW_HEIGHT
    },
    [files],
  )

  const setBulkSelection = useCallback(
    (sid, fid) => {
      const lastSelectedSegmentSid = isUndefined(lastSelectedSegment)
        ? sid
        : lastSelectedSegment.sid

      const from = Math.min(sid, lastSelectedSegmentSid)
      const to = Math.max(sid, lastSelectedSegmentSid)

      SegmentActions.setBulkSelectionInterval(from, to, fid)
    },
    [lastSelectedSegment],
  )

  const onScroll = useCallback(() => {
    if (!listRef?.current || !essentialRows.length) return

    const scrollValue = listRef.current.scrollTop
    const scrollBottomValue =
      listRef.current.firstChild.offsetHeight -
      (scrollValue + listRef.current.offsetHeight)

    const {current: persistence} = persistenceVariables
    persistence.scrollDirectionTop = scrollValue < persistence.lastScrollTop
    if (scrollBottomValue < 700 && !persistence.scrollDirectionTop) {
      SegmentActions.getMoreSegments('after')
    } else if (
      scrollValue < 500 &&
      persistence.scrollDirectionTop &&
      essentialRows.length !==
        persistence.currentSegmentsNumberBeforeGetMoreSegments
    ) {
      SegmentActions.getMoreSegments('before')
      persistence.currentSegmentsNumberBeforeGetMoreSegments =
        essentialRows.length
    }
    persistence.lastScrollTop = scrollValue
    setScrollTopVisible(scrollValue > 400)
  }, [essentialRows])

  const findFirstVisibleRow = useCallback(
    (item, scrollOffset) => item.end > scrollOffset + 30,
    [],
  )

  // segments details - ex. div collection type ecc.
  const segmentsDetails = useMemo(() => {
    const getCollectionType = (segment) => {
      let collectionType
      if (segment.notes) {
        segment.notes.forEach(function (item) {
          if (item.note && item.note !== '') {
            if (item.note.indexOf('Collection Name: ') !== -1) {
              let split = item.note.split(': ')
              if (split.length > 1) {
                collectionType = split[1]
              }
            }
          }
        })
      }
      return collectionType
    }

    //
    let currentFileId = 0
    const collectionsTypeArray = []

    return new Array(segments.size).fill({}).map((item, index) => {
      const segImmutable = segments.get(index)

      const cached = cachedSegmentsToJS.current.get(segImmutable.get('sid'))
      const segment =
        cached && segImmutable.equals(cached.segImmutable)
          ? cached.segment
          : segImmutable.toJS()

      cachedSegmentsToJS.current.set(segment.sid, {
        segImmutable,
        segment,
        previousSegmentId: segments.get(index - 1)?.get('sid'),
        nextSegmentId: segments.get(index + 1)?.get('sid'),
      })

      const collectionType = getCollectionType(segment)
      let collectionTypeSeparator
      if (
        collectionType &&
        collectionsTypeArray.indexOf(collectionType) === -1
      ) {
        let classes = isSideOpen ? 'slide-right' : ''
        const isFirstSegment =
          files?.length &&
          parseInt(segment.sid) === parseInt(files[0].first_segment)
        classes = isFirstSegment ? classes + ' first-segment' : classes
        collectionTypeSeparator = (
          <div
            className={'collection-type-separator ' + classes}
            key={collectionType + segment.sid + Math.random() * 10}
          >
            Collection Name: <b>{collectionType}</b>
          </div>
        )
        collectionsTypeArray.push(collectionType)
        const {segmentsWithCollectionType} = persistenceVariables.current
        if (segmentsWithCollectionType.indexOf(segment.sid) === -1) {
          segmentsWithCollectionType.push(segment.sid)
        }
      }
      const props = {
        sid: segImmutable.get('sid'),
        currentFileId,
        collectionTypeSeparator,
      }
      currentFileId = SegmentUtils.getSegmentFileId(segment)
      return props
    })
  }, [files, isSideOpen, segments])

  // set width and height of area
  useEffect(() => {
    const recalcHeight = () => {
      const headerHeight =
        document.getElementsByTagName('header')[0]?.offsetHeight ?? 0
      const footerHeight =
        document.getElementsByTagName('footer')[0]?.offsetHeight ?? 0
      const wrapperEl = document.getElementById('context-preview-wrapper')
      const wrapperHeight = wrapperEl ? wrapperEl.offsetHeight : 0

      setHeightArea(
        window.innerHeight - (headerHeight + footerHeight + wrapperHeight),
      )
    }

    recalcHeight()
    window.addEventListener('resize', recalcHeight)

    const elements = [
      document.getElementById('context-preview-wrapper'),
      document.querySelector('header'),
    ].filter(Boolean)

    let observer

    if (elements.length) {
      observer = new ResizeObserver(recalcHeight)
      elements.forEach((el) => observer.observe(el))
    }

    return () => {
      window.removeEventListener('resize', recalcHeight)
      if (observer) observer.disconnect()
    }
  }, [])

  // add actions listener
  useEffect(() => {
    let wasRemovedAllSegments = false

    const renderSegments = (segments) => {
      if (!segments.size) return
      setSegments(segments)
      if (wasRemovedAllSegments) {
        wasRemovedAllSegments = false
        setRows([])
        setEssentialRows([])
      }
    }
    const removeAllSegments = () => (wasRemovedAllSegments = true)
    const scrollToSegment = (sid) => {
      persistenceVariables.current.lastScrolled = sid
      setScrollToSid(sid)
      setScrollToSelected(false)
      ContextPreviewChannel.sendMessage({
        type: 'highlight',
        sid,
      })
    }
    const scrollToSelectedSegment = (sid) => {
      setScrollToSid(sid)
      setScrollToSelected(true)
    }
    const openSide = () => setIsSideOpen(true)
    const closeSide = () => setIsSideOpen(false)
    const storeJobInfo = (files) => setFiles(files)

    const sseConnection = (clientId) => {
      setClientConnected(!!clientId)
      setClientId(clientId)
    }

    const mousedownHandler = () =>
      (persistenceVariables.current.isUserDraggingCursor = true)
    const mouseupHandler = () =>
      (persistenceVariables.current.isUserDraggingCursor = false)

    SegmentStore.addListener(SegmentConstants.RENDER_SEGMENTS, renderSegments)
    SegmentStore.addListener(
      SegmentConstants.REMOVE_ALL_SEGMENTS,
      removeAllSegments,
    )
    SegmentStore.addListener(
      SegmentConstants.SCROLL_TO_SEGMENT,
      scrollToSegment,
    )
    SegmentStore.addListener(
      SegmentConstants.SCROLL_TO_SELECTED_SEGMENT,
      scrollToSelectedSegment,
    )
    SegmentStore.addListener(SegmentConstants.OPEN_SIDE, openSide)
    SegmentStore.addListener(SegmentConstants.CLOSE_SIDE, closeSide)
    CatToolStore.addListener(CatToolConstants.STORE_FILES_INFO, storeJobInfo)
    CatToolStore.addListener(CatToolConstants.CLIENT_CONNECT, sseConnection)

    document.addEventListener('mousedown', mousedownHandler)
    document.addEventListener('mouseup', mouseupHandler)
    return () => {
      SegmentStore.removeListener(
        SegmentConstants.RENDER_SEGMENTS,
        renderSegments,
      )
      SegmentStore.removeListener(
        SegmentConstants.REMOVE_ALL_SEGMENTS,
        removeAllSegments,
      )
      SegmentStore.removeListener(
        SegmentConstants.SCROLL_TO_SEGMENT,
        scrollToSegment,
      )
      SegmentStore.removeListener(
        SegmentConstants.SCROLL_TO_SELECTED_SEGMENT,
        scrollToSelectedSegment,
      )
      SegmentStore.removeListener(SegmentConstants.OPEN_SIDE, openSide)
      SegmentStore.removeListener(SegmentConstants.CLOSE_SIDE, closeSide)
      CatToolStore.removeListener(
        CatToolConstants.STORE_FILES_INFO,
        storeJobInfo,
      )
      CatToolStore.removeListener(
        CatToolConstants.CLIENT_CONNECT,
        sseConnection,
      )

      document.removeEventListener('mousedown', mousedownHandler)
      document.removeEventListener('mouseup', mouseupHandler)
    }
  }, [])

  // set list rows
  useEffect(() => {
    const haveSegmentsChanges = !!segments.find((segment, index) => {
      const previousSegment = rows[index]?.segImmutable
      return previousSegment?.get('opened') !== segment.get('opened')
    })

    if (!segments || !haveSegmentsChanges) return
    if (segments.size !== rows.length) setHasCachedRows(false)
    setRows(
      new Array(segments.size).fill({}).map((item, index) => {
        const newestSegment = segments.get(index)
        const newestSid = newestSegment.get('sid')
        const hasRendered = !!rowsRenderedHeight.current.get(newestSid)
        const cachedHeight = newestSegment.get('opened')
          ? rowsRenderedHeight.current.get(newestSid)
          : cachedRowsHeightMap.current.get(newestSid)
        const prevStateRow = cachedHeight
          ? {height: cachedHeight, hasRendered}
          : {
              height: getRowHeightWithMargin({
                id: newestSid,
                height: ROW_HEIGHT,
              }),
              hasRendered: false,
            }
        return {
          id: newestSid,
          height: prevStateRow?.height,
          hasRendered: prevStateRow?.hasRendered,
          segImmutable: newestSegment,
        }
      }),
    )
  }, [segments, rows, getRowHeightWithMargin])

  // cache rows before start index
  useEffect(() => {
    if (!rows.length || hasCachedRows) return
    const stopIndexFromStartSegmentId = rows.findIndex(
      ({id}) => id === startSegmentId,
    )

    const stopIndex = !essentialRows.length
      ? // At the first time i get index from the startSegmentId prop
        stopIndexFromStartSegmentId >= 0
        ? stopIndexFromStartSegmentId
        : 0
      : // Was added more segments before and i get index by first row of essentialRows
        essentialRows[0]?.id !== rows[0]?.id
        ? rows.findIndex(({id}) => id === essentialRows[0]?.id)
        : // Was added more segments before and i get index by essentialRows length
          essentialRows[essentialRows.length - 1]?.id !==
            rows[rows.length - 1]?.id
          ? essentialRows.length - 1
          : // default start index of virtual list component
            startIndex

    // The previous segment is read before filtering: an opened segment past
    // stopIndex must be measured against its real neighbour in the list.
    const rowsToMeasure = rows
      .map((row, index) => ({
        row,
        previousSegment: index > 0 ? rows[index - 1].segImmutable : undefined,
      }))
      .filter(
        ({row}, index) => index <= stopIndex || row.segImmutable.get('opened'),
      )
      .filter(({row}) => !cachedRowsHeightMap.current.get(row.id))

    // React cannot render the measuring markup synchronously from inside an
    // effect, so it runs in a microtask: after the effect, still before the
    // browser paints or handles any input.
    let cancelled = false
    queueMicrotask(() => {
      if (cancelled) return
      // A microtask runs outside React, so no error boundary catches a failure here:
      // the list is shown anyway, with the default height for every row not measured,
      // and the error still reaches the page's global error handler.
      try {
        const heights = measureSegmentStructures(
          rowsToMeasure.map(({row}) => row.segImmutable.toJS()),
          isSideOpen,
        )
        rowsToMeasure.forEach(({row, previousSegment}, index) => {
          cachedRowsHeightMap.current.set(
            row.id,
            getRowHeightWithMargin({
              id: row.id,
              height: getSegmentRealHeight({
                segment: row.segImmutable,
                previousSegment,
                height: heights[index],
              }),
            }),
          )
        })
      } finally {
        rowsToMeasure.forEach(({row}) => {
          if (!cachedRowsHeightMap.current.get(row.id))
            cachedRowsHeightMap.current.set(
              row.id,
              getRowHeightWithMargin({id: row.id, height: ROW_HEIGHT}),
            )
        })
        setHasCachedRows(true)
      }
    })
    return () => {
      cancelled = true
    }
  }, [
    rows,
    essentialRows,
    startSegmentId,
    hasCachedRows,
    startIndex,
    getSegmentRealHeight,
    getRowHeightWithMargin,
    isSideOpen,
  ])

  // adapt scroll when was added more segments before
  useLayoutEffect(() => {
    if (!rows.length || !essentialRows.length || !hasCachedRows) return
    const {current} = persistenceVariables

    const hasAddedSegmentsBefore =
      rows.length > essentialRows.length &&
      essentialRows[0]?.id !== rows[0]?.id &&
      // compared as numbers on purpose: segment ids arrive as strings from the API, while
      // config.first_job_segment is a JSON number
      Number(rows[0]?.id) !== Number(config.first_job_segment)
    if (!hasAddedSegmentsBefore || current.haveBeenAddedSegmentsBefore) return

    const stopIndex = rows.findIndex(({id}) => id === essentialRows[0].id)
    const additionalHeight = rows
      .filter((row, index) => index < stopIndex)
      .reduce((acc, {id}) => acc + cachedRowsHeightMap.current.get(id), 0)

    // set new height to content element
    const contentElement = listRef.current.firstChild
    contentElement.style.height = `${
      contentElement.offsetHeight + additionalHeight
    }px`

    const defaultRowHeight = getRowHeightWithMargin({
      id: essentialRows[0].id,
      height: ROW_HEIGHT,
    })

    cachedRowsHeightMap.current.set(essentialRows[0].id, defaultRowHeight)

    const difference = essentialRows[0].height - defaultRowHeight

    for (let i = 0; i < contentElement.children.length; i++) {
      const rowElement = contentElement.children[i]
      const translateY = parseFloat(
        rowElement.style.transform.substring(
          rowElement.style.transform.indexOf('(') + 1,
          rowElement.style.transform.indexOf('px'),
        ),
      )
      rowElement.style.transform = `translateY(${
        translateY + additionalHeight - (i > 0 ? difference : 0)
      }px)`
    }

    // shift by the prepended height rather than jump to it: after a scroll to a segment that
    // was not loaded yet the list is no longer at the top, and dropping its offset leaves the
    // opened segment above the viewport
    listRef.current.scrollTop += additionalHeight

    current.haveBeenAddedSegmentsBefore = true
  }, [rows, essentialRows, hasCachedRows, getRowHeightWithMargin])

  // updating rows height
  useEffect(() => {
    if (startIndex === undefined || !stopIndex || !hasCachedRows) return
    setRows((prevState) => {
      // update with new height
      const nextState = prevState.map((row, index) =>
        rowsRenderedHeight.current.get(row.id)
          ? {
              ...row,
              height:
                index < startIndex && !row.segImmutable.get('opened')
                  ? cachedRowsHeightMap.current.get(row.id)
                  : rowsRenderedHeight.current.get(row.id),
              hasRendered: true,
            }
          : {
              ...row,
              height: cachedRowsHeightMap.current.get(row.id) ?? row.height,
            },
      )
      // get rendered rows
      const rowsRendered = nextState.filter(
        (row, index) => index >= startIndex && index <= stopIndex,
      )
      rowsRendered.forEach(
        ({id, height, segImmutable}) =>
          !segImmutable.get('opened') &&
          cachedRowsHeightMap.current.set(id, height),
      )
      // }
      return nextState
    })
  }, [startIndex, stopIndex, hasCachedRows, onUpdateRow])

  // set essential rows of virtual list component
  useEffect(() => {
    const {haveBeenAddedSegmentsBefore, isUserDraggingCursor} =
      persistenceVariables.current
    if (
      !hasCachedRows ||
      (startIndex === 0 && haveBeenAddedSegmentsBefore && !isUserDraggingCursor)
    )
      return
    if (essentialRows.length !== rows.length) {
      setEssentialRows(
        rows.map(({id, height, hasRendered}) => ({
          id,
          height: rowsRenderedHeight.current.get(id)
            ? rowsRenderedHeight.current.get(id)
            : (cachedRowsHeightMap.current.get(id) ?? height),
          hasRendered,
        })),
      )
    }
    if (rows.length && essentialRows.length === rows.length) {
      const haveSameHeight = essentialRows.every(
        ({height}, index) => height === rows[index].height,
      )
      if (haveSameHeight) return

      const rowsRendered = rows.filter(
        (row, index) => index >= startIndex && index <= stopIndex,
      )
      const haveBeenRowsRendered =
        rowsRendered.every(({hasRendered}) => hasRendered) &&
        rowsRendered.length
      if (!haveBeenRowsRendered) return

      // rows above the viewport get their real height only after a scroll to a segment has
      // landed; keep the first visible row in place, or the opened segment moves out of view
      if (!isUserDraggingCursor && listRef.current) {
        const {scrollTop} = listRef.current
        let offset = 0
        for (
          let index = 0;
          index < essentialRows.length &&
          offset + essentialRows[index].height <= scrollTop;
          index++
        ) {
          offset += essentialRows[index].height
          scrollAnchorShiftRef.current +=
            rows[index].height - essentialRows[index].height
        }
      }

      setEssentialRows(
        rows.map(({id, height, hasRendered}) => ({id, height, hasRendered})),
      )
    }
  }, [rows, essentialRows, hasCachedRows, startIndex, stopIndex])

  // apply the anchor shift once the list has laid out the new heights, before paint
  useLayoutEffect(() => {
    const shift = scrollAnchorShiftRef.current
    if (!shift || !listRef.current) return
    scrollAnchorShiftRef.current = 0
    listRef.current.scrollTop += shift
  }, [essentialRows])

  // reset scrollTo
  useEffect(() => {
    if (!rows.length || !hasCachedRows) return
    const rowsRendered = rows.filter(
      (row, index) => index >= startIndex && index <= stopIndex,
    )
    const haveBeenRowsRendered =
      rowsRendered.every(({hasRendered}) => hasRendered) && rowsRendered.length
    if (!haveBeenRowsRendered) return

    setScrollToSid(undefined)
    persistenceVariables.current.haveBeenAddedSegmentsBefore = false
  }, [rows, essentialRows, hasCachedRows, startIndex, stopIndex])

  // single segment props to move down RowSegment component
  const getSegmentPropsBySid = (sid) => {
    const details = segmentsDetails.find(
      ({sid: iteratedSid}) => iteratedSid === sid,
    )
    if (!details) return
    const {currentFileId, collectionTypeSeparator} = details
    const {segment, segImmutable, previousSegmentId, nextSegmentId} =
      cachedSegmentsToJS.current.get(sid)
    const {segment: previousSegment} =
      cachedSegmentsToJS.current.get(previousSegmentId) ?? {}
    const {segment: nextSegment} =
      cachedSegmentsToJS.current.get(nextSegmentId) ?? {}

    return {
      segment,
      segImmutable,
      isReview,
      speech2textEnabledFn: Speech2Text.enabled,
      setLastSelectedSegment: (sid) => setLastSelectedSegment({sid}),
      setBulkSelection,
      sideOpen: isSideOpen,
      files: files,
      currentFileId: currentFileId ? currentFileId.toString() : '0',
      collectionTypeSeparator,
      guessTagActive,
      speechToTextActive,
      multiMatchLangs,
      previousSegment,
      nextSegment,
    }
  }

  useEffect(() => {
    const openSegment = (sid) => {
      const index = essentialRows.findIndex(({id}) =>
        sid?.toString().indexOf('-') === -1
          ? parseInt(id) === parseInt(sid)
          : id === sid,
      )

      let isOnScreen = false
      if (index !== -1 && listRef.current) {
        const rowTop = essentialRows
          .slice(0, index)
          .reduce((sum, row) => sum + row.height, 0)
        const rowBottom = rowTop + essentialRows[index].height
        const scrollTop = listRef.current.scrollTop
        const viewportBottom = scrollTop + listRef.current.clientHeight
        isOnScreen = rowBottom > scrollTop && rowTop < viewportBottom
      }

      const {segment} = cachedSegmentsToJS.current.get(sid) ?? {}
      const fileId = segment
        ? SegmentUtils.getSegmentFileId(segment)
        : undefined
      const isFileChanged =
        typeof previousOpenedFileIdRef.current === 'number' &&
        fileId !== previousOpenedFileIdRef.current
      previousOpenedFileIdRef.current = fileId

      setIsSegmentOpenedNotRendered(Symbol(!isOnScreen && isFileChanged))
    }

    SegmentStore.addListener(SegmentConstants.OPEN_SEGMENT, openSegment)

    return () =>
      SegmentStore.removeListener(SegmentConstants.OPEN_SEGMENT, openSegment)
  }, [essentialRows])

  const goToFirstSegment = () => SegmentActions.scrollToSegment(firstJobSegment)

  const getProjectBar = () => {
    const props =
      (typeof firstRowIdVisible !== 'undefined' &&
        getSegmentPropsBySid(firstRowIdVisible)) ||
      lastProjectBarPropsRef.current

    if (!props) return

    lastProjectBarPropsRef.current = props

    return (
      <div ref={stickyBarRef} className={`sticky-project-bar`}>
        <ProjectBar
          {...{
            ...props,
            listRef: listRef.current,
            isSticky: true,
            isSegmentOpenedNotRendered,
            previousOpenedFileIdRef,
          }}
        />
      </div>
    )
  }

  return (
    <>
      <VirtualList
        ref={listRef}
        className="virtual-list"
        items={essentialRows}
        scrollToIndex={{
          value: scrollToParams.scrollTo,
          align: scrollToParams.position,
          offset:
            scrollToParams.position === 'start'
              ? (stickyBarRef.current?.getBoundingClientRect().height ??
                DEFAULT_STICKY_BAR_HEIGHT)
              : undefined,
        }}
        overscan={OVERSCAN}
        height={heightArea}
        overlapHeader={getProjectBar()}
        onRender={(index) => {
          const props = getSegmentPropsBySid(essentialRows[index].id)
          return (
            props && (
              <RowSegment
                {...{
                  onChangeRowHeight,
                  ...essentialRows[index],
                  ...props,
                  clientConnected,
                  clientId,
                  ...(index === essentialRows.length - 1 && {
                    isLastRow: true,
                  }),
                  scrollValue: listRef.current ? listRef.current.scrollTop : 0,
                }}
              />
            )
          )
        }}
        onScroll={onScroll}
        itemStyle={(index) =>
          segments.get(index) &&
          segments.get(index).get('opened') && {zIndex: 1}
        }
        renderedRange={renderedRange}
        setFirstRowIdVisible={setFirstRowIdVisible}
        findFirstVisibleRow={findFirstVisibleRow}
      />
      {scrollTopVisible && (
        <div
          className={'pointer-first-segment'}
          title="Go to first segment"
          onClick={goToFirstSegment}
        ></div>
      )}
    </>
  )
}

SegmentsContainer.propTypes = {
  isReview: PropTypes.bool,
  startSegmentId: PropTypes.string,
  firstJobSegment: PropTypes.string,
}

export default SegmentsContainer

// Segment structure placeholder
const getSegmentStructure = (segment, sideOpen) => {
  let source = segment.segment
  let target = segment.translation
  if (SegmentUtils.checkCurrentSegmentTPEnabled(segment)) {
    source = SegmentStringUtils.removeTagsFromText(source)
    target = SegmentStringUtils.removeTagsFromText(target)
  }

  return (
    <section className={`status-draft ${sideOpen ? 'slide-right' : ''}`}>
      <div className="sid">
        <div className="txt">0000000</div>
        <div className="txt segment-add-inBulk">
          <input type="checkbox" />
        </div>
        <div className="actions">
          <button className="split" title="Click to split segment">
            <IconSplit />
          </button>
          <p className="split-shortcut">CTRL + S</p>
        </div>
      </div>

      <div className="body">
        <div className="header toggle"></div>
        <div
          className="text segment-body-content"
          style={{boxSizing: 'content-box'}}
        >
          <div className="wrap">
            <div className="outersource">
              <SegmentView
                as="div"
                className="source item"
                tabIndex="0"
                segment={source}
                isRtl={!!config.isSourceRTL}
              />
              <div className="copy" title="Copy source to target">
                <a href="#"> </a>
                <p>CTRL+I</p>
              </div>
              <div className="target item">
                <div className="textarea-container">
                  <SegmentView
                    as="div"
                    className="targetarea editarea"
                    spellCheck="true"
                    segment={target}
                    isRtl={!!config.isTargetRTL}
                  />
                  <div className="toolbar">
                    <a
                      className="revise-qr-link"
                      title="Segment Quality Report."
                      target="_blank"
                      href="#"
                    >
                      QR
                    </a>
                    <a
                      href="#"
                      className="autofillTag"
                      title={`Copy missing tags from source to target (${Shortcuts.cattol.events.addTags.keystrokes[Shortcuts.shortCutsKeyType]})`}
                    >
                      {' '}
                    </a>
                    <ul className="editToolbar">
                      <li className="uppercase" title="Uppercase">
                        {' '}
                      </li>
                      <li className="lowercase" title="Lowercase">
                        {' '}
                      </li>
                      <li className="capitalize" title="Capitalized">
                        {' '}
                      </li>
                    </ul>
                  </div>
                </div>
                <p className="warnings"></p>
                <ul className="buttons toggle">
                  <li>
                    <a href="#" className="translated">
                      {' '}
                      Translated{' '}
                    </a>
                    <p>CTRL+ENTER</p>
                  </li>
                </ul>
              </div>
            </div>
          </div>
          <div className="status-container">
            <div className="status no-hover" />
          </div>
        </div>
        <div className="edit-distance">Edit Distance:</div>
      </div>
      <div className="segment-side-buttons">
        <div
          data-mount="translation-issues-button"
          className="translation-issues-button"
        >
          {' '}
        </div>
      </div>
      <div className="segment-side-container"></div>
    </section>
  )
}

// Height of the placeholder structure of each segment as laid out in the list.
// All segments render in one detached root and one layout; the root and its
// container are gone before this returns. Must run outside React rendering
// and effects, where flushSync cannot render synchronously.
const measureSegmentStructures = (segments, sideOpen) => {
  if (!segments.length) return []
  const container = document.createElement('div')
  document.getElementById('outer').appendChild(container)
  const root = createRoot(container, rootErrorOptions)
  try {
    flushSync(() =>
      root.render(
        segments.map((segment, index) => (
          <div key={index}>{getSegmentStructure(segment, sideOpen)}</div>
        )),
      ),
    )
    return Array.from(
      container.children,
      (child) => child.getElementsByTagName('section')[0].clientHeight,
    )
  } finally {
    root.unmount()
    container.remove()
  }
}
