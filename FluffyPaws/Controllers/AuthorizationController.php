<?php

namespace FluffyPaws\Controllers;

use Fluffy\Controllers\BaseController;
use Fluffy\Data\Entities\Auth\UserEntity;
use Fluffy\Data\Entities\Auth\UserEntityMap;
use Fluffy\Data\Mapper\IMapper;
use Fluffy\Data\Repositories\UserRepository;
use Fluffy\Domain\Message\HttpContext;
use Fluffy\Security\Capability;
use Fluffy\Security\Permissions;
use Fluffy\Services\Auth\AuthorizationService;
use Fluffy\Services\Auth\ISignInPolicy;
use Fluffy\Services\Auth\TwoFactorService;
use Fluffy\Swoole\RateLimit\IRateLimitService;
use FluffyPaws\Services\Auth\AuthFormGuard;
use FluffyPaws\Services\Auth\EmailConfirmedNotifier;
use FluffyPaws\Services\Emails\EmailService;
use FluffyPaws\Services\Localization\LocalizationService;
use FluffyPaws\Services\Time\TimeZones;
use SharedPaws\Models\Auth\ConfirmEmailModel;
use SharedPaws\Models\Auth\LoginModel;
use SharedPaws\Models\Auth\LoginValidation;
use Fluffy\Domain\Configuration\Config;
use SharedPaws\Models\Auth\RegisterModel;
use SharedPaws\Models\Auth\RegisterValidation;
use SharedPaws\Models\Auth\ResetPasswordModel;
use SharedPaws\Models\Auth\ResetPasswordValidation;
use SharedPaws\Models\Auth\TimeZoneModel;
use SharedPaws\Support\TimeZoneNames;
use SharedPaws\Models\Auth\TwoFactorCodeModel;
use SharedPaws\Models\Auth\UserAuthSessionModel;
use SharedPaws\Models\Auth\UserViewModel;
use SharedPaws\Validation\ValidationRules;

class AuthorizationController extends BaseController
{
    /** What a sign-in refused by the app's ISignInPolicy (an organisation's SSO) is told. */
    public const REFUSED_MESSAGE = 'Your organisation signs you in here. Use "Sign in with SSO" with your work email.';

    function __construct(
        protected AuthorizationService $auth,
        protected IMapper $mapper,
        protected EmailService $emailService,
        protected Config $config,
        protected AuthFormGuard $formGuard,
        protected UserRepository $users
    ) {}

    /** The signed "form issued at" token register / reset-password send back (AuthFormGuard). */
    public function FormToken()
    {
        return ['FormToken' => $this->formGuard->issueToken(), 'MinSeconds' => $this->formGuard->minSeconds()];
    }

    /**
     * Whether registration insists on a name / a confirmed password, from `configs/app.php`.
     *
     * Absent means true, so an app that has not opted out keeps the rules it always had. The
     * Register component reads the same two keys from publicConfig for the browser — they must
     * agree, or a form submits fields the server rejects (or accepts ones the form never showed).
     */
    private function registerFlag(string $key): bool
    {
        $auth = $this->config->values['auth'] ?? [];
        return !array_key_exists($key, $auth) || (bool) $auth[$key];
    }

    public function Me()
    {
        $user = $this->auth->getAuthorizedUser();
        $response = new UserAuthSessionModel();
        if ($user !== null) {
            $response->user = $this->mapper->map(UserViewModel::class, $user);
            // permissions(), not the user's own bits: an admin without two-factor sign-in has none yet.
            $permissions = $this->auth->permissions();
            $response->user->CanAccessAdmin = Permissions::can($permissions, Capability::AccessAdmin);
            $response->user->TimeZoneOffsets = TimeZones::offsets($user->TimeZone);
            $response->roles = Permissions::roleNames($permissions);
            $response->capabilities = Permissions::capabilityNames($permissions);
            $response->twoFactorSetupRequired = $this->auth->twoFactorSetupRequired();
            $response->isAuthenticated = true;
            // Impersonation overlay: $user is the effective (target) user; surface
            // the acting admin so the client can render the "viewing as" banner.
            if ($this->auth->isImpersonating()) {
                $response->impersonating = true;
                $real = $this->auth->getRealUser();
                $name = $real ? trim(($real->FirstName ?? '') . ' ' . ($real->LastName ?? '')) : '';
                $response->impersonatorName = $name !== '' ? $name : ($real?->UserName ?? null);
            }
        }
        return $response;
    }

    /**
     * POST authorization/time-zone: the browser reports its zone for an account that has none.
     *
     * Only fills an empty setting. A zone the person chose is never replaced here, so signing in
     * from another country does not move their dates. Always 200 for a signed-in user; `zone` is
     * what the account holds afterwards.
     */
    public function TimeZone(TimeZoneModel $model)
    {
        $user = $this->auth->getAuthorizedUser();
        if ($user === null) {
            return $this->Unauthorized();
        }
        // Canonical name: a browser on older ICU data reports Europe/Kiev, which the Account picker
        // (current names only) would then show as an extra entry.
        $zone = TimeZones::valid(TimeZoneNames::canonical((string) $model->Zone));
        // UTC from a browser is usually a hidden zone (privacy mode, headless). Not worth keeping:
        // an empty setting already reads as UTC, and stays open for the real zone.
        if (in_array($zone, ['UTC', 'Etc/UTC', 'Etc/UCT', 'UCT', 'Etc/Universal', 'Universal', 'Etc/Zulu', 'Zulu'], true)) {
            $zone = null;
        }
        // Not while an admin views as this person: the browser is the admin's, not theirs.
        if ($user->TimeZone === null && $zone !== null && !$this->auth->isImpersonating()) {
            $user->TimeZone = $zone;
            $this->users->update($user, [UserEntityMap::PROPERTY_TimeZone]);
        }
        return ['zone' => $user->TimeZone];
    }

    public function Session()
    {
        $session = $this->auth->getOrStartSession();
        return ['CSRFToken' => $session->CSRF];
    }

    public function Logout()
    {
        $this->auth->logout();
        return ['success' => true];
    }

    public function Login(LoginModel $loginModel, LocalizationService $localization, IRateLimitService $rateLimit, HttpContext $httpContext, TwoFactorService $twoFactor)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }

        if (!$rateLimit->limit($httpContext->request->getIp(), 10, 5 * 60)) {
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        $validationRules = (new LoginValidation($loginModel, fn(string $key) => $localization->localize($key)))->getValidationRules();
        // replace rule
        // $validationRules['Email']['email']  = function () use ($loginModel) {
        //     return (!$loginModel->Email || filter_var($loginModel->Email, FILTER_VALIDATE_EMAIL)) ? true : 'Email is in wrong format, please check again.';
        // };
        $validationMessages = [];
        foreach ($validationRules as $property => $rules) {
            foreach ($rules as $validationRule) {
                $validationResult = $validationRule();
                if ($validationResult !== true) {
                    $validationMessages[] = $validationResult === false ? "Validation has failed for $property." : $validationResult;
                }
            }
        }
        if (count($validationMessages) > 0) {
            return $this->BadRequest($validationMessages);
        }
        $result = $this->auth->authorizeBasic($loginModel->Email, $loginModel->Password);
        if ($result->Disabled) {
            return $this->Forbidden('This account has been disabled.');
        }
        if ($result->Refused !== null) {
            // The password was right, but the app's ISignInPolicy wants another way in (SSO).
            return $this->Forbidden(self::REFUSED_MESSAGE);
        }
        if (!$result->Success) {
            return $this->Unauthorized($localization->localize('login.validation.wrong-username-or-password'));
        }
        if ($twoFactor->needsChallenge($result->User)) {
            // Not signed in yet: the page asks for the code and posts it to TwoFactor().
            $twoFactor->startChallenge($result->User, $loginModel->RememberMe);
            return ['success' => false, 'twoFactor' => true];
        }
        $this->auth->authorizeUser($result->User, $loginModel->RememberMe);
        return ['success' => true];
    }

    /** The second sign-in step, after Login (or a provider or invitation sign-in) asked for a code. */
    public function TwoFactor(TwoFactorCodeModel $model, IRateLimitService $rateLimit, HttpContext $httpContext, TwoFactorService $twoFactor)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }
        if (!$rateLimit->limit('tfa:ip:' . $httpContext->request->getIp(), 10, 5 * 60)) {
            return $this->TooManyRequests('Too many attempts. Wait a few minutes and try again.');
        }
        $result = $twoFactor->complete(trim($model->Code ?? ''));
        return match ($result) {
            TwoFactorService::RESULT_OK => ['success' => true],
            TwoFactorService::RESULT_EXPIRED => $this->Unauthorized('Your sign-in timed out. Sign in again.'),
            TwoFactorService::RESULT_TOO_MANY => $this->TooManyRequests('Too many wrong codes. Wait 15 minutes and try again.'),
            default => $this->Unauthorized('That code didn\'t work. Try the current code from your app, or a recovery code.'),
        };
    }

    public function Register(RegisterModel $registerModel, LocalizationService $localization, IRateLimitService $rateLimit, HttpContext $httpContext)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }
        $validationMessages = [];
        $validationRules = (new RegisterValidation($registerModel, fn(string $key) => $localization->localize($key)))
            ->getValidationRules(true, $this->registerFlag('registerAskName'), $this->registerFlag('registerAskPasswordConfirmation'));
        // replace rule
        // $validationRules['Email']['email']  = function () use ($registerModel) {
        //     return (!$registerModel->Email || filter_var($registerModel->Email, FILTER_VALIDATE_EMAIL)) ? true : 'Email is in wrong format, please check again.';
        // };
        foreach ($validationRules as $property => $rules) {
            foreach ($rules as $validationRule) {
                $validationResult = $validationRule();
                if ($validationResult !== true) {
                    $validationMessages[] = $validationResult === false ? "Validation has failed for $property." : $validationResult;
                }
            }
        }
        if (count($validationMessages) > 0) {
            return $this->BadRequest($validationMessages);
        }

        if ($this->formGuard->emailSuffixRefused($registerModel->Email)) {
            return $this->BadRequest([$localization->localize('register.validation.email-not-accepted')]);
        }

        $ip = $httpContext->request->getIp();
        if (!$rateLimit->limit($ip, 10, 5 * 60)) {
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        // A plain failure, not a silent success: a person whose password manager filled the
        // honeypot must be told to try again, and the message names no rule.
        $botReason = $this->formGuard->botReason($registerModel->Website, $registerModel->FormToken);
        if ($botReason !== null) {
            AuthFormGuard::log('register', $botReason, $ip, $registerModel->Email);
            return $this->BadRequest([$localization->localize('register.validation.failed')]);
        }
        if ($this->formGuard->dottedGmail($registerModel->Email)) {
            AuthFormGuard::log('register', 'dotted-gmail', $ip, $registerModel->Email);
            return $this->BadRequest([$localization->localize('register.validation.email-not-accepted')]);
        }
        if (!$this->formGuard->takeMailBudget($ip)) {
            AuthFormGuard::log('register', 'mail-budget', $ip, $registerModel->Email);
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        // DB validations
        $user = $this->mapper->map(UserEntity::class, $registerModel);
        if ($this->auth->signInRefusal($user, ISignInPolicy::METHOD_REGISTER) !== null) {
            return $this->BadRequest([self::REFUSED_MESSAGE]);
        }
        $registerResult = $this->auth->registerUser($user);
        if (!$registerResult->Success) {
            if ($registerResult->UserNameTaken) {
                $validationMessages[] = $localization->localize('register.validation.user-exists'); //'Sorry, user with this email already exists. Try to login or click "I forgot my password".';
            }
            if (count($validationMessages) === 0) { // failed due to server error
                $validationMessages[] = $localization->localize('register.validation.failed'); //'Sorry, something went wrong. Please try again later.';
            }
            return $this->BadRequest($validationMessages);
        }
        // authorize
        $this->auth->authorizeUser($registerResult->User, true);
        if (!$registerResult->User->EmailConfirmed) {
            $verificationCode = $this->auth->createVerificationCode($registerResult->User->Id);
            // send activation email
            $this->emailService->dispatchUserActivateEmail($this->mapper->map(UserViewModel::class, $user), $verificationCode->Code);
        }
        return ['success' => true];
    }

    /**
     * Send the activation email again to the signed-in user's own address.
     *
     * The activation code lives 3 days and the mail can land in spam, so without this the
     * only way out of an unconfirmed account is a support ticket. Deliberately scoped to the
     * session user — no address is accepted from the request, so this cannot be used to mail
     * a stranger. Idempotent: an already-confirmed account returns success and sends nothing.
     */
    public function ResendVerification(LocalizationService $localization, IRateLimitService $rateLimit, HttpContext $httpContext)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }

        $user = $this->auth->getAuthorizedUser();
        if ($user === null) {
            return $this->Unauthorized('Please sign in first.');
        }

        // An admin viewing as someone else must not be able to fire mail at that person.
        if ($this->auth->isImpersonating()) {
            return $this->Forbidden('Not available while impersonating.');
        }

        if ($user->EmailConfirmed) {
            return ['success' => true];
        }

        // Two buckets: one per account (the real limit — a mailbox nobody can drain by
        // switching IP) and one per IP (a signup farm resending across many fresh accounts).
        // Both keys are prefixed so they do not share the login/register bucket, which is
        // keyed by the bare IP.
        if (
            !$rateLimit->limit("resend-verification:user:{$user->Id}", 3, 15 * 60)
            || !$rateLimit->limit('resend-verification:ip:' . $httpContext->request->getIp(), 10, 15 * 60)
        ) {
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        $verificationCode = $this->auth->createVerificationCode($user->Id);
        $this->emailService->dispatchUserActivateEmail($this->mapper->map(UserViewModel::class, $user), $verificationCode->Code);
        return ['success' => true];
    }

    /**
     * Confirm an email address from the code in the activation mail.
     *
     * POST, and deliberately so. This used to be the GET the emailed link pointed at, which
     * meant anything that fetches links in transit confirmed the address before the human
     * ever saw the mail — Microsoft Defender (Safe Links) scans every URL in inbound mail on
     * delivery, so Outlook/Hotmail signups landed already confirmed with the one-shot code
     * burnt, and the real click then hit the failure page. The link now opens a page
     * (ConfirmEmailPage) whose button posts here: scanners issue GETs, they do not submit.
     *
     * Still code-only, no session required — the mail is often opened on another device.
     */
    public function ConfirmEmail(ConfirmEmailModel $confirmModel, LocalizationService $localization, IRateLimitService $rateLimit, HttpContext $httpContext, UserRepository $users, EmailConfirmedNotifier $confirmedNotifier)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }

        // Prefixed so it does not share the bare-IP login/register bucket. The code is 32
        // random chars, so this is not what stops guessing — it caps a client hammering the
        // endpoint, and it is loose enough that a page reload or two never trips it.
        if (!$rateLimit->limit('confirm-email:ip:' . $httpContext->request->getIp(), 20, 5 * 60)) {
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        $userCode = $confirmModel->Code ? $this->auth->verifyCode($confirmModel->Code) : null;
        if ($userCode === null) {
            return $this->BadRequest([$localization->localize('confirm-email.failed')]);
        }
        /** @var UserEntity|null $user */
        $user = $users->getById($userCode->UserId);
        $wasUnconfirmed = $user !== null && !$user->EmailConfirmed;
        $this->auth->activateUser($userCode->UserId);
        $this->auth->invalidateCode($userCode);
        if ($wasUnconfirmed) {
            $confirmedNotifier->notify($userCode->UserId);
        }
        return ['success' => true];
    }

    public function ResetPassword(string $Email, UserRepository $users, LocalizationService $localization, IRateLimitService $rateLimit, HttpContext $httpContext, ?string $Website = null, ?string $FormToken = null)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }

        $ip = $httpContext->request->getIp();
        if (!$rateLimit->limit($ip, 10, 5 * 60)) {
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }

        $validationMessages = [];
        $validationRules = ValidationRules::rules((object)['email' => $Email])
            ->required('email', $localization->localize('register.validation.email-required'))
            ->email('email', $localization->localize('register.validation.wrong-email'))
            ->toList();

        foreach ($validationRules as $property => $rules) {
            foreach ($rules as $validationRule) {
                $validationResult = $validationRule();
                if ($validationResult !== true) {
                    $validationMessages[] = $validationResult === false ? "Validation has failed for $property." : $validationResult;
                }
            }
        }
        if (count($validationMessages) > 0) {
            return $this->BadRequest($validationMessages);
        }
        // Refused the same way as an unknown address - a silent success - so a bot learns nothing.
        // A person who trips it sees "email sent", never gets it, and can simply ask again.
        $botReason = $this->formGuard->botReason($Website, $FormToken)
            ?? ($this->formGuard->dottedGmail($Email) ? 'dotted-gmail' : null);
        if ($botReason !== null) {
            AuthFormGuard::log('reset-password', $botReason, $ip, $Email);
            return ['success' => true];
        }
        $user = $users->find(UserEntityMap::PROPERTY_UserName, $Email);
        if ($user === null) {
            // nothing to send
            return ['success' => true];
        }
        if ($this->auth->signInRefusal($user, ISignInPolicy::METHOD_RESET) !== null) {
            // A password would not let them in (their organisation signs them in): no reset mail.
            AuthFormGuard::log('reset-password', 'sign-in-policy', $ip, $Email);
            return ['success' => true];
        }
        if (!$this->formGuard->takeMailBudget($ip)) {
            AuthFormGuard::log('reset-password', 'mail-budget', $ip, $Email);
            return $this->TooManyRequests($localization->localize('rate-limit.too-many-requests'));
        }
        $verificationCode = $this->auth->createVerificationCode($user->Id);
        // send activation email
        $this->emailService->dispatchPasswordResetEmail($this->mapper->map(UserViewModel::class, $user), $verificationCode->Code);
        return ['success' => true];
    }

    public function ResetPasswordConfirm(ResetPasswordModel $resetPasswordModel, LocalizationService $localization)
    {
        if (!$this->auth->authorizeCSRF()) {
            return $this->Forbidden('Invalid CSRF-token.');
        }
        $validationMessages = [];
        $validationRules = (new ResetPasswordValidation($resetPasswordModel, fn(string $key) => $localization->localize($key)))->getValidationRules();
        $validationRules['Code'] = ['required' => fn() => $resetPasswordModel->Code ? true : 'Verification code is required.'];
        foreach ($validationRules as $property => $rules) {
            foreach ($rules as $validationRule) {
                $validationResult = $validationRule();
                if ($validationResult !== true) {
                    $validationMessages[] = $validationResult === false ? "Validation has failed for $property." : $validationResult;
                }
            }
        }
        if (count($validationMessages) > 0) {
            return $this->BadRequest($validationMessages);
        }
        $userCode = $this->auth->verifyCode($resetPasswordModel->Code);
        if ($userCode !== null) {
            $this->auth->changePassword($userCode->UserId, $resetPasswordModel->Password);
            $this->auth->invalidateCode($userCode);
            // ?? send email with warning about changed password
            return ['success' => true];
        }
        return $this->BadRequest([$localization->localize('reset-password.reset-failed')]);
        // 'Password reset failed. Perhaps reset code expired or changing password is not allowed for inactive users.']);
    }
}
