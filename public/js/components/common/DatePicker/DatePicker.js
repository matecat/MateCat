import React from 'react'
import PropTypes from 'prop-types'
import ReactDatePicker from 'react-datepicker'
import {Button, BUTTON_SIZE, BUTTON_TYPE} from '../Button/Button'
import IconDown from '../../../../img/icons/IconDown'

import 'react-datepicker/dist/react-datepicker.css'
import styles from './DatePicker.module.scss'

export const DatePicker = ({selected, onChange}) => {
  return (
    <ReactDatePicker
      portalId="datepicker-portal"
      calendarClassName={styles.datepickerCalendar}
      popperClassName={styles.popperCalendar}
      selected={selected}
      onChange={onChange}
      renderCustomHeader={({
        date,
        decreaseMonth,
        increaseMonth,
        prevMonthButtonDisabled,
        nextMonthButtonDisabled,
      }) => (
        <div className="datepicker-header">
          <Button
            type={BUTTON_TYPE.ICON}
            size={BUTTON_SIZE.ICON_SMALL}
            onClick={decreaseMonth}
            disabled={prevMonthButtonDisabled}
            className="datepicker-header-prev-month"
            aria-label="Previous month"
          >
            <IconDown size={16} />
          </Button>

          <span className="datepicker-month">
            {date.toLocaleDateString(undefined, {
              month: 'long',
              year: 'numeric',
            })}
          </span>

          <Button
            type={BUTTON_TYPE.ICON}
            size={BUTTON_SIZE.ICON_SMALL}
            onClick={increaseMonth}
            disabled={nextMonthButtonDisabled}
            className="datepicker-header-next-month"
            aria-label="Next month"
          >
            <IconDown size={16} />
          </Button>
        </div>
      )}
    />
  )
}

DatePicker.propTypes = {
  selected: PropTypes.instanceOf(Date),
  onChange: PropTypes.func.isRequired,
}
