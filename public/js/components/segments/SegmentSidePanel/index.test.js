import * as indexExports from './index'
import {
  SegmentSidePanel,
  SidePanelSection,
  SIDE_PANEL_ACCENT,
} from './SegmentSidePanel'
import {formatPanelDate} from './formatPanelDate'

describe('SegmentSidePanel/index', () => {
  test('re-exports the side panel shell and its helpers', () => {
    expect(indexExports.SegmentSidePanel).toBe(SegmentSidePanel)
    expect(indexExports.SidePanelSection).toBe(SidePanelSection)
    expect(indexExports.SIDE_PANEL_ACCENT).toBe(SIDE_PANEL_ACCENT)
    expect(indexExports.formatPanelDate).toBe(formatPanelDate)
  })
})
