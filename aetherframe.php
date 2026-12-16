<?php
/**
 * Plugin bootstrap for aetherframe.
 *
 * @package   Aetherframe
 * @license   GPL-2.0-or-later
 *
 * @wordpress-plugin
 * Plugin Name:       aetherframe
 * Plugin URI:        https://docs.aetherframe.io/sdks/wordpress/
 * Description:       show supported provider urls as aetherframe embeds in new and existing posts. preview embeds in the block editor and the classic editor.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:            aetherframe
 * Author URI:        https://aetherframe.io/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain:       aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

const VERSION = '1.0.0';
const PLUGIN_FILE = __FILE__;
const DOCS_URL = 'https://docs.aetherframe.io/sdks/wordpress/';
const SITE_URL = 'https://aetherframe.io/';
const ACCOUNT_URL = 'https://aetherframe.io/dashboard/account';

require_once __DIR__ . '/includes/frames.php';
require_once __DIR__ . '/includes/embed-policy.php';
require_once __DIR__ . '/includes/connection.php';
require_once __DIR__ . '/includes/account.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/native-embeds.php';

/**
 * Register the browser scripts, the block and the shortcode. Each screen enqueues only what it uses.
 */
function register_assets() {
  $url = plugins_url('assets/', PLUGIN_FILE);

  wp_register_script('aetherframe-frames', $url . 'frames.js', [], VERSION, true);

  // the frame of a native embed has no address until the runtime mounts it, so this stylesheet hides
  // it for readers without javascript; noscript_stylesheet() wraps its tag in <noscript>
  wp_register_style('aetherframe-noscript', $url . 'noscript.css', [], VERSION);

  // optimizers can inline, combine or move the runtime, so it reads its own address and the sdk's
  // from here instead of from its script element
  wp_add_inline_script(
    'aetherframe-frames',
    'globalThis.aetherframeRuntime = ' . wp_json_encode(
      [
        'script' => runtime_script_url(),
        'sdk' => add_query_arg('ver', VERSION, $url . 'vendor/browser.js'),
      ]
    ) . ';',
    'before'
  );

  wp_register_script(
    'aetherframe-picker',
    $url . 'picker.js',
    ['wp-api-fetch', 'wp-i18n', 'aetherframe-frames'],
    VERSION,
    true
  );

  wp_register_script(
    'aetherframe-block',
    $url . 'block.js',
    [
      'aetherframe-picker',
      'wp-blocks',
      'wp-block-editor',
      'wp-element',
      'wp-components',
      'wp-data',
    ],
    VERSION,
    true
  );

  wp_register_script(
    'aetherframe-classic',
    $url . 'classic.js',
    ['aetherframe-picker', 'mce-view', 'media-editor'],
    VERSION,
    true
  );

  wp_register_script(
    'aetherframe-settings',
    $url . 'settings.js',
    ['aetherframe-picker'],
    VERSION,
    true
  );

  foreach (['aetherframe-picker', 'aetherframe-block', 'aetherframe-classic', 'aetherframe-settings'] as $handle) {
    wp_set_script_translations($handle, 'aetherframe');
  }

  register_block_type(
    dirname(PLUGIN_FILE) . '/block',
    ['render_callback' => __NAMESPACE__ . '\\render_block_frame']
  );

  add_shortcode('aetherframe', __NAMESPACE__ . '\\render_shortcode_frame');
}

add_action('init', __NAMESPACE__ . '\\register_assets');
register_deactivation_hook(PLUGIN_FILE, __NAMESPACE__ . '\\deactivate');

/**
 * Add the insert button beside Add Media in the Classic Editor's post content editor. Front-end
 * editors also fire media_buttons, and the admin screen API exists only in wp-admin.
 *
 * @param string $editor_id ID of the editor that prints its media buttons.
 */
function classic_button($editor_id) {
  if ($editor_id !== 'content' || !is_admin()) {
    return;
  }

  $screen = get_current_screen();

  if (!$screen || $screen->is_block_editor()) {
    return;
  }

  wp_enqueue_script('aetherframe-classic');

  echo '<button type="button" class="button" id="aetherframe-insert">'
    . esc_html__('insert aetherframe', 'aetherframe')
    . '</button>';
}

add_action('media_buttons', __NAMESPACE__ . '\\classic_button');

add_filter(
  'plugin_action_links_' . plugin_basename(PLUGIN_FILE),
  static function ($links) {
    array_unshift(
      $links,
      '<a href="' . esc_url(admin_url('options-general.php?page=aetherframe')) . '">'
        . esc_html__('settings', 'aetherframe')
        . '</a>'
    );

    return $links;
  }
);
