import React, {useContext, useState} from 'react'
import SocialButtons from './SocialButtons'
import {useForm, Controller} from 'react-hook-form'
import {INPUT_TYPE, Input} from '../common/Input/Input'
import {EMAIL_PATTERN} from '../../constants/Constants'
import {
  BUTTON_HTML_TYPE,
  BUTTON_MODE,
  BUTTON_SIZE,
  BUTTON_TYPE,
  Button,
} from '../common/Button/Button'
import {ONBOARDING_STEP} from '../../constants/OnBoardingConstants'
import {OnBoardingContext} from './OnBoardingContext'
import Checkmark from '../../../img/icons/Checkmark'
import {registerUser} from '../../api/registerUser'
import CommonUtils from '../../utils/commonUtils'
import {resendEmailConfirmation} from '../../api/resendEmailConfirmation/resendEmailConfirmation'
import {Checkbox, CHECKBOX_STATE} from '../common/Checkbox'

const Register = () => {
  const {setStep, redirectAfterLogin} = useContext(OnBoardingContext)
  const [errorMessage, setErrorMessage] = useState()
  const [isShowingConfirmRegistration, setIsShowingConfirmRegistration] =
    useState(false)
  const [isEmailSentAgain, setIsEmailSentAgain] = useState(false)

  const {handleSubmit, control, getValues} = useForm()

  const handleFormSubmit = (formData) => {
    setErrorMessage()
    const data = {
      event: 'open_register',
      type: 'email',
    }
    CommonUtils.dispatchAnalyticsEvents(data)
    registerUser({
      firstname: formData.name,
      surname: formData.surname,
      email: formData.email,
      password: formData.password,
      passwordConfirmation: formData.password,
      wantedUrl: window.location.href,
    })
      .then(() => {
        setIsShowingConfirmRegistration(true)
      })
      .catch((error) => {
        let generalErrorText
        if (error.message) {
          generalErrorText = error.message
        } else {
          generalErrorText =
            'There was a problem saving the data, please try again later or contact support.'
        }
        setErrorMessage(generalErrorText)
      })
  }

  const showTerms = () => {
    window.open('https://site.matecat.com/terms/', '_blank')
  }
  const gotoSignin = () => setStep(ONBOARDING_STEP.LOGIN)
  const resendEmail = () =>
    resendEmailConfirmation(getValues('email')).then(() =>
      setIsEmailSentAgain(true),
    )

  const confirmRegistration = (
    <div className="register-component-confirm-registration">
      <h2>Confirm registration</h2>
      <p>
        To complete your registration please follow the instructions in the
        email we sent you to <strong>{getValues('email')}</strong>
      </p>
      <div className="footer-buttons">
        <Button
          type={BUTTON_TYPE.PRIMARY}
          size={BUTTON_SIZE.BIG}
          onClick={redirectAfterLogin}
        >
          OK
        </Button>
        <Button
          className="link-underline"
          type={BUTTON_TYPE.PRIMARY}
          mode={BUTTON_MODE.LINK}
          size={BUTTON_SIZE.LINK_MEDIUM}
          onClick={resendEmail}
        >
          Resend email
        </Button>
        {isEmailSentAgain && (
          <span className="email-sent-again">Email sent again</span>
        )}
      </div>
    </div>
  )

  return !isShowingConfirmRegistration ? (
    <div className="register-component">
      <div className="column-info">
        <h2>Sign up to Matecat</h2>
        <ul>
          <li>
            <Checkmark size={20} /> Completely free!
          </li>
          <li>
            <Checkmark size={20} /> User friendly
          </li>
          <li>
            <Checkmark size={20} /> GPT-powered AI assistant
          </li>
          <li>
            <Checkmark size={20} /> Best-in-class adaptive Machine Translation
          </li>
          <li>
            <Checkmark size={20} /> Best terminology QA in the industry
          </li>
          <li>
            <Checkmark size={20} /> Live support chat
          </li>
        </ul>
      </div>
      <div className="column-form">
        <h2>Create your account</h2>
        <div className="register-social">
          <span>Sign up with</span>
          <SocialButtons />
        </div>
        <div className="register-divider">
          <div />
          <span>or</span>
          <div />
        </div>
        <form
          className="register-form"
          onSubmit={handleSubmit(handleFormSubmit)}
        >
          <div className="register-name-row">
            <fieldset>
              <Controller
                control={control}
                defaultValue=""
                name="name"
                rules={{
                  required: 'This field is mandatory',
                }}
                render={({
                  field: {name, onChange, value},
                  fieldState: {error},
                }) => (
                  <Input
                    label="Name"
                    placeholder="Name"
                    {...{name, value, onChange, error}}
                  />
                )}
              />
            </fieldset>
            <fieldset>
              <Controller
                control={control}
                defaultValue=""
                name="surname"
                rules={{
                  required: 'This field is mandatory',
                }}
                render={({
                  field: {name, onChange, value},
                  fieldState: {error},
                }) => (
                  <Input
                    label="Surname"
                    placeholder="Surname"
                    {...{name, value, onChange, error}}
                  />
                )}
              />
            </fieldset>
          </div>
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
          <fieldset>
            <Controller
              control={control}
              defaultValue=""
              name="password"
              rules={{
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
              }}
              render={({
                field: {name, onChange, value},
                fieldState: {error},
              }) => (
                <Input
                  type={INPUT_TYPE.PASSWORD}
                  label="Password"
                  placeholder="Create a password"
                  {...{name, value, onChange, error}}
                />
              )}
            />
          </fieldset>
          <fieldset>
            <Controller
              control={control}
              defaultValue=""
              name="confirmPassword"
              rules={{
                required: 'This field is mandatory',
                validate: (value, formValues) =>
                  value !== formValues.password
                    ? "Passwords don't match"
                    : true,
              }}
              render={({
                field: {name, onChange, value},
                fieldState: {error},
              }) => (
                <Input
                  type={INPUT_TYPE.PASSWORD}
                  label="Confirm password"
                  placeholder="Repeat your password"
                  {...{name, value, onChange, error}}
                />
              )}
            />
          </fieldset>
          <fieldset>
            <Controller
              control={control}
              defaultValue={false}
              name="terms"
              rules={{
                required: 'This field is mandatory',
              }}
              render={({
                field: {name, onChange, value},
                fieldState: {error},
              }) => (
                <div className="terms-and-conditions">
                  <div className="input-container">
                    <Checkbox
                      name={name}
                      value={
                        value
                          ? CHECKBOX_STATE.CHECKED
                          : CHECKBOX_STATE.UNCHECKED
                      }
                      onChange={(isChecked) => onChange(isChecked)}
                    />
                    <span>
                      I accept the{' '}
                      <Button
                        type={BUTTON_TYPE.PRIMARY}
                        mode={BUTTON_MODE.LINK}
                        size={BUTTON_SIZE.LINK_MEDIUM}
                        onClick={showTerms}
                      >
                        Terms and Conditions
                      </Button>
                    </span>
                  </div>

                  {error && (
                    <span className="terms-and-conditions-error">
                      Please agree to the Terms of Service
                    </span>
                  )}
                </div>
              )}
            />
          </fieldset>
          <Button
            type={BUTTON_TYPE.PRIMARY}
            size={BUTTON_SIZE.BIG}
            htmlType={BUTTON_HTML_TYPE.SUBMIT}
          >
            Create account
          </Button>
          {errorMessage && (
            <span className="form-errorMessage">{errorMessage}</span>
          )}
        </form>
        <div className="footer-links-container">
          Already have an account?{' '}
          <Button
            type={BUTTON_TYPE.PRIMARY}
            mode={BUTTON_MODE.LINK}
            size={BUTTON_SIZE.LINK_MEDIUM}
            onClick={gotoSignin}
          >
            Sign in
          </Button>
        </div>
      </div>
    </div>
  ) : (
    confirmRegistration
  )
}

export default Register
