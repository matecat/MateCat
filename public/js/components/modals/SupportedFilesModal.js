import React, {useEffect, useState} from 'react'
import CommonUtils from '../../utils/commonUtils'
import {getSupportedFiles} from '../../api/getSupportedFiles'

const isZip = (item) => item[0].ext === 'zip'
// Longer extensions take two cells of the format grid
const WIDE_NAME_LENGTH = 6

const SupportedFilesModal = ({supportedFiles: preloaded}) => {
  // The page passes the list it preloaded; if the modal is opened before that
  // request settles, it receives nothing and fetches the list itself.
  const [fetched, setFetched] = useState()
  const supportedFiles = preloaded ?? fetched ?? {}

  useEffect(() => {
    if (preloaded) return
    let active = true
    getSupportedFiles()
      .then((data) => active && setFetched(data))
      .catch((error) => console.log('Error retrieving supported files', error))
    return () => {
      active = false
    }
  }, [preloaded])

  const keys = Object.keys(supportedFiles)
  // A ZIP is a container for other formats, not a format of its own: it gets a
  // note instead of a section.
  const acceptsZip = keys.some((name) => supportedFiles[name].some(isZip))
  const formats = keys
    .map((name) => ({
      name,
      items: supportedFiles[name]
        .filter((item) => !isZip(item))
        .sort((a, b) => a[0].ext.localeCompare(b[0].ext)),
    }))
    .filter(({items}) => items.length > 0)
    .sort((a, b) => b.items.length - a.items.length)

  return (
    <div className="supported-formats">
      {acceptsZip && (
        <p className="matecat-modal-supporting zip-note">
          You can also upload ZIP archives containing files in any of these
          formats.
        </p>
      )}
      <div className="fileformat">
        {formats.map(({name, items}) => (
          <div className="format-box" key={name}>
            <h4>{name}</h4>
            <div className="file-list">
              {items.map((item, index) => (
                <div
                  key={index}
                  data-testid={`format-${item[0].ext}`}
                  className={
                    item[0].ext.length > WIDE_NAME_LENGTH ? 'file-wide' : ''
                  }
                >
                  {CommonUtils.getFileIcon(item[0].ext, 16)}
                  <span>{item[0].ext}</span>
                </div>
              ))}
            </div>
          </div>
        ))}
      </div>
    </div>
  )
}

export default SupportedFilesModal
