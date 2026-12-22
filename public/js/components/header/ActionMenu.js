import React, {useState} from 'react'
import Icon3Dots from '../../../img/icons/Icon3Dots'
import {exportQualityReport} from '../../api/exportQualityReport'
import CatToolActions from '../../actions/CatToolActions'
import ShortCutsModal from '../modals/ShortCutsModal'
import ModalsActions from '../../actions/ModalsActions'
import {useHotkeys} from 'react-hotkeys-hook'
import {Shortcuts} from '../../utils/shortcuts'
import {
  DROPDOWN_MENU_ALIGN,
  DropdownMenu,
} from '../common/DropdownMenu/DropdownMenu'
import {BUTTON_SIZE} from '../common/Button/Button'

export const ActionMenu = ({
  jobUrls,
  qrMenu = true,
  cattoolMenu = false,
  isReview,
  projectName,
  source_code,
  target_code,
  jid,
  password,
  reviewPassword,
  allowLinkToAnalysis,
  analysisEnabled,
  pid,
  showReviseLink = true,
}) => {
  useHotkeys(
    Shortcuts.cattol.events.openShortcutsModal.keystrokes[
      Shortcuts.shortCutsKeyType
    ],
    (event) => {
      // Ctrl+H would otherwise open the browser history
      event.preventDefault()
      event.stopPropagation()
      openShortcutsModal()
    },
    {enableOnContentEditable: true, enableOnFormTags: true},
  )
  const [isExportCsvDisabled, setIsExportCsvDisabled] = useState(false)
  const [isExportJsonDisabled, setIsExportJsonDisabled] = useState(false)
  const [isExportXMLDisabled, setIsExportXMLDisabled] = useState(false)

  // Not default-prevented from the menu: that keeps the Radix menu open behind
  // the modal, blocking the wheel until the first click outside it
  const openShortcutsModal = () => {
    ModalsActions.showModalComponent(ShortCutsModal, {}, 'Shortcuts', {
      width: '90%',
      maxWidth: '720px',
    })
  }

  const getQualityReportMenu = () => {
    return [
      ...(jobUrls.revise_urls
        ? [
            {
              label: (
                <>
                  <span>Revise</span>
                </>
              ),
              onClick: () => {
                window.open(jobUrls.revise_urls[0].url)
              },
            },
          ]
        : []),
      {
        label: (
          <>
            <span>Translate</span>
          </>
        ),
        onClick: () => {
          window.open(jobUrls.translate_url)
        },
      },
      {
        label: (
          <>
            <span
              className={`${isExportCsvDisabled ? ' disabled' : ''}`}
              title="Export CSV"
            >
              Download QA report CSV
            </span>
          </>
        ),
        onClick: () => {
          !isExportCsvDisabled ? handlerExportCsv() : null
        },
      },
      {
        label: (
          <>
            <span
              className={`${isExportJsonDisabled ? ' disabled' : ''}`}
              title="Export JSON"
            >
              Download QA report JSON
            </span>
          </>
        ),
        onClick: () => {
          !isExportJsonDisabled ? handlerExportJson() : null
        },
      },
      {
        label: (
          <>
            <span
              className={`item${isExportXMLDisabled ? ' disabled' : ''}`}
              title="Export XML"
            >
              Download QA report XML
            </span>
          </>
        ),
        onClick: () => {
          !isExportXMLDisabled ? handlerExportXML() : null
        },
      },
    ]
  }

  const getCattoolMenu = () => {
    return [
      ...(!isReview && showReviseLink
        ? [
            {
              label: (
                <>
                  <span title="Revise">Revise</span>
                </>
              ),
              onClick: () => {
                window.open(
                  `/revise/${projectName}/${source_code}-${target_code}/${jid}-${reviewPassword}`,
                )
              },
            },
          ]
        : []),
      ...(isReview
        ? [
            {
              label: (
                <>
                  <span title="Translate">Translate</span>
                </>
              ),
              onClick: () => {
                window.open(
                  `/translate/${projectName}/${source_code}-${target_code}/${jid}-${password}`,
                )
              },
            },
          ]
        : []),
      ...(allowLinkToAnalysis && analysisEnabled
        ? [
            {
              label: (
                <>
                  <span title="Analysis">Volume analysis</span>
                </>
              ),
              onClick: () => {
                window.open(`/jobanalysis/${pid}-${jid}-${password}`)
              },
            },
          ]
        : []),
      {
        label: (
          <>
            <span title="XLIFF-to-target converter">
              XLIFF-to-target converter
            </span>
          </>
        ),
        onClick: () => {
          window.open(`/utils/xliff-to-target`)
        },
      },
      {
        label: (
          <>
            <span title="Shortcuts">Shortcuts</span>
          </>
        ),
        onClick: () => openShortcutsModal(),
      },
    ]
  }

  const handlerExportCsv = () => {
    setIsExportCsvDisabled(true)

    exportQualityReport()
      .then(({blob, filename}) => {
        const aTag = document.createElement('a')
        const blobURL = URL.createObjectURL(blob)
        aTag.download = filename
        aTag.href = blobURL
        document.body.appendChild(aTag)
        aTag.click()
        document.body.removeChild(aTag)
      })
      .catch((errors) => {
        const notification = {
          title: 'Error',
          text: `Downloading CSV error status code: ${errors.status}`,
          type: 'error',
        }
        CatToolActions.addNotification(notification)
      })
      .finally(() => setIsExportCsvDisabled(false))
  }

  const handlerExportJson = () => {
    setIsExportJsonDisabled(true)

    exportQualityReport({format: 'json'})
      .then(({blob, filename}) => {
        const aTag = document.createElement('a')
        const blobURL = URL.createObjectURL(blob)
        aTag.download = filename
        aTag.href = blobURL
        document.body.appendChild(aTag)
        aTag.click()
        document.body.removeChild(aTag)
      })
      .catch((errors) => {
        const notification = {
          title: 'Error',
          text: `Downloading JSON error status code: ${errors.status}`,
          type: 'error',
        }
        CatToolActions.addNotification(notification)
      })
      .finally(() => setIsExportJsonDisabled(false))
  }
  const handlerExportXML = () => {
    setIsExportXMLDisabled(true)

    exportQualityReport({format: 'xml'})
      .then(({blob, filename}) => {
        const aTag = document.createElement('a')
        const blobURL = URL.createObjectURL(blob)
        aTag.download = filename
        aTag.href = blobURL
        document.body.appendChild(aTag)
        aTag.click()
        document.body.removeChild(aTag)
      })
      .catch((errors) => {
        const notification = {
          title: 'Error',
          text: `Downloading XML error status code: ${errors.status}`,
          type: 'error',
        }
        CatToolActions.addNotification(notification)
      })
      .finally(() => setIsExportXMLDisabled(false))
  }

  return (
    <DropdownMenu
      dropdownClassName="action-menu"
      align={DROPDOWN_MENU_ALIGN.RIGHT}
      toggleButtonProps={{
        children: <Icon3Dots />,
        size: BUTTON_SIZE.ICON_STANDARD,
        'data-onboarding': cattoolMenu ? 'cattool-actions-menu' : undefined,
      }}
      items={
        cattoolMenu ? getCattoolMenu() : qrMenu ? getQualityReportMenu() : null
      }
    />
  )
}
