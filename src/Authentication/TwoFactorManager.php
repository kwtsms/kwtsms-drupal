<?php

declare(strict_types=1);

namespace Drupal\kwtsms\Authentication;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\kwtsms\Event\OtpRequestEvent;
use Drupal\kwtsms\Service\KwtsmsGateway;
use Drupal\kwtsms\Service\PhoneNormalizer;
use Drupal\kwtsms\Service\SmsLogger;
use Drupal\kwtsms\Service\TemplateRenderer;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Decides who needs a second step at login, and runs that step.
 *
 * Core signs the user in first. The user is then taken out of the session, and
 * put back after the code is verified. This covers every way to log in (form,
 * one-time link, JSON login) and every page, also update.php.
 */
class TwoFactorManager {

  use StringTranslationTrait;

  /**
   * Session key with the user ID that waits for its code.
   */
  private const PENDING = 'kwtsms_2fa_uid';

  /**
   * Session key with the page to open after the code.
   */
  private const TARGET = 'kwtsms_2fa_target';

  /**
   * Request attribute, set when this request started the second step.
   */
  public const STARTED = '_kwtsms_2fa_started';

  /**
   * Constructs a TwoFactorManager instance.
   *
   * @param \Drupal\kwtsms\Authentication\OtpAuthProvider $otpProvider
   *   The OTP auth provider service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\kwtsms\Service\KwtsmsGateway $gateway
   *   The kwtSMS gateway service.
   * @param \Drupal\kwtsms\Service\TemplateRenderer $templateRenderer
   *   The template renderer service.
   * @param \Drupal\kwtsms\Service\PhoneNormalizer $phoneNormalizer
   *   The phone normalizer service.
   * @param \Drupal\kwtsms\Service\SmsLogger $smsLogger
   *   The SMS logger service.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   */
  public function __construct(
    private readonly OtpAuthProvider $otpProvider,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly KwtsmsGateway $gateway,
    private readonly TemplateRenderer $templateRenderer,
    private readonly PhoneNormalizer $phoneNormalizer,
    private readonly SmsLogger $smsLogger,
    private readonly MessengerInterface $messenger,
  ) {}

  /**
   * Determines whether two-factor authentication is required for an account.
   *
   * Returns TRUE only when the OTP mode is set to '2fa' and the account holds
   * at least one role that is listed in the otp_roles configuration.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to evaluate.
   *
   * @return bool
   *   TRUE when 2FA should be enforced for this account.
   */
  public function shouldRequire2fa(AccountInterface $account): bool {
    $config = $this->configFactory->get('kwtsms.settings');

    if ($config->get('otp_mode') !== '2fa') {
      return FALSE;
    }

    $configuredRoles = (array) ($config->get('otp_roles') ?? []);
    if (empty($configuredRoles)) {
      return FALSE;
    }

    $accountRoles = $account->getRoles();
    foreach ($accountRoles as $role) {
      if (in_array($role, $configuredRoles, TRUE)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Starts the second step for a user who just logged in.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that logged in.
   */
  public function start(AccountInterface $account): void {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || !$request->hasSession()) {
      return;
    }
    $session = $request->getSession();
    // A new login replaces an unfinished one in the same session.
    $session->remove(self::PENDING);
    $session->remove(self::TARGET);
    if (!$this->shouldRequire2fa($account)) {
      return;
    }
    // Close the session first: no error below can leave it open.
    $session->remove('uid');
    $session->set(self::PENDING, (int) $account->id());
    $request->attributes->set(self::STARTED, TRUE);

    /** @var \Drupal\user\UserInterface|null $user */
    $user = $this->entityTypeManager->getStorage('user')->load($account->id());
    $phone = $user ? $this->getPhone($user) : '';
    if ($phone === '') {
      $this->messenger->addError($this->t('Your account has no valid phone number for the code. Contact the site administrator.'));
      return;
    }
    $this->sendCode($user, $phone, (string) $request->getClientIp());
  }

  /**
   * Sends a login code, within the request limits.
   */
  private function sendCode(UserInterface $user, string $phone, string $ip): void {
    if ($this->otpProvider->checkLockout($phone, 'two_factor')) {
      $this->messenger->addError($this->t('This phone number is temporarily locked. Please try again later.'));
      return;
    }
    if ($this->otpProvider->checkResendCooldown($phone, 'two_factor')) {
      $this->messenger->addWarning($this->t('A code was recently sent. Enter that code, or wait before you log in again for a new one.'));
      return;
    }
    if (!$this->otpProvider->checkRateLimit($phone, 'two_factor', $ip)['allowed']) {
      $this->messenger->addError($this->t('Too many codes requested. Please try again later.'));
      return;
    }
    $event = new OtpRequestEvent($phone, 'two_factor', $ip);
    $this->eventDispatcher->dispatch($event, OtpRequestEvent::EVENT_NAME);
    if ($event->isBlocked()) {
      $this->smsLogger->info('OTP request blocked: @reason', ['@reason' => $event->getBlockReason()]);
      $this->messenger->addError($this->t('The code could not be sent. Please try again later.'));
      return;
    }

    $uid = (int) $user->id();
    $code = $this->otpProvider->requestOtp($phone, 'two_factor', $uid, $ip);
    if ($code === NULL) {
      $this->messenger->addWarning($this->t('A code was recently sent. Enter that code, or wait before you log in again for a new one.'));
      return;
    }
    $message = $this->templateRenderer->render('otp_login', ['user' => $user], ['[kwtsms:otp-code]' => $code]);
    $result = $message ? $this->gateway->send([$phone], $message, '2fa', ['template_id' => 'otp_login', 'uid' => $uid]) : [];
    if (empty($result['success'])) {
      $this->messenger->addError($this->t('The code could not be sent. Please try again later.'));
    }
  }

  /**
   * Returns the normalized phone number of a user, or an empty string.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user.
   *
   * @return string
   *   The phone number.
   */
  public function getPhone(UserInterface $user): string {
    $phone = $user->hasField('field_phone') ? (string) ($user->get('field_phone')->value ?? '') : '';
    $phone = $phone === '' ? '' : $this->phoneNormalizer->normalize($phone);
    return $phone !== '' && $this->phoneNormalizer->verify($phone)['valid'] ? $phone : '';
  }

  /**
   * Returns the user ID that waits for its code in this session.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return int|null
   *   The user ID, or NULL when no code is needed.
   */
  public function getPendingUid(Request $request): ?int {
    if (!$request->hasSession()) {
      return NULL;
    }
    $uid = (int) $request->getSession()->get(self::PENDING, 0);
    return $uid > 0 ? $uid : NULL;
  }

  /**
   * Opens the session after the code was verified.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Drupal\Core\Url
   *   The page the login was going to.
   */
  public function complete(Request $request): Url {
    $session = $request->getSession();
    $target  = (string) $session->get(self::TARGET, '');
    $uid = (int) $session->get(self::PENDING, 0);
    $session->remove(self::PENDING);
    $session->remove(self::TARGET);
    $session->migrate();
    $session->set('uid', $uid);
    return $target === '' ? Url::fromRoute('<front>') : Url::fromUri($target);
  }

  /**
   * Remembers the page to open after the code, when it is on this site.
   *
   * A one-time link needs it: its page lets the user set a new password.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $target
   *   The redirect target.
   */
  public function setTarget(Request $request, string $target): void {
    $base = $request->getSchemeAndHttpHost() . $request->getBasePath();
    if (UrlHelper::isExternal($target) && UrlHelper::externalIsLocal($target, $base)) {
      $request->getSession()->set(self::TARGET, $target);
    }
  }

}
