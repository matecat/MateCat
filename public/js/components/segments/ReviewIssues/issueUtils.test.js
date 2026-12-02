import {
  buildIssuePayload,
  canUserManageIssue,
  collectIssues,
  cycleIndex,
  formatCommentDate,
  getInitialRevisionTab,
  getIssueSelection,
  getLatestVersionNumber,
  getSelectableCategories,
  getSeverityShortLabel,
  groupByParentCategory,
  hasSubcategories,
  REVISION_TAB,
  sortByDateDesc,
  sortCategories,
  splitByRevision,
} from './issueUtils'

describe('collectIssues', () => {
  test('flattens the issues of every version', () => {
    expect(
      collectIssues([
        {issues: [{id: 1}]},
        {issues: []},
        {},
        {issues: [{id: 2}]},
      ]),
    ).toEqual([{id: 1}, {id: 2}])
  })

  test('returns no issues without versions', () => {
    expect(collectIssues()).toEqual([])
  })
})

test('getLatestVersionNumber reads the first version, 0 without one', () => {
  expect(
    getLatestVersionNumber([{version_number: 4}, {version_number: 3}]),
  ).toBe(4)
  expect(getLatestVersionNumber([])).toBe(0)
})

test('sortByDateDesc puts the newest first without mutating the input', () => {
  const issues = [
    {id: 1, created_at: '2026-01-01 10:00:00'},
    {id: 2, created_at: '2026-01-03 10:00:00'},
    {id: 3, created_at: '2026-01-02 10:00:00'},
  ]
  expect(sortByDateDesc(issues).map(({id}) => id)).toEqual([2, 3, 1])
  expect(issues.map(({id}) => id)).toEqual([1, 2, 3])
})

test('splitByRevision files R2 issues apart from the rest', () => {
  expect(
    splitByRevision([
      {id: 1, revision_number: 1},
      {id: 2, revision_number: 2},
      {id: 3},
    ]),
  ).toEqual({
    r1: [{id: 1, revision_number: 1}, {id: 3}],
    r2: [{id: 2, revision_number: 2}],
  })
})

describe('groupByParentCategory', () => {
  const categories = {
    10: {id: '10', label: 'Accuracy', id_parent: null},
    11: {id: '11', label: 'Mistranslation', id_parent: '10'},
    20: {id: '20', label: 'Fluency', id_parent: null},
  }
  const getCategory = (id) => categories[id]

  test('groups subcategory issues under their parent, newest first', () => {
    const groups = groupByParentCategory(
      [
        {id: 1, id_category: '11', created_at: '2026-01-01'},
        {id: 2, id_category: '20', created_at: '2026-01-02'},
        {id: 3, id_category: '10', created_at: '2026-01-03'},
      ],
      getCategory,
    )
    expect(groups.map(({category}) => category.label)).toEqual([
      'Accuracy',
      'Fluency',
    ])
    expect(groups[0].issues.map(({id}) => id)).toEqual([3, 1])
  })

  test('skips issues of an unknown category', () => {
    expect(
      groupByParentCategory([{id: 1, id_category: '99'}], getCategory),
    ).toEqual([])
  })
})

describe('getInitialRevisionTab', () => {
  test('prefers the current revision when it has issues', () => {
    expect(getInitialRevisionTab({r1: [1], r2: [1]}, 2)).toBe(REVISION_TAB.R2)
    expect(getInitialRevisionTab({r1: [1], r2: [1]}, 1)).toBe(REVISION_TAB.R1)
  })

  test('falls back to the tab that has issues', () => {
    expect(getInitialRevisionTab({r1: [], r2: [1]}, 1)).toBe(REVISION_TAB.R2)
    expect(getInitialRevisionTab({r1: [1], r2: []}, 2)).toBe(REVISION_TAB.R1)
    expect(getInitialRevisionTab({r1: [], r2: []}, 2)).toBe(REVISION_TAB.R1)
  })
})

describe('categories', () => {
  const nested = [
    {id: '20', label: 'Fluency', subcategories: []},
    {
      id: '10',
      label: 'Accuracy',
      subcategories: [
        {id: '11', label: 'Mistranslation'},
        {id: '12', label: 'Omission'},
      ],
    },
  ]

  test('getSelectableCategories lists subcategories in place of their parent', () => {
    expect(getSelectableCategories(nested).map(({id}) => id)).toEqual([
      '20',
      '11',
      '12',
    ])
  })

  test('hasSubcategories looks at every category, not only the first', () => {
    expect(hasSubcategories(nested)).toBe(true)
    expect(hasSubcategories([nested[0]])).toBe(false)
  })

  test('sortCategories orders by numeric id', () => {
    expect(
      sortCategories([{id: '100'}, {id: '20'}, {id: '3'}]).map(({id}) => id),
    ).toEqual(['3', '20', '100'])
  })
})

test('cycleIndex wraps both ways, also with a single item', () => {
  expect(cycleIndex(2, 1, 3)).toBe(0)
  expect(cycleIndex(0, -1, 3)).toBe(2)
  expect(cycleIndex(0, -1, 1)).toBe(0)
  expect(cycleIndex(0, 1, 0)).toBe(0)
})

test('getSeverityShortLabel prefers the code', () => {
  expect(getSeverityShortLabel({label: 'Minor', code: 'MIN'})).toBe('MIN')
  expect(getSeverityShortLabel({label: 'Critical'})).toBe('Cri')
})

describe('buildIssuePayload', () => {
  const category = {id: '10'}
  const selection = {
    selected_string: 'casa',
    start_node: 1,
    start_offset: 2,
    end_node: 3,
    end_offset: 4,
  }

  test('covers the whole segment without a selection', () => {
    expect(
      buildIssuePayload({
        category,
        severity: 'Minor',
        version: 2,
        selection: null,
      }),
    ).toEqual({
      id_category: '10',
      severity: 'Minor',
      version: 2,
      start_node: 0,
      start_offset: 0,
      end_node: 0,
      end_offset: 0,
    })
  })

  test('sends the selected range under the keys the server reads', () => {
    expect(
      buildIssuePayload({category, severity: 'Minor', version: 2, selection}),
    ).toEqual({
      id_category: '10',
      severity: 'Minor',
      version: 2,
      target_text: 'casa',
      start_node: 1,
      start_offset: 2,
      end_node: 3,
      end_offset: 4,
    })
  })

  test('keeps the text but not the offsets on a split part', () => {
    expect(
      buildIssuePayload({
        category,
        severity: 'Minor',
        version: 2,
        selection,
        isSplitPart: true,
      }),
    ).toMatchObject({
      target_text: 'casa',
      start_node: 0,
      start_offset: 0,
      end_node: 0,
      end_offset: 0,
    })
  })
})

test('getIssueSelection rebuilds the range of an issue on selected text', () => {
  expect(
    getIssueSelection({
      target_text: 'casa',
      start_node: 1,
      start_offset: 2,
      end_node: 3,
      end_offset: 4,
    }),
  ).toEqual({
    selected_string: 'casa',
    start_node: 1,
    start_offset: 2,
    end_node: 3,
    end_offset: 4,
  })
  expect(getIssueSelection({target_text: null})).toBeNull()
  expect(getIssueSelection(undefined)).toBeNull()
})

describe('canUserManageIssue', () => {
  beforeEach(() => {
    global.config = {ownerIsMe: false, id_team: 7}
  })

  test('lets the owner, a team member or the author manage the issue', () => {
    const issue = {uid: 5}
    expect(canUserManageIssue(issue, {teams: [], user: {uid: 1}})).toBe(false)
    expect(canUserManageIssue(issue, {teams: [{id: 7}], user: {uid: 1}})).toBe(
      true,
    )
    expect(canUserManageIssue(issue, {teams: [], user: {uid: 5}})).toBe(true)
    global.config.ownerIsMe = true
    expect(canUserManageIssue(issue, {})).toBe(true)
  })
})

test('formatCommentDate parses the server format and passes through junk', () => {
  expect(formatCommentDate('2026-01-02 10:30:00')).toMatch(/2026/)
  expect(formatCommentDate('not a date')).toBe('not a date')
  expect(formatCommentDate(undefined)).toBe('')
})
