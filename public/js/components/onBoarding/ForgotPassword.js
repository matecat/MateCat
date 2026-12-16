import React, {useContext, useState} from 'react'
import {useForm, Controller} from 'react-hook-form'
import {EMAIL_PATTERN} from '../../constants/Constants'
import {INPUT_TYPE, Input} from '../common/Input/Input'
import {
  BUTTON_HTML_TYPE,
  BUTTON_MODE,
  BUTTON_TYPE,
  Button,
} from '../common/Button/Button'
import {forgotPassword} from '../../api/forgotPassword'
import {ONBOARDING_STEP} from '../../constants/OnBoardingConstants'
import {OnBoardingContext} from './OnBoardingContext'

const ForgotPassword = () => {
  const {setStep} = useContext(OnBoardingContext)
  const {handleSubmit, control} = useForm()
  const [errorMessage, setErrorMessage] = useState()
  const [showSuccess, setShowSuccess] = useState(false)
  const handleFormSubmit = (formData) => {
    setErrorMessage()
    forgotPassword(formData.email, window.location.href)
      .then(() => {
        setShowSuccess(true)
      })
      .catch(({errors}) => {
        const error = errors?.[0]
          ? errors[0].message
          : 'There was a problem saving the data, please try again later or contact support.'
        setErrorMessage(error)
      })
  }

  const goToLogin = () => setStep(ONBOARDING_STEP.LOGIN)

  return (
    <div className="forgotpassword-component">
      {showSuccess ? (
        <>
          <div className="forgotpassword-header">
            <h2>Forgot password</h2>
            <p>
              Success! Check your email and click the link to reset your
              password.
            </p>
          </div>
          <div className="forgotpassword-footer">
            <Button type={BUTTON_TYPE.PRIMARY} onClick={goToLogin}>
              Back to sign in
            </Button>
          </div>
        </>
      ) : (
        <form
          className="forgotpassword-form"
          onSubmit={handleSubmit(handleFormSubmit)}
        >
          <div className="forgotpassword-header">
            <h2>Forgot password</h2>
            <p>
              Enter your email address and we&apos;ll send you a link to reset
              your password.
            </p>
          </div>
          <div className="forgotpassword-body">
            <fieldset>
              <Controller
                control={control}
                defaultValue=""
                name="email"
                rules={{
                  required: 'This field is mandatory',
                  pattern: {
                    value: EMAIL_PATTERN,
                    message: 'Enter a valid email address',
                  },
                }}
                render={({
                  field: {name, onChange, value},
                  fieldState: {error},
                }) => (
                  <Input
                    type={INPUT_TYPE.EMAIL}
                    label="Email"
                    placeholder="Enter your email"
                    {...{name, value, onChange, error}}
                  />
                )}
              />
            </fieldset>
            {errorMessage && (
              <span className="form-errorMessage">{errorMessage}</span>
            )}
          </div>
          <div className="forgotpassword-footer">
            <Button
              type={BUTTON_TYPE.DEFAULT}
              mode={BUTTON_MODE.GHOST}
              tabIndex={0}
              onClick={goToLogin}
            >
              Back to sign in
            </Button>
            <Button
              type={BUTTON_TYPE.PRIMARY}
              htmlType={BUTTON_HTML_TYPE.SUBMIT}
            >
              Send link
            </Button>
          </div>
        </form>
      )}
    </div>
  )
}

export default ForgotPassword
