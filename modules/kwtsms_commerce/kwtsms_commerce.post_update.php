<?php

/**
 * @file
 * Post update functions for kwtSMS Commerce.
 */

declare(strict_types=1);

use Drupal\Core\Config\FileStorage;

/**
 * Add missing message templates and tie them to this module.
 */
function kwtsms_commerce_post_update_templates(): void {
  $path = \Drupal::service('extension.list.module')->getPath('kwtsms_commerce');
  $source = new FileStorage($path . '/config/install');
  $storage = \Drupal::entityTypeManager()->getStorage('kwtsms_template');
  foreach ($source->listAll('kwtsms.template.') as $name) {
    $values = $source->read($name);
    $template = $storage->load($values['id']);
    if ($template === NULL) {
      $template = $storage->create($values);
    }
    // The uninstall removes the templates only with this dependency.
    $template->set('dependencies', $values['dependencies']);
    $template->save();
  }
}
