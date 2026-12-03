import React, {useContext, useEffect, useState} from 'react'
import PropTypes from 'prop-types'
import {ReviewIssuesContext} from '../ReviewIssuesContext'
import {SegmentedControl} from '../../../common/SegmentedControl'
import {
  getInitialRevisionTab,
  groupByParentCategory,
  REVISION_TAB,
  sortByDateDesc,
  splitByRevision,
} from '../issueUtils'
import {IssueCard} from './IssueCard'
import styles from './IssueList.module.scss'

const isSecondRevisionEnabled = () => config.secondRevisionsCount > 0

const getCurrentRevisionTab = () =>
  config.revisionNumber === 2 ? REVISION_TAB.R2 : REVISION_TAB.R1

const IssueGroups = ({issues}) => {
  const {categories} = useContext(ReviewIssuesContext)

  if (issues.length === 0) {
    return <p className={styles.empty}>No issues in this revision.</p>
  }

  if (!categories.withSubcategories) {
    return sortByDateDesc(issues).map((issue) => (
      <IssueCard key={issue.id} issue={issue} />
    ))
  }

  return groupByParentCategory(issues, categories.getCategory).map(
    ({category, issues}) => (
      <div key={category.id} className={styles.group}>
        <div className={styles.groupLabel}>{category.label}</div>
        {issues.map((issue) => (
          <IssueCard key={issue.id} issue={issue} />
        ))}
      </div>
    ),
  )
}

IssueGroups.propTypes = {
  issues: PropTypes.arrayOf(PropTypes.object).isRequired,
}

/**
 * The issues of the segment, split in an R1 and an R2 tab when the job has a
 * second revision.
 */
export const IssueList = ({issues}) => {
  const {segment, lastAddedIssueId, setEditingIssueId} =
    useContext(ReviewIssuesContext)
  const byRevision = splitByRevision(issues)
  const withTabs = isSecondRevisionEnabled()

  const [selectedTab, setSelectedTab] = useState(() =>
    getInitialRevisionTab(byRevision, config.revisionNumber),
  )

  // A new issue belongs to the current revision: show its tab.
  useEffect(() => {
    if (lastAddedIssueId) setSelectedTab(getCurrentRevisionTab())
  }, [lastAddedIssueId])

  if (!withTabs) {
    return (
      <div className={styles.list}>
        <div className={styles.scroll}>
          <IssueGroups issues={issues} />
        </div>
      </div>
    )
  }

  // The ids become DOM ids of the radio inputs: keep them unique per segment.
  const toOptionId = (tab) => `issues-${tab}-${segment.sid}`

  return (
    <div className={styles.list}>
      <SegmentedControl
        name={`issues-revision-${segment.sid}`}
        className={`${styles.tabs} ${
          selectedTab === REVISION_TAB.R2 ? styles.tabsR2 : styles.tabsR1
        }`}
        compact
        selectedId={toOptionId(selectedTab)}
        onChange={(optionId) => {
          // The edit form of the other tab unmounts: leave no edit behind, or
          // the new-issue form stays without keyboard navigation.
          setEditingIssueId(undefined)
          setSelectedTab(
            Object.values(REVISION_TAB).find(
              (tab) => toOptionId(tab) === optionId,
            ),
          )
        }}
        options={[REVISION_TAB.R1, REVISION_TAB.R2].map((tab) => ({
          id: toOptionId(tab),
          name: `${tab.toUpperCase()} issues (${byRevision[tab].length})`,
        }))}
      />
      <div className={styles.scroll}>
        <IssueGroups issues={byRevision[selectedTab]} />
      </div>
    </div>
  )
}

IssueList.propTypes = {
  issues: PropTypes.arrayOf(PropTypes.object).isRequired,
}
