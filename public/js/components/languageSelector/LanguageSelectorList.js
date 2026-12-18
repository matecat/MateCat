import React, {
  forwardRef,
  useCallback,
  useEffect,
  useImperativeHandle,
  useLayoutEffect,
  useRef,
  useState,
} from 'react'
import TEXT_UTILS from '../../utils/textUtils'
import Checkmark from '../../../img/icons/Checkmark'

const LanguageSelectorList = forwardRef((props, ref) => {
  const {
    querySearch,
    selectedLanguages,
    languagesList,
    onToggleLanguage,
    onResetResults,
  } = props
  const [position, setPosition] = useState(0)
  // Items per column, from the rendered heights: names that wrap on two
  // lines make a column taller than another with the same number of items
  const [balancedSizes, setBalancedSizes] = useState(null)
  const [layoutTick, setLayoutTick] = useState(0)
  const itemRefs = useRef([])

  const currentSelectedElementRef = useRef(null)
  const wrapperScrollRef = useRef(null)

  const onClickElement = (language) => () => {
    onToggleLanguage(language)
  }

  const getFilteredLanguages = () => {
    // const querySplitted = TEXT_UTILS.escapeRegExp(querySearch)
    //   .split(' ')
    //   .join('|')
    // const regex = new RegExp(
    //   querySplitted.substr(querySplitted.lastIndexOf('|') + 1) === ''
    //     ? querySplitted.substring(0, querySplitted.lastIndexOf('|'))
    //     : querySplitted,
    //   'i',
    // )
    const wordsFromQuery = TEXT_UTILS.escapeRegExp(querySearch)
      .split(' ')
      .filter((word) => word)

    const langs =
      languagesList && languagesList.length
        ? languagesList.filter(({name, nameWithoutDiacriticalMarks, id}) =>
            wordsFromQuery.every((word) => {
              const regex = new RegExp(word, 'i')
              return (
                regex.test(name) ||
                regex.test(id) ||
                regex.test(nameWithoutDiacriticalMarks)
              )
            }),
          )
        : []
    const sortInputFirst = (input, data) => {
      let first = []
      let others = []
      for (let i = 0; i < data.length; i++) {
        if (
          data[i].name.toLowerCase().indexOf(input.toLowerCase()) === 0 ||
          data[i].nameWithoutDiacriticalMarks
            ?.toLowerCase()
            .indexOf(input.toLowerCase()) === 0
        ) {
          first.push(data[i])
        } else {
          others.push(data[i])
        }
      }
      first.sort()
      others.sort()
      return first.concat(others)
    }
    //Sort languages
    return sortInputFirst(querySearch, langs)
  }

  const getLanguagesInColumns = (filteredLanguages) => {
    const fitsBalancedSizes =
      balancedSizes &&
      balancedSizes.reduce((total, size) => total + size, 0) ===
        filteredLanguages.length

    const columns = fitsBalancedSizes
      ? splitBySizes(filteredLanguages, balancedSizes)
      : chunk(filteredLanguages, Math.ceil(languagesList.length / COLUMNS))

    if (columns.length >= COLUMNS) {
      return columns
    } else {
      return columns.concat(
        buildRangeArray(COLUMNS - columns.length).map(function () {
          return []
        }),
      )
    }
  }

  const scrollIfTagNavigationIsOverflow = () => {
    if (currentSelectedElementRef.current) {
      const relativePositionOfTag =
        currentSelectedElementRef.current.offsetTop -
        wrapperScrollRef.current.offsetTop +
        currentSelectedElementRef.current.clientHeight
      const bottomPositionOfWrapper =
        wrapperScrollRef.current.clientHeight +
        wrapperScrollRef.current.scrollTop
      if (relativePositionOfTag > bottomPositionOfWrapper) {
        //check if element is overflowBottom of parent
        wrapperScrollRef.current.scrollTop =
          relativePositionOfTag + 10 - wrapperScrollRef.current.clientHeight
      } else if (
        wrapperScrollRef.current.scrollTop >
        relativePositionOfTag - currentSelectedElementRef.current.clientHeight
      ) {
        //check if element is overflowTop of parent
        wrapperScrollRef.current.scrollTop =
          relativePositionOfTag -
          currentSelectedElementRef.current.clientHeight -
          10
      }
    }
  }

  const isFirstRender = useRef(true)
  const prevQuerySearchRef = useRef(querySearch)

  useEffect(() => {
    if (isFirstRender.current) {
      isFirstRender.current = false
      prevQuerySearchRef.current = querySearch
      return
    }
    scrollIfTagNavigationIsOverflow()
    if (prevQuerySearchRef.current !== querySearch) {
      setPosition(0)
    }
    prevQuerySearchRef.current = querySearch
  })

  const latestRef = useRef(null)
  latestRef.current = {
    position,
    querySearch,
    onToggleLanguage,
    onResetResults,
    getFilteredLanguages,
  }

  const navigateLanguagesList = useCallback((event) => {
    const {
      position,
      querySearch,
      onToggleLanguage,
      onResetResults,
      getFilteredLanguages,
    } = latestRef.current
    const keyCode = event.keyCode
    if (keyCode === 38 || keyCode === 40) {
      event.preventDefault()
    }

    if (querySearch) {
      const filteredLanguages = getFilteredLanguages()
      if (keyCode === 38) {
        // up key
        if (position !== 0) {
          setPosition(position - 1)
        }
      } else if (keyCode === 40) {
        // down key
        if (position + 1 < filteredLanguages.length) {
          setPosition(position + 1)
        }
      } else if (keyCode === 13 && filteredLanguages.length) {
        //enter with 1 language filtered
        onToggleLanguage(filteredLanguages[position])
        onResetResults()
        event.stopPropagation()
      }
    }
  }, [])

  useImperativeHandle(ref, () => ({navigateLanguagesList}), [
    navigateLanguagesList,
  ])

  const filteredLanguages = getFilteredLanguages()
  const filteredKey = filteredLanguages.map(({code}) => code).join('|')

  useLayoutEffect(() => {
    const heights = itemRefs.current
      .slice(0, filteredLanguages.length)
      .map((el) => (el ? el.offsetHeight : 0))
    // Results that fit in one column stay together in the first one
    const fitsOneColumn =
      filteredLanguages.length <= Math.ceil(languagesList.length / COLUMNS)
    const sizes = fitsOneColumn ? null : balanceColumns(heights, COLUMNS)
    setBalancedSizes((current) =>
      sizes && current && sizes.join() === current.join() ? current : sizes,
    )
  }, [filteredKey, layoutTick, filteredLanguages.length, languagesList.length])

  useEffect(() => {
    const onResize = () => setLayoutTick((tick) => tick + 1)
    window.addEventListener('resize', onResize)
    return () => window.removeEventListener('resize', onResize)
  }, [])

  let counterItem = -1
  const languages = getLanguagesInColumns(filteredLanguages)
  currentSelectedElementRef.current = null

  return (
    <div className="languages-columns" ref={wrapperScrollRef}>
      {languages.map((languagesColumn, key) => {
        return (
          <ul key={key} className={'dropdown__list'} lang="en">
            {languagesColumn.map((e) => {
              counterItem++
              const itemIndex = counterItem
              let elementClass = ''
              const isHover = querySearch && counterItem === position
              if (
                selectedLanguages &&
                selectedLanguages.map((e) => e.code).indexOf(e.code) > -1
              ) {
                elementClass = `selected ${isHover ? 'hover' : ''}`
              } else if (isHover) {
                elementClass = 'hover'
              }
              return (
                <li
                  key={`${counterItem}`}
                  ref={(el) => {
                    itemRefs.current[itemIndex] = el
                    if (isHover) {
                      currentSelectedElementRef.current = el
                    }
                  }}
                  className={`lang-item ${elementClass}`}
                  onClick={onClickElement(e)}
                >
                  <div className="language-dropdown-item-container">
                    <div className="code-badge">
                      <span className={`code-badge-${elementClass}`}>
                        {e.code}
                      </span>
                    </div>
                    <span>{e.name}</span>
                  </div>
                  <span className={'check'}>
                    <Checkmark size={16} />
                  </span>
                </li>
              )
            })}
          </ul>
        )
      })}
    </div>
  )
})

LanguageSelectorList.displayName = 'LanguageSelectorList'

LanguageSelectorList.defaultProps = {
  selectedLanguages: false,
  languagesList: true,
  onToggleLanguage: true,
  querySearch: true,
  onResetResults: () => {},
}

export default LanguageSelectorList

const COLUMNS = 4

/**
 * Split item heights, in order, into `columns` contiguous groups whose total
 * heights are as close as possible. Returns the size of each group, or null
 * when the heights are unknown (nothing rendered yet, or no layout as in jsdom)
 * or there are too few items to spread over every column.
 */
export const balanceColumns = (heights, columns) => {
  const total = heights.reduce((sum, height) => sum + height, 0)
  if (!total || heights.length < columns) return null

  const sizes = []
  let start = 0
  let remaining = total

  for (let column = 0; column < columns - 1; column++) {
    const target = remaining / (columns - column)
    const maxEnd = heights.length - (columns - column - 1)
    let end = start
    let height = 0

    while (end < maxEnd) {
      const next = height + heights[end]
      // Stop before the item when leaving it out lands closer to the target
      if (end > start && next > target && next - target > target - height) {
        break
      }
      height = next
      end++
    }

    sizes.push(end - start)
    remaining -= height
    start = end
  }
  sizes.push(heights.length - start)

  return sizes
}

export const splitBySizes = (array, sizes) => {
  let start = 0
  return sizes.map((size) => {
    const part = array.slice(start, start + size)
    start += size
    return part
  })
}

export const chunk = (array, size) => {
  const firstChunk = array.slice(0, size)

  if (!firstChunk.length) return array
  else return [firstChunk].concat(chunk(array.slice(size, array.length), size))
}

export const buildRangeArray = (items) =>
  Array.apply(null, {length: items}).map(Number.call, Number)
