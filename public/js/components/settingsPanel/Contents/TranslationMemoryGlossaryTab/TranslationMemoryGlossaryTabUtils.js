import {omit} from 'lodash'

export const SPECIAL_ROWS_ID = {
  defaultTranslationMemory: 'mmSharedKey',
  addSharedResource: 'addSharedResource',
  newResource: 'newResource',
}

export const isOwnerOfKey = (key) => !/[*]/g.test(key)

export const orderTmKeys = (tmKeys, keysOrdered) => {
  const order = (acc, cur) => {
    const copyAcc = [...acc]
    const index = keysOrdered.findIndex((key) => key === cur.key)

    if (index >= 0) {
      const previousItem = copyAcc[index]
      copyAcc[index] = cur
      if (previousItem) copyAcc.push(previousItem)
    } else {
      copyAcc.push(cur)
    }
    return copyAcc
  }
  return Array.isArray(keysOrdered)
    ? tmKeys.reduce(order, []).filter((row) => row)
    : tmKeys
}

// The editor's key rows: the job keys first, then the user's keyring keys the job does not use.
// A job key is marked as set by another user when the server says only someone else can change how the job uses
// it: an owner key for everyone but the job owner, and a key another user added for the job owner.
// A key the user added in the other phase (translate or revise) is left out, its keyring copy too: the job uses it
// only in that phase, so activating it here would have no effect
export const mergeJobAndUserTmKeys = ({jobKeys = [], userKeys = []}) => {
  const hiddenKeys = jobKeys
    .filter(({added_in_other_phase}) => added_in_other_phase)
    .map(({key}) => key)

  return [
    ...jobKeys.map((key) => ({
      ...omit(key, ['set_by_other_user', 'added_in_other_phase']),
      isSetByOtherUser: Boolean(key.set_by_other_user),
    })),
    ...userKeys,
  ]
    .filter(({key}) => !hiddenKeys.includes(key))
    .reduce(
      (acc, cur) =>
        !acc.some(({key}) => key === cur.key) ? [...acc, cur] : acc,
      [],
    )
    .map((key) => ({
      ...key,
      id: key.key,
      isActive: Boolean(key.r || key.w),
      // a masked key is never reordered, even when it is an owner key
      isLocked: !key.owner || !isOwnerOfKey(key.key),
    }))
}

export const getTmDataStructureToSendServer = ({tmKeys = [], keysOrdered}) => {
  const mine = tmKeys
    .filter(({key, isActive}) => isOwnerOfKey(key) && isActive)
    .map(({tm, glos, key, name, r, w, penalty, isSetByOtherUser}) => ({
      tm,
      glos,
      key,
      name,
      r,
      w,
      penalty,
      // the server does not add such a key back when whoever set it has removed it meanwhile
      ...(isSetByOtherUser && {set_by_other_user: true}),
    }))

  return JSON.stringify({
    ownergroup: [],
    mine: orderTmKeys(mine, keysOrdered),
    anonymous: [],
  })
}

// The keys of the selected template as saved, before any unsaved change
export const getSavedTemplateTm = (projectTemplates = []) =>
  projectTemplates.find(
    ({isSelected, isTemporary}) => isSelected && !isTemporary,
  )?.tm ?? []

// A key as the template stores it, without the row-only fields. A zero penalty
// is left out when the saved entry has none, so undoing a change gives back the
// saved entry and the template is no longer shown as modified
export const toTemplateTmEntry = (tmKey, savedTm = []) => {
  const entry = omit(tmKey, ['id', 'isActive', 'isSetByOtherUser'])
  const saved = savedTm.find(({key}) => key === entry.key)

  return entry.penalty || !saved || 'penalty' in saved
    ? entry
    : omit(entry, ['penalty'])
}
