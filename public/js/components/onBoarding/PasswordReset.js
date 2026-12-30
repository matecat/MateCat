import React, {useContext, useState} from 'react'
import {useForm, Controller} from 'react-hook-form'
import {INPUT_TYPE, Input} from '../common/Input/Input'
import {
  BUTTON_HTML_TYPE,
  BUTTON_MODE,
  BUTTON_TYPE,
  Button,
} from '../common/Button/Button'
import {resetPasswordUser} from '../../api/resetPasswordUser'
import {ONBOARDING_STEP} from '../../constants/OnBoardingConstants'
import {OnBoardingContext} from './OnBoardingContext'
import {setNewUserPassword} from '../../api/setNewUserPassword'
import ModalsActions from '../../actions/ModalsActions'

const PasswordReset = ({newPassword = false}) => {
  const {handleSubmit, control} = useForm()
  const {setStep} = useContext(OnBoardingContext)

  const [errorMessage, setErrorMessage] = useState()
  const [showSuccess, setShowSuccess] = useState(false)
  const handleFormSubmit = (formData) => {
    setErrorMessage()
    if (!newPassword) {
      resetPasswordUser(
        formData.password,
        formData.newPassword,
        formData.confirmNewPassword,
      )
        .then(() => {
          setShowSuccess(true)
        })
        .catch((errors) => {
          const text =
            errors && errors.length && errors[0].code === 0
              ? errors[0].message
              : 'There was a problem saving the data, please try again later or contact support.'
          setErrorMessage(text)
        })
    } else {
      setNewUserPassword(formData.newPassword, formData.confirmNewPassword)
        .then(() => {
          setShowSuccess(true)
        })
        .catch((errors) => {
          const text =
            errors && errors.length && errors[0].code === 0
              ? errors[0].message
              : 'There was a problem saving the data, please try again later or contact support.'
          setErrorMessage(text)
        })
    }
  }

  const passwordRules = {
    required: 'This field is mandatory',
    minLength: {
      value: 12,
      message: 'Password must be at least 12 characters',
    },
    pattern: {
      value: /[!"#$%&'()*+,-./:;<=>?@[\]^_`{|}~]/g,
      message:
        'Password must contain at least one special character: !"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~',
    },
  }

  const title = newPassword ? 'Set a new password' : 'Reset password'

  const renderPasswordInput = ({name, label, placeholder, rules}) => (
    <fieldset>
      <Controller
        control={control}
        defaultValue=""
        name={name}
        rules={rules}
        render={({field: {name, onChange, value}, fieldState: {error}}) => (
          <Input
            type={INPUT_TYPE.PASSWORD}
            {...{label, placeholder, name, value, onChange, error}}
          />
        )}
      />
    </fieldset>
  )

  return (
    <div className="passwordreset-component">
      {showSuccess ? (
        <>
          <div className="passwordreset-header">
            <h2>{title}</h2>
            <p>
              Your password has been changed. You can now use the new password
              to log in.
            </p>
          </div>
          <div className="passwordreset-footer">
            {newPassword ? (
              <Button
                type={BUTTON_TYPE.PRIMARY}
                onClick={() => setStep(ONBOARDING_STEP.LOGIN)}
              >
                Back to sign in
              </Button>
            ) : (
              <Button
                type={BUTTON_TYPE.PRIMARY}
                onClick={() => ModalsActions.onCloseModal()}
              >
                Close
              </Button>
            )}
          </div>
        </>
      ) : (
        <form
          className="passwordreset-form"
          onSubmit={handleSubmit(handleFormSubmit)}
        >
          <div className="passwordreset-header">
            <h2>{title}</h2>
            {newPassword && (
              <p>Choose a new password for your Matecat account.</p>
            )}
          </div>
          <div className="passwordreset-body">
            {!newPassword &&
              renderPasswordInput({
                name: 'password',
                label: 'Current password',
                placeholder: 'Enter your current password',
                rules: {required: 'This field is mandatory'},
              })}
            {renderPasswordInput({
              name: 'newPassword',
              label: 'New password',
              placeholder: 'Enter a new password',
              rules: passwordRules,
            })}
            {renderPasswordInput({
              name: 'confirmNewPassword',
              label: 'Confirm new password',
              placeholder: 'Repeat the new password',
              rules: {
                required: 'This field is mandatory',
                validate: (value, formValues) =>
                  value !== formValues.newPassword
                    ? "Passwords don't match"
                    : true,
              },
            })}
            {errorMessage && (
              <span className="form-errorMessage">{errorMessage}</span>
            )}
          </div>
          <div className="passwordreset-footer">
            {!newPassword && (
              <Button
                type={BUTTON_TYPE.DEFAULT}
                mode={BUTTON_MODE.GHOST}
                onClick={() => ModalsActions.onCloseModal()}
              >
                Cancel
              </Button>
            )}
            <Button
              type={BUTTON_TYPE.PRIMARY}
              htmlType={BUTTON_HTML_TYPE.SUBMIT}
            >
              Reset password
            </Button>
          </div>
        </form>
      )}
    </div>
  )
}

export default PasswordReset
