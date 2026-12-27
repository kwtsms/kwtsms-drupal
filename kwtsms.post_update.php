<?php

/**
 * @file
 * Post update functions for kwtSMS.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;

/**
 * Add settings and message templates that an older install does not have.
 */
function kwtsms_post_update_missing_config(): void {
  $path = \Drupal::service('extension.list.module')->getPath('kwtsms');
  $source = new FileStorage($path . '/config/install');

  $settings = \Drupal::configFactory()->getEditable('kwtsms.settings');
  foreach ($source->read('kwtsms.settings') as $key => $value) {
    if ($settings->get($key) === NULL) {
      $settings->set($key, $value);
    }
  }
  $settings->save();

  $storage = \Drupal::entityTypeManager()->getStorage('kwtsms_template');
  foreach ($source->listAll('kwtsms.template.') as $name) {
    $values = $source->read($name);
    if ($storage->load($values['id']) === NULL) {
      $storage->create($values)->save();
    }
  }
}
