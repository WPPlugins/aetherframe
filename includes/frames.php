<?php
/**
 * Permalink grammar and the frame slot that the block and the shortcode render.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

/**
 * Parse the issued URL without rewriting its revision marker, theme or dimension order.
 *
 * @param mixed $src Candidate aef.to permalink.
 * @return int[]|null Width and height, or null when the permalink is not canonical.
 */
function dimensions($src) {
  if (
    !is_string($src)
      || !preg_match('~\Ahttps://aef\.to/[a-zA-Z0-9]{6}(?:\+[a-zA-Z0-9]{4})?\?w=([1-9][0-9]{0,3})&h=([1-9][0-9]{0,3})(?:&t=(?:dark|light|ethereal|[a-zA-Z0-9]{2}))?\z~', $src, $m)
  ) {
    return null;
  }

  $w = (int) $m[1];
  $h = (int) $m[2];

  if (max($w, $h) > 8000 || max($w, $h) > 20 * min($w, $h)) {
    return null;
  }

  return [$w, $h];
}

/**
 * URL of the frame runtime for documents that load it outside the script queue. The release
 * query also reaches the SDK entry module that the runtime imports beside it.
 *
 * @return string
 */
function runtime_script_url() {
  return add_query_arg('ver', VERSION, plugins_url('assets/frames.js', PLUGIN_FILE));
}

/**
 * The saved permalink when it is canonical. Classic Editor can encode ampersands when moving a
 * shortcode through TinyMCE, so entities are decoded before validation.
 *
 * @param mixed $src Saved permalink.
 * @return string|null
 */
function saved_permalink($src) {
  if (!is_string($src)) {
    return null;
  }

  $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');

  if (!dimensions($src)) {
    return null;
  }

  return $src;
}

/**
 * The slot that assets/frames.js binds, with a link for readers without the runtime. Rendering
 * reads only the saved permalink, so it needs no request to the service. A saved title names the
 * frame and its link.
 *
 * @param string $src                Canonical permalink.
 * @param string $wrapper_attributes Escaped attributes for the figure element.
 * @param mixed  $title              Saved title, or an empty string.
 * @return string
 */
function frame_slot($src, $wrapper_attributes, $title = '') {
  wp_enqueue_script('aetherframe-frames');

  list($name, $link) = frame_labels(
    [
      'provider' => 'aetherframe',
      'title' => is_string($title) ? $title : '',
    ]
  );

  return sprintf(
    '<figure %1$s data-aef-src="%2$s" data-frame-title="%3$s"><a href="%2$s">%4$s</a></figure>',
    $wrapper_attributes,
    esc_url($src),
    esc_attr($name),
    esc_html($link)
  );
}

/**
 * Render callback of the aetherframe/embed block. Block supports such as an additional CSS class
 * reach the figure through the block wrapper attributes.
 *
 * @param array $attributes Block attributes.
 * @return string Frame slot markup, or an empty string for an invalid permalink.
 */
function render_block_frame($attributes) {
  $src = saved_permalink($attributes['src'] ?? null);

  if ($src === null) {
    return '';
  }

  return frame_slot($src, get_block_wrapper_attributes(), $attributes['title'] ?? '');
}

/**
 * Callback of the [aetherframe src="…" title="…"] shortcode.
 *
 * @param array|string $atts Shortcode attributes, or an empty string when there are none.
 * @return string Frame slot markup, or an empty string for an invalid permalink.
 */
function render_shortcode_frame($atts) {
  $atts = shortcode_atts(
    [
      'src' => '',
      'title' => '',
    ],
    $atts,
    'aetherframe'
  );

  $src = saved_permalink($atts['src']);

  if ($src === null) {
    return '';
  }

  return frame_slot($src, 'class="wp-block-aetherframe-embed"', $atts['title']);
}
