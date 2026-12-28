@include('partials.login-form', [
    'registrationOpen' => $registrationOpen,
    'captchaRequired' => $captchaRequired,
    'challengeUrl' => $challengeUrl,
    'mail' => $mail,
    'loginId' => $loginId,
    'providers' => $providers,
])
