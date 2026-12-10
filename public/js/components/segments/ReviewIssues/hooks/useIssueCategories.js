import {useMemo} from 'react'
import {
  getSelectableCategories,
  hasSubcategories,
  sortCategories,
} from '../issueUtils'

/**
 * The LQA categories of the job, read once from the page config.
 *
 * - `nested`: top-level categories, ordered by id, with their subcategories
 * - `selectable`: the rows of the issue form, in the order they are rendered
 * - `withSubcategories`: whether the form groups rows under their parent
 * - `getCategory(id)`: any category or subcategory by id
 * - `getSeverity(categoryId, label)`: a severity of that category
 */
export const useIssueCategories = () =>
  useMemo(() => {
    const flat = config.lqa_flat_categories ?? []
    const nested = sortCategories(config.lqa_nested_categories?.categories)

    const byId = new Map(
      flat.map((category) => [String(category.id), category]),
    )
    // The nested list carries the severities of every row, subcategories
    // included, so it fills in whatever the flat list lacks.
    getSelectableCategories(nested).forEach((category) => {
      const key = String(category.id)
      byId.set(key, {...category, ...byId.get(key)})
    })

    const getCategory = (id) => byId.get(String(id))
    const getSeverity = (categoryId, label) =>
      getCategory(categoryId)?.severities?.find(
        (severity) => severity.label === label,
      )

    return {
      nested,
      selectable: getSelectableCategories(nested),
      withSubcategories: hasSubcategories(nested),
      getCategory,
      getSeverity,
    }
  }, [])
