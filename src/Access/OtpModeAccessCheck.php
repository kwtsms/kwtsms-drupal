<?php

declare(strict_types=1);

namespace Drupal\kwtsms\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\Access\AccessInterface;

/**
 * Opens the SMS login page only when SMS login is switched on.
 */
class OtpModeAccessCheck implements AccessInterface {

  /**
   * Constructs an OtpModeAccessCheck instance.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory service.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Checks access.
   */
  public function access(): AccessResultInterface {
    $config = $this->configFactory->get('kwtsms.settings');
    return AccessResult::allowedIf($config->get('otp_mode') === 'primary')
      ->addCacheableDependency($config);
  }

}
