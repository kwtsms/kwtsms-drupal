<?php

declare(strict_types=1);

namespace Drupal\kwtsms\EventSubscriber;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\kwtsms\Authentication\TwoFactorManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps a session that waits for its SMS code signed out.
 */
class TwoFactorSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a TwoFactorSubscriber instance.
   *
   * @param \Drupal\kwtsms\Authentication\TwoFactorManager $twoFactorManager
   *   The two-factor manager service.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user proxy.
   */
  public function __construct(
    private readonly TwoFactorManager $twoFactorManager,
    private readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Directly after core sets the account (priority 300), before routing.
      KernelEvents::REQUEST => ['onRequest', 299],
      KernelEvents::RESPONSE => ['onResponse', 0],
    ];
  }

  /**
   * Treats the visitor as anonymous until the code is verified.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest() || $this->currentUser->isAnonymous()) {
      return;
    }
    if ($this->twoFactorManager->getPendingUid($event->getRequest()) !== NULL) {
      $this->currentUser->setAccount(new AnonymousUserSession());
    }
  }

  /**
   * Sends the redirect that follows a login to the code page.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$request->attributes->get(TwoFactorManager::STARTED)) {
      return;
    }
    $response = $event->getResponse();
    if ($response instanceof RedirectResponse) {
      $this->twoFactorManager->setTarget($request, $response->getTargetUrl());
      $response->setTargetUrl(Url::fromRoute('kwtsms.two_factor_verify')->setAbsolute()->toString());
    }
  }

}
