<?php
/**
 * Removes every site's credentials, connection state, stored frames and pending state when the
 * plugin is deleted. Posts keep their content.
 *
 * @package Aetherframe
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

/**
 * Delete this site's options, from credentials to stored frames, and its scheduled events.
 */
function aetherframe_remove_site_settings() {
  global $wpdb;

  // everything the plugin stores is an option under its prefix. wordpress has no api that lists
  // options by prefix
  $after = '';

  do {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time indexed scan on plugin deletion.
    $names = $wpdb->get_col(
      $wpdb->prepare(
        "SELECT option_name FROM $wpdb->options WHERE option_name > %s AND option_name LIKE %s ORDER BY option_name LIMIT 100",
        $after,
        $wpdb->esc_like('aetherframe_') . '%'
      )
    );

    foreach ($names as $name) {
      delete_option($name);
      $after = $name;
    }

    $batch = count($names);
  } while ($batch === 100);

  foreach (['aetherframe_check_account', 'aetherframe_drain_queue', 'aetherframe_sweep'] as $hook) {
    wp_unschedule_hook($hook);
  }
}

/**
 * Remove the settings of every site in a network, or of the single site.
 */
function aetherframe_remove_settings() {
  if (is_multisite()) {
    $offset = 0;

    do {
      $sites = get_sites(
        [
          'fields' => 'ids',
          'number' => 100,
          'offset' => $offset,
        ]
      );

      foreach ($sites as $site) {
        switch_to_blog($site);
        aetherframe_remove_site_settings();
        restore_current_blog();
      }

      $batch = count($sites);

      $offset += $batch;
    } while ($batch === 100);
  } else {
    aetherframe_remove_site_settings();
  }
}

aetherframe_remove_settings();
