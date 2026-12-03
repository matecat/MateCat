import * as indexExports from './index'
import {ReviewIssuesPanel} from './ReviewIssuesPanel'

describe('ReviewIssues/index', () => {
  test('re-exports ReviewIssuesPanel', () => {
    expect(indexExports.ReviewIssuesPanel).toBe(ReviewIssuesPanel)
  })
})
