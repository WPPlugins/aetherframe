<?php
/**
 * The Settings → aetherframe screen: connection, embed behavior and the embed test.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

/**
 * Read the account of a submitted pair and record the answer, unless the service refused the pair.
 * WordPress can sanitize a first save twice, so each pair is read once per request.
 *
 * @param array $keys Valid submitted key pair.
 * @return bool Whether the service refused the pair.
 */
function refused_keys($keys) {
  static $refused = [];

  $pair = pair_print($keys);

  if (!isset($refused[$pair])) {
    $reply = read_account($keys);

    $refused[$pair] = $reply['answer'] === 'refused';

    if (!$refused[$pair]) {
      record_account($keys, $reply);
    }
  }

  return $refused[$pair];
}

/**
 * Settings API sanitizer. A blank secret keeps the saved one, and an invalid pair keeps the previous
 * pair. A pair the service refuses is not saved; a pair it cannot check yet is saved and checked
 * again by cron.
 *
 * @param mixed $input Submitted key pair.
 * @return array Key pair to save.
 */
function sanitize_keys($input) {
  $saved = get_option(KEYS_OPTION, []);
  $saved = is_array($saved) ? $saved : [];

  if (managed_credentials() || !is_array($input)) {
    return $saved;
  }

  if (!empty($input['clear'])) {
    return [];
  }

  // a pasted key often carries the space or line break that followed it
  $public = is_string($input['public'] ?? null) ? trim($input['public']) : '';
  $secret = is_string($input['secret'] ?? null) ? trim($input['secret']) : '';

  $keys = [
    'public' => $public,
    'secret' => $secret === '' ? ($saved['secret'] ?? '') : $secret,
  ];

  if ($public === '' && $keys['secret'] === '') {
    return [];
  }

  if (!valid_keys($keys) || (($saved['public'] ?? '') !== $public && $secret === '')) {
    add_settings_error(
      KEYS_OPTION,
      'invalid_pair',
      __(
        'enter a 64-character lowercase hex public key and its matching afsk_ secret. the previous settings were kept.',
        'aetherframe'
      )
    );

    return $saved;
  }

  if (refused_keys($keys)) {
    add_settings_error(
      KEYS_OPTION,
      'refused_pair',
      __(
        'aetherframe refused this key pair. check that both keys are current in your account and that this server’s clock is correct. the previous settings were kept.',
        'aetherframe'
      )
    );

    return $saved;
  }

  // a pause belongs to the answers the previous key pair received
  clear_pauses();

  return $keys;
}

add_action(
  'admin_init',
  static function () {
    register_setting(
      'aetherframe_embed_behavior',
      POLICY_OPTION,
      [
        'type' => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\\sanitize_embed_policy',
        'show_in_rest' => false,
      ]
    );

    register_setting(
      'aetherframe',
      KEYS_OPTION,
      [
        'type' => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\\sanitize_keys',
        'show_in_rest' => false,
      ]
    );
  }
);

add_action(
  'admin_menu',
  static function () {
    add_options_page(
      __('aetherframe settings', 'aetherframe'),
      'aetherframe',
      'manage_options',
      'aetherframe',
      __NAMESPACE__ . '\\settings_page'
    );
  }
);

add_action(
  'admin_enqueue_scripts',
  static function ($page) {
    if ($page === 'settings_page_aetherframe') {
      wp_enqueue_style(
        'aetherframe-settings',
        plugins_url('assets/settings.css', PLUGIN_FILE),
        [],
        VERSION
      );

      wp_enqueue_script('aetherframe-settings');
    }
  }
);

/**
 * The status label and tone of a connection state.
 *
 * @param array $state Connection state.
 * @return array Label and tone: `ok`, `warn`, `error` or `neutral`.
 */
function connection_status($state) {
  if ($state['status'] === 'refused') {
    return [__('keys refused', 'aetherframe'), 'error'];
  }

  if ($state['status'] === 'no_api_access') {
    return [__('api access not included', 'aetherframe'), 'error'];
  }

  if ($state['status'] === 'clock') {
    return [__('server clock off', 'aetherframe'), 'error'];
  }

  if ($state['status'] === 'connected') {
    return [__('connected', 'aetherframe'), 'ok'];
  }

  if ($state['problem'] !== '') {
    return [__('not confirmed', 'aetherframe'), 'warn'];
  }

  return [__('checking', 'aetherframe'), 'neutral'];
}

/**
 * What the administrator needs to know about a state, or '' when nothing is wrong.
 *
 * @param array $state   Connection state.
 * @param bool  $managed Whether wp-config.php owns the keys.
 * @return string
 */
function connection_notice($state, $managed) {
  $stored = __('WordPress can still show unexpired embeds stored for the last confirmed account.', 'aetherframe');

  if ($state['account'] === null) {
    $stored = __('embeds the site stored stay hidden until aetherframe confirms which account these keys belong to.', 'aetherframe');
  }

  if ($state['status'] === 'refused') {
    $next = $managed
      ? __('confirm both keys are current in your account and that this server’s clock is correct, then choose check connection or update the keys in wp-config.php.', 'aetherframe')
      : __('confirm both keys are current in your account and that this server’s clock is correct, then choose check connection, or choose disconnect account and save new keys.', 'aetherframe');

    return __('aetherframe refused these keys, so the plugin stopped looking up and creating embeds.', 'aetherframe')
      . ' ' . $stored . ' ' . $next;
  }

  if ($state['status'] === 'no_api_access') {
    return __('the account’s plan does not include api access, so the plugin stopped looking up and creating embeds.', 'aetherframe')
      . ' ' . $stored . ' '
      . __('choose check connection after changing the plan.', 'aetherframe');
  }

  if ($state['status'] === 'clock') {
    $offset = human_time_diff(0, abs($state['skew']));

    // translators: %s: how far the server clock ran ahead at the last check, such as "5 mins".
    $clock = sprintf(__('the last account check was refused. this server’s clock was about %s ahead of aetherframe’s.', 'aetherframe'), $offset);

    if ($state['skew'] < 0) {
      // translators: %s: how far the server clock ran behind at the last check, such as "5 mins".
      $clock = sprintf(__('the last account check was refused. this server’s clock was about %s behind aetherframe’s.', 'aetherframe'), $offset);
    }

    return $clock . ' ' . $stored . ' '
      . __('correct the server clock, which most hosts keep in sync with NTP, then choose check connection.', 'aetherframe');
  }

  $problems = [
    'unreachable' => __('the last check could not reach aetherframe.', 'aetherframe'),
    'unavailable' => __('aetherframe could not answer the last check.', 'aetherframe'),
    'unexpected' => __('the last check got an answer this plugin does not recognize.', 'aetherframe'),
  ];

  if (!isset($problems[$state['problem']])) {
    return '';
  }

  if ($state['account'] === null) {
    return $problems[$state['problem']] . ' ' . $stored . ' '
      . __('until then pages show the configured fallback, and WP-Cron is scheduled to check again every 15 minutes.', 'aetherframe');
  }

  return $problems[$state['problem']] . ' '
    . __('WordPress can still show unexpired embeds stored for the last confirmed account, and WP-Cron is scheduled to check again every 15 minutes.', 'aetherframe');
}

/**
 * This period's embed creations as the panel shows them.
 *
 * @param mixed $creates The account's embedCreates, or null.
 * @return array Text, the share used from 0 to 100 or null without a limit, and the reset text.
 */
function creations_summary($creates) {
  if (!is_array($creates) || $creates['limit'] === 0) {
    return [__('not included in this plan', 'aetherframe'), null, ''];
  }

  if ($creates['limit'] === -1) {
    return [__('unlimited', 'aetherframe'), null, ''];
  }

  $text = sprintf(
    // translators: 1: embeds created this period, 2: the period's creation limit.
    __('%1$s of %2$s used', 'aetherframe'),
    number_format_i18n($creates['used']),
    number_format_i18n($creates['limit'])
  );

  $share = min(100, (int) round(100 * $creates['used'] / $creates['limit']));
  $reset = strtotime($creates['resetsAt']);

  if ($reset === false) {
    return [$text, $share, ''];
  }

  $when = sprintf(
    // translators: %s: the date the creation count starts over.
    __('resets %s', 'aetherframe'),
    wp_date(get_option('date_format'), $reset)
  );

  return [$text, $share, $when];
}

/**
 * The pauses in force for these keys, as the panel reports them, or '' when none is.
 *
 * @param array $keys Valid key pair.
 * @return string
 */
function pause_notice($keys) {
  $general = pause_until('aetherframe_pause', $keys['public']);
  $creation = pause_until('aetherframe_pause_create', $keys['public']);

  if ($general > 0) {
    return sprintf(
      // translators: %s: how long until the pause ends, such as "4 mins".
      __('lookups and creation are paused for %s. WordPress can still show stored embeds, and check connection resumes requests now.', 'aetherframe'),
      human_time_diff(time(), $general)
    );
  }

  if ($creation > 0) {
    return sprintf(
      // translators: %s: how long until the pause ends, such as "40 mins".
      __('creation is paused for %s. lookups can continue.', 'aetherframe'),
      human_time_diff(time(), $creation)
    );
  }

  return '';
}

/**
 * The queued sources the panel counts: how many wait and when the oldest was queued.
 *
 * @return array `count` and `oldest`, 0 when none waits.
 */
function queue_summary() {
  $queue = queued_sources();
  $times = array_column($queue, 'at');

  return [
    'count' => count($queue),
    'oldest' => $times ? min($times) : 0,
  ];
}

/**
 * A warning when queued sources wait longer than a background run takes to start, or ''.
 *
 * @param array $queue Result of queue_summary().
 * @return string
 */
function queue_notice($queue) {
  if ($queue['count'] === 0 || $queue['oldest'] > time() - 15 * MINUTE_IN_SECONDS) {
    return '';
  }

  return sprintf(
    // translators: %s: how long the oldest url has waited, such as "3 hours".
    __('the oldest url has waited %s for a lookup. check the WP-Cron schedule and any request pause shown here. check connection looks up a few waiting urls now.', 'aetherframe'),
    human_time_diff($queue['oldest'])
  );
}

/**
 * Today's new embeds as the panel shows them.
 *
 * @param int $limit The daily limit, 0 for none.
 * @return array Text, the share used from 0 to 100 or null without a limit, and a note.
 */
function daily_summary($limit) {
  $count = creations_today();

  if ($limit === 0) {
    return [
      sprintf(
        // translators: %s: embeds the site asked for today.
        _n('%s today', '%s today', $count, 'aetherframe'),
        number_format_i18n($count)
      ),
      null,
      __('no daily limit', 'aetherframe'),
    ];
  }

  $text = sprintf(
    // translators: 1: embeds the site asked for today, 2: the daily limit.
    __('%1$s of %2$s today', 'aetherframe'),
    number_format_i18n($count),
    number_format_i18n($limit)
  );

  $note = $count >= $limit
    ? __('limit reached. creation resumes tomorrow, site time.', 'aetherframe')
    : __('the count starts over at midnight, site time.', 'aetherframe');

  return [$text, min(100, (int) round(100 * $count / $limit)), $note];
}

/**
 * The stored embeds as the panel counts them.
 *
 * @param array $usage Result of stored_usage().
 * @return string
 */
function stored_summary($usage) {
  $embeds = sprintf(
    // translators: %s: how many embeds the site stores.
    _n('%s embed', '%s embeds', $usage['frames'], 'aetherframe'),
    number_format_i18n($usage['frames'])
  );

  return $embeds . ' · ' . size_format($usage['bytes']);
}

/**
 * The other urls the stored embeds card counts: those waiting for a lookup and those the account
 * does not hold, or '' when there are none.
 *
 * @param array $usage Result of stored_usage().
 * @param array $queue Result of queue_summary().
 * @return string
 */
function pending_summary($usage, $queue) {
  $lines = [];

  if ($queue['count'] > 0) {
    $lines[] = sprintf(
      // translators: %s: how many urls wait for a background lookup.
      _n('%s url waits for a background lookup.', '%s urls wait for a background lookup.', $queue['count'], 'aetherframe'),
      number_format_i18n($queue['count'])
    );
  }

  if ($usage['misses'] > 0) {
    $lines[] = sprintf(
      // translators: %s: how many lookup misses the site remembers.
      _n(
        'the site remembers %s lookup miss for up to 6 hours.',
        'the site remembers %s lookup misses for up to 6 hours.',
        $usage['misses'],
        'aetherframe'
      ),
      number_format_i18n($usage['misses'])
    );
  }

  return implode(' ', $lines);
}

/**
 * Whether the purge button has anything to forget.
 *
 * @param array $usage Result of stored_usage().
 * @param array $queue Result of queue_summary().
 * @return bool
 */
function purge_available($usage, $queue) {
  return $usage['frames'] > 0 || $usage['refusals'] > 0 || $queue['count'] > 0;
}

/**
 * What the purge confirmation says it will forget.
 *
 * @param array $usage Result of stored_usage().
 * @return string
 */
function purge_question($usage) {
  return sprintf(
    // translators: %s: how many embeds the site stores.
    _n(
      'this forgets %s stored embed, the urls waiting for a lookup and the urls the account does not hold.',
      'this forgets %s stored embeds, the urls waiting for a lookup and the urls the account does not hold.',
      $usage['frames'],
      'aetherframe'
    ),
    number_format_i18n($usage['frames'])
  );
}

/**
 * The connected account: its status, details and limits, with the check and disconnect actions.
 *
 * @param array $keys    Valid key pair.
 * @param bool  $managed Whether wp-config.php owns the keys.
 */
function connection_panel($keys, $managed) {
  $state = connection($keys);
  $account = saved_account($keys);
  $notice = connection_notice($state, $managed);
  $usage = stored_usage();
  $queue = queue_summary();
  $policy = embed_policy();
  $warnings = array_filter([pause_notice($keys), queue_notice($queue)]);

  list($label, $tone) = connection_status($state);

  // phpcs:disable Generic.WhiteSpace.ScopeIndent,SlevomatCodingStandard.ControlStructures.BlockControlStructureSpacing -- The template indents by its HTML nesting.
  ?>
  <div class="af-account">
    <p class="af-account-head">
      <span class="af-status af-status-<?php echo esc_attr($tone); ?>"><?php echo esc_html($label); ?></span>
      <span class="description">
        <?php
        if ($state['checked_at'] > 0) {
          // translators: %s: how long ago, such as "3 mins".
          echo esc_html(sprintf(__('checked %s ago', 'aetherframe'), human_time_diff($state['checked_at'])));
        } else {
          esc_html_e('not checked yet', 'aetherframe');
        }
        ?>
      </span>
    </p>

    <?php if ($notice !== '') : ?>
      <p class="af-notice af-notice-<?php echo esc_attr($tone === 'error' ? 'error' : 'warn'); ?>" role="<?php echo esc_attr($tone === 'error' ? 'alert' : 'status'); ?>"><?php echo esc_html($notice); ?></p>
    <?php endif; ?>

    <?php foreach ($warnings as $warning) : ?>
      <p class="af-notice af-notice-warn" role="status"><?php echo esc_html($warning); ?></p>
    <?php endforeach; ?>

    <?php if (!is_array($account)) : ?>
      <p class="description"><?php esc_html_e('the account details appear after aetherframe answers the first check.', 'aetherframe'); ?></p>
    <?php endif; ?>

    <dl class="af-details">
      <?php if (is_array($account)) : ?>
        <?php list($creations, $share, $reset) = creations_summary($account['embedCreates']); ?>
        <div>
          <dt><?php esc_html_e('account', 'aetherframe'); ?></dt>
          <dd><?php echo is_string($account['email'] ?? null) && $account['email'] !== '' ? esc_html($account['email']) : esc_html__('no email on file', 'aetherframe'); ?></dd>
        </div>
        <div>
          <dt><?php esc_html_e('plan', 'aetherframe'); ?></dt>
          <dd><?php echo is_string($account['plan'] ?? null) && $account['plan'] !== '' ? esc_html($account['plan']) : esc_html__('no plan with embed creation', 'aetherframe'); ?></dd>
        </div>
        <div>
          <dt><?php esc_html_e('api access', 'aetherframe'); ?></dt>
          <dd><?php echo empty($account['apiAccess']) ? esc_html__('not included', 'aetherframe') : esc_html__('included', 'aetherframe'); ?></dd>
        </div>
        <div>
          <dt><?php esc_html_e('embed creations', 'aetherframe'); ?></dt>
          <dd>
            <?php echo esc_html($creations); ?>
            <?php if ($share !== null) : ?>
              <span class="af-meter" aria-hidden="true"><span style="inline-size: <?php echo (int) $share; ?>%"></span></span>
            <?php endif; ?>

            <?php if ($reset !== '') : ?>
              <span class="description"><?php echo esc_html($reset); ?></span>
            <?php endif; ?>
          </dd>
        </div>
      <?php endif; ?>

      <?php if ($policy['published'] === 'create' || $policy['archive'] === 'create' || $policy['editor'] === 'create') : ?>
        <?php list($today, $today_share, $today_note) = daily_summary($policy['daily']); ?>
        <div>
          <dt><?php esc_html_e('new embeds today', 'aetherframe'); ?></dt>
          <dd id="af-daily">
            <?php echo esc_html($today); ?>
            <?php if ($today_share !== null) : ?>
              <span class="af-meter" aria-hidden="true"><span style="inline-size: <?php echo (int) $today_share; ?>%"></span></span>
            <?php endif; ?>
            <span class="description"><?php echo esc_html($today_note); ?></span>
          </dd>
        </div>
      <?php endif; ?>

      <div class="af-stored">
        <dt><?php esc_html_e('stored embeds', 'aetherframe'); ?></dt>
        <dd id="af-stored-summary">
          <?php echo esc_html(stored_summary($usage)); ?>
          <?php $pending = pending_summary($usage, $queue); ?>
          <?php if ($pending !== '') : ?>
            <span class="description" id="af-pending"><?php echo esc_html($pending); ?></span>
          <?php endif; ?>
          <span class="description" id="af-purge-help"><?php esc_html_e('purging clears stored embeds and pending lookups. the account stays connected. later page views can queue supported urls again.', 'aetherframe'); ?></span>
        </dd>
        <dd class="af-stored-action">
          <button class="button" type="button" id="af-purge" aria-haspopup="dialog" aria-controls="af-purge-confirm" aria-describedby="af-purge-help"<?php disabled(!purge_available($usage, $queue)); ?>><?php esc_html_e('purge stored embeds', 'aetherframe'); ?></button>
        </dd>
      </div>
    </dl>

    <dialog class="af-dialog" id="af-purge-confirm" aria-labelledby="af-purge-title">
      <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <h2 id="af-purge-title"><?php esc_html_e('purge stored embeds?', 'aetherframe'); ?></h2>
        <p><?php echo esc_html(purge_question($usage) . ' ' . __('the account stays connected. later page views can queue supported urls again.', 'aetherframe')); ?></p>
        <input type="hidden" name="action" value="aetherframe_purge" />
        <?php wp_nonce_field('aetherframe_purge'); ?>

        <div class="af-actions">
          <button class="button af-button-danger" type="submit" id="af-purge-confirmed"><?php esc_html_e('purge stored embeds', 'aetherframe'); ?></button>
          <button class="button" type="submit" formmethod="dialog" formnovalidate autofocus><?php esc_html_e('cancel', 'aetherframe'); ?></button>
        </div>
      </form>
    </dialog>

    <div class="af-actions">
      <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
        <input type="hidden" name="action" value="aetherframe_check" />
        <?php wp_nonce_field('aetherframe_check'); ?>
        <button class="button" type="submit" id="af-check-connection"><?php esc_html_e('check connection', 'aetherframe'); ?></button>
      </form>

      <?php if (!$managed) : ?>
        <form action="options.php" method="post">
          <?php settings_fields('aetherframe'); ?>
          <input type="hidden" name="aetherframe_credentials[clear]" value="1" />
          <button class="button" type="submit" id="af-disconnect" aria-describedby="af-disconnect-help"><?php esc_html_e('disconnect account', 'aetherframe'); ?></button>
        </form>
      <?php endif; ?>
    </div>

    <p class="description" id="af-disconnect-help">
      <?php
      if ($managed) {
        esc_html_e('the keys are managed in wp-config.php.', 'aetherframe');
      } else {
        esc_html_e('disconnecting removes the saved keys, and pages show no stored embed until keys are saved again. keys for the same account bring the stored embeds back at once, and keys for another account replace them. posts keep their content.', 'aetherframe');
      }
      ?>
    </p>
  </div>
  <?php
  // phpcs:enable
}

/**
 * Render the settings screen. The secret field never receives the saved secret.
 */
function settings_page() {
  if (!current_user_can('manage_options')) {
    return;
  }

  $keys = credentials();
  $managed = managed_credentials();
  $policy = embed_policy();

  // phpcs:disable Generic.WhiteSpace.ScopeIndent,SlevomatCodingStandard.ControlStructures.BlockControlStructureSpacing -- The template indents by its HTML nesting.
  ?>
  <div class="wrap aetherframe-settings">
    <header class="af-header">
      <h1>
        <a class="af-wordmark" href="<?php echo esc_url(SITE_URL); ?>"><img src="<?php echo esc_url(plugins_url('assets/wordmark.svg', PLUGIN_FILE)); ?>" width="1793" height="238" alt="aetherframe" /></a>
        <span class="screen-reader-text"><?php esc_html_e('settings', 'aetherframe'); ?></span>
      </h1>

      <a class="button af-manage" id="af-manage-account" href="<?php echo esc_url(ACCOUNT_URL); ?>" target="_blank" rel="noopener">
        <?php esc_html_e('manage account', 'aetherframe'); ?>
        <span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'aetherframe'); ?></span>
        <svg class="af-external" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false"><path d="M9.5 2.5h4v4M13.5 2.5 7.5 8.5M11.5 9.5v3a1 1 0 0 1-1 1h-7a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1h3" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" /></svg>
      </a>
    </header>

    <?php // wordpress places its notices after this rule, below the header row ?>
    <hr class="wp-header-end" />

    <section class="af-panel">
      <h2><?php esc_html_e('connection', 'aetherframe'); ?></h2>
      <p><?php esc_html_e('connect an api-enabled account to look up provider urls in your embed library. an issued aef.to permalink works without credentials.', 'aetherframe'); ?></p>

      <?php if (valid_keys($keys)) : ?>
        <?php connection_panel($keys, $managed); ?>
      <?php elseif ($managed) : ?>
        <p><?php esc_html_e('define both AETHERFRAME_PUBLIC_KEY and AETHERFRAME_SECRET_KEY in wp-config.php with a valid key pair.', 'aetherframe'); ?></p>
      <?php else : ?>
        <form action="options.php" method="post">
          <?php settings_fields('aetherframe'); ?>
          <label for="af-public"><?php esc_html_e('public key', 'aetherframe'); ?></label>
          <input class="regular-text code" id="af-public" name="aetherframe_credentials[public]" autocomplete="off" spellcheck="false" />
          <label for="af-secret"><?php esc_html_e('secret key', 'aetherframe'); ?></label>
          <input class="regular-text code" type="password" id="af-secret" name="aetherframe_credentials[secret]" autocomplete="new-password" aria-describedby="af-secret-help" />
          <p id="af-secret-help" class="description">
            <?php
            echo wp_kses(
              sprintf(
                // translators: %s: link to the keys section of the aetherframe account.
                __('paste the afsk_ secret from %s. saving checks the pair with aetherframe.', 'aetherframe'),
                '<a href="' . esc_url(ACCOUNT_URL . '#keys') . '" target="_blank" rel="noopener">'
                  . esc_html__('the keys section of your account', 'aetherframe')
                  . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'aetherframe') . '</span></a>'
              ),
              [
                'a' => [
                  'href' => true,
                  'target' => true,
                  'rel' => true,
                ],
                'span' => ['class' => true],
              ]
            );
            ?>
          </p>

          <?php
          submit_button(
            __('save connection', 'aetherframe'),
            'primary',
            'submit',
            false,
            ['id' => 'af-save-connection']
          );
          ?>
        </form>
      <?php endif; ?>
    </section>

    <section class="af-panel">
      <h2><?php esc_html_e('native embed behavior', 'aetherframe'); ?></h2>
      <p><?php esc_html_e('choose how WordPress handles standalone provider urls, embed blocks and native shortcodes. these settings apply on the next render, including to older posts.', 'aetherframe'); ?></p>

      <form action="options.php" method="post">
        <?php
        settings_fields('aetherframe_embed_behavior');

        $contexts = [
          'published' => __('published posts', 'aetherframe'),
          'archive' => __('existing posts', 'aetherframe'),
          'editor' => __('editors and previews', 'aetherframe'),
        ];
        ?>

        <?php foreach ($contexts as $context => $label) : ?>
          <label for="af-<?php echo esc_attr($context); ?>"><?php echo esc_html($label); ?></label>
          <select id="af-<?php echo esc_attr($context); ?>" name="aetherframe_embed_policy[<?php echo esc_attr($context); ?>]">
            <?php if ($context === 'archive') : ?>
              <option value="inherit" <?php selected($policy[$context], 'inherit'); ?>><?php esc_html_e('follow published posts', 'aetherframe'); ?></option>
            <?php endif; ?>
            <option value="native" <?php selected($policy[$context], 'native'); ?>><?php esc_html_e('use native WordPress', 'aetherframe'); ?></option>
            <option value="existing" <?php selected($policy[$context], 'existing'); ?>><?php esc_html_e('use existing account embeds only', 'aetherframe'); ?></option>
            <option value="create" <?php selected($policy[$context], 'create'); ?>><?php esc_html_e('use existing embeds and create missing ones', 'aetherframe'); ?></option>
          </select>

          <?php if ($context === 'archive') : ?>
            <p class="description"><?php esc_html_e('this setting applies to public views of posts that were already on this site when these controls first ran. later edits keep a post in the same group.', 'aetherframe'); ?></p>
          <?php endif; ?>
        <?php endforeach; ?>

        <p class="description"><?php esc_html_e('when WordPress renders a public post, the plugin uses a stored embed or the configured fallback. it can queue a provider url for WP-Cron to look up after the page renders, and creation mode can also create the embed there. when a reader opens an aetherframe embed, their browser connects to aef.to. an issued permalink works without account keys. only creation mode can spend embed creation quota. the editor mode also applies to provider urls submitted through the plugin’s insert controls and to the embed test.', 'aetherframe'); ?></p>

        <?php
        $creators = [
          'manage_options' => __('administrators', 'aetherframe'),
          'edit_others_posts' => __('editors and administrators', 'aetherframe'),
          'publish_posts' => __('authors, editors and administrators', 'aetherframe'),
          'edit_posts' => __('contributors, authors, editors and administrators', 'aetherframe'),
        ];
        ?>

        <label for="af-creators"><?php esc_html_e('who can create embeds in the editor', 'aetherframe'); ?></label>
        <select id="af-creators" name="aetherframe_embed_policy[creators]" aria-describedby="af-creators-help">
          <?php foreach ($creators as $capability => $label) : ?>
            <option value="<?php echo esc_attr($capability); ?>" <?php selected($policy['creators'], $capability); ?>><?php echo esc_html($label); ?></option>
          <?php endforeach; ?>
        </select>
        <p id="af-creators-help" class="description"><?php esc_html_e('applies while the editor mode creates missing embeds. everyone else who edits posts gets existing account embeds only.', 'aetherframe'); ?></p>

        <label for="af-daily-limit"><?php esc_html_e('new embeds per day', 'aetherframe'); ?></label>
        <input class="small-text" type="number" min="0" max="<?php echo (int) DAILY_CREATIONS_MAX; ?>" step="1" id="af-daily-limit" name="aetherframe_embed_policy[daily]" value="<?php echo (int) $policy['daily']; ?>" aria-describedby="af-daily-help" />
        <p id="af-daily-help" class="description"><?php esc_html_e('once the site asks for this many new embeds in a day, site time, creation stops until the next day and lookups continue. 0 sets no daily limit, and the plan’s own limit still applies.', 'aetherframe'); ?></p>
        <label for="af-fallback"><?php esc_html_e('when a supported url has no available frame', 'aetherframe'); ?></label>
        <select id="af-fallback" name="aetherframe_embed_policy[fallback]">
          <option value="native" <?php selected($policy['fallback'], 'native'); ?>><?php esc_html_e('use native WordPress', 'aetherframe'); ?></option>
          <option value="html" <?php selected($policy['fallback'], 'html'); ?>><?php esc_html_e('use fallback html', 'aetherframe'); ?></option>
        </select>
        <label for="af-fallback-html"><?php esc_html_e('fallback html', 'aetherframe'); ?></label>
        <textarea id="af-fallback-html" class="large-text code" name="aetherframe_embed_policy[html]" rows="4" aria-describedby="af-fallback-help"><?php echo esc_textarea($policy['html']); ?></textarea>
        <p id="af-fallback-help" class="description"><?php esc_html_e('use {url} for the original provider url. links, basic formatting and sandboxed iframes are supported. scripts and event handlers are removed.', 'aetherframe'); ?></p>

        <?php
        submit_button(
          __('save embed behavior', 'aetherframe'),
          'primary',
          'submit',
          false,
          ['id' => 'af-save-behavior']
        );
        ?>
      </form>
    </section>

    <section class="af-panel">
      <h2><?php esc_html_e('test an embed', 'aetherframe'); ?></h2>

      <form id="aetherframe-test">
        <label for="af-test-url"><?php esc_html_e('permalink or provider url', 'aetherframe'); ?></label>
        <input class="regular-text code" type="url" required id="af-test-url" aria-describedby="af-test-help" />
        <p id="af-test-help" class="description"><?php echo $policy['editor'] === 'create' ? esc_html__('testing a provider url can create an embed and use quota.', 'aetherframe') : esc_html__('testing a provider url checks your account for an existing embed. this test uses no creation quota.', 'aetherframe'); ?></p>
        <button class="button" type="submit"><?php esc_html_e('test embed', 'aetherframe'); ?></button>
      </form>

      <p role="status" id="af-test-status"></p>
      <div id="af-test-preview"></div>
    </section>

    <a href="<?php echo esc_url(DOCS_URL); ?>"><?php esc_html_e('WordPress plugin documentation', 'aetherframe'); ?></a>
  </div>
  <?php
  // phpcs:enable
}

add_action(
  'admin_init',
  static function () {
    wp_add_privacy_policy_content(
      'aetherframe',
      wpautop(
        esc_html__(
          'According to its embed settings, this site sends the URLs of supported embedded content to aetherframe to find an existing embed in the site’s account or to create one. To show the connected account to administrators, it also reads that account’s email address, plan and usage from aetherframe and stores them in its database. When a page shows an aetherframe embed, your browser connects to aef.to, which receives your network address and the origin of this site. The embedded provider may also receive requests and cookies from your browser when its content loads. Native embeds and configured fallback players may connect your browser directly to their providers.',
          'aetherframe'
        )
      )
    );
  }
);
