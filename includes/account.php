<?php
/**
 * The connected account: its signed read through POST /v1/account, the connection state that stops
 * the embed pipeline when the service refuses the keys, and the frame cache those answers govern.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

/**
 * Autoloaded connection state, read on every resolve. The account details shown in settings live
 * in ACCOUNT_OPTION instead, which WordPress loads only on the settings screen.
 */
const CONNECTION_OPTION = 'aetherframe_connection';
const ACCOUNT_OPTION = 'aetherframe_account';

/**
 * Number in every stored frame's name. A purge moves it forward, so the frames stored under an
 * earlier account can no longer be read, even from a persistent object cache.
 */
const GENERATION_OPTION = 'aetherframe_cache_generation';

/**
 * The account the stored frames belong to: the one POST /v1/account named in the last answer that
 * named an account. It outlives the keys. Frames show only under keys whose own answer named this
 * account (frames_visible()); new keys for the same account keep them, and the first answer for
 * another account purges them.
 */
const OWNER_OPTION = 'aetherframe_frames_account';

/**
 * Prefix of the non-autoloaded option that stores each frame, followed by its source_id(). Options
 * live in the database, so a persistent object cache that evicts or flushes its copies loses none.
 */
const FRAME_PREFIX = 'aetherframe_stored_';

/**
 * Prefix of the non-autoloaded option that remembers a source's refused request, followed by its
 * source_id() and, for a lookup, `_lookup`. The value is the string `<expires_at> <status> <code>`,
 * which the settings screen counts in sql (stored_usage()).
 */
const MISS_PREFIX = 'aetherframe_miss_';

/**
 * The last option name the sweep examined under each prefix it walks, keyed by the prefix, so each
 * run continues where the last one stopped. A prefix is missing while its walk starts over.
 */
const SWEEP_OPTION = 'aetherframe_sweep_after';

/**
 * Rows the sweep examines under each prefix in one run.
 */
const SWEEP_BATCH = 200;

/**
 * Abandoned lock rows the sweep deletes in one run.
 */
const LOCK_BATCH = 500;

/**
 * Cron hook that deletes expired frames and refusals and abandoned locks (sweep_storage()): every
 * fifteen minutes while the plugin is active, with or without keys, and again at once after a run
 * that found a full batch.
 */
const SWEEP_HOOK = 'aetherframe_sweep';

/**
 * Cron hook that reads the account: every fifteen minutes, and at once after POST /v1/embed refuses
 * the keys or the plan.
 */
const CHECK_HOOK = 'aetherframe_check_account';
const CHECK_SCHEDULE = 'aetherframe_quarter_hour';

/**
 * A stored frame expires this long after the service last confirmed it. While the keys are refused,
 * nothing confirms it again, so it expires at the end of that time.
 */
const FRAME_TTL = 30 * DAY_IN_SECONDS;

/**
 * A confirmed frame is served this long before a reader queues its recheck. A change to the
 * account's embeds revision makes every frame confirmed before it due at once.
 */
const RECHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

/**
 * The fields of the connection state; fresh_connection() describes them.
 */
const CONNECTION_FIELDS = ['pair', 'status', 'checked_at', 'problem', 'skew', 'account', 'revision', 'stale_before'];

/**
 * The fields of a well-formed POST /v1/account answer, sorted.
 */
const ACCOUNT_FIELDS = ['account', 'apiAccess', 'email', 'embedCreates', 'embedsRevision', 'plan'];

/**
 * The hash that ties the connection state to its key pair. Keys rotate as whole pairs, so the
 * public key alone changes with every new pair.
 *
 * @param array $keys Valid key pair.
 * @return string
 */
function pair_print($keys) {
  return hash('sha256', $keys['public'] . ':' . $keys['secret']);
}

/**
 * The state of a key pair before the service has answered for it.
 *
 * - `status`: `unknown` before the first answer, `connected`, `refused` when the service refused
 *   the keys, `no_api_access` when the account's plan does not include api access, or `clock` when
 *   it refused them at a clock difference that refuses every token (clock_refuses()).
 * - `checked_at`: when the last check finished, answered or not.
 * - `problem`: why the last check got no answer (`unreachable`, `unavailable`, `unexpected`), or ''.
 * - `skew`: seconds this server's clock ran ahead of the service's at the last `clock` answer.
 * - `account`: the account id the last answer for this pair named, or null before any answer did.
 * - `revision`: the account's embeds revision from the last answer, or null.
 * - `stale_before`: frames confirmed at or before this time predate a permalink change.
 *
 * @param array $keys Valid key pair.
 * @return array
 */
function fresh_connection($keys) {
  return [
    'pair' => pair_print($keys),
    'status' => 'unknown',
    'checked_at' => 0,
    'problem' => '',
    'skew' => 0,
    'account' => null,
    'revision' => null,
    'stale_before' => 0,
  ];
}

/**
 * The saved state, or null when it is missing or does not have the shape fresh_connection() gives,
 * field by field.
 *
 * @return array|null
 */
function saved_connection() {
  $state = get_option(CONNECTION_OPTION);

  if (!is_array($state) || array_diff(CONNECTION_FIELDS, array_keys($state))) {
    return null;
  }

  $shaped = is_string($state['pair'])
    && in_array($state['status'], ['unknown', 'connected', 'refused', 'no_api_access', 'clock'], true)
    && is_int($state['checked_at'])
    && in_array($state['problem'], ['', 'unreachable', 'unavailable', 'unexpected'], true)
    && is_int($state['skew'])
    && ($state['account'] === null || (is_string($state['account']) && preg_match('/\A[0-9a-f]{64}\z/', $state['account'])))
    && ($state['revision'] === null || is_int($state['revision']))
    && is_int($state['stale_before']);

  return $shaped ? $state : null;
}

/**
 * The connection state of the key pair. A new pair, or a missing or damaged state, starts unknown,
 * with no account, and queues an account check. Until an answer names the pair's account, the
 * stored frames stay hidden and no request reaches the service; the answer keeps them for
 * OWNER_OPTION's account and purges them for another. A new pair keeps the revision it replaces, so
 * a permalink change during the swap still marks frames stale.
 *
 * A page view passes $write false: it reads the new state without writing the autoloaded option,
 * which the account check writes once the service answers.
 *
 * @param array $keys  Valid key pair.
 * @param bool  $write Whether a new state is saved.
 * @return array
 */
function connection($keys, $write = true) {
  $state = saved_connection();
  $pair = pair_print($keys);

  if ($state !== null && $state['pair'] === $pair) {
    return $state;
  }

  $fresh = fresh_connection($keys);

  if ($state !== null) {
    $fresh['revision'] = $state['revision'];
    $fresh['stale_before'] = $state['stale_before'];
  }

  queue_account_check();

  if (!$write) {
    return $fresh;
  }

  // requests that start at once all write the same fresh state
  if (get_option(CONNECTION_OPTION) === false) {
    add_option(CONNECTION_OPTION, $fresh, '', true);
  } else {
    update_option(CONNECTION_OPTION, $fresh, true);
  }

  schedule_checks();

  return $fresh;
}

/**
 * Whether the stored frames may show under this connection state: an answer for its key pair named
 * the account, and that account owns the frames. Before that answer nothing ties the frames to the
 * keys, so they stay hidden.
 *
 * @param array $state Connection state.
 * @return bool
 */
function frames_visible($state) {
  return $state['account'] !== null && get_option(OWNER_OPTION) === $state['account'];
}

/**
 * Take the stored frames for the account an answer named. Frames of another account, and frames
 * with no recorded owner, are purged.
 *
 * @param string $account Account id from a well-formed POST /v1/account answer.
 * @return bool Whether the frames were purged.
 */
function adopt_frames($account) {
  if (get_option(OWNER_OPTION) === $account) {
    return false;
  }

  purge_frames();
  update_option(OWNER_OPTION, $account, false);

  return true;
}

/**
 * Why the pipeline is stopped for this state, or null while it runs. A well-formed answer stops
 * it: a refusal of the keys, a plan without api access, or a clock the service refuses. Before any
 * answer names the pair's account it stays stopped too, so no request reaches the service under
 * keys whose account is unknown. An unanswered check leaves a running pipeline on the last answer.
 *
 * @param array $state Connection state.
 * @return \WP_Error|null
 */
function pipeline_stop($state) {
  if ($state['status'] === 'refused') {
    return failure(
      'keys_refused',
      __('aetherframe refused the saved keys. check them in Settings → aetherframe.', 'aetherframe'),
      401
    );
  }

  if ($state['status'] === 'no_api_access') {
    return failure(
      'api_access_off',
      __('the connected account’s plan does not include api access.', 'aetherframe'),
      403
    );
  }

  if ($state['status'] === 'clock') {
    return failure(
      'clock_skew',
      __('this server’s clock differs from aetherframe’s by more than two minutes. correct the server clock.', 'aetherframe'),
      401
    );
  }

  if ($state['account'] === null) {
    return failure(
      'account_pending',
      __('aetherframe has not confirmed the account of these keys yet. try again in a moment.', 'aetherframe'),
      503,
      MINUTE_IN_SECONDS
    );
  }

  return null;
}

/**
 * Whether the service confirmed a stored frame recently enough, and after the account's last
 * permalink change.
 *
 * @param array $record Stored frame record.
 * @param array $state  Connection state.
 * @return bool
 */
function is_current($record, $state) {
  $verified = (int) ($record['verified_at'] ?? 0);

  return $verified > time() - RECHECK_INTERVAL && $verified > (int) $state['stale_before'];
}

/**
 * The generation-scoped identifier of a source, shared by its stored frame, its refusal cache and
 * its lock. The generation stands for the account: another account's first answer purges, which
 * moves it forward, so the identifier holds no key and survives new keys for the same account.
 *
 * @param string $url Provider URL.
 * @return string
 */
function source_id($url) {
  return (int) get_option(GENERATION_OPTION, 0) . '_' . hash('sha256', $url);
}

/**
 * The option that stores a source's frame.
 *
 * @param string $id Source identifier from source_id().
 * @return string
 */
function frame_name($id) {
  return FRAME_PREFIX . $id;
}

/**
 * A source's stored frame whoever it belongs to, or null when it is missing, expired or invalid.
 * Pages read frames through stored_frame(), which checks the owner.
 *
 * @param string $id Source identifier from source_id().
 * @return array|null
 */
function frame_record($id) {
  $record = get_option(frame_name($id));

  if (
    !is_array($record)
      || !dimensions($record['src'] ?? '')
      || !is_string($record['provider'] ?? null)
      || !is_string($record['type'] ?? null)
      || !is_int($record['expires_at'] ?? null)
      || $record['expires_at'] <= time()
  ) {
    return null;
  }

  return [
    'src' => $record['src'],
    'provider' => $record['provider'],
    'type' => $record['type'],
    'title' => is_string($record['title'] ?? null) ? $record['title'] : '',
    'verified_at' => (int) ($record['verified_at'] ?? 0),
  ];
}

/**
 * The stored frame of a source when the frames may show under this state (frames_visible()), or
 * null.
 *
 * @param array  $state Connection state.
 * @param string $id    Source identifier from source_id().
 * @return array|null
 */
function stored_frame($state, $id) {
  return frames_visible($state) ? frame_record($id) : null;
}

/**
 * Store a frame for FRAME_TTL from now.
 *
 * @param string $id     Source identifier from source_id().
 * @param array  $record Frame record with src, provider, type, title and verified_at.
 */
function write_frame($id, $record) {
  update_option(
    frame_name($id),
    [
      'src' => $record['src'],
      'provider' => $record['provider'],
      'type' => $record['type'],
      'title' => $record['title'] ?? '',
      'verified_at' => (int) $record['verified_at'],
      'expires_at' => time() + FRAME_TTL,
    ],
    false
  );

  schedule_sweep();
}

/**
 * Store a frame the service confirmed, and tell page caches: the `aetherframe_frame_stored` action
 * receives the provider URL and the permalink, so an integration can purge the pages that showed
 * the fallback while the source waited.
 *
 * @param string $id     Source identifier from source_id().
 * @param array  $record Frame record with src, provider, type, title and verified_at.
 * @param string $url    Provider URL the frame shows.
 */
function store_frame($id, $record, $url) {
  write_frame($id, $record);

  /**
   * Fires after the service confirmed a frame for a provider URL and the site stored it.
   *
   * @param string $url Provider URL.
   * @param string $src The aef.to permalink that pages now show for it.
   */
  do_action('aetherframe_frame_stored', $url, $record['src']);
}

/**
 * Delete a source's stored frame.
 *
 * @param string $id Source identifier from source_id().
 */
function forget_frame($id) {
  delete_option(frame_name($id));
}

/**
 * Whether a row the sweep examines still serves: it belongs to the current generation, keeps its
 * shape and has not expired.
 *
 * @param string $prefix     FRAME_PREFIX or MISS_PREFIX.
 * @param string $name       Option name.
 * @param mixed  $value      Stored value.
 * @param string $generation Current generation followed by `_`.
 * @return bool
 */
function row_serves($prefix, $name, $value, $generation) {
  if (!str_starts_with(substr($name, strlen($prefix)), $generation)) {
    return false;
  }

  if ($prefix === MISS_PREFIX) {
    return refusal_entry($value) !== null;
  }

  return is_array($value) && is_int($value['expires_at'] ?? null) && $value['expires_at'] > time();
}

/**
 * Delete the stored frames and remembered refusals that expired, lost their shape or belong to an
 * earlier generation, SWEEP_BATCH rows under each prefix per run, continuing after the last name
 * the previous run examined, and the abandoned locks. A run that found a full batch schedules the
 * next one at once. A purge deletes every frame and refusal itself; the sweep removes the rows a
 * purge raced with and those that expired.
 *
 * @return int Rows deleted.
 */
function sweep_storage() {
  global $wpdb;

  $saved = get_option(SWEEP_OPTION, []);
  $cursors = [];
  $generation = (int) get_option(GENERATION_OPTION, 0) . '_';
  $deleted = 0;
  $full = false;

  foreach ([FRAME_PREFIX, MISS_PREFIX] as $prefix) {
    $after = is_array($saved) && is_string($saved[$prefix] ?? null) ? $saved[$prefix] : '';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API that lists options by prefix; the sweep walks the option_name index in cron.
    $rows = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT option_name, option_value FROM $wpdb->options WHERE option_name LIKE %s AND option_name > %s ORDER BY option_name LIMIT %d",
        $wpdb->esc_like($prefix) . '%',
        $after,
        SWEEP_BATCH
      ),
      ARRAY_A
    );

    foreach ($rows as $row) {
      if (!row_serves($prefix, $row['option_name'], maybe_unserialize($row['option_value']), $generation)) {
        delete_option($row['option_name']);
        $deleted += 1;
      }
    }

    if (count($rows) === SWEEP_BATCH) {
      $cursors[$prefix] = end($rows)['option_name'];
      $full = true;
    }
  }

  if ($cursors) {
    update_option(SWEEP_OPTION, $cursors, false);
  } else {
    delete_option(SWEEP_OPTION);
  }

  $locks = delete_abandoned_locks();

  if ($full || $locks === LOCK_BATCH) {
    wp_schedule_single_event(time(), SWEEP_HOOK, [true]);
  }

  return $deleted + $locks;
}

/**
 * Schedule the recurring sweep, unless it is scheduled already. Writing a frame or a refusal
 * schedules it, and an administrator's request restores it if the cron table lost it.
 */
function schedule_sweep() {
  if (wp_next_scheduled(SWEEP_HOOK) === false) {
    wp_schedule_event(time() + 15 * MINUTE_IN_SECONDS, CHECK_SCHEDULE, SWEEP_HOOK);
  }
}

add_action(
  SWEEP_HOOK,
  static function () {
    sweep_storage();
  }
);

/**
 * Lock rows of requests that died holding them, an hour or more old, LOCK_BATCH per call: a source
 * nobody resolves again never takes its lock name again, and a purge leaves the locks of its
 * earlier generation behind.
 *
 * @return int Rows deleted.
 */
function delete_abandoned_locks() {
  global $wpdb;

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API that lists options by prefix; the sweep and a purge ask.
  $names = $wpdb->get_col(
    $wpdb->prepare(
      "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s AND option_value < %d LIMIT %d",
      $wpdb->esc_like('aetherframe_frame_lock_') . '%' . $wpdb->esc_like('.lock'),
      time() - HOUR_IN_SECONDS,
      LOCK_BATCH
    )
  );

  foreach ($names as $name) {
    delete_option($name);
  }

  return count($names);
}

/**
 * Forget every stored frame, remembered refusal and queued source. Moving the generation forward
 * hides the frames and refusals at once, from a persistent object cache too, and their rows are
 * deleted.
 */
function purge_frames() {
  update_option(GENERATION_OPTION, max(time(), (int) get_option(GENERATION_OPTION, 0) + 1), true);
  delete_option(QUEUE_OPTION);
  delete_option(SWEEP_OPTION);
  delete_abandoned_locks();

  global $wpdb;

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API that deletes options by prefix; the new generation already hides these rows from every cache.
  $wpdb->query(
    $wpdb->prepare(
      "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
      $wpdb->esc_like(FRAME_PREFIX) . '%',
      $wpdb->esc_like(MISS_PREFIX) . '%'
    )
  );
}

/**
 * How many frames the current generation holds and the bytes their records take, how many
 * unexpired refusals its sources remember, and how many of those say the account holds no embed
 * for the source. A frame past FRAME_TTL counts until the sweep deletes it.
 *
 * @return array `frames`, `bytes`, `refusals` and `misses`.
 */
function stored_usage() {
  global $wpdb;

  $generation = (int) get_option(GENERATION_OPTION, 0);

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API that counts options by prefix; only the settings screen asks.
  $usage = $wpdb->get_row(
    $wpdb->prepare(
      "SELECT COUNT(*) AS frames, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM $wpdb->options WHERE option_name LIKE %s",
      $wpdb->esc_like(FRAME_PREFIX . $generation . '_') . '%'
    ),
    ARRAY_A
  );

  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API that counts options by prefix; only the settings screen asks.
  $refusals = $wpdb->get_row(
    $wpdb->prepare(
      "SELECT COUNT(*) AS refusals, COALESCE(SUM(option_name LIKE %s AND option_value LIKE %s), 0) AS misses FROM $wpdb->options WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, ' ', 1) AS UNSIGNED) > %d",
      '%' . $wpdb->esc_like('_lookup'),
      '%' . $wpdb->esc_like(' 404 EMBED_NOT_FOUND'),
      $wpdb->esc_like(MISS_PREFIX . $generation . '_') . '%',
      time()
    ),
    ARRAY_A
  );

  return [
    'frames' => (int) ($usage['frames'] ?? 0),
    'bytes' => (int) ($usage['bytes'] ?? 0),
    'refusals' => (int) ($refusals['refusals'] ?? 0),
    'misses' => (int) ($refusals['misses'] ?? 0),
  ];
}

/**
 * Forget the connection after the keys are removed: the state, the account details, the queue, the
 * pauses and the scheduled checks. Without keys no page shows a stored frame; the frames stay with
 * OWNER_OPTION, so keys saved again for the same account show them once their first answer names
 * it, and keys for another account purge them at that answer.
 */
function forget_connection() {
  delete_option(CONNECTION_OPTION);
  delete_option(ACCOUNT_OPTION);
  delete_option(QUEUE_OPTION);
  clear_pauses();
  wp_unschedule_hook(CHECK_HOOK);
  wp_unschedule_hook(DRAIN_HOOK);
}

/**
 * Removed or replaced keys that no longer form a pair end the connection. A new valid pair is
 * checked at once, unless the settings form checked it within the last minute while saving it, so
 * a swap between keys of the same account hides the stored frames only for that request. Keys set
 * in wp-config.php are noticed where the state is next read, which queues their check.
 *
 * @param mixed $previous Previous key pair.
 * @param mixed $saved    Saved key pair.
 */
function keys_updated($previous, $saved) {
  if (!valid_keys($saved)) {
    forget_connection();

    return;
  }

  if (valid_keys($previous) && pair_print($previous) === pair_print($saved)) {
    return;
  }

  $state = saved_connection();

  if ($state !== null && $state['pair'] === pair_print($saved) && $state['checked_at'] > time() - MINUTE_IN_SECONDS) {
    return;
  }

  check_account();
}

add_action('update_option_' . KEYS_OPTION, __NAMESPACE__ . '\\keys_updated', 10, 2);
add_action(
  'add_option_' . KEYS_OPTION,
  static function ($option, $saved) {
    keys_updated(null, $saved);
  },
  10,
  2
);
add_action('delete_option_' . KEYS_OPTION, __NAMESPACE__ . '\\forget_connection');

/**
 * Whether the counts of this period's creations have the wire shape.
 *
 * @param mixed $creates The embedCreates field.
 * @return bool
 */
function valid_creates($creates) {
  if ($creates === null) {
    return true;
  }

  if (!is_array($creates)) {
    return false;
  }

  $fields = array_keys($creates);

  sort($fields);

  return $fields === ['limit', 'resetsAt', 'used']
    && is_int($creates['used'])
    && $creates['used'] >= 0
    && is_int($creates['limit'])
    && $creates['limit'] >= -1
    && is_string($creates['resetsAt']);
}

/**
 * Whether a decoded POST /v1/account answer has exactly the documented fields and types. The route
 * bounds the email; the plan name is unbounded, so the response size limit in read_account() leaves
 * room for a long one, and the settings screen escapes both.
 *
 * @param array $data Decoded response body.
 * @return bool
 */
function valid_account($data) {
  $fields = array_keys($data);

  sort($fields);

  if ($fields !== ACCOUNT_FIELDS) {
    return false;
  }

  if (!is_string($data['account']) || !preg_match('/\A[0-9a-f]{64}\z/', $data['account'])) {
    return false;
  }

  foreach (['email', 'plan'] as $field) {
    if ($data[$field] !== null && !is_string($data[$field])) {
      return false;
    }
  }

  return is_bool($data['apiAccess'])
    && valid_creates($data['embedCreates'])
    && is_int($data['embedsRevision'])
    && $data['embedsRevision'] >= 0;
}

/**
 * A fresh token for one POST /v1/account request.
 *
 * @param array $keys Valid key pair.
 * @return string HS256 JWT.
 */
function account_token($keys) {
  $claims = [
    'iss' => 'aetherframe-sdk',
    'aud' => 'aetherframe:v1:account',
    'publicKey' => $keys['public'],
  ] + token_times() + [
    'jti' => wp_generate_uuid4(),
  ];

  return signed_token($claims, $keys);
}

/**
 * Seconds this server's clock runs ahead of the service's, from the `Date` header of its answer,
 * or 0 when the answer carries no readable date.
 *
 * @param array $result Response from wp_safe_remote_post().
 * @return int
 */
function clock_skew($result) {
  $date = wp_remote_retrieve_header($result, 'date');
  $service = is_string($date) && $date !== '' ? strtotime($date) : false;

  return $service === false ? 0 : time() - $service;
}

/**
 * Whether the service refuses every token on time alone at this skew: token_times() dates a token
 * a minute back and the service accepts an issue time at most a minute ahead of its clock, so a
 * server more than two minutes ahead fails, and so does one three minutes behind, whose tokens
 * expire on arrival.
 *
 * @param int $skew Seconds this server's clock runs ahead of the service's.
 * @return bool
 */
function clock_refuses($skew) {
  return $skew > 2 * MINUTE_IN_SECONDS || $skew <= -3 * MINUTE_IN_SECONDS;
}

/**
 * Read the account the key pair belongs to.
 *
 * Only the route's own answers count: a well-formed account, or its exact 401 refusal. A refusal
 * dated where clock_refuses() holds is the clock's, since the service then refuses every token on
 * time alone. A redirect, a proxy's page, a 404 from a service that has
 * not deployed the route, a limit or an outage leaves the connection as it was.
 *
 * @param array $keys Valid key pair.
 * @return array `answer` is `account` with `account`, `refused`, `clock` with `skew`, or `none`
 *               with `problem`.
 */
function read_account($keys) {
  $result = wp_safe_remote_post(
    'https://aetherframe.io/v1/account',
    [
      'timeout' => 5,
      'redirection' => 0,
      'limit_response_size' => 16384,
      'headers' => [
        'Accept' => 'application/json',
        'Authorization' => 'Bearer ' . account_token($keys),
      ],
    ]
  );

  if (is_wp_error($result)) {
    return [
      'answer' => 'none',
      'problem' => 'unreachable',
    ];
  }

  $status = (int) wp_remote_retrieve_response_code($result);
  $data = json_decode(wp_remote_retrieve_body($result), true);

  if ($status === 200 && is_array($data) && valid_account($data)) {
    return [
      'answer' => 'account',
      'account' => $data,
    ];
  }

  $refusal = [
    'error' => 'Unauthorized',
    'message' => 'invalid credentials',
  ];

  if ($status === 401 && $data === $refusal) {
    $skew = clock_skew($result);

    if (clock_refuses($skew)) {
      return [
        'answer' => 'clock',
        'skew' => $skew,
      ];
    }

    return ['answer' => 'refused'];
  }

  return [
    'answer' => 'none',
    'problem' => $status === 429 || $status >= 500 ? 'unavailable' : 'unexpected',
  ];
}

/**
 * The account details the last answer for this key pair saved, or null when there are none, they
 * came from another pair's answer, or they lost their shape.
 *
 * @param array $keys Valid key pair.
 * @return array|null `pair`, `email`, `plan`, `apiAccess` and `embedCreates`.
 */
function saved_account($keys) {
  $account = get_option(ACCOUNT_OPTION);

  if (
    !is_array($account)
      || ($account['pair'] ?? null) !== pair_print($keys)
      || !(is_string($account['email'] ?? null) || ($account['email'] ?? null) === null)
      || !(is_string($account['plan'] ?? null) || ($account['plan'] ?? null) === null)
      || !is_bool($account['apiAccess'] ?? null)
      || !valid_creates($account['embedCreates'] ?? null)
  ) {
    return null;
  }

  return $account;
}

/**
 * Whether this period's creation counts leave the plan a creation.
 *
 * @param array|null $creates The embedCreates field of a well-formed answer.
 * @return bool
 */
function creations_left($creates) {
  if ($creates === null) {
    return false;
  }

  return $creates['limit'] === -1 || $creates['used'] < $creates['limit'];
}

/**
 * Apply an account read to the state of the key pair it was made with. A well-formed answer ends
 * the pauses it disproves, and a running pipeline resumes the queue.
 *
 * @param array $keys  Valid key pair the read signed with.
 * @param array $reply Result of read_account().
 * @return array The new state.
 */
function record_account($keys, $reply) {
  $state = connection($keys);
  $now = time();
  $first = $state['checked_at'] === 0;

  $state['checked_at'] = $now;
  $state['problem'] = '';
  $state['skew'] = 0;

  if ($reply['answer'] === 'refused') {
    $state['status'] = 'refused';
  } elseif ($reply['answer'] === 'clock') {
    $state['status'] = 'clock';
    $state['skew'] = $reply['skew'];
  } elseif ($reply['answer'] === 'account') {
    $account = $reply['account'];
    $revision = $account['embedsRevision'];

    // another account's revisions say nothing about this one's frames, which the purge removed
    if (adopt_frames($account['account'])) {
      $state['revision'] = null;
      $state['stale_before'] = 0;
    }

    $state['account'] = $account['account'];
    $state['status'] = $account['apiAccess'] ? 'connected' : 'no_api_access';

    // the revision carries no order: any difference means a permalink changed its spelling
    if ($state['revision'] !== null && $state['revision'] !== $revision) {
      $state['stale_before'] = $now;
    }

    $state['revision'] = $revision;

    // the service answered, so a general pause has ended; a creation pause ends once the plan
    // has creations left
    clear_pauses(creations_left($account['embedCreates']));

    update_option(
      ACCOUNT_OPTION,
      [
        'pair' => pair_print($keys),
        'email' => $account['email'],
        'plan' => $account['plan'],
        'apiAccess' => $account['apiAccess'],
        'embedCreates' => $account['embedCreates'],
      ],
      false
    );
  } else {
    $state['problem'] = $reply['problem'];
  }

  update_option(CONNECTION_OPTION, $state, true);

  // this answer settles any check queued before it. keys whose account is unknown show no stored
  // frame, so a first check that got no answer is tried again a minute later, then every 15 minutes
  wp_clear_scheduled_hook(CHECK_HOOK, [true]);

  if ($first && $state['account'] === null && $reply['answer'] === 'none') {
    wp_schedule_single_event($now + MINUTE_IN_SECONDS, CHECK_HOOK, [true]);
  }

  if (pipeline_stop($state) === null && queued_sources()) {
    schedule_drain(time());
  }

  return $state;
}

/**
 * Read the account of the current keys and record the answer. The answer is dropped when the keys
 * changed during the request, so a disconnect is never followed by the old account's details.
 *
 * @return array|null The new state, or null when there are no keys or they changed.
 */
function check_account() {
  $keys = credentials();

  if (!valid_keys($keys)) {
    return null;
  }

  $pair = pair_print($keys);
  $reply = read_account($keys);

  // another request may have saved or removed the keys while this one waited for the service
  wp_cache_delete(KEYS_OPTION, 'options');

  $current = credentials();

  if (!valid_keys($current) || pair_print($current) !== $pair) {
    return null;
  }

  return record_account($keys, $reply);
}

/**
 * Check the account at the next cron run. WordPress keeps one such event at a time.
 */
function queue_account_check() {
  if (wp_next_scheduled(CHECK_HOOK, [true]) === false) {
    wp_schedule_single_event(time(), CHECK_HOOK, [true]);
  }
}

add_filter(
  'cron_schedules',
  static function ($schedules) {
    $schedules[CHECK_SCHEDULE] = [
      'interval' => 15 * MINUTE_IN_SECONDS,
      'display' => __('every 15 minutes (aetherframe account check)', 'aetherframe'),
    ];

    return $schedules;
  }
);

add_action(
  CHECK_HOOK,
  static function ($queued = false) {
    $state = saved_connection();

    // refused keys and a wrong clock are asked about hourly: only someone changing the keys or
    // the clock fixes them
    if (
      !$queued
        && $state !== null
        && in_array($state['status'], ['refused', 'clock'], true)
        && $state['checked_at'] > time() - HOUR_IN_SECONDS
    ) {
      return;
    }

    check_account();
  }
);

/**
 * Schedule the periodic account check, unless it is scheduled already.
 */
function schedule_checks() {
  if (wp_next_scheduled(CHECK_HOOK) === false) {
    wp_schedule_event(time() + 15 * MINUTE_IN_SECONDS, CHECK_SCHEDULE, CHECK_HOOK);
  }
}

// a connection schedules the check when its state is written, and storing a frame or a refusal
// schedules the sweep; an administrator's request restores both if the cron table lost them, so
// page views do no scheduling work
add_action(
  'admin_init',
  static function () {
    schedule_sweep();

    if (saved_connection() !== null) {
      schedule_checks();
    }
  }
);

/**
 * Unschedule this site's events: the account check, the queue and the sweep.
 */
function unschedule_site() {
  foreach ([CHECK_HOOK, DRAIN_HOOK, SWEEP_HOOK] as $hook) {
    wp_unschedule_hook($hook);
  }
}

/**
 * Stop the scheduled work while the plugin is inactive, on every site of a network when it was
 * active for the network. Stored frames and settings stay.
 *
 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
 */
function deactivate($network_wide = false) {
  if (!is_multisite() || !$network_wide) {
    unschedule_site();

    return;
  }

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
      unschedule_site();
      restore_current_blog();
    }

    $batch = count($sites);
    $offset += $batch;
  } while ($batch === 100);
}

add_action(
  'admin_post_aetherframe_check',
  static function () {
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('you cannot check this connection.', 'aetherframe'), 403);
    }

    check_admin_referer('aetherframe_check');

    // an administrator's check ends every pause, and also resolves a few queued sources, which
    // helps a site whose wp-cron does not run
    clear_pauses();
    check_account();
    drain_queue(5, 10);
    wp_safe_redirect(admin_url('options-general.php?page=aetherframe'));
    exit;
  }
);

// purging keeps the connection: later views can queue eligible sources again
add_action(
  'admin_post_aetherframe_purge',
  static function () {
    if (!current_user_can('manage_options')) {
      wp_die(esc_html__('you cannot purge the stored embeds.', 'aetherframe'), 403);
    }

    check_admin_referer('aetherframe_purge');
    purge_frames();

    add_settings_error(
      KEYS_OPTION,
      'purged',
      __('stored embeds purged. the account stays connected, and later page views can queue supported urls again.', 'aetherframe'),
      'success'
    );

    // the settings screen shows these notices after a redirect carrying `settings-updated`
    set_transient('settings_errors', get_settings_errors(), 30);
    wp_safe_redirect(admin_url('options-general.php?page=aetherframe&settings-updated=true'));
    exit;
  }
);

// the settings screen shows an answer at most fifteen minutes old, or a minute old while no answer
// has named the account of the keys
add_action(
  'load-settings_page_aetherframe',
  static function () {
    $keys = credentials();

    if (!valid_keys($keys)) {
      return;
    }

    $state = connection($keys);
    $age = $state['account'] === null ? MINUTE_IN_SECONDS : 15 * MINUTE_IN_SECONDS;

    if ($state['checked_at'] <= time() - $age) {
      check_account();
    }
  }
);
