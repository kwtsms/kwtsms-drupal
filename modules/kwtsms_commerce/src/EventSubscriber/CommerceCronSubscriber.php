<?php

declare(strict_types=1);

namespace Drupal\kwtsms_commerce\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\kwtsms\Service\KwtsmsGateway;
use Drupal\kwtsms\Service\PhoneNormalizer;
use Drupal\kwtsms\Service\SmsLogger;
use Drupal\kwtsms\Service\TemplateRenderer;

/**
 * Handles cron-based Commerce SMS tasks: low stock alerts and abandoned carts.
 *
 * Called from kwtsms_commerce_cron() in kwtsms_commerce.module.
 */
class CommerceCronSubscriber {

  /**
   * Seconds a low stock marker lives; renewed while the stock stays low.
   */
  private const LOW_STOCK_TTL = 2592000;

  /**
   * Seconds an order stays marked as reminded.
   */
  private const ORDER_TTL = 7776000;

  /**
   * Seconds before the same phone number may get another cart reminder.
   */
  private const PHONE_TTL = 86400;

  /**
   * Maximum cart reminders per cron run.
   */
  private const CART_LIMIT = 50;

  /**
   * Constructs a CommerceCronSubscriber instance.
   *
   * @param \Drupal\kwtsms\Service\KwtsmsGateway $gateway
   *   The kwtSMS gateway service.
   * @param \Drupal\kwtsms\Service\TemplateRenderer $templateRenderer
   *   The kwtSMS template renderer service.
   * @param \Drupal\kwtsms\Service\SmsLogger $smsLogger
   *   The kwtSMS logger service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface $keyValue
   *   The expirable key-value factory.
   * @param \Drupal\kwtsms\Service\PhoneNormalizer $phoneNormalizer
   *   The phone normalizer service.
   */
  public function __construct(
    protected KwtsmsGateway $gateway,
    protected TemplateRenderer $templateRenderer,
    protected SmsLogger $smsLogger,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected KeyValueExpirableFactoryInterface $keyValue,
    protected PhoneNormalizer $phoneNormalizer,
  ) {}

  /**
   * Checks product variation stock levels and sends low stock alerts.
   *
   * Sends one SMS to the admin phones when a variation's stock falls to the
   * threshold. The next alert needs the stock to go above it and fall again,
   * as seen by cron.
   */
  public function checkLowStock(): void {
    $config = $this->configFactory->get('kwtsms.settings');
    // A marker claimed while nothing can be sent would lose the alert.
    if (!$config->get('commerce_low_stock_enabled') || !$this->canSend()) {
      return;
    }

    $threshold = (int) $config->get('commerce_low_stock_threshold');
    $adminPhones = (string) ($config->get('admin_phones') ?? '');
    if ($adminPhones === '') {
      return;
    }

    $hasVariations = $this->entityTypeManager
      ->hasDefinition('commerce_product_variation');
    if (!$hasVariations) {
      return;
    }

    // Also split one-per-line entries (field help says so).
    $phones = array_map('trim', preg_split('/[\r\n,;]+/', (string) $adminPhones));
    $phones = array_values(array_filter($phones));
    if (empty($phones)) {
      return;
    }

    $storage = $this->entityTypeManager
      ->getStorage('commerce_product_variation');
    $query = $storage->getQuery()->accessCheck(FALSE);

    try {
      // Sold out is included, so that it does not count as restocked.
      $ids = $query
        ->condition('field_stock', $threshold, '<=')
        ->execute();
    }
    catch (\Exception $e) {
      $this->smsLogger->debug(
        'Low stock check skipped: @msg',
        ['@msg' => $e->getMessage()]
      );
      return;
    }

    // Forget variations that are no longer low, so they can alert again.
    $alerted = $this->keyValue->get('kwtsms_commerce.low_stock');
    $alerted->deleteMultiple(array_keys(array_diff_key($alerted->getAll(), array_flip($ids))));

    if (empty($ids)) {
      return;
    }

    $variations = $storage->loadMultiple($ids);
    foreach ($variations as $variation) {
      $stockLevel = (int) $variation->get('field_stock')->value;
      $product = method_exists($variation, 'getProduct')
        ? $variation->getProduct()
        : NULL;

      $message = $this->templateRenderer->render('low_stock', [
        'commerce_product' => $product,
      ], [
        '[kwtsms:stock-level]' => (string) $stockLevel,
      ]);

      if ($message !== NULL && $message !== '') {
        $id = (string) $variation->id();
        if ($alerted->has($id)) {
          $alerted->setWithExpire($id, TRUE, self::LOW_STOCK_TTL);
          continue;
        }
        // Claimed before the send: a timeout must not cause a second SMS.
        if ($stockLevel <= 0 || !$alerted->setWithExpireIfNotExists($id, TRUE, self::LOW_STOCK_TTL)) {
          continue;
        }
        $this->gateway->send($phones, $message, 'low_stock', [
          'template_id' => 'low_stock',
        ]);
      }
    }
  }

  /**
   * Finds draft orders older than the configured threshold.
   *
   * Sends one reminder per order, and at most one per phone number in 24
   * hours. Only orders last changed within the 24 hours before the threshold
   * are considered. Overlapping runs are prevented by the Drupal cron lock.
   */
  public function checkAbandonedCarts(): void {
    $config = $this->configFactory->get('kwtsms.settings');
    if (!$config->get('commerce_abandoned_cart_enabled') || !$this->canSend()) {
      return;
    }

    $hours = (int) $config->get('commerce_abandoned_cart_hours');
    $now = $this->time->getRequestTime();
    $cutoff = $now - ($hours * 3600);

    if (!$this->entityTypeManager->hasDefinition('commerce_order')) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('commerce_order');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('state', 'draft')
      ->condition('changed', $cutoff - 86400, '>')
      ->condition('changed', $cutoff, '<')
      ->sort('changed')
      ->execute();

    if (empty($ids)) {
      return;
    }

    // The limit is applied after skipping, so skipped orders never block others.
    $reminded = $this->keyValue->get('kwtsms_commerce.cart_order');
    $recipients = $this->keyValue->get('kwtsms_commerce.cart_phone');
    $ids = array_diff($ids, array_keys($reminded->getMultiple(array_values($ids))));
    $sent = 0;
    foreach (array_chunk($ids, self::CART_LIMIT) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $order) {
        if ($sent >= self::CART_LIMIT) {
          return;
        }
        if (!$order->hasItems()) {
          continue;
        }

        $phone = $this->getOrderPhone($order);
        $number = $phone === '' ? '' : $this->phoneNormalizer->normalize($phone);
        if (!$this->phoneNormalizer->verify($number)['valid']) {
          continue;
        }

        $message = $this->templateRenderer->render('abandoned_cart', [
          'commerce_order' => $order,
        ]);
        if ($message === NULL || $message === '') {
          continue;
        }

        // Claimed before the send and kept even if kwtSMS refuses it.
        if (!$recipients->setWithExpireIfNotExists($number, TRUE, self::PHONE_TTL)) {
          continue;
        }
        $reminded->setWithExpire($order->id(), TRUE, self::ORDER_TTL);
        $sent++;
        $this->gateway->send([$phone], $message, 'abandoned_cart', [
          'template_id' => 'abandoned_cart',
          'uid' => (int) $order->getCustomerId(),
        ]);
      }
    }
  }

  /**
   * Whether the gateway is switched on, connected and has credits.
   */
  private function canSend(): bool {
    $balance = $this->gateway->getCachedBalance();
    return $this->configFactory->get('kwtsms.settings')->get('enabled')
      && $this->gateway->isConnected()
      && ($balance === NULL || $balance > 0);
  }

  /**
   * Resolves the customer phone number from an order.
   *
   * Tries the billing profile field_phone first, then falls back to the
   * customer user's field_phone.
   *
   * @param object $order
   *   The commerce order entity.
   *
   * @return string
   *   The phone number, or an empty string if none found.
   */
  private function getOrderPhone(object $order): string {
    try {
      if ($order instanceof OrderInterface) {
        $billingProfile = $order->getBillingProfile();
        $hasPhone = $billingProfile !== NULL
          && $billingProfile->hasField('field_phone');
        if ($hasPhone) {
          $phoneValue = $billingProfile->get('field_phone')->value;
          if (!empty($phoneValue)) {
            return (string) $phoneValue;
          }
        }

        $customer = $order->getCustomer();
        $customerHasPhone = $customer !== NULL
          && !$customer->isAnonymous()
          && $customer->hasField('field_phone');
        if ($customerHasPhone) {
          $phoneValue = $customer->get('field_phone')->value;
          if (!empty($phoneValue)) {
            return (string) $phoneValue;
          }
        }
      }
    }
    catch (\Exception $e) {
      $orderId = method_exists($order, 'id')
        ? $order->id()
        : 'unknown';
      $this->smsLogger->error(
        'Failed to resolve phone for order @id: @message',
        [
          '@id' => $orderId,
          '@message' => $e->getMessage(),
        ]
      );
    }

    return '';
  }

}
