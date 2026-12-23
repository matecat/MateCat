import React from 'react'
import {render, screen} from '@testing-library/react'
import FatalErrorModal from './FatalErrorModal'

test('renders the provided text', () => {
  render(<FatalErrorModal text="Something went wrong" />)

  // Supporting text: the header tightens its padding above it
  expect(screen.getByText('Something went wrong')).toHaveClass(
    'matecat-modal-supporting',
  )
})
