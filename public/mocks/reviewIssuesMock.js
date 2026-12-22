// Fixtures shared by the tests of the issue panel.

export const nestedCategories = [
  {
    id: '1',
    label: 'Accuracy',
    subcategories: [],
    severities: [
      {label: 'Minor', code: 'MIN'},
      {label: 'Major', code: 'MAJ'},
    ],
  },
  {
    id: '2',
    label: 'Fluency',
    subcategories: [],
    severities: [{label: 'Minor'}, {label: 'Major'}],
  },
]

export const flatCategories = nestedCategories.map(
  ({id, label, severities}) => ({id, label, severities, id_parent: null}),
)

export const nestedCategoriesWithSubcategories = [
  {
    id: '1',
    label: 'Accuracy',
    subcategories: [
      {id: '11', label: 'Mistranslation', severities: [{label: 'Minor'}]},
      {id: '12', label: 'Omission', severities: [{label: 'Minor'}]},
    ],
  },
  {
    id: '2',
    label: 'Fluency',
    subcategories: [],
    severities: [{label: 'Minor'}],
  },
]

export const flatCategoriesWithSubcategories = [
  {id: '1', label: 'Accuracy', id_parent: null},
  {id: '11', label: 'Mistranslation', id_parent: '1'},
  {id: '12', label: 'Omission', id_parent: '1'},
  {id: '2', label: 'Fluency', id_parent: null},
]

export const setConfig = (overrides = {}) => {
  global.config = {
    lqa_flat_categories: flatCategories,
    lqa_nested_categories: {categories: nestedCategories},
    revisionNumber: 1,
    secondRevisionsCount: 0,
    ownerIsMe: true,
    id_team: 1,
    ...overrides,
  }
}

export const makeIssue = (overrides = {}) => ({
  id: 1,
  id_segment: '100',
  id_category: '1',
  severity: 'Minor',
  revision_number: 1,
  created_at: '2026-01-01 10:00:00',
  comments: [],
  target_text: null,
  uid: 5,
  ...overrides,
})
