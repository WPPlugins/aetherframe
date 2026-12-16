<?php
/**
 * Embed modes for published posts, older posts and editors, and the fallback for a missing frame.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

const POLICY_OPTION = 'aetherframe_embed_policy';
const ARCHIVE_BOUNDARY = 'aetherframe_initial_post_id';

/**
 * Where a page view renders a source: a published post, a post from the archive, or an editor or
 * preview. Each scope reads its own embed mode.
 */
const SCOPES = ['published', 'archive', 'editor'];

/**
 * The capabilities that may have embeds created from the editor, from the narrowest group to the
 * widest: administrators, editors, authors and contributors.
 */
const CREATOR_CAPABILITIES = ['manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts'];

/**
 * New embeds a site creates per day unless its administrator chooses another limit, and the
 * highest limit the setting takes. 0 sets no daily limit.
 */
const DAILY_CREATIONS = 100;
const DAILY_CREATIONS_MAX = 100000;

/**
 * Capture the site's post IDs on first use. Editing, backdating or reactivating keeps the same archive.
 */
function record_archive_boundary() {
  if (get_option(ARCHIVE_BOUNDARY) !== false) {
    return;
  }

  global $wpdb;

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed read across all post types and statuses on initialization.
  $highest = $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM $wpdb->posts");

  if ($highest !== null) {
    add_option(ARCHIVE_BOUNDARY, (int) $highest, '', true);
  }
}

register_activation_hook(PLUGIN_FILE, __NAMESPACE__ . '\\record_archive_boundary');
add_action('init', __NAMESPACE__ . '\\record_archive_boundary', 1);

/**
 * Read the saved embed policy, replacing each missing or unknown value with its default.
 *
 * @return array{published: string, archive: string, editor: string, fallback: string, html: string, creators: string, daily: int}
 */
function embed_policy() {
  $saved = get_option(POLICY_OPTION, []);
  $saved = is_array($saved) ? $saved : [];
  $modes = ['native', 'existing', 'create'];
  $daily = $saved['daily'] ?? null;

  return [
    'published' => in_array($saved['published'] ?? '', $modes, true) ? $saved['published'] : 'existing',
    'archive' => in_array($saved['archive'] ?? '', $modes, true) ? $saved['archive'] : 'inherit',
    'editor' => in_array($saved['editor'] ?? '', $modes, true) ? $saved['editor'] : 'existing',
    'fallback' => ($saved['fallback'] ?? '') === 'html' ? 'html' : 'native',
    'html' => is_string($saved['html'] ?? null) ? $saved['html'] : '',
    'creators' => in_array($saved['creators'] ?? '', CREATOR_CAPABILITIES, true) ? $saved['creators'] : 'publish_posts',
    'daily' => is_int($daily) && $daily >= 0 && $daily <= DAILY_CREATIONS_MAX ? $daily : DAILY_CREATIONS,
  ];
}

/**
 * The scope of the current page view. A public view of a post from the archive keeps its own scope
 * even while the archive follows published posts, so a later change of the archive mode applies to
 * the sources it already queued.
 *
 * @param bool $editor Whether an editor, preview or authoring request is rendering the embed.
 * @return string One of SCOPES.
 */
function native_embed_scope($editor) {
  if ($editor) {
    return 'editor';
  }

  $post_id = get_the_ID();

  if ($post_id && $post_id <= (int) get_option(ARCHIVE_BOUNDARY)) {
    return 'archive';
  }

  return 'published';
}

/**
 * The mode the background queue resolves a scope's sources with. An editor's preview only looks
 * sources up there; creating for an editor takes a request from an insert control or an embed
 * block's preview.
 *
 * @param string $scope One of SCOPES.
 * @return string One of native, existing or create.
 */
function scope_mode($scope) {
  $policy = embed_policy();

  if ($scope === 'editor') {
    return $policy['editor'] === 'native' ? 'native' : 'existing';
  }

  if ($scope === 'archive' && $policy['archive'] !== 'inherit') {
    return $policy['archive'];
  }

  return $policy['published'];
}

/**
 * Select the mode for the current rendering context. Public views of archived posts can override it.
 *
 * @param bool $editor Whether an editor, preview or authoring request is rendering the embed.
 * @return string One of native, existing or create.
 */
function native_embed_mode($editor) {
  if ($editor) {
    return embed_policy()['editor'];
  }

  return scope_mode(native_embed_scope(false));
}

/**
 * Allow readable markup and embedded players. Sandbox each pasted iframe in editor and reader documents.
 *
 * @param string $html Fallback HTML template.
 * @return string Sanitized HTML.
 */
function sanitize_fallback_html($html) {
  $tags = [
    'a' => [
      'href' => true,
      'title' => true,
    ],
    'p' => [],
    'br' => [],
    'strong' => [],
    'em' => [],
    'blockquote' => ['cite' => true],
    'div' => ['class' => true],
    'span' => ['class' => true],
    'figure' => [],
    'figcaption' => [],
    'iframe' => [
      'src' => true,
      'width' => true,
      'height' => true,
      'title' => true,
      'allowfullscreen' => true,
    ],
  ];

  $html = wp_kses($html, $tags, ['https', 'http']);
  $html = preg_replace('/<!--.*?-->/s', '', $html);
  $html = str_replace(['[', ']'], ['&#91;', '&#93;'], $html);
  $tags = new \WP_HTML_Tag_Processor($html);

  while ($tags->next_tag('IFRAME')) {
    $tags->set_attribute('sandbox', 'allow-scripts allow-presentation');
    $tags->set_attribute('referrerpolicy', 'no-referrer');
    $tags->set_attribute('loading', 'lazy');
  }

  // an explicit set, so every php version trims the same characters, html whitespace included
  return trim($tags->get_updated_html(), " \t\n\r\f\v\0");
}

/**
 * Expand the configured fallback for a source without an available frame.
 *
 * @param string $url Provider URL.
 * @return string|false Sanitized fallback HTML, or false to hand the source back to the native WordPress embed handler.
 */
function fallback_markup($url) {
  $policy = embed_policy();

  if ($policy['fallback'] !== 'html' || $policy['html'] === '') {
    return false;
  }

  return sanitize_fallback_html(str_replace('{url}', esc_url($url), $policy['html']));
}

/**
 * The submitted daily limit as an integer, or null when it is not a whole number in range. A
 * missing value keeps the current limit.
 *
 * @param mixed $daily Submitted limit.
 * @param int   $current Current limit.
 * @return int|null
 */
function submitted_daily_limit($daily, $current) {
  if ($daily === null) {
    return $current;
  }

  if (is_int($daily)) {
    $daily = (string) $daily;
  }

  if (!is_string($daily) || !preg_match('/\A[0-9]{1,6}\z/', trim($daily))) {
    return null;
  }

  $value = (int) trim($daily);

  return $value <= DAILY_CREATIONS_MAX ? $value : null;
}

/**
 * Settings API sanitizer. An invalid submission keeps the previous policy and reports why.
 *
 * @param mixed $input Submitted policy.
 * @return array Policy to save.
 */
function sanitize_embed_policy($input) {
  $previous = embed_policy();
  $daily = is_array($input) ? submitted_daily_limit($input['daily'] ?? null, $previous['daily']) : null;

  if (
    !is_array($input)
      || !in_array($input['published'] ?? '', ['native', 'existing', 'create'], true)
      || !in_array($input['archive'] ?? 'inherit', ['inherit', 'native', 'existing', 'create'], true)
      || !in_array($input['editor'] ?? '', ['native', 'existing', 'create'], true)
      || !in_array($input['fallback'] ?? '', ['native', 'html'], true)
      || !in_array($input['creators'] ?? $previous['creators'], CREATOR_CAPABILITIES, true)
      || $daily === null
      || !is_string($input['html'] ?? null)
      || strlen($input['html']) > 16384
  ) {
    add_settings_error(
      POLICY_OPTION,
      'invalid_policy',
      __(
        'check the embed modes, the daily limit and the fallback html, which takes at most 16 KiB. your previous settings were kept.',
        'aetherframe'
      )
    );

    return $previous;
  }

  $html = sanitize_fallback_html($input['html']);

  if ($input['fallback'] === 'html' && $html === '') {
    add_settings_error(
      POLICY_OPTION,
      'empty_fallback',
      __(
        'paste fallback html or set the fallback to native WordPress. your previous settings were kept.',
        'aetherframe'
      )
    );

    return $previous;
  }

  return [
    'published' => $input['published'],
    'archive' => $input['archive'] ?? 'inherit',
    'editor' => $input['editor'],
    'fallback' => $input['fallback'],
    'html' => $html,
    'creators' => $input['creators'] ?? $previous['creators'],
    'daily' => $daily,
  ];
}
