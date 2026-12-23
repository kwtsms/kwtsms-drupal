<?php

declare(strict_types=1);

namespace Drupal\kwtsms\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\kwtsms\Authentication\OtpAuthProvider;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Verify step of the OTP login flow.
 *
 * Accepts the 6-digit code sent in the previous step, verifies it against the
 * stored hash, and finalizes login when the code is valid and a user is found.
 */
class OtpVerifyForm extends FormBase {

  /**
   * Constructs an OtpVerifyForm instance.
   *
   * @param \Drupal\kwtsms\Authentication\OtpAuthProvider $otpProvider
   *   The OTP auth provider service.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private tempstore factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   */
  public function __construct(
    private readonly OtpAuthProvider $otpProvider,
    private readonly PrivateTempStoreFactory $tempStoreFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('kwtsms.otp_provider'),
      $container->get('tempstore.private'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'kwtsms_otp_verify_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['code'] = [
      '#type'        => 'textfield',
      '#title'       => $this->t('Verification Code'),
      '#required'    => TRUE,
      '#maxlength'   => 6,
      '#size'        => 6,
      '#description' => $this->t('Enter the 6-digit code sent to your phone.'),
      '#attributes'  => ['autocomplete' => 'one-time-code', 'inputmode' => 'numeric'],
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type'  => 'submit',
      '#value' => $this->t('Verify'),
    ];

    $form['actions']['resend'] = [
      '#type'  => 'link',
      '#title' => $this->t('Resend code'),
      '#url'   => Url::fromRoute($this->startRoute()),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $store = $this->tempStoreFactory->get('kwtsms_otp');
    $phone = (string) ($store->get('otp_phone') ?? '');

    if ($phone === '') {
      $this->messenger()->addError($this->t('Session expired. Please start over.'));
      $form_state->setRedirectUrl(Url::fromRoute('user.login'));
      return;
    }

    $purpose = $store->get('otp_purpose') === 'password_reset' ? 'password_reset' : 'login';
    $code    = trim((string) $form_state->getValue('code'));
    $result  = $this->otpProvider->verifyOtp($phone, $code, $purpose);

    if (!$result['valid']) {
      $this->messenger()->addError($this->t('Invalid or expired code.'));
      return;
    }

    $uid = $result['uid'];

    if ($uid <= 0) {
      $this->messenger()->addError($this->t('Invalid or expired code.'));
      return;
    }

    /** @var \Drupal\user\UserInterface|null $user */
    $user = $this->entityTypeManager->getStorage('user')->load($uid);

    if ($user === NULL || $user->isBlocked()) {
      $this->messenger()->addError($this->t('Invalid or expired code.'));
      return;
    }

    // Clear the stored phone from the session.
    $store->delete('otp_phone');
    $store->delete('otp_purpose');

    if ($purpose === 'password_reset') {
      // The one-time login link opens the form for a new password.
      $form_state->setRedirectUrl(Url::fromUri(user_pass_reset_url($user)));
      return;
    }

    user_login_finalize($user);

    $form_state->setRedirectUrl(Url::fromRoute('<front>'));
  }

  /**
   * Returns the route of the form that sent the code.
   */
  private function startRoute(): string {
    $purpose = $this->tempStoreFactory->get('kwtsms_otp')->get('otp_purpose');
    return $purpose === 'password_reset' ? 'kwtsms.password_reset_sms' : 'kwtsms.otp_login';
  }

}
