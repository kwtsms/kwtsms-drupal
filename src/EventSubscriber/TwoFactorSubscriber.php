<?php

declare(strict_types=1);

namespace Drupal\kwtsms\EventSubscriber;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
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
 * Sends a login to the code page, and refuses a password without a code.
 */
class TwoFactorSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a TwoFactorSubscriber instance.
   *
   * @param \Drupal\kwtsms\Authentication\TwoFactorManager $twoFactorManager
   *   The two-factor manager service.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user proxy.
   * @param \Drupal\Core\Authentication\AuthenticationProviderInterface|null $basicAuth
   *   The core HTTP Basic provider, when that module is on.
   */
  public function __construct(
    private readonly TwoFactorManager $twoFactorManager,
    private readonly AccountProxyInterface $currentUser,
    private readonly ?AuthenticationProviderInterface $basicAuth = NULL,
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
   * Refuses HTTP Basic for users who need a code: it sends only a password.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest() || $this->currentUser->isAnonymous()) {
      return;
    }
    if ($this->basicAuth?->applies($event->getRequest()) && $this->twoFactorManager->shouldRequire2fa($this->currentUser)) {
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
