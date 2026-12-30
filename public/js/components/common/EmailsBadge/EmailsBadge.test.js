import React from 'react'

import {render, screen, fireEvent} from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import {EmailsBadge, SPECIALS_SEPARATORS} from './EmailsBadge'

test('Component works properly', async () => {
  const user = userEvent.setup()
  let emails = []
  const setEmails = (data) => (emails = data)

  render(<EmailsBadge name="invite" value={emails} onChange={setEmails} />)

  const inputElement = screen.getByTestId('email-input')
  const areaElement = screen.getByTestId('email-area')

  await user.type(inputElement, 'abcd test@mail.com')
  expect(inputElement).toHaveValue('test@mail.com')

  await user.click(document.body)
  expect(emails).toEqual(['abcd', 'test@mail.com'])

  await user.type(inputElement, '{backspace}')
  expect(emails).toEqual(['abcd', 'test@mail.com'])
  expect(areaElement).toHaveFocus()

  await user.keyboard('{backspace}')
  expect(emails).toEqual(['abcd'])

  await user.keyboard('{backspace}')
  expect(emails).toEqual(['abcd'])

  await user.keyboard('{backspace}')
  expect(emails).toEqual([])

  await user.type(
    inputElement,
    'abcd test@mail.com; mail@yahoo.com test@mail.com,',
  )
  expect(emails).toEqual(['abcd', 'test@mail.com', 'mail@yahoo.com'])

  const emailsPaste = `lwuckert@gmail.com
    collins.cory@yahoo.com
    rrice@gmail.com
    lia84@gmail.com
    david65@gmail.com
    haley.alycia@hotmail.com
    schroeder.malinda@lakin.info
    jeanette90@jacobs.com
    kunze.isaac@buckridge.com
    enienow@gmail.com`

  inputElement.focus()
  await user.paste(emailsPaste)
  expect(emails).toEqual([
    'abcd',
    'test@mail.com',
    'mail@yahoo.com',
    'lwuckert@gmail.com',
    'collins.cory@yahoo.com',
    'rrice@gmail.com',
    'lia84@gmail.com',
    'david65@gmail.com',
    'haley.alycia@hotmail.com',
    'schroeder.malinda@lakin.info',
    'jeanette90@jacobs.com',
    'kunze.isaac@buckridge.com',
    'enienow@gmail.com',
  ])
})

describe('EmailsBadge additional behaviors', () => {
  it('renders the default placeholder when there are no emails', () => {
    render(<EmailsBadge name="invite" value={[]} onChange={() => {}} />)
    expect(
      screen.getByText('john@email.com, federico@email.com, sara@email.com'),
    ).toBeInTheDocument()
  })

  it('renders a custom string placeholder', () => {
    render(
      <EmailsBadge
        name="invite"
        value={[]}
        onChange={() => {}}
        placeholder="Type an email"
      />,
    )
    expect(screen.getByText('Type an email')).toBeInTheDocument()
  })

  it('does not render the placeholder once there are emails', () => {
    render(
      <EmailsBadge name="invite" value={['a@mail.com']} onChange={() => {}} />,
    )
    expect(
      screen.queryByText('john@email.com, federico@email.com, sara@email.com'),
    ).not.toBeInTheDocument()
  })

  it('disables the input when disabled is true', () => {
    render(
      <EmailsBadge name="invite" value={[]} onChange={() => {}} disabled />,
    )
    expect(screen.getByTestId('email-input')).toBeDisabled()
  })

  it('keeps the chips of a disabled badge read-only', () => {
    const onChange = jest.fn()
    render(
      <EmailsBadge
        name="invite"
        value={['a@example.com']}
        onChange={onChange}
        disabled
      />,
    )
    expect(screen.getByText('a@example.com')).toBeInTheDocument()
    expect(
      screen.queryByTestId('email-badge-tag-remove'),
    ).not.toBeInTheDocument()

    fireEvent.click(screen.getByText('a@example.com'))
    fireEvent.keyDown(screen.getByTestId('email-area'), {key: 'Backspace'})

    expect(screen.getByText('a@example.com')).toBeInTheDocument()
    // onChange fires on mount with the initial value; it must never drop the chip
    onChange.mock.calls.forEach(([emails]) =>
      expect(emails).toEqual(['a@example.com']),
    )
  })

  it('renders the error message when an error prop with a message is provided', () => {
    render(
      <EmailsBadge
        name="invite"
        value={[]}
        onChange={() => {}}
        error={{message: 'Invalid email address'}}
      />,
    )
    expect(screen.getByText('Invalid email address')).toBeInTheDocument()
  })

  it('does not render an error message when error is not provided', () => {
    render(<EmailsBadge name="invite" value={[]} onChange={() => {}} />)
    expect(screen.queryByText('Invalid email address')).not.toBeInTheDocument()
  })

  it('removes a chip when its close button is clicked', () => {
    let emails = ['a@mail.com', 'b@mail.com']
    const onChange = (data) => (emails = data)
    const {rerender} = render(
      <EmailsBadge name="invite" value={emails} onChange={onChange} />,
    )

    const chipText = screen.getByText('a@mail.com')
    const closeButton =
      chipText.parentElement.querySelector('svg').parentElement
    fireEvent.click(closeButton)

    expect(emails).toEqual(['b@mail.com'])

    rerender(<EmailsBadge name="invite" value={emails} onChange={onChange} />)
    expect(screen.queryByText('a@mail.com')).not.toBeInTheDocument()
    expect(screen.getByText('b@mail.com')).toBeInTheDocument()
  })

  it('does not commit a new email while typing when validateUserTyping returns false', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)
    const validateUserTyping = jest.fn(() => false)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        validateUserTyping={validateUserTyping}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, 'a')

    expect(validateUserTyping).toHaveBeenCalled()
    expect(emails).toEqual([])
  })

  it('commits emails as usual when validateUserTyping returns true', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)
    const validateUserTyping = jest.fn(() => true)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        validateUserTyping={validateUserTyping}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, 'a@mail.com,')

    expect(emails).toEqual(['a@mail.com'])
  })

  it('commits the pending email on Enter when EnterKey is a configured separator', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        separators={[',', SPECIALS_SEPARATORS.EnterKey]}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, 'a@mail.com')
    await user.keyboard('{Enter}')

    expect(emails).toEqual(['a@mail.com'])
  })

  it('updates emails when the value prop changes externally', () => {
    const {rerender} = render(
      <EmailsBadge name="invite" value={['a@mail.com']} onChange={() => {}} />,
    )
    expect(screen.getByText('a@mail.com')).toBeInTheDocument()

    rerender(
      <EmailsBadge name="invite" value={['b@mail.com']} onChange={() => {}} />,
    )
    expect(screen.queryByText('a@mail.com')).not.toBeInTheDocument()
    expect(screen.getByText('b@mail.com')).toBeInTheDocument()
  })

  it('drops an entry that is only whitespace instead of committing an empty chip', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        separators={[',', SPECIALS_SEPARATORS.EnterKey]}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, '   ')
    await user.keyboard('{Enter}')

    expect(emails).toEqual([])
  })

  it('keeps the padding when trimChips is false', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        separators={[',', SPECIALS_SEPARATORS.EnterKey]}
        trimChips={false}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, ' my key ')
    await user.keyboard('{Enter}')

    expect(emails).toEqual([' my key '])
  })

  it('trims the padding by default', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        separators={[',', SPECIALS_SEPARATORS.EnterKey]}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, ' my-key ')
    await user.keyboard('{Enter}')

    expect(emails).toEqual(['my-key'])
  })

  it('closes a chip on the space bar when the space is a configured separator', async () => {
    const user = userEvent.setup()
    let emails = []
    const setEmails = (data) => (emails = data)

    render(
      <EmailsBadge
        name="invite"
        value={emails}
        onChange={setEmails}
        separators={[',', ' ', SPECIALS_SEPARATORS.EnterKey]}
      />,
    )

    const inputElement = screen.getByTestId('email-input')
    await user.type(inputElement, 'div span,p')
    await user.keyboard('{Enter}')

    expect(emails).toEqual(['div', 'span', 'p'])
  })

  it('spells out the edge whitespace when revealEdgeWhitespace is set', () => {
    render(
      <EmailsBadge
        name="invite"
        value={[' my key  ']}
        onChange={() => {}}
        revealEdgeWhitespace
      />,
    )

    // one dot per edge space, the internal space untouched
    expect(screen.getByText('•')).toBeInTheDocument()
    expect(screen.getByText('••')).toBeInTheDocument()
    expect(screen.getByText('my key')).toBeInTheDocument()
    // getByTitle normalizes whitespace, so assert on the raw attribute
    expect(document.querySelector('[title]')).toHaveAttribute(
      'title',
      ' my key  ',
    )
  })

  it('renders the value as-is when revealEdgeWhitespace is not set', () => {
    render(
      <EmailsBadge name="invite" value={[' my key  ']} onChange={() => {}} />,
    )

    expect(screen.queryByText('•')).not.toBeInTheDocument()
    expect(document.querySelector('[title]')).toBeNull()
  })

  it('supports a RegExp validateChip prop for marking invalid chips', () => {
    render(
      <EmailsBadge
        name="invite"
        value={['not-an-email']}
        onChange={() => {}}
        validateChip={/^\S+@\S+$/}
      />,
    )
    expect(screen.getByText('not-an-email')).toBeInTheDocument()
  })

  it('renders the chip remove icon at a tappable size', () => {
    render(
      <EmailsBadge name="invite" value={['a@mail.com']} onChange={() => {}} />,
    )
    expect(screen.getByTestId('email-badge-tag-remove').innerHTML).toContain(
      'width="14" height="14"',
    )
  })

  it('commits the typed email when Tab moves the focus out of the field', async () => {
    const user = userEvent.setup()
    let emails = []
    render(
      <>
        <EmailsBadge
          name="invite"
          value={[]}
          onChange={(data) => (emails = data)}
        />
        <button>Next</button>
      </>,
    )

    await user.type(screen.getByTestId('email-input'), 'test@mail.com')
    await user.tab()

    expect(screen.getByRole('button', {name: 'Next'})).toHaveFocus()
    expect(emails).toEqual(['test@mail.com'])
  })

  it('keeps the typed text in the input when ArrowLeft moves to the chips', async () => {
    const user = userEvent.setup()
    let emails = []
    render(
      <EmailsBadge
        name="invite"
        value={['a@mail.com']}
        onChange={(data) => (emails = data)}
      />,
    )

    const input = screen.getByTestId('email-input')
    await user.type(input, 'b@mail')
    await user.keyboard('{Home}{ArrowLeft}')

    expect(screen.getByTestId('email-area')).toHaveFocus()
    expect(input).toHaveValue('b@mail')
    expect(emails).toEqual(['a@mail.com'])
  })
})
