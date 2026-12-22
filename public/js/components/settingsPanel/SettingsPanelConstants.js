import {SCHEMA_KEYS} from '../../hooks/useProjectTemplates'

export const SETTINGS_PANEL_TABS = {
  translationMemoryGlossary: 'tm',
  machineTranslation: 'mt',
  other: 'other',
  analysis: 'analysis',
  qualityFramework: 'qf',
  fileImport: 'fileImport',
  editorSettings: 'editorSettings',
  editorOther: 'editorOther',
}

export const TM_SUBTABS = {
  resourceManagement: 'resourceManagement',
  advanced: 'advanced',
}

export const TEMPLATE_PROPS_BY_TM_SUBTAB = {
  [TM_SUBTABS.resourceManagement]: [
    SCHEMA_KEYS.tm,
    SCHEMA_KEYS.getPublicMatches,
    SCHEMA_KEYS.publicTmPenalty,
    SCHEMA_KEYS.tmPrioritization,
  ],
  [TM_SUBTABS.advanced]: [SCHEMA_KEYS.pretranslate, SCHEMA_KEYS.dialectStrict],
}

export const TEMPLATE_PROPS_BY_TAB = {
  [SETTINGS_PANEL_TABS.translationMemoryGlossary]: [
    ...TEMPLATE_PROPS_BY_TM_SUBTAB[TM_SUBTABS.resourceManagement],
    ...TEMPLATE_PROPS_BY_TM_SUBTAB[TM_SUBTABS.advanced],
  ],
  [SETTINGS_PANEL_TABS.machineTranslation]: [SCHEMA_KEYS.mt],
  [SETTINGS_PANEL_TABS.qualityFramework]: [SCHEMA_KEYS.qaModelTemplateId],
  [SETTINGS_PANEL_TABS.fileImport]: [
    SCHEMA_KEYS.segmentationRule,
    SCHEMA_KEYS.filtersTemplateId,
    SCHEMA_KEYS.XliffConfigTemplateId,
  ],
  [SETTINGS_PANEL_TABS.analysis]: [SCHEMA_KEYS.payableRateTemplateId],
  [SETTINGS_PANEL_TABS.other]: [
    SCHEMA_KEYS.speech2text,
    SCHEMA_KEYS.tagProjection,
    SCHEMA_KEYS.lexica,
    SCHEMA_KEYS.crossLanguageMatches,
    SCHEMA_KEYS.idTeam,
  ],
  [SETTINGS_PANEL_TABS.editorSettings]: [],
  [SETTINGS_PANEL_TABS.editorOther]: [],
}

export const DEFAULT_ENGINE_MEMORY = {
  id: 1,
  name: 'Lara (free)',
  description:
    'Free version of Lara that adapts to your translation memories and learns from your corrections. For even better quality, upgrade to Lara to unlock glossaries, different translation styles and alternative translations. <a href="https://app.laratranslate.com/pricing" target="_blank" rel="noopener noreferrer">Click here</a>.',
  default: true,
  engine_type: 'MMTLite',
}
