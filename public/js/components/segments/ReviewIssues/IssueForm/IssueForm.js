import React, {useContext} from 'react'
import PropTypes from 'prop-types'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {useSubmitIssue} from '../hooks/useSubmitIssue'
import {useIssueKeyboardNavigation} from '../hooks/useIssueKeyboardNavigation'
import {getIssueSelection} from '../issueUtils'
import {CategoryRow} from './CategoryRow'
import {SPINNER_LOADER_SIZE, SpinnerLoader} from '../../../common/SpinnerLoader'
import styles from './IssueForm.module.scss'

/**
 * The LQA categories with their severities: picking a severity files a new
 * issue, or, with `editingIssue`, changes that issue's category and severity.
 */
export const IssueForm = ({
  editingIssue,
  keyboardEnabled = false,
  onSuccess,
}) => {
  const {segment, version, selection, categories} =
    useContext(ReviewIssuesContext)

  const {submitIssue, isSubmitting} = useSubmitIssue({
    segment,
    version,
    // An edit keeps the text the issue was filed on
    selection: editingIssue ? getIssueSelection(editingIssue) : selection,
    editingIssue,
    onSuccess,
  })

  const keyboard = useIssueKeyboardNavigation({
    categories: categories.selectable,
    onSubmit: submitIssue,
    enabled: keyboardEnabled,
  })

  const getHighlightedSeverityIndex = (category) => {
    if (keyboard.active) {
      return keyboard.categoryId === String(category.id)
        ? keyboard.severityIndex
        : null
    }
    if (
      editingIssue &&
      String(editingIssue.id_category) === String(category.id)
    ) {
      const index = (category.severities ?? []).findIndex(
        ({label}) => label === editingIssue.severity,
      )
      return index >= 0 ? index : null
    }
    return null
  }

  const renderRow = (category) => (
    <CategoryRow
      key={category.id}
      category={category}
      onSelectSeverity={submitIssue}
      highlightedSeverityIndex={getHighlightedSeverityIndex(category)}
      disabled={isSubmitting}
    />
  )

  return (
    <div className={styles.form} aria-busy={isSubmitting}>
      {isSubmitting && (
        <div className={styles.loader}>
          <SpinnerLoader size={SPINNER_LOADER_SIZE.SMALL} label="" />
        </div>
      )}
      {categories.withSubcategories
        ? categories.nested.map((group) => (
            <div key={group.id} className={styles.group}>
              <div className={styles.groupLabel}>{group.label}</div>
              {(group.subcategories?.length > 0
                ? group.subcategories
                : [group]
              ).map(renderRow)}
            </div>
          ))
        : categories.selectable.map(renderRow)}
    </div>
  )
}

IssueForm.propTypes = {
  editingIssue: PropTypes.object,
  keyboardEnabled: PropTypes.bool,
  onSuccess: PropTypes.func,
}
