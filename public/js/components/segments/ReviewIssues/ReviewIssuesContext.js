import {createContext} from 'react'

/**
 * State shared by the issue panel of one segment and everything inside it.
 *
 * - segment, version, selection, isReview, canAct (the segment is not locked)
 * - categories: the result of useIssueCategories
 * - editingIssueId / setEditingIssueId: the issue whose edit form is open
 * - lastAddedIssueId: the issue the reviewer filed last from this panel
 * - deleteIssue(issue): hides the issue and deletes it after an undo window
 * - onIssueFiled(issueId): to call once a new issue is filed
 */
export const ReviewIssuesContext = createContext({})
