import React, {useEffect, useState} from 'react'
import CommonUtils from '../../utils/commonUtils'
import {Accordion} from '../common/Accordion/Accordion'
import {filterXSS} from 'xss'

// Links the deployment does not allow are flattened to inert markdown text. Core allows none
// (isAllowedLinkRedirect is `() => false`); plugins override it.
const removeNotAllowedLinksFromHtml = (html) => {
  const div = document.createElement('div')
  div.innerHTML = html
  const links = div.getElementsByTagName('a')
  const linksArray = Array.from(links)
  for (var i = 0; i < linksArray.length; i++) {
    const linkElement = linksArray[i]
    const link = linkElement.getAttribute('href')
    if (!CommonUtils.isAllowedLinkRedirect(link)) {
      const text = '[' + linkElement.textContent + '](' + link + ')'
      // Replace the node we already hold: re-querying by href breaks on an anchor with no
      // href and on any href containing a quote.
      linkElement.parentNode &&
        linkElement.parentNode.replaceChild(
          document.createTextNode(text),
          linkElement,
        )
    }
  }
  return div.innerHTML
}

// Plain-text instructions keep their line breaks. Text that already carries block markup (plugins
// render markdown to paragraphs first) is left alone, or every newline between blocks doubles.
const BLOCK_MARKUP = /<(p|br|div|ul|ol|li|h[1-6]|blockquote|pre|table)\b/i
const preserveLineBreaks = (text) =>
  BLOCK_MARKUP.test(text) ? text : text.replace(/\r\n|\r|\n/g, '<br/>')

// A paragraph that opens with a bold "Label:" starts a note of its own
const getLeadingLabel = (node) => {
  if (node.nodeName !== 'P') return null
  const first = Array.from(node.childNodes).find(
    (child) => child.nodeType !== Node.TEXT_NODE || child.textContent.trim(),
  )
  if (!first || !['B', 'STRONG'].includes(first.nodeName)) return null
  const match = first.textContent.trim().match(/^(.+?)\s*:$/)
  return match ? {element: first, label: match[1]} : null
}

const isBlank = (node) =>
  node.nodeName === 'BR' ||
  ((node.nodeType === Node.TEXT_NODE || node.nodeName === 'P') &&
    !node.textContent.trim() &&
    !node.querySelector?.('img'))

// Instructions written as labelled paragraphs ("<p><b>ID order: </b>…</p>",
// as a plugin composes them) become one note per label, the label without its
// colon and the text under it. Instructions that do not open with a label stay
// a single note: null.
export const splitLabelledNotes = (html) => {
  const container = document.createElement('div')
  container.innerHTML = html
  const nodes = Array.from(container.childNodes).filter(
    (node) => !isBlank(node),
  )
  if (!nodes.length || !getLeadingLabel(nodes[0])) return null

  const notes = []
  nodes.forEach((node) => {
    const leading = getLeadingLabel(node)
    if (leading) {
      const value = document.createElement('div')
      Array.from(node.childNodes)
        .slice(Array.from(node.childNodes).indexOf(leading.element) + 1)
        .forEach((child) => value.appendChild(child.cloneNode(true)))
      notes.push({label: leading.label, value})
    } else {
      notes[notes.length - 1].value.appendChild(node.cloneNode(true))
    }
  })

  return notes
    .map(({label, value}) => {
      // The text after the label and the breaks closing it are not content
      while (value.lastChild && isBlank(value.lastChild))
        value.lastChild.remove()
      if (value.firstChild?.nodeType === Node.TEXT_NODE)
        value.firstChild.textContent = value.firstChild.textContent.trimStart()
      return {label, html: value.innerHTML}
    })
    .filter(({html}) => html.trim())
}

const JobMetadataModal = (props) => {
  const [currentFile, setCurrentFile] = useState(props.currentFile)

  const isMtcReferenceValued = ({metadata}) =>
    typeof metadata?.['mtc:references'] === 'string'

  // Instructions keep their anchors and are injected with dangerouslySetInnerHTML, so the
  // escaping and the link decision happen here. Plugins render markdown over the same value
  // first; filterXSS and the link check are both idempotent.
  const getHtml = (text) =>
    text
      ? removeNotAllowedLinksFromHtml(filterXSS(preserveLineBreaks(text)))
      : text

  // The notes of a file, one labelled entry each: in the accordion of the
  // file list and in the box of the single file
  const getInstructionNotes = (instructions) => {
    const html = getHtml(instructions)
    const notes = splitLabelledNotes(html) ?? [{label: 'Instructions', html}]
    return notes.map(({label, html}, index) => (
      <div className="file-notes-entry" key={index}>
        <span className="file-notes-label">{label}</span>
        <div
          className="instructions-text"
          dangerouslySetInnerHTML={{__html: html}}
        />
      </div>
    ))
  }

  const getFileNotes = (file) => (
    <>
      {file.metadata.instructions &&
        getInstructionNotes(file.metadata.instructions)}
      {isMtcReferenceValued(file) && (
        <div className="file-notes-entry">
          <span className="file-notes-label">Reference</span>
          <div
            className="file-notes-value"
            dangerouslySetInnerHTML={{
              __html: removeNotAllowedLinksFromHtml(
                filterXSS(file.metadata['mtc:references']),
              ),
            }}
          />
        </div>
      )}
    </>
  )

  const createFileList = () => {
    return props.files.map((file) => {
      let isCurrentFile = currentFile && currentFile === file.id

      const title = (
        <div className="title">
          {CommonUtils.getFileIcon(
            file.file_name.split('.')[file.file_name.split('.').length - 1],
            20,
          )}

          <div className="title-name">{file.file_name}</div>
        </div>
      )

      return (
        file.metadata &&
        (file.metadata.instructions || isMtcReferenceValued(file)) && (
          <Accordion
            key={file.id}
            id={file.id}
            className="instructions-accordion"
            title={title}
            expanded={isCurrentFile}
            onShow={(id) => setCurrentFile(currentFile !== id ? id : undefined)}
          >
            <div className="file-notes-list">{getFileNotes(file)}</div>
          </Accordion>
        )
      )
    })
  }

  // Notes of the file the segment belongs to, one labelled entry each
  const createSingleFile = () => {
    const file = props.files.find(
      (file) => parseInt(file.id) === parseInt(props.currentFile),
    )
    return (
      <div className="file-notes">
        <p className="matecat-modal-supporting">
          Please read the following notes and references carefully.
        </p>
        <div className="instructions-container file-notes-box">
          {getFileNotes(file)}
        </div>
      </div>
    )
  }

  useEffect(() => {
    setTimeout(() => {
      const element = document.querySelector('.title.current.active')
      element && element.scrollIntoView({behavior: 'smooth'})
    }, 200)
  }, [])

  if (props.showCurrent) {
    return <div className="instructions-modal-file">{createSingleFile()}</div>
  }

  const hasFileInstructions =
    props.files &&
    props.files.some(
      (file) => file.metadata.instructions || isMtcReferenceValued(file),
    )

  return (
    <div className="instructions-modal">
      <p className="matecat-modal-supporting">
        Read the instructions for each file before you start translating.
      </p>
      {props.projectInfo && (
        // Divs, not sections: the cattool styles every <section> as a
        // segment row (floated, 88% wide, 5% left margin)
        <div className="instructions-section project-instructions">
          <h4>Project instructions</h4>
          <div
            className="instructions-text"
            dangerouslySetInnerHTML={{
              __html: getHtml(props.projectInfo),
            }}
          />
        </div>
      )}
      {hasFileInstructions && (
        <div className="instructions-section">
          <h4>File instructions</h4>
          <div className="file-instructions-accordion">{createFileList()}</div>
        </div>
      )}
    </div>
  )
}

export default JobMetadataModal
