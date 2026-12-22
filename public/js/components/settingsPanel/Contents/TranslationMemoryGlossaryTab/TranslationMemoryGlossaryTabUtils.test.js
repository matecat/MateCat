import {
  SPECIAL_ROWS_ID,
  isOwnerOfKey,
  orderTmKeys,
  getTmDataStructureToSendServer,
  toTemplateTmEntry,
  mergeJobAndUserTmKeys,
} from './TranslationMemoryGlossaryTabUtils'

describe('TranslationMemoryGlossaryTabUtils', () => {
  test('SPECIAL_ROWS_ID exposes the expected ids', () => {
    expect(SPECIAL_ROWS_ID).toEqual({
      defaultTranslationMemory: 'mmSharedKey',
      addSharedResource: 'addSharedResource',
      newResource: 'newResource',
    })
  })

  describe('isOwnerOfKey', () => {
    test('returns true for a key without asterisks', () => {
      expect(isOwnerOfKey('abc123')).toBe(true)
    })

    test('returns false for a key containing an asterisk', () => {
      expect(isOwnerOfKey('abc*123')).toBe(false)
    })
  })

  describe('orderTmKeys', () => {
    const keyA = {key: 'a'}
    const keyB = {key: 'b'}
    const keyC = {key: 'c'}

    test('returns tmKeys unchanged when keysOrdered is not an array', () => {
      const tmKeys = [keyA, keyB]
      expect(orderTmKeys(tmKeys, undefined)).toBe(tmKeys)
    })

    test('reorders tmKeys following keysOrdered', () => {
      const result = orderTmKeys([keyA, keyB, keyC], ['c', 'a', 'b'])
      expect(result).toEqual([keyC, keyA, keyB])
    })

    test('appends keys not present in keysOrdered at the end', () => {
      const result = orderTmKeys([keyA, keyB, keyC], ['b'])
      expect(result).toEqual([keyB, keyA, keyC])
    })

    test('filters out empty/falsy slots produced during reduction', () => {
      const result = orderTmKeys([keyA], ['x', 'y'])
      expect(result).toEqual([keyA])
    })
  })

  describe('getTmDataStructureToSendServer', () => {
    test('keeps only active, owned keys and serializes the expected shape', () => {
      const tmKeys = [
        {
          tm: true,
          glos: false,
          key: 'ownedActive',
          name: 'Owned Active',
          r: true,
          w: false,
          penalty: 0,
          isActive: true,
        },
        {
          tm: true,
          glos: true,
          key: 'ownedInactive',
          name: 'Owned Inactive',
          r: false,
          w: false,
          penalty: 0,
          isActive: false,
        },
        {
          tm: false,
          glos: true,
          key: 'notOwned*',
          name: 'Not Owned',
          r: true,
          w: true,
          penalty: 10,
          isActive: true,
        },
      ]

      const result = JSON.parse(
        getTmDataStructureToSendServer({tmKeys, keysOrdered: ['ownedActive']}),
      )

      expect(result).toEqual({
        ownergroup: [],
        anonymous: [],
        mine: [
          {
            tm: true,
            glos: false,
            key: 'ownedActive',
            name: 'Owned Active',
            r: true,
            w: false,
            penalty: 0,
          },
        ],
      })
    })

    test('marks the keys set by another user, and only those', () => {
      const row = {key: 'a', name: 'A', r: true, w: true, isActive: true}
      const {mine} = JSON.parse(
        getTmDataStructureToSendServer({
          tmKeys: [
            {...row, isSetByOtherUser: true},
            {...row, key: 'b', isSetByOtherUser: false},
          ],
        }),
      )

      expect(mine[0].set_by_other_user).toBe(true)
      expect(mine[1]).not.toHaveProperty('set_by_other_user')
    })

    test('defaults tmKeys to an empty array when not provided', () => {
      const result = JSON.parse(
        getTmDataStructureToSendServer({keysOrdered: []}),
      )
      expect(result).toEqual({ownergroup: [], anonymous: [], mine: []})
    })
  })
})

describe('toTemplateTmEntry', () => {
  const row = {
    id: 'abc',
    isActive: true,
    key: 'abc',
    name: 'My key',
    r: true,
    w: true,
    penalty: 0,
  }

  test('undoing a change gives back a saved entry that has no penalty', () => {
    const saved = {key: 'abc', name: 'My key', r: true, w: true}

    expect(toTemplateTmEntry(row, [saved])).toEqual(saved)
  })

  test('keeps a zero penalty the saved entry already has', () => {
    const saved = {key: 'abc', name: 'My key', r: true, w: true, penalty: 0}

    expect(toTemplateTmEntry(row, [saved])).toEqual(saved)
  })

  test('keeps a penalty the user set', () => {
    const saved = {key: 'abc', name: 'My key', r: true, w: true}

    expect(toTemplateTmEntry({...row, penalty: 5}, [saved])).toEqual({
      ...saved,
      penalty: 5,
    })
  })

  test('keeps the penalty of a key the template did not have', () => {
    expect(toTemplateTmEntry(row, [])).toEqual({
      key: 'abc',
      name: 'My key',
      r: true,
      w: true,
      penalty: 0,
    })
  })
})

describe('mergeJobAndUserTmKeys', () => {
  const ownerJobKey = {key: 'ownerkey', owner: true, r: 1, w: 0}
  const translatorJobKey = {key: 'mykey', owner: false, r: 1, w: 1}
  const keyringOnly = {key: 'keyringonly', owner: true, r: 0, w: 0}

  test('locks the job keys the server marks as set by another user', () => {
    const rows = mergeJobAndUserTmKeys({
      jobKeys: [
        {...ownerJobKey, set_by_other_user: true},
        {...translatorJobKey, set_by_other_user: false},
      ],
      userKeys: [keyringOnly],
    })

    expect(
      rows.map(({key, isSetByOtherUser}) => [key, isSetByOtherUser]),
    ).toEqual([
      ['ownerkey', true],
      ['mykey', false],
      ['keyringonly', undefined],
    ])
  })

  test('follows the server for a key another user added, whatever the key owner flag', () => {
    // a team member who is not the job owner added mykey: the server leaves it editable for them
    const rows = mergeJobAndUserTmKeys({
      jobKeys: [
        {...ownerJobKey, set_by_other_user: false},
        {...translatorJobKey, set_by_other_user: true},
      ],
    })

    expect(rows.map(({isSetByOtherUser}) => isSetByOtherUser)).toEqual([
      false,
      true,
    ])
  })

  test('keeps the job copy of a key that is also in the keyring, without the server field', () => {
    const rows = mergeJobAndUserTmKeys({
      jobKeys: [{...ownerJobKey, set_by_other_user: true}],
      userKeys: [{...ownerJobKey, r: 0, w: 0}],
    })

    expect(rows).toEqual([
      {
        ...ownerJobKey,
        id: 'ownerkey',
        isActive: true,
        isLocked: false,
        isSetByOtherUser: true,
      },
    ])
  })

  test('leaves out a key the user added in the other phase, its keyring copy too', () => {
    const rows = mergeJobAndUserTmKeys({
      jobKeys: [
        {...ownerJobKey, added_in_other_phase: false},
        {...translatorJobKey, added_in_other_phase: true},
      ],
      userKeys: [{...translatorJobKey, owner: true, r: 0, w: 0}, keyringOnly],
    })

    expect(rows.map(({key}) => key)).toEqual(['ownerkey', 'keyringonly'])
    // the server field never reaches the rows
    expect(rows[0]).not.toHaveProperty('added_in_other_phase')
  })

  test('does not lock a job key the server sends without the flag', () => {
    const rows = mergeJobAndUserTmKeys({jobKeys: [translatorJobKey]})

    expect(rows[0].isSetByOtherUser).toBe(false)
  })

  test('never lets a masked key be reordered, even an owner key', () => {
    const rows = mergeJobAndUserTmKeys({
      jobKeys: [ownerJobKey, {...ownerJobKey, key: '***************key02'}],
    })

    expect(rows.map(({isLocked}) => isLocked)).toEqual([false, true])
  })

  test('toTemplateTmEntry leaves the flags out of the template', () => {
    expect(
      toTemplateTmEntry({
        key: 'k',
        r: true,
        w: false,
        isSetByOtherUser: true,
      }),
    ).toEqual({key: 'k', r: true, w: false})
  })
})
