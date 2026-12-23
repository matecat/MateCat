import {isUndefined, clone, findIndex} from 'lodash'

import {
  addSearchResultToSegments,
  removeSearchResultToSegments,
} from '../../../../actions/segmentDispatchActions'
import CatToolActions from '../../../../actions/CatToolActions'
import SegmentStore from '../../../../stores/SegmentStore'
import TextUtils from '../../../../utils/textUtils'
import {searchTermIntoSegments} from '../../../../api/searchTermIntoSegments'
import {replaceAllIntoSegments} from '../../../../api/replaceAllIntoSegments'
import AlertModal from '../../../modals/AlertModal'
import ModalsActions from '../../../../actions/ModalsActions'
import {tagSignatures} from '../../../../utils/segmentText/tagModel'
import {decodeHtmlEntities} from '../../../../utils/segmentText/tagUtils'
import {scanPairedTags} from '../../../../utils/segmentText/tagScan'
import {OPAQUE_TAG} from '../../../segmentView/segmentModel'
import {
  REVISE_STEP_NUMBER,
  SEGMENTS_STATUS,
} from '../../../../constants/Constants'

let SearchUtils = {
  searchEnabled: true,
  searchOpen: false,
  searchParams: {
    search: 0,
  },
  total: 0,
  searchResults: [],
  occurrencesList: [],
  searchResultsDictionary: {},
  featuredSearchResult: 0,
  searchSegmentsResult: [],

  /**
   * Called by the search component to execute search
   * @returns {boolean}
   */
  execFind: function (params) {
    let nbspRegexp = new RegExp(tagSignatures.nbsp.placeholder, 'g')
    let spaceRegexp = tagSignatures.space
      ? new RegExp(tagSignatures.space.placeholder, 'g')
      : null
    let searchSource = params.searchSource
      .replace(nbspRegexp, ' ')
      .replace(spaceRegexp, ' ')
    if (searchSource !== '' && searchSource !== ' ') {
      this.searchParams.source = searchSource
    } else {
      delete this.searchParams.source
    }
    let searchTarget = params.searchTarget
      .replace(nbspRegexp, ' ')
      .replace(spaceRegexp, ' ')
    if (searchTarget !== '' && searchTarget !== ' ') {
      this.searchParams.target = searchTarget
    } else {
      delete this.searchParams.target
    }

    let selectStatus = params.selectStatus
    if (selectStatus !== '') {
      selectStatus =
        selectStatus.toUpperCase() === SEGMENTS_STATUS.APPROVED &&
        params.revisionNumber === REVISE_STEP_NUMBER.REVISE2
          ? SEGMENTS_STATUS.APPROVED2
          : selectStatus
      this.searchParams.status = selectStatus
      this.searchParams.status = this.searchParams.status.toLowerCase()
    } else {
      delete this.searchParams.status
    }

    let replaceTarget = params.replaceTarget
    if (replaceTarget !== '') {
      this.searchParams.replace = replaceTarget
    } else {
      delete this.searchParams.replace
    }
    this.searchParams['match-case'] = params.matchCase
    this.searchParams['exact-match'] = params.exactMatch
    this.searchParams['inCurrentChunkOnly'] = !params.entireJob

    if (
      isUndefined(this.searchParams.source) &&
      isUndefined(this.searchParams.target) &&
      this.searchParams.status == 'all'
    ) {
      ModalsActions.showModalComponent(
        AlertModal,
        {
          text: 'Enter text in source or target input boxes or select a status.',
        },
        'Search alert',
      )
      return false
    }

    let p = this.searchParams

    this.searchMode =
      !isUndefined(p.source) && !isUndefined(p.target)
        ? 'source&target'
        : 'normal'

    this.searchParams.searchMode = this.searchMode

    let source = p.source ? p.source : ''
    let target = p.target ? p.target : ''
    let replace = p.replace ? p.replace : ''

    this.searchOpen = true
    let makeSearchFn = () => {
      let dd = new Date()

      searchTermIntoSegments({
        token: dd.getTime(),
        source: source,
        target: target,
        status: this.searchParams.status,
        matchcase: this.searchParams['match-case'],
        exactmatch: this.searchParams['exact-match'],
        inCurrentChunkOnly: this.searchParams['inCurrentChunkOnly'],
        replace,
      }).then((data) => {
        SearchUtils.execFind_success(data)
      })
    }
    makeSearchFn()
  },
  /**
   * Call in response to request getSearch
   * @param response
   */
  execFind_success: function (response) {
    this.resetSearch()
    this.searchSegmentsResult = response.segments
    if (response.segments.length > 0) {
      let searchObject = this.createSearchObject(response.segments)

      this.occurrencesList = clone(searchObject.occurrencesList)
      this.searchResultsDictionary = clone(searchObject.searchResultsDictionary)

      this.searchParams.current = searchObject.occurrencesList[0]

      CatToolActions.storeSearchResults({
        total: response.total,
        searchResults: searchObject.searchResults,
        occurrencesList: this.occurrencesList,
        searchResultsDictionary: clone(this.searchResultsDictionary),
        featuredSearchResult: 0,
      })
      addSearchResultToSegments(
        this.occurrencesList,
        this.searchResultsDictionary,
        0,
        searchObject.searchParams,
      )
      console.log('this.searchResultsDictionary', this.searchResultsDictionary)
    } else {
      removeSearchResultToSegments()
      this.resetSearch()
      CatToolActions.storeSearchResults({
        total: 0,
        searchResults: [],
        occurrencesList: [],
        searchResultsDictionary: {},
        featuredSearchResult: 0,
      })
    }
  },

  updateSearchObjectAfterReplace: function (segmentsResult) {
    this.searchSegmentsResult = segmentsResult
      ? segmentsResult
      : this.searchSegmentsResult
    let searchObject = this.createSearchObject(this.searchSegmentsResult)
    this.occurrencesList = searchObject.occurrencesList
    this.searchResultsDictionary = searchObject.searchResultsDictionary
    return searchObject
  },

  updateSearchObject: function () {
    let currentFeaturedSegment = this.occurrencesList[this.featuredSearchResult]
    let searchObject = this.createSearchObject(this.searchSegmentsResult)
    this.occurrencesList = searchObject.occurrencesList
    this.searchResultsDictionary = searchObject.searchResultsDictionary
    let newIndex = findIndex(
      this.occurrencesList,
      (item) => item === currentFeaturedSegment,
    )
    if (newIndex > -1) {
      this.featuredSearchResult = newIndex
    } else {
      this.featuredSearchResult = this.featuredSearchResult + 1
    }
    searchObject.featuredSearchResult = this.featuredSearchResult
    console.log('updateSearchObject', searchObject)
    return searchObject
  },

  getSearchRegExp(
    textToMatch,
    ignoreCase,
    isExactMatch,
    addZWSVOnSpace = false,
  ) {
    let ignoreFlag = ignoreCase ? '' : 'i'
    textToMatch = TextUtils.escapeRegExp(textToMatch)
    if (tagSignatures.space && addZWSVOnSpace) {
      textToMatch = textToMatch.replace(
        /·/g,
        '​' + tagSignatures.space.placeholder + '​',
      )
    }
    let reg = new RegExp('(' + textToMatch + ')', 'g' + ignoreFlag)
    if (isExactMatch) {
      reg = new RegExp('\\b(' + textToMatch + ')\\b', 'g' + ignoreFlag)
    }
    return reg
  },

  /**
   * The text of each tag of the segment string `raw` in the open segment's decodedTranslation, which createSearchObject
   * numbers the hits in: the editor writes it there as Draft's plain text, where a tag is its chip label and a carriage
   * return a line break (none before a line feed). By offset in `raw`; a tag with no entry stays its markup.
   */
  getSearchedTagTexts: function (raw) {
    return new Map(
      scanPairedTags(raw).map(({offset, length, name, placeholder}) => [
        offset,
        name !== 'carriageReturn'
          ? placeholder
          : raw.startsWith(
                tagSignatures.lineFeed.encodedPlaceholder,
                offset + length,
              )
            ? ''
            : '\n',
      ]),
    )
  },

  /**
   * Which pieces of a segment string that same decodedTranslation shows as the space placeholder: none unless
   * whitespace is shown. `pieces` is the segment string cut in pieces, a character of text or a tag each. A space is
   * told from one inside a tag in the whole segment, its entities decoded, as the store reads it: in
   * `a b##$_0D$##&gt; a b` the `>` of the text, past the line break, closes a tag the first space is taken to be in.
   * @returns {Set<number>} the indexes of those pieces
   */
  getSearchedSpaces: function (pieces) {
    if (!tagSignatures.space) return new Set()
    const pieceAt = []
    const segment = pieces
      .map((piece, i) => {
        const text = decodeHtmlEntities(piece)
        for (let k = 0; k < text.length; k++) pieceAt.push(i)
        return text
      })
      .join('')
    return new Set(
      [...segment.matchAll(new RegExp(tagSignatures.space.textRegex))].map(
        (match) => pieceAt[match.index],
      ),
    )
  },

  /**
   * The text of each character of `text`, translation text between two tags, in that same decodedTranslation: an nbsp
   * or a tab is its chip placeholder, a space at an offset in `spaces` the space placeholder (getSearchedSpaces), a
   * zero-width space nothing.
   */
  getSearchedChars: function (text, spaces) {
    const shown = new Map(
      Object.values(tagSignatures)
        .filter(({unicodeChar}) => unicodeChar)
        .map(({unicodeChar, placeholder}) => [unicodeChar, placeholder]),
    )
    return text
      .split('')
      .map((char, i) =>
        shown.has(char)
          ? shown.get(char)
          : spaces.has(i)
            ? tagSignatures.space.placeholder
            : char === '\u200B'
              ? ''
              : char,
      )
  },

  getMatchesInText: function (text, textToMatch, ignoreCase, isExactMatch) {
    let reg = this.getSearchRegExp(textToMatch, ignoreCase, isExactMatch)
    return text.matchAll(reg)
  },

  createSearchObject: function (segments) {
    let searchProgressiveIndex = 0
    let occurrencesList = [],
      searchResultsDictionary = {}
    let searchParams = {}
    // the terms as the text they are searched in shows them: a character with a chip (nbsp, tab...) as its placeholder
    const shown = new Map(
      Object.values(tagSignatures)
        .filter(({unicodeChar, placeholder}) => unicodeChar && placeholder)
        .map(({unicodeChar, placeholder}) => [unicodeChar, placeholder]),
    )
    const asShown = (term) =>
      term ? [...term].map((char) => shown.get(char) ?? char).join('') : null
    searchParams.source = asShown(this.searchParams.source)
    searchParams.target = asShown(this.searchParams.target)

    if (tagSignatures.space) {
      searchParams.target = this.searchParams.target
        ? searchParams.target.replace(/ /g, tagSignatures.space.placeholder)
        : this.searchParams.target
      searchParams.source = this.searchParams.source
        ? searchParams.source.replace(/ /g, tagSignatures.space.placeholder)
        : this.searchParams.source
    }
    searchParams.ingnoreCase = !!this.searchParams['match-case']
    searchParams.exactMatch = this.searchParams['exact-match']
    let searchResults = segments.map((sid) => {
      let segment = SegmentStore.getSegmentByIdToJS(sid)
      let item = {id: sid, occurrences: []}
      if (segment) {
        if (this.searchParams.searchMode === 'source&target') {
          let textSource = segment.decodedSource
          const matchesSource = this.getMatchesInText(
            textSource,
            searchParams.source,
            searchParams.ingnoreCase,
            this.searchParams['exact-match'],
          )
          let textTarget = segment.decodedTranslation
          const matchesTarget = this.getMatchesInText(
            textTarget,
            searchParams.target,
            searchParams.ingnoreCase,
            this.searchParams['exact-match'],
          )

          let sourcesMatches = [],
            targetMatches = []
          for (const match of matchesSource) {
            sourcesMatches.push(match)
          }
          for (const match of matchesTarget) {
            targetMatches.push(match)
          }
          //Check if source and target has the same occurrences
          let matches =
            sourcesMatches.length > targetMatches.length
              ? sourcesMatches
              : targetMatches
          for (const match of matches) {
            occurrencesList.push(sid)
            item.occurrences.push({
              matchPosition: match.index,
              searchProgressiveIndex: searchProgressiveIndex,
            })
            searchProgressiveIndex++
          }
        } else {
          if (this.searchParams.source) {
            let text = segment.decodedSource
            const matchesSource = this.getMatchesInText(
              text,
              searchParams.source,
              searchParams.ingnoreCase,
              this.searchParams['exact-match'],
            )
            for (const match of matchesSource) {
              occurrencesList.push(sid)
              item.occurrences.push({
                matchPosition: match.index,
                searchProgressiveIndex: searchProgressiveIndex,
              })
              searchProgressiveIndex++
            }
          } else if (this.searchParams.target) {
            let text = segment.decodedTranslation
            const matchesTarget = this.getMatchesInText(
              text,
              searchParams.target,
              searchParams.ingnoreCase,
              this.searchParams['exact-match'],
            )
            for (const match of matchesTarget) {
              occurrencesList.push(sid)
              item.occurrences.push({
                matchPosition: match.index,
                searchProgressiveIndex: searchProgressiveIndex,
              })
              searchProgressiveIndex++
            }
          }
        }
      } else {
        searchProgressiveIndex++
        occurrencesList.push(sid)
      }
      searchResultsDictionary[sid] = item
      return item
    })
    // console.log("SearchResults", searchResults);
    // console.log("occurrencesList", occurrencesList);
    // console.log("searchResultsDictionary", searchResultsDictionary);
    return {
      searchParams: searchParams,
      searchResults: searchResults,
      occurrencesList: occurrencesList,
      searchResultsDictionary: searchResultsDictionary,
    }
  },

  /**
   * Toggle the Search container
   * @param e
   */
  toggleSearch: function (e) {
    if (!this.searchEnabled) return
    if (this.searchOpen) {
      CatToolActions.closeSearch()
    } else {
      e.preventDefault()
      CatToolActions.toggleSearch()
    }
  },
  /**
   * Executes the replace all for segments if all the params are ok
   * @returns {boolean}
   */
  execReplaceAll: function (params, includeLocked) {
    // $('.search-display .numbers').text('No segments found');
    // this.applySearch();

    let searchSource = params.searchSource
    if (
      searchSource !== '' &&
      searchSource !== ' ' &&
      searchSource !== "'" &&
      searchSource !== '"'
    ) {
      this.searchParams.source = searchSource
    } else {
      delete this.searchParams.source
    }

    let searchTarget = params.searchTarget
    if (searchTarget !== '' && searchTarget !== ' ') {
      this.searchParams.target = searchTarget
    } else {
      ModalsActions.showModalComponent(
        AlertModal,
        {
          text: 'You must specify the Target value to replace.',
        },
        'Search alert',
      )
      delete this.searchParams.target
      return false
    }

    let replaceTarget = params.replaceTarget
    if (replaceTarget !== '') {
      this.searchParams.replace = replaceTarget
    } else {
      ModalsActions.showModalComponent(
        AlertModal,
        {
          text: 'You must specify the replacement value.',
        },
        'Search alert',
      )
      delete this.searchParams.replace
      return false
    }

    if (params.selectStatus !== '' && params.selectStatus !== 'all') {
      this.searchParams.status = params.selectStatus
    } else {
      delete this.searchParams.status
    }

    this.searchParams['match-case'] = params.matchCase
    this.searchParams['exact-match'] = params.exactMatch

    let p = this.searchParams
    let source = p.source ? TextUtils.htmlEncode(p.source) : ''
    let target = p.target ? TextUtils.htmlEncode(p.target) : ''
    let replace = p.replace ? p.replace : ''
    let dd = new Date()

    return replaceAllIntoSegments({
      token: dd.getTime(),
      source,
      target,
      status: p.status,
      matchcase: p['match-case'],
      exactmatch: p['exact-match'],
      replace,
      includeLocked,
    })
  },

  updateFeaturedResult(value) {
    this.featuredSearchResult = value
  },

  /**
   * The search hits of a segment, as SegmentView marks: `text` is the
   * segment's markable text (segmentModel.markableText), every tag one
   * `OPAQUE_TAG`, and `labels` the text of each `OPAQUE_TAG` in the text
   * the cattool searches, in order (segmentModel.searchedTagText). The
   * cattool numbers the hits of a segment in that text (createSearchObject),
   * so the hits are searched with each tag as its text: a hit inside a tag
   * takes its number and comes back as a mark over the tag, with `tag: true`.
   * The hit that is the current occurrence gets currSearchItem.
   */
  getSearchMarks: function (text, isSource, sid, labels = []) {
    if (this.occurrencesList.indexOf(sid) === -1) return []
    let reg
    const isCurrent = this.occurrencesList[this.featuredSearchResult] === sid
    const occurrences = this.searchResultsDictionary[sid].occurrences
    let params = this.searchParams

    let searchMarker = 'searchMarker'
    let ignoreCase = params['match-case'] ? '' : 'i'
    if (this.searchMode === 'source&target') {
      let txt = isSource ? params.source : params.target
      txt = TextUtils.escapeRegExp(txt)
      reg = new RegExp('(' + txt + ')', 'g' + ignoreCase)
    } else if (
      (!isUndefined(params.source) && isSource) ||
      (!isUndefined(params.target) && !isSource)
    ) {
      let txt = params.source ? params.source : params.target
      let regTxt = TextUtils.escapeRegExp(txt)

      reg = new RegExp('(' + regTxt + ')', 'g' + ignoreCase)

      if (params['exact-match']) {
        reg = new RegExp('\\b(' + regTxt + ')\\b', 'g' + ignoreCase)
      }

      // Finding double spaces
      if (txt === '  ') {
        reg = new RegExp(/(\u00A0 )/, 'gi')
      }
    }
    if (!reg) return []

    // The text with each tag as its label, and per character the offset in
    // `text` it comes from and whether it is part of a label. A tag with no
    // label stays `OPAQUE_TAG`, which no term matches.
    let searched = ''
    const offsets = []
    const inLabel = []
    let tag = 0
    for (let i = 0; i < text.length; i++) {
      const label = text[i] === OPAQUE_TAG ? labels[tag++] : undefined
      const part = label || text[i]
      searched += part
      for (let k = 0; k < part.length; k++) {
        offsets.push(i)
        inLabel.push(!!label)
      }
    }

    const marks = []
    for (const match of searched.matchAll(reg)) {
      if (!match[0]) continue
      const from = match.index
      const to = from + match[0].length
      const className =
        isCurrent &&
        occurrences[marks.length] &&
        occurrences[marks.length].searchProgressiveIndex ===
          this.featuredSearchResult
          ? searchMarker + ' currSearchItem'
          : searchMarker
      const mark = {start: offsets[from], end: offsets[to - 1] + 1, className}
      if (inLabel.slice(from, to).some(Boolean)) mark.tag = true
      marks.push(mark)
    }
    return marks
  },
  resetSearch: function () {
    this.searchResults = []
    this.occurrencesList = []
    this.searchResultsDictionary = {}
    this.featuredSearchResult = 0
    this.searchSegmentsResult = []
    removeSearchResultToSegments()
  },
  /**
   * Close search container
   */
  closeSearch: function () {
    this.resetSearch()
    CatToolActions.closeSubHeader()
    removeSearchResultToSegments()

    CatToolActions.storeSearchResults({
      total: 0,
      searchResults: [],
      occurrencesList: [],
      searchResultsDictionary: {},
      featuredSearchResult: 0,
    })
  },
}

export default SearchUtils
