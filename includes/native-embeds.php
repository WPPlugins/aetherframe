<?php
/**
 * Native WordPress embeds rendered through aetherframe: standalone URLs, Embed blocks, embed and
 * media shortcodes, the oEmbed preview proxy and the block editor's live previews.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

/**
 * Pure provider host rules shared by PHP rendering and the editor's source-only previews.
 *
 * @return array{exact: string[], domains: string[]} Exact hosts, and domains that also match their subdomains.
 */
function provider_hosts() {
  return [
    'exact' => [
      'youtube.com',
      'm.youtube.com',
      'youtu.be',
      'twitter.com',
      'mobile.twitter.com',
      'x.com',
      'vimeo.com',
      'player.vimeo.com',
      'facebook.com',
      'fb.watch',
      'fb.com',
      'instagram.com',
      'tiktok.com',
      'spotify.com',
      'open.spotify.com',
      'spotify.link',
      'slideshare.net',
      'speakerdeck.com',
      'flic.kr',
      'snd.sc',
      'dailymotion.com',
      'dai.ly',
      'wordpress.com',
      // phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Source URL matching only. All plugin assets ship in the ZIP.
      'imgur.com',
      'i.imgur.com',
      'm.imgur.com',
      // phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent
    ],
    'domains' => [
      'codepen.io',
      'flickr.com',
      'giphy.com',
      'pinterest.com',
      'reddit.com',
      'soundcloud.com',
      'tenor.com',
      'videopress.com',
    ],
  ];
}

/**
 * Whether the URL belongs to a provider the service can embed. Provider hosts are ASCII, so a host
 * written with characters outside ASCII matches none, as in WordPress's own embed handlers.
 *
 * @param mixed $url Candidate provider URL.
 * @return bool
 */
function native_provider_url($url) {
  $url = source_url($url);

  if (!valid_source($url)) {
    return false;
  }

  $host = preg_replace('/^www\.(?!www\.)/', '', strtolower(wp_parse_url($url, PHP_URL_HOST)));
  $hosts = provider_hosts();

  if (in_array($host, $hosts['exact'], true)) {
    return true;
  }

  foreach ($hosts['domains'] as $domain) {
    if ($domain === $host || str_ends_with($host, '.' . $domain)) {
      return true;
    }
  }

  return false;
}

/**
 * Core's oEmbed proxy can call the classic handler when its own provider fails. Keep the
 * editor policy active throughout that callback and while the posts API prepares edit responses.
 *
 * @param \WP_REST_Request|null $request REST request entering or leaving its callbacks.
 * @param bool                  $enter   Whether the request is entering its callbacks.
 * @return bool Whether an editor REST request is in progress.
 */
function editor_rest_context($request = null, $enter = false) {
  static $active = [];

  if ($request) {
    $id = spl_object_id($request);

    if (!$enter) {
      unset($active[$id]);
    } elseif (
      $request->get_route() === '/oembed/1.0/proxy'
        || $request['context'] === 'edit'
        || str_starts_with($request->get_route(), '/wp/v2/block-renderer/')
    ) {
      $active[$id] = true;
    }
  }

  return !empty($active);
}

add_filter(
  'rest_request_before_callbacks',
  static function ($response, $handler, $request) {
    editor_rest_context($request, true);

    return $response;
  },
  10,
  3
);

add_filter(
  'rest_request_after_callbacks',
  static function ($response, $handler, $request) {
    editor_rest_context($request, false);

    return $response;
  },
  10,
  3
);

/**
 * Resolve a native source under the mode for its context, or null to leave it to WordPress. A page
 * render reads stored frames only. An editor's preview of one source asks the service, but only
 * looks it up: creating an embed takes the editor's own request, through the create control a
 * preview shows or an insert control.
 *
 * @param string $url         Provider URL or permalink.
 * @param bool   $editor      Whether an editor, preview or authoring request is rendering the embed.
 * @param bool   $interactive Whether an editor asked for this one source, as the embed block's
 *                            preview and the classic editor's preview do.
 * @return array|\WP_Error|null
 */
function native_frame($url, $editor = false, $interactive = false) {
  $mode = native_embed_mode($editor);

  if ($mode === 'native' || (!dimensions($url) && !native_provider_url($url))) {
    return null;
  }

  if (
    $editor
      && !current_user_can('edit_posts')
      && (!get_the_ID() || !current_user_can('edit_post', get_the_ID()))
  ) {
    return null;
  }

  if ($interactive) {
    return resolve_source($url, 'existing', 'preview', 'editor');
  }

  return resolve_source($url, $mode, 'render', native_embed_scope($editor));
}

/**
 * The accessible name of a frame and the text of its link: the provider's title for the embed,
 * otherwise its provider's name, and generic words for a permalink, which carries neither.
 *
 * @param array $frame Frame record.
 * @return string[] The frame title and the link text.
 */
function frame_labels($frame) {
  $title = is_string($frame['title'] ?? null) ? trim($frame['title']) : '';
  $provider = is_string($frame['provider'] ?? null) ? $frame['provider'] : '';

  if ($title !== '') {
    // translators: %s: the embedded content's title, as its provider names it.
    return [$title, sprintf(__('open %s', 'aetherframe'), $title)];
  }

  if ($provider === '' || $provider === 'aetherframe') {
    return [__('embedded content', 'aetherframe'), __('open embed', 'aetherframe')];
  }

  return [
    // translators: %s: the provider's name, such as youtube.
    sprintf(__('%s embed', 'aetherframe'), $provider),
    // translators: %s: the provider's name, such as youtube.
    sprintf(__('open on %s', 'aetherframe'), $provider),
  ];
}

/**
 * Wrap the stylesheet for readers without javascript in <noscript>, so a reader whose browser runs
 * the runtime keeps the reserved space of each frame until it mounts.
 *
 * @param string $tag    The stylesheet's link tag.
 * @param string $handle The stylesheet's handle.
 * @return string
 */
function noscript_stylesheet($tag, $handle) {
  if ($handle !== 'aetherframe-noscript') {
    return $tag;
  }

  return '<noscript>' . trim($tag) . "</noscript>\n";
}

add_filter('style_loader_tag', __NAMESPACE__ . '\\noscript_stylesheet', 10, 2);

/**
 * Ask page caches not to keep this page while one of its sources waits for its first lookup, for
 * ten minutes after the source was queued. A site whose cron runs late keeps caching its pages.
 *
 * @param int $queued When the source was queued.
 */
function keep_out_of_page_cache($queued) {
  if ($queued <= time() - 10 * MINUTE_IN_SECONDS || defined('DONOTCACHEPAGE')) {
    return;
  }

  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page-cache plugins read.
  define('DONOTCACHEPAGE', true);
}

/**
 * Sources whose embed handler left them to WordPress in this request. Core then asks the oEmbed
 * filter for the same source, which leaves them to WordPress too, so the answer core caches in
 * post meta is always its own.
 *
 * @param string    $url     Provider URL or permalink.
 * @param bool|null $decline True to record a source, false to forget it, null to ask.
 * @return bool
 */
function declined_source($url, $decline = null) {
  static $declined = [];

  if ($decline === true) {
    $declined[$url] = true;
  } elseif ($decline === false) {
    unset($declined[$url]);
  }

  return isset($declined[$url]);
}

/**
 * Whether the request renders a feed or an AMP page, where WordPress's own embeds apply.
 *
 * @return bool
 */
function native_only_request() {
  return is_feed() || (function_exists('amp_is_request') && amp_is_request());
}

/**
 * Render an SDK-compatible iframe even when a headless frontend consumes content.rendered.
 *
 * @param array  $frame      Frame record with src, provider and title.
 * @param string $url        Provider URL for the reader's link.
 * @param array  $attributes Shortcode or oEmbed attributes; a numeric width caps the frame.
 * @return string
 */
function native_frame_markup($frame, $url, $attributes = []) {
  $src = $frame['src'];

  list($width, $height) = dimensions($src);
  list($title, $link) = frame_labels($frame);

  $limit = $attributes['width'] ?? '';
  $style = 'display:block;width:100%;height:auto;border:0;aspect-ratio:' . $width . '/' . $height;

  if (is_scalar($limit) && ctype_digit((string) $limit) && (int) $limit > 0) {
    $style .= ';max-width:' . (int) $limit . 'px';
  }

  wp_enqueue_script('aetherframe-frames');
  wp_enqueue_style('aetherframe-noscript');

  return sprintf(
    '<span class="aetherframe-native"><iframe data-aef-src="%1$s" width="%2$d" height="%3$d" loading="lazy" title="%4$s" style="%5$s"></iframe><a href="%6$s">%7$s</a></span>',
    esc_url($src),
    $width,
    $height,
    esc_attr($title),
    esc_attr($style),
    esc_url($url),
    esc_html($link)
  );
}

/**
 * The frame, the fallback HTML or false for WordPress's own handling of a native source.
 *
 * @param string $url        Provider URL or permalink.
 * @param array  $attributes Shortcode or oEmbed attributes.
 * @return string|false
 */
function native_embed_html($url, $attributes = []) {
  // core can warm provider html after a save. actual views apply the selected mode
  if (doing_action('wp_ajax_oembed-cache') || native_only_request()) {
    return false;
  }

  $classic = doing_action('wp_ajax_parse-embed') || doing_action('wp_ajax_parse-media-shortcode');

  $editor = $classic
    || (is_admin() && !wp_doing_ajax())
    || editor_rest_context()
    || (is_preview() && get_the_ID() && current_user_can('edit_post', get_the_ID()));

  $frame = native_frame($url, $editor, $classic);

  if ($frame === null) {
    return false;
  }

  if (is_wp_error($frame)) {
    if ($frame->get_error_code() === 'pending') {
      keep_out_of_page_cache((int) ($frame->get_error_data()['queued'] ?? 0));
    }

    return fallback_markup($url);
  }

  $html = native_frame_markup($frame, $url, $attributes);

  if ($classic) {
    // tinymce writes the ajax response into its own preview document
    $html .= wp_get_script_tag(['src' => runtime_script_url()]);
  }

  return $html;
}

// `WP_Embed` tries registered handlers before consulting old `_oembed_*` post metadata
add_action(
  'init',
  static function () {
    wp_embed_register_handler(
      'aetherframe',
      '~^https?://~i',
      static function ($matches, $attr, $url, $rawattr) {
        $html = native_embed_html($url, $rawattr);

        declined_source($url, $html === false);

        return $html;
      },
      0
    );
  }
);

add_filter(
  'pre_oembed_result',
  static function ($result, $url, $args) {
    if ($result !== null || declined_source($url)) {
      return $result;
    }

    $html = native_embed_html($url, $args);

    return $html === false ? null : $html;
  },
  10,
  3
);

// direct `render_block()` calls bypass the autoembed pass of `the_content`. only the saved wrapper's
// source text is replaced; its figure, alignment, caption and any already rendered html survive
add_filter(
  'render_block_core/embed',
  static function ($html, $block) {
    $url = $block['attrs']['url'] ?? '';

    if (!is_string($url) || $url === '') {
      return $html;
    }

    $replaced = preg_replace_callback(
      '~(<div\b[^>]*>)(\s*)(https?://[^\s<>]+)(\s*</div>)~i',
      static function ($matches) use ($url) {
        if (html_entity_decode($matches[3], ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $url) {
          return $matches[0];
        }

        $tag = new \WP_HTML_Tag_Processor($matches[1]);

        if (!$tag->next_tag(['class_name' => 'wp-block-embed__wrapper'])) {
          return $matches[0];
        }

        $embed = native_embed_html($url);

        return $embed === false ? $matches[0] : $matches[1] . $matches[2] . $embed . $matches[4];
      },
      $html
    );

    // a regex failure on unusual markup leaves the block as core rendered it
    return is_string($replaced) ? $replaced : $html;
  },
  10,
  2
);

/**
 * Render [video] and [audio] shortcodes whose src names a supported provider.
 *
 * @param string $output Markup from an earlier override, or an empty string.
 * @param array  $attr   Shortcode attributes.
 * @return string
 */
function native_media_shortcode($output, $attr) {
  if ($output !== '' || empty($attr['src']) || !is_string($attr['src'])) {
    return $output;
  }

  $html = native_embed_html(wp_specialchars_decode($attr['src'], ENT_QUOTES), $attr);

  return $html === false ? $output : $html;
}

add_filter('wp_video_shortcode_override', __NAMESPACE__ . '\\native_media_shortcode', 10, 2);
add_filter('wp_audio_shortcode_override', __NAMESPACE__ . '\\native_media_shortcode', 10, 2);

// the block editor fetches this proxy directly. core has checked its permissions at this point,
// and has yet to read its own provider html transient or contact the remote provider
add_filter(
  'rest_dispatch_request',
  static function ($result, $request, $route) {
    if (
      $result !== null
        || $route !== '/oembed/1.0/proxy'
        || !in_array($request->get_method(), ['GET', 'HEAD'], true)
    ) {
      return $result;
    }

    $url = $request['url'];
    $frame = native_frame($url, true, true);

    if ($frame === null) {
      return $result;
    }

    if (is_wp_error($frame)) {
      $html = fallback_markup($url);

      if ($html === false) {
        return $result;
      }

      return [
        'version' => '1.0',
        'type' => 'rich',
        'html' => $html,
      ];
    }

    list($width, $height) = dimensions($frame['src']);

    $answer = [
      'version' => '1.0',
      'type' => $frame['type'] === 'video' ? 'video' : 'rich',
      'provider_name' => $frame['provider'],
      'width' => $width,
      'height' => $height,
      'html' => native_frame_markup($frame, $url),
      'scripts' => [runtime_script_url()],
      'aetherframe' => $frame['src'],
    ];

    if ($frame['title'] !== '') {
      $answer['title'] = $frame['title'];
    }

    return $answer;
  },
  10,
  3
);

// native shortcode and paragraph blocks expose source text. their editor stays, with a live preview
// alongside it that never serializes the issued permalink into block attributes
add_action(
  'enqueue_block_editor_assets',
  static function () {
    $policy = embed_policy();

    if ($policy['editor'] === 'native') {
      return;
    }

    $handle = 'aetherframe-native-editor';

    wp_enqueue_script(
      $handle,
      plugins_url('assets/native-editor.js', PLUGIN_FILE),
      [
        'wp-element',
        'wp-hooks',
        'wp-data',
        'wp-components',
        'wp-shortcode',
        'wp-i18n',
        'aetherframe-picker',
      ],
      VERSION,
      true
    );

    wp_set_script_translations($handle, 'aetherframe');

    $keys = valid_keys(credentials());

    $hosts = [
      'exact' => [],
      'domains' => [],
    ];

    if ($keys || $policy['fallback'] === 'html') {
      $hosts = provider_hosts();
    }

    // a paragraph or shortcode preview looks its url up once the block loses focus; a miss
    // offers creation only after the server checks the editor's capability again
    $config = [
      'hosts' => $hosts,
      'lookups' => $keys,
      'fallback' => $policy['fallback'],
    ];

    wp_add_inline_script($handle, 'globalThis.aetherframeEditor = ' . wp_json_encode($config) . ';', 'before');
  }
);
