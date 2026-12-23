<?php

declare(strict_types=1);

namespace Drupal\kwtsms\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\kwtsms\Authentication\OtpAuthProvider;
use Drupal\kwtsms\Authentication\TwoFactorManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Verify step of the two-factor authentication flow.
 *
 * The user arrives here after a successful password login when their account
 * role requires 2FA. They enter the 6-digit code sent to their registered
 * phone number. On success, login is finalized.
 */
class TwoFactorVerifyForm extends FormBase {

  /**
   * Constructs a TwoFactorVerifyForm instance.
   *
   * @param \Drupal\kwtsms\Authentication\OtpAuthProvider $otpProvider
   *   The OTP auth provider service.
   * @param \Drupal\kwtsms\Authentication\TwoFactorManager $twoFactorManager
   *   The two-factor manager service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    private readonly OtpAuthProvider $otpProvider,
    private readonly TwoFactorManager $twoFactorManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('kwtsms.otp_provider'),
      $container->get('kwtsms.two_factor_manager'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'kwtsms_two_factor_verify_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array|RedirectResponse {
    if ($this->twoFactorManager->getPendingUid($this->getRequest()) === NULL) {
      return $this->redirect('user.login');
    }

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

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = $this->twoFactorManager->getPendingUid($this->getRequest());

    if ($uid === NULL) {
      $this->messenger()->addError($this->t('Session expired. Please log in again.'));
      $form_state->setRedirectUrl(Url::fromRoute('user.login'));
      return;
    }

    /** @var \Drupal\user\UserInterface|null $user */
    $user  = $this->entityTypeManager->getStorage('user')->load($uid);
    $phone = $user && $user->isActive() ? $this->twoFactorManager->getPhone($user) : '';
    $code  = trim((string) $form_state->getValue('code'));

    $result = $phone === '' ? ['valid' => FALSE] : $this->otpProvider->verifyOtp($phone, $code, 'two_factor');
    // Two accounts can share a number: the code must belong to this account.
    if (!$result['valid'] || $result['uid'] !== $uid) {
      $this->messenger()->addError($this->t('Invalid or expired code.'));
      return;
    }

    $form_state->setRedirectUrl($this->twoFactorManager->complete($this->getRequest()));
  }

}
