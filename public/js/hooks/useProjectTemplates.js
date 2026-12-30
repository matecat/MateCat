import {useEffect, useRef} from 'react'
import PropTypes from 'prop-types'
import {
  getProjectTemplateDefault,
  getProjectTemplates,
} from '../api/getProjectTemplates/getProjectTemplates'
import useTemplates, {normalizeTemplatesWithNullProps} from './useTemplates'
import {ComponentExtendInterface} from '../utils/ComponentExtendInterface'
import {CHARS_SIZE_COUNTER_TYPES} from '../utils/charsSizeCounterUtil'
import defaultMTOptions from '../components/settingsPanel/Contents/defaultTemplates/mtOptions.json'

export const isStandardTemplate = ({id} = {}) => id === 0

export const STANDARD_TEMPLATE = {
  id: 0,
  name: 'Standard',
  is_default: true,
  uid: 1,
  id_team: 1,
  segmentation_rule: {
    name: 'General',
    id: 'standard',
  },
  mt: {
    id: 1,
    extra: {},
  },
  tm: [],
  payable_rate_template_id: null,
  qa_model_template_id: null,
  get_public_matches: true,
  public_tm_penalty: 0,
  pretranslate: {
    match_101: {enabled: true, status: 'APPROVED', lock: true},
    match_100: {enabled: false, status: 'APPROVED', lock: true},
  },
  created_at: 'Fri, 02 Feb 24 16:48:34 +0100',
  modified_at: 'Fri, 02 Feb 24 16:48:34 +0100',
  filtersTemplateId: null,
  XliffConfigTemplateId: null,
  source_language: null,
  subject: null,
  target_language: [],
  tm_prioritization: false,
  character_counter_count_tags: false,
  character_counter_mode: 'google_ads',
  dialect_strict: false,
  dialect_variants: null,
  mt_quality_value_in_editor: null,
  icu_enabled: true,
}

const CATTOOL_TEMPLATE = {
  id: 0,
  name: '',
}

export const SCHEMA_KEYS = {
  id: 'id',
  uid: 'uid',
  isDefault: 'is_default',
  createdAt: 'created_at',
  modifiedAt: 'modified_at',
  name: 'name',
  idTeam: 'id_team',
  segmentationRule: 'segmentation_rule',
  mt: 'mt',
  tm: 'tm',
  payableRateTemplateId: 'payable_rate_template_id',
  qaModelTemplateId: 'qa_model_template_id',
  getPublicMatches: 'get_public_matches',
  publicTmPenalty: 'public_tm_penalty',
  pretranslate: 'pretranslate',
  filtersTemplateId: 'filters_template_id',
  XliffConfigTemplateId: 'xliff_config_template_id',
  sourceLanguage: 'source_language',
  subject: 'subject',
  targetLanguage: 'target_language',
  tmPrioritization: 'tm_prioritization',
  characterCounterCountTags: 'character_counter_count_tags',
  characterCounterMode: 'character_counter_mode',
  dialectStrict: 'dialect_strict',
  dialectVariants: 'dialect_variants',
  mtQualityValueInEditor: 'mt_quality_value_in_editor',
  subfilteringHandlers: 'subfiltering_handlers',
  icuEnabled: 'icu_enabled',
  mandatoryIssues: 'mandatory_issues',
}

export class UseProjectTemplateInterface extends ComponentExtendInterface {
  getCharacterCounterMode() {}
}

// Exported so a plugin can assign over the member on the singleton. The class
// stays exported as well, for plugins still patching the prototype; core reads
// through the singleton at call time, so either mechanism is seen.
export const useProjectTemplateInterface = new UseProjectTemplateInterface()

function useProjectTemplates({
  tmKeys,
  mtEngines,
  isCattool = config.is_cattool,
} = {}) {
  const {
    templates: projectTemplates,
    setTemplates: setProjectTemplates,
    currentTemplate: currentProjectTemplate,
    modifyingCurrentTemplate,
    checkSpecificTemplatePropsAreModified,
  } = useTemplates(SCHEMA_KEYS)

  const tmKeysRef = useRef()
  tmKeysRef.current = tmKeys
  const mtEnginesRef = useRef()
  mtEnginesRef.current = mtEngines

  const canRetrieveTemplates = Array.isArray(tmKeys) && Array.isArray(mtEngines)

  // retrieve templates
  useEffect(() => {
    if (!canRetrieveTemplates) return

    let cleanup = false

    if (!config.is_cattool) {
      Promise.all([getProjectTemplateDefault(), getProjectTemplates()]).then(
        ([templateDefault, {items}]) => {
          if (!cleanup) {
            const shouldUsePresetCharacterMode = Object.values(
              CHARS_SIZE_COUNTER_TYPES,
            ).some(
              (value) =>
                value === useProjectTemplateInterface.getCharacterCounterMode(),
            )

            const setDefaultExtraMT = (template) => {
              const mt = mtEnginesRef.current.find(
                ({id}) => id === template.mt?.id,
              )

              const defaultExtra = defaultMTOptions[mt?.engine_type]
              if (mt && defaultExtra) {
                return {
                  ...template,
                  mt: {
                    ...template.mt,
                    extra: {
                      ...normalizeTemplatesWithNullProps(
                        [template.mt?.extra ?? {}],
                        defaultExtra,
                      )[0],
                    },
                  },
                }
              }

              return template
            }

            const templateDefaultNormalized = {
              ...templateDefault,
              ...(shouldUsePresetCharacterMode && {
                character_counter_mode:
                  useProjectTemplateInterface.getCharacterCounterMode(),
              }),
            }
            // check if users templates have some properties value to undefined or null and assign them default value
            const templatesNormalized = normalizeTemplatesWithNullProps(
              items.map(setDefaultExtraMT),
              templateDefaultNormalized,
              ['subfiltering_handlers'],
            )

            const shouldStandardToBeDefault = templatesNormalized.every(
              ({is_default}) => !is_default,
            )
            setProjectTemplates(
              [
                {
                  ...templateDefaultNormalized,
                  ...(shouldStandardToBeDefault && {is_default: true}),
                },
                ...templatesNormalized,
              ].map((template) => ({
                ...template,
                tm: template.tm.map((item) => ({
                  ...item,
                  name:
                    tmKeysRef.current.find(({key}) => key === item.key)?.name ??
                    item.name,
                })),
                isSelected: template.is_default,
              })),
            )
          }
        },
      )
    } else {
      setProjectTemplates([{...STANDARD_TEMPLATE, isSelected: true}])
    }

    return () => (cleanup = true)
  }, [canRetrieveTemplates, setProjectTemplates])

  useEffect(() => {
    if (isCattool) {
      setProjectTemplates([{...CATTOOL_TEMPLATE, isSelected: true}])
    }
  }, [isCattool, setProjectTemplates])

  return {
    projectTemplates,
    currentProjectTemplate,
    setProjectTemplates,
    modifyingCurrentTemplate,
    checkSpecificTemplatePropsAreModified,
  }
}

useProjectTemplates.propTypes = {
  tmKeys: PropTypes.array,
  mtEngines: PropTypes.array,
  isCattool: PropTypes.bool,
}

export default useProjectTemplates
