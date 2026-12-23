<?php

declare(strict_types=1);

namespace Drupal\kwtsms_commerce\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Event\OrderEvent;
use Drupal\commerce_order\Event\OrderEvents;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\kwtsms\Service\KwtsmsGateway;
use Drupal\kwtsms\Service\SmsLogger;
use Drupal\kwtsms\Service\TemplateRenderer;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens to Commerce order transitions and sends SMS.
 */
class OrderEventSubscriber implements EventSubscriberInterface {

  /**
   * Constructs an OrderEventSubscriber instance.
   *
   * @param \Drupal\kwtsms\Service\KwtsmsGateway $gateway
   *   The kwtSMS gateway service.
   * @param \Drupal\kwtsms\Service\TemplateRenderer $templateRenderer
   *   The kwtSMS template renderer service.
   * @param \Drupal\kwtsms\Service\SmsLogger $logger
   *   The kwtSMS logger service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(
    protected KwtsmsGateway $gateway,
    protected TemplateRenderer $templateRenderer,
    protected SmsLogger $logger,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      OrderEvents::ORDER_PAID => ['onOrderPaid'],
      'commerce_order.place.post_transition' => ['onOrderPlaced'],
      'commerce_order.fulfill.post_transition' => ['onOrderTransition'],
      'commerce_order.cancel.post_transition' => ['onOrderTransition'],
      'commerce_shipment.ship.post_transition' => ['onShipmentUpdate'],
      'commerce_shipment.cancel.post_transition' => ['onShipmentUpdate'],
    ];
  }

  /**
   * Marks the order as paid.
   *
   * Nothing is sent here: this runs before the order is saved, and the order
   * may still be a draft without an order number.
   *
   * @param \Drupal\commerce_order\Event\OrderEvent $event
   *   The order event.
   */
  public function onOrderPaid(OrderEvent $event): void {
    $event->getOrder()->setData('kwtsms_payment_received', TRUE);
  }

  /**
   * Handles the order placed transition.
   *
   * Sends an order_placed SMS to the customer and an order_placed_admin SMS
   * to configured admin phones.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The workflow transition event.
   */
  public function onOrderPlaced(WorkflowTransitionEvent $event): void {
    if (!$this->configFactory->get('kwtsms.settings')->get('commerce_order_placed')) {
      return;
    }

    /** @var \Drupal\commerce_order\Entity\OrderInterface $order */
    $order = $event->getEntity();

    $phone = $this->getOrderPhone($order);
    if ($phone !== '') {
      $this->sendTemplate([$phone], 'order_placed', $order, 'order_placed');
    }

    $this->sendToAdmins('order_placed_admin', $order);
  }

  /**
   * Whether a saved order is due for the payment received SMS.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The saved order.
   *
   * @return bool
   *   TRUE for a placed, fully paid order with a total above zero.
   */
  public function isPaymentSmsDue(OrderInterface $order): bool {
    return $order->getData('kwtsms_payment_received')
      && !in_array($order->getState()->getId(), ['draft', 'canceled'], TRUE)
      && $order->isPaid()
      && !$order->getTotalPrice()->isZero();
  }

  /**
   * Sends the payment received SMS to the customer and the admin phones.
   *
   * The caller makes sure this runs once per order.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The paid order.
   */
  public function sendPaymentSms(OrderInterface $order): void {
    if (!$this->configFactory->get('kwtsms.settings')->get('commerce_order_paid_enabled')) {
      return;
    }

    $phone = $this->getOrderPhone($order);
    if ($phone !== '') {
      $this->sendTemplate([$phone], 'order_paid_customer', $order, 'order_paid_customer');
    }

    $this->sendToAdmins('order_paid_admin', $order);
  }

  /**
   * Handles order fulfill and cancel transitions.
   *
   * Sends an order_status SMS to the customer, if the setting for that
   * transition is on and the order was placed.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The workflow transition event.
   */
  public function onOrderTransition(WorkflowTransitionEvent $event): void {
    /** @var \Drupal\commerce_order\Entity\OrderInterface $order */
    $order = $event->getEntity();
    $transitionId = $event->getTransition()->getId();
    $setting = $transitionId === 'cancel' ? 'commerce_order_canceled' : 'commerce_order_completed';

    // A cart or draft that was never placed has no placed time.
    if ($order->getPlacedTime() && $this->configFactory->get('kwtsms.settings')->get($setting)) {
      $phone = $this->getOrderPhone($order);
      if ($phone !== '') {
        $this->sendTemplate([$phone], 'order_status', $order, 'order_status');
      }
    }

    $this->logger->info('Order @id transitioned via @transition.', [
      '@id' => $order->id(),
      '@transition' => $transitionId,
    ]);
  }

  /**
   * Sends a template to the admin phones, if any are configured.
   *
   * @param string $templateId
   *   The template ID, also used as the event type.
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   */
  private function sendToAdmins(string $templateId, OrderInterface $order): void {
    $adminPhones = $this->configFactory->get('kwtsms.settings')->get('admin_phones');
    if (!empty($adminPhones)) {
      $this->sendTemplate($adminPhones, $templateId, $order, $templateId);
    }
  }

  /**
   * Renders a template and sends it. A failure never breaks the order.
   *
   * @param array|string $recipients
   *   The phone numbers.
   * @param string $templateId
   *   The template ID.
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $eventType
   *   The event type stored in the SMS log.
   */
  private function sendTemplate(array|string $recipients, string $templateId, OrderInterface $order, string $eventType): void {
    try {
      $message = $this->templateRenderer->render($templateId, ['commerce_order' => $order]);
      if ($message === NULL || $message === '') {
        $this->logger->error('Order @id: SMS skipped, template @template is missing or empty.', [
          '@id' => $order->id(),
          '@template' => $templateId,
        ]);
        return;
      }
      $this->sendAfterCommit($order, $recipients, $message, $eventType);
    }
    catch (\Throwable $e) {
      $this->logger->error('Order @id: SMS @template failed: @message', [
        '@id' => $order->id(),
        '@template' => $templateId,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Sends once the running save is committed, or at once outside a save.
   *
   * A slow gateway does not hold the order's database locks, and a save that
   * is rolled back sends nothing.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param array|string $recipients
   *   The phone numbers.
   * @param string $message
   *   The rendered message.
   * @param string $eventType
   *   The event type stored in the SMS log.
   * @param array $options
   *   Options for the gateway.
   */
  private function sendAfterCommit(OrderInterface $order, array|string $recipients, string $message, string $eventType, array $options = []): void {
    $id = $order->id();
    $send = function (bool $committed = TRUE) use ($id, $recipients, $message, $eventType, $options): void {
      if (!$committed) {
        return;
      }
      try {
        $this->gateway->send($recipients, $message, $eventType, $options);
      }
      catch (\Throwable $e) {
        $this->logger->error('Order @id: SMS @event failed: @message', [
          '@id' => $id,
          '@event' => $eventType,
          '@message' => $e->getMessage(),
        ]);
      }
    };

    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback($send);
      return;
    }
    $send();
  }

  /**
   * Handles Commerce Shipping shipment transitions.
   *
   * Sends a shipping_update SMS to the customer when a shipment is shipped
   * or canceled.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The workflow transition event.
   */
  public function onShipmentUpdate(WorkflowTransitionEvent $event): void {
    $config = $this->configFactory->get('kwtsms.settings');
    if (!$config->get('commerce_shipping_enabled')) {
      return;
    }

    $shipment = $event->getEntity();
    if (!method_exists($shipment, 'getOrder')) {
      return;
    }

    $order = $shipment->getOrder();
    if ($order === NULL) {
      return;
    }

    $phone = $this->getOrderPhone($order);
    if ($phone === '') {
      return;
    }

    try {
      $transition = $event->getTransition();
      $status = $transition->getToState()->getLabel();
      $message = $this->templateRenderer->render('shipping_update', [
        'commerce_order' => $order,
      ], [
        '[kwtsms:shipping-status]' => (string) $status,
      ]);

      if ($message !== NULL && $message !== '') {
        $eventType = 'shipping_' . $transition->getId();
        $this->sendAfterCommit(
          $order,
          [$phone],
          $message,
          $eventType,
          [
            'template_id' => 'shipping_update',
            'uid' => (int) $order->getCustomerId(),
          ]
        );
      }
    }
    catch (\Throwable $e) {
      $this->logger->error('Order @id: shipping SMS failed: @message', [
        '@id' => $order->id(),
        '@message' => $e->getMessage(),
      ]);
    }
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
    // Try billing profile first.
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

        // Fall back to customer user field_phone.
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
    catch (\Throwable $e) {
      $this->logger->error('Failed to resolve phone for order @id: @message', [
        '@id' => method_exists($order, 'id') ? $order->id() : 'unknown',
        '@message' => $e->getMessage(),
      ]);
    }

    return '';
  }

}
