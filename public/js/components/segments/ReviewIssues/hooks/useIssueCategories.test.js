import {renderHook} from '@testing-library/react'
import {useIssueCategories} from './useIssueCategories'

beforeEach(() => {
  global.config = {
    lqa_flat_categories: [
      {id: '10', label: 'Accuracy', id_parent: null},
      {id: '11', label: 'Mistranslation', id_parent: '10'},
      {id: '2', label: 'Style', id_parent: null},
    ],
    lqa_nested_categories: {
      categories: [
        {
          id: '10',
          label: 'Accuracy',
          subcategories: [
            {id: '11', label: 'Mistranslation', severities: [{label: 'Minor'}]},
          ],
        },
        {
          id: '2',
          label: 'Style',
          subcategories: [],
          severities: [{label: 'Major'}],
        },
      ],
    },
  }
})

test('orders the categories and lists the rows of the form', () => {
  const {result} = renderHook(() => useIssueCategories())
  expect(result.current.nested.map(({id}) => id)).toEqual(['2', '10'])
  expect(result.current.selectable.map(({id}) => id)).toEqual(['2', '11'])
  expect(result.current.withSubcategories).toBe(true)
})

test('finds a subcategory and its severities', () => {
  const {result} = renderHook(() => useIssueCategories())
  expect(result.current.getCategory(11)).toMatchObject({
    label: 'Mistranslation',
    id_parent: '10',
  })
  expect(result.current.getSeverity('11', 'Minor')).toEqual({label: 'Minor'})
  expect(result.current.getSeverity('11', 'Unknown')).toBeUndefined()
  expect(result.current.getCategory('99')).toBeUndefined()
})

test('copes with a job without LQA model', () => {
  global.config = {}
  const {result} = renderHook(() => useIssueCategories())
  expect(result.current.selectable).toEqual([])
  expect(result.current.withSubcategories).toBe(false)
})
