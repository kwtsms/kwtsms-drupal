<?php

/**
 * @file
 * Enables kwtsms on a fresh site without drush and checks its tables.
 *
 * FILE:      .github/ci/enable-without-drush.php
 * AUTHOR:    M Alhassoun
 * WHAT:      Boots Drupal, installs the kwtsms module, checks its three tables and loads every kwtsms service.
 * WHY:       No drush release installs next to Drupal 12 yet.
 * USAGE:     cd site/web && php <module>/.github/ci/enable-without-drush.php
 * DEPENDS:   An installed site; the current directory is its web root.
 */

use Drupal\Core\DrupalKernel;
use Symfony\Component\HttpFoundation\Request;

$autoloader = require getcwd() . '/autoload.php';
$request = Request::create('http://localhost/');
$kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
$kernel->boot();
$kernel->preHandle($request);

\Drupal::service('module_installer')->install(['kwtsms']);
foreach (['kwtsms_sms_log', 'kwtsms_otp', 'kwtsms_cache'] as $table) {
  if (!\Drupal::database()->schema()->tableExists($table)) {
    throw new \RuntimeException("Table $table is missing");
  }
}
$container = \Drupal::getContainer();
$count = 0;
foreach ($container->getServiceIds() as $id) {
  if (str_starts_with($id, 'kwtsms')) {
    $container->get($id);
    $count++;
  }
}
if (!$count) {
  throw new \RuntimeException('No kwtsms service found');
}
echo 'Drupal ' . \Drupal::VERSION . ', PHP ' . PHP_VERSION . ": kwtsms enabled, 3 tables, $count services\n";
