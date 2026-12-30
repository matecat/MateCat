import React from 'react'
import PropTypes from 'prop-types'
import SegmentView from '../../../segmentView/SegmentView'

// The term as a segment string: its text escaped, so SegmentView reads no tag in it.
const asSegment = (term) =>
  term.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')

/**
 * A search term as text, its special characters drawn as in the segments (narrow spaces, bidi marks, tabs...): the
 * results summary shows the term this way, where an input shows them as blank or nothing.
 */
export const SearchTermText = ({term}) => (
  <SegmentView segment={asSegment(term ?? '')} showWhitespace={false} />
)

SearchTermText.propTypes = {
  term: PropTypes.string,
}
