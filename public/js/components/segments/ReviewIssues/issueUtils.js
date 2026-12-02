// A range covering the whole segment. An issue on a split part is stored on
// the whole segment, where offsets measured inside the part would point at
// the wrong text, so a split part always uses this range.
const FULL_SEGMENT_RANGE = {
  start_node: 0,
  start_offset: 0,
  end_node: 0,
  end_offset: 0,
}

export const REVISION_TAB = {
  R1: 'r1',
  R2: 'r2',
}

/**
 * All the issues of a segment, across its versions.
 *
 * @param {Array<{issues?: Array}>} versions
 * @returns {Array}
 */
export const collectIssues = (versions = []) =>
  versions.flatMap(({issues}) => (Array.isArray(issues) ? issues : []))

/**
 * Version number the next issue is filed against: the latest version, 0 when
 * the segment has none yet.
 */
export const getLatestVersionNumber = (versions = []) =>
  versions[0]?.version_number ?? 0

export const sortByDateDesc = (issues) =>
  [...issues].sort((a, b) => new Date(b.created_at) - new Date(a.created_at))

/**
 * Issues split by the revision phase that filed them.
 *
 * @returns {{r1: Array, r2: Array}}
 */
export const splitByRevision = (issues) => ({
  [REVISION_TAB.R1]: issues.filter(
    ({revision_number}) => revision_number !== 2,
  ),
  [REVISION_TAB.R2]: issues.filter(
    ({revision_number}) => revision_number === 2,
  ),
})

/**
 * Issues grouped under the top-level category they belong to (the parent of a
 * subcategory, the category itself otherwise), newest first in each group.
 * Groups keep the order in which their first issue appears.
 *
 * @param {Array} issues
 * @param {(id: string|number) => object|undefined} getCategory
 * @returns {Array<{category: object, issues: Array}>}
 */
export const groupByParentCategory = (issues, getCategory) => {
  const groups = new Map()
  sortByDateDesc(issues).forEach((issue) => {
    const category = getCategory(issue.id_category)
    if (!category) return
    const parent = category.id_parent
      ? (getCategory(category.id_parent) ?? category)
      : category
    const key = String(parent.id)
    if (!groups.has(key)) groups.set(key, {category: parent, issues: []})
    groups.get(key).issues.push(issue)
  })
  return [...groups.values()]
}

/**
 * Tab to show first: the current revision's own tab when it has issues,
 * otherwise whichever tab has any.
 */
export const getInitialRevisionTab = ({r1, r2}, revisionNumber) => {
  if (revisionNumber === 2 && r2.length > 0) return REVISION_TAB.R2
  if (r1.length > 0) return REVISION_TAB.R1
  return r2.length > 0 ? REVISION_TAB.R2 : REVISION_TAB.R1
}

/**
 * Categories in the order the form renders them, each one a row the reviewer
 * can pick: the subcategories of a category that has them, the category itself
 * otherwise. The flat list from the config also holds the parents, which are
 * never a row of their own when they have subcategories.
 */
export const getSelectableCategories = (nestedCategories) =>
  nestedCategories.flatMap((category) =>
    category.subcategories?.length > 0 ? category.subcategories : [category],
  )

export const hasSubcategories = (nestedCategories) =>
  nestedCategories.some((category) => category.subcategories?.length > 0)

export const sortCategories = (nestedCategories = []) =>
  [...nestedCategories].sort((a, b) => parseInt(a.id) - parseInt(b.id))

/**
 * Index one step forward or back in a list of `length` items, wrapping around.
 */
export const cycleIndex = (index, step, length) =>
  length > 0 ? (((index + step) % length) + length) % length : 0

/**
 * Short label of a severity: its code when it has one, the first three letters
 * of its label otherwise.
 */
export const getSeverityShortLabel = (severity) =>
  severity.code || severity.label.substring(0, 3)

/**
 * Payload of a new or edited issue.
 *
 * @param {object} options
 * @param {object} options.category
 * @param {string} options.severity severity label
 * @param {number} options.version
 * @param {object|null} options.selection text selected in the target
 * @param {boolean} options.isSplitPart
 */
export const buildIssuePayload = ({
  category,
  severity,
  version,
  selection,
  isSplitPart,
}) => {
  const base = {id_category: category.id, severity, version}
  if (!selection) return {...base, ...FULL_SEGMENT_RANGE}
  return {
    ...base,
    target_text: selection.selected_string,
    ...(isSplitPart
      ? FULL_SEGMENT_RANGE
      : {
          start_node: selection.start_node,
          start_offset: selection.start_offset,
          end_node: selection.end_node,
          end_offset: selection.end_offset,
        }),
  }
}

/**
 * The text range an existing issue was filed on, in the shape of a selection,
 * so that editing its category or severity keeps it. Null for an issue on the
 * whole segment.
 */
export const getIssueSelection = (issue) =>
  issue?.target_text
    ? {
        selected_string: issue.target_text,
        start_node: issue.start_node,
        start_offset: issue.start_offset,
        end_node: issue.end_node,
        end_offset: issue.end_offset,
      }
    : null

/**
 * Whether the current user may edit or delete an issue: the job owner, a member
 * of the job's team, or the issue's author.
 */
export const canUserManageIssue = (issue, userInfo) =>
  Boolean(
    config.ownerIsMe ||
    userInfo?.teams?.some(({id}) => id === config.id_team) ||
    (userInfo?.user && userInfo.user.uid === issue.uid),
  )

const commentDateFormat = new Intl.DateTimeFormat(undefined, {
  dateStyle: 'medium',
  timeStyle: 'short',
})

/**
 * Date of an issue comment as the reader's locale writes it. The server sends
 * `YYYY-MM-DD HH:mm:ss`, which not every engine parses with the space.
 */
export const formatCommentDate = (value) => {
  if (!value) return ''
  const date = new Date(String(value).replace(' ', 'T'))
  return Number.isNaN(date.getTime())
    ? String(value)
    : commentDateFormat.format(date)
}
