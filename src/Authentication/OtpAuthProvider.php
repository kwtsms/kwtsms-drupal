<?php

declare(strict_types=1);

namespace Drupal\kwtsms\Authentication;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\kwtsms\Service\KwtsmsGateway;
use Drupal\kwtsms\Service\PhoneNormalizer;
use Drupal\kwtsms\Service\SmsLogger;
use Drupal\Component\Datetime\TimeInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Manages OTP lifecycle: generation, verification, rate limiting, and lockout.
 *
 * OTP codes are stored as bcrypt hashes only. Plain codes are returned to the
 * caller for delivery and are never persisted.
 */
class OtpAuthProvider {

  /**
   * OTP expiry in seconds (5 minutes).
   */
  private const OTP_TTL = 300;

  /**
   * Constructs an OtpAuthProvider instance.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\kwtsms\Service\KwtsmsGateway $gateway
   *   The kwtSMS gateway service.
   * @param \Drupal\kwtsms\Service\PhoneNormalizer $phoneNormalizer
   *   The phone normalizer service.
   * @param \Drupal\kwtsms\Service\SmsLogger $smsLogger
   *   The SMS logger service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock service.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly KwtsmsGateway $gateway,
    private readonly PhoneNormalizer $phoneNormalizer,
    private readonly SmsLogger $smsLogger,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RequestStack $requestStack,
    private readonly TimeInterface $time,
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Checks the limits again and generates an OTP, one request at a time.
   *
   * The limits count the codes in the database. Without the locks, parallel
   * requests all count before the first one is saved and each sends an SMS.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $purpose
   *   OTP purpose (e.g. 'login', 'password_reset').
   * @param int $uid
   *   User ID to associate with the OTP (0 for anonymous).
   * @param string $ip
   *   The requester's IP address.
   *
   * @return string|null
   *   The plain 6-digit code, or NULL when a limit is reached.
   */
  public function requestOtp(string $phone, string $purpose, int $uid, string $ip): ?string {
    // One address can ask for many numbers, so its limit needs its own lock.
    // Always in this order: two requests never wait for each other.
    $locks = array_filter([
      $ip === '' ? '' : 'kwtsms_otp_ip:' . $ip,
      'kwtsms_otp:' . $purpose . ':' . $phone,
    ]);
    $held = [];
    try {
      foreach ($locks as $name) {
        if (!$this->lock->acquire($name)) {
          $this->lock->wait($name, 5);
          if (!$this->lock->acquire($name)) {
            return NULL;
          }
        }
        $held[] = $name;
      }
      if ($this->checkLockout($phone, $purpose)
        || $this->checkResendCooldown($phone, $purpose)
        || !$this->checkRateLimit($phone, $purpose, $ip)['allowed']) {
        return NULL;
      }
      return $this->generateOtp($phone, $purpose, $uid);
    }
    finally {
      foreach (array_reverse($held) as $name) {
        $this->lock->release($name);
      }
    }
  }

  /**
   * Generates a new OTP for the given phone and purpose.
   *
   * Invalidates any previous unused OTPs for the same phone and purpose,
   * generates a fresh 6-digit code, hashes it with bcrypt, and inserts a
   * new row into the kwtsms_otp table.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $purpose
   *   OTP purpose (e.g. 'login', 'password_reset').
   * @param int $uid
   *   Optional user ID to associate with the OTP (0 for anonymous).
   *
   * @return string
   *   The plain 6-digit code. Store or send this; never persisted in the DB.
   */
  public function generateOtp(string $phone, string $purpose, int $uid = 0): string {
    $now = $this->time->getRequestTime();

    // Invalidate all previous unused OTPs for this phone and purpose.
    $this->database->update('kwtsms_otp')
      ->fields(['used' => 1])
      ->condition('phone', $phone)
      ->condition('purpose', $purpose)
      ->condition('used', 0)
      ->execute();

    $code     = (string) random_int(100000, 999999);
    $codeHash = password_hash($code, PASSWORD_DEFAULT);

    $request   = $this->requestStack->getCurrentRequest();
    $ipAddress = $request ? $request->getClientIp() : '';

    $this->database->insert('kwtsms_otp')
      ->fields([
        'phone'      => $phone,
        'code_hash'  => $codeHash,
        'uid'        => $uid,
        'purpose'    => $purpose,
        'attempts'   => 0,
        'ip_address' => $ipAddress ?? '',
        'created'    => $now,
        'expires'    => $now + self::OTP_TTL,
        'used'       => 0,
      ])
      ->execute();

    $this->smsLogger->info(
      'OTP generated for a number ending in @phone, purpose @purpose',
      ['@phone' => substr($phone, -3), '@purpose' => $purpose],
    );

    return $code;
  }

  /**
   * Verifies an OTP code for the given phone and purpose.
   *
   * Every call takes one attempt before the code is compared, and a code works
   * once. Both steps are single conditional updates, so parallel requests
   * cannot pass the limit. Returns a failure result when no valid (unused,
   * unexpired) OTP is found, when the attempt limit is reached, or when the
   * code does not match the stored hash.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $code
   *   The plain OTP code entered by the user.
   * @param string $purpose
   *   OTP purpose to match against.
   *
   * @return array{valid: bool, reason: string, uid: int}
   *   Result array with keys 'valid', 'reason', and 'uid'.
   */
  public function verifyOtp(string $phone, string $code, string $purpose): array {
    $now = $this->time->getRequestTime();

    $row = $this->database->select('kwtsms_otp', 'o')
      ->fields('o')
      ->condition('o.phone', $phone)
      ->condition('o.purpose', $purpose)
      ->condition('o.used', 0)
      ->condition('o.expires', $now, '>')
      ->orderBy('o.id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchObject();

    if (!$row) {
      return ['valid' => FALSE, 'reason' => 'Invalid or expired code', 'uid' => 0];
    }

    $lockoutAttempts = (int) ($this->configFactory->get('kwtsms.settings')->get('otp_lockout_attempts') ?? 5);

    $counted = $this->database->update('kwtsms_otp')
      ->expression('attempts', 'attempts + 1')
      ->condition('id', $row->id)
      ->condition('used', 0)
      ->condition('attempts', $lockoutAttempts, '<')
      ->execute();

    if (!$counted) {
      return ['valid' => FALSE, 'reason' => 'Too many attempts. Please try again later.', 'uid' => 0];
    }

    if (!password_verify($code, $row->code_hash)) {
      return ['valid' => FALSE, 'reason' => 'Invalid or expired code', 'uid' => 0];
    }

    // Clear the attempts too: a right code on the last attempt is no lockout.
    $claimed = $this->database->update('kwtsms_otp')
      ->fields(['used' => 1, 'attempts' => 0])
      ->condition('id', $row->id)
      ->condition('used', 0)
      ->execute();

    if (!$claimed) {
      return ['valid' => FALSE, 'reason' => 'Invalid or expired code', 'uid' => 0];
    }

    return ['valid' => TRUE, 'reason' => '', 'uid' => (int) $row->uid];
  }

  /**
   * Checks rate limits for OTP requests from a phone number and IP address.
   *
   * Both the per-phone and per-IP limits are checked against OTPs created in
   * the last hour.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $purpose
   *   OTP purpose. Each purpose has its own limits, so requests for one cannot
   *   block another.
   * @param string $ip
   *   The requester's IP address.
   *
   * @return array{allowed: bool, reason: string}
   *   Result with 'allowed' boolean and 'reason' string.
   */
  public function checkRateLimit(string $phone, string $purpose, string $ip): array {
    $config        = $this->configFactory->get('kwtsms.settings');
    $perPhoneLimit = (int) ($config->get('otp_per_phone_hour') ?? 5);
    $perIpLimit    = (int) ($config->get('otp_per_ip_hour') ?? 10);
    $since         = $this->time->getRequestTime() - 3600;

    $phoneCount = (int) $this->database->select('kwtsms_otp', 'o')
      ->condition('o.phone', $phone)
      ->condition('o.purpose', $purpose)
      ->condition('o.created', $since, '>=')
      ->countQuery()
      ->execute()
      ->fetchField();

    if ($phoneCount >= $perPhoneLimit) {
      return ['allowed' => FALSE, 'reason' => 'Too many OTP requests for this phone number. Please try again later.'];
    }

    if ($ip !== '') {
      $ipCount = (int) $this->database->select('kwtsms_otp', 'o')
        ->condition('o.ip_address', $ip)
        ->condition('o.created', $since, '>=')
        ->countQuery()
        ->execute()
        ->fetchField();

      if ($ipCount >= $perIpLimit) {
        return ['allowed' => FALSE, 'reason' => 'Too many OTP requests from your location. Please try again later.'];
      }
    }

    return ['allowed' => TRUE, 'reason' => ''];
  }

  /**
   * Checks whether the given phone is currently locked out.
   *
   * A phone is locked out when there is an OTP with attempts at or above the
   * lockout threshold created within the lockout window.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $purpose
   *   OTP purpose. Each purpose has its own limits, so requests for one cannot
   *   block another.
   *
   * @return bool
   *   TRUE when the phone is locked out.
   */
  public function checkLockout(string $phone, string $purpose): bool {
    $config          = $this->configFactory->get('kwtsms.settings');
    $lockoutAttempts = (int) ($config->get('otp_lockout_attempts') ?? 5);
    $lockoutMinutes  = (int) ($config->get('otp_lockout_minutes') ?? 15);
    $since           = $this->time->getRequestTime() - ($lockoutMinutes * 60);

    $count = (int) $this->database->select('kwtsms_otp', 'o')
      ->condition('o.phone', $phone)
      ->condition('o.purpose', $purpose)
      ->condition('o.attempts', $lockoutAttempts, '>=')
      ->condition('o.created', $since, '>=')
      ->countQuery()
      ->execute()
      ->fetchField();

    return $count > 0;
  }

  /**
   * Checks whether the phone is within the resend cooldown window.
   *
   * @param string $phone
   *   Normalized phone number.
   * @param string $purpose
   *   OTP purpose. Each purpose has its own limits, so requests for one cannot
   *   block another.
   *
   * @return bool
   *   TRUE when a resend is not yet allowed (cooldown is active).
   */
  public function checkResendCooldown(string $phone, string $purpose): bool {
    $cooldown = (int) ($this->configFactory->get('kwtsms.settings')->get('otp_resend_cooldown') ?? 60);
    $since    = $this->time->getRequestTime() - $cooldown;

    $count = (int) $this->database->select('kwtsms_otp', 'o')
      ->condition('o.phone', $phone)
      ->condition('o.purpose', $purpose)
      ->condition('o.created', $since, '>')
      ->countQuery()
      ->execute()
      ->fetchField();

    return $count > 0;
  }

  /**
   * Looks up a Drupal user ID by their stored phone number field.
   *
   * Queries active users with field_phone matching the given normalized phone.
   * A number on two active accounts matches none: the code could open the wrong
   * account.
   * Access checks are bypassed so the lookup works regardless of permissions.
   *
   * @param string $phone
   *   Normalized phone number.
   *
   * @return int|null
   *   The user ID, or NULL when not exactly one active user matches.
   */
  public function findUserByPhone(string $phone): ?int {
    $storage = $this->entityTypeManager->getStorage('user');

    // The site adds this field itself. A query on a missing field stops the page.
    if (!$storage->create()->hasField('field_phone')) {
      $this->smsLogger->error('User accounts have no field_phone field, so no code is sent.', []);
      return NULL;
    }

    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_phone', $phone)
      ->condition('status', 1)
      ->range(0, 2)
      ->execute();

    return count($ids) === 1 ? (int) reset($ids) : NULL;
  }

}
