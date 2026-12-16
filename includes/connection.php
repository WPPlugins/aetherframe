<?php
/**
 * Signed account lookups and embed creation through POST /v1/embed, the stored frames they confirm,
 * the background queue that resolves sources for page views, and the REST routes that run them.
 *
 * @package Aetherframe
 */

namespace Aetherframe\WordPress;

defined('ABSPATH') || exit;

const KEYS_OPTION = 'aetherframe_credentials';

/**
 * Service refusals that pause creation only. Lookups use no creation quota.
 */
const CREATION_REFUSALS = [
  'MONTHLY_EMBED_CREATE_LIMIT_EXCEEDED',
  'CREATION_RATE_LIMIT_EXCEEDED',
  'EMBED_CREATION_DISABLED',
  'EMBED_CREATE_ENTITLEMENT_MISSING',
];

/**
 * Service refusals about one provider. The refusal cache of each source covers them.
 */
const SOURCE_REFUSALS = [
  'PROVIDER_UPSTREAM_THROTTLED',
  'PROVIDER_UNAVAILABLE',
  'PROVIDER_NOT_CONFIGURED',
];

/**
 * Sources that page views found without a current stored frame, keyed by url, with the scope whose
 * mode resolves them and when they were queued. The option is not autoloaded.
 */
const QUEUE_OPTION = 'aetherframe_queue';
const QUEUE_LIMIT = 200;

/**
 * Cron hook that resolves queued sources. One run handles at most DRAIN_BATCH sources and starts no
 * new one after DRAIN_SECONDS.
 */
const DRAIN_HOOK = 'aetherframe_drain_queue';
const DRAIN_BATCH = 25;
const DRAIN_SECONDS = 20;

/**
 * How long the site remembers that the account holds no embed for a url before asking again.
 */
const MISS_TTL = 6 * HOUR_IN_SECONDS;

/**
 * The longest pause that a refusal, a rate limit or an outage sets for every request. A creation
 * limit pauses creation only, for at most an hour.
 */
const PAUSE_LIMIT = 15 * MINUTE_IN_SECONDS;

/**
 * The day and the number of embeds the site asked aetherframe to create on it. Not autoloaded.
 */
const CREATIONS_OPTION = 'aetherframe_creations';

/**
 * Keep the saved key pair out of the options that WordPress autoloads on every request, on every
 * site of a network.
 *
 * @param bool|null $autoload Default autoload value.
 * @param string    $option   Option name.
 * @return bool|null
 */
function keys_autoload($autoload, $option) {
  if ($option === KEYS_OPTION) {
    return false;
  }

  return $autoload;
}

add_filter('wp_default_autoload_value', __NAMESPACE__ . '\\keys_autoload', 10, 2);

/**
 * Whether wp-config.php constants own the key pair.
 *
 * @return bool
 */
function managed_credentials() {
  return defined('AETHERFRAME_PUBLIC_KEY') || defined('AETHERFRAME_SECRET_KEY');
}

/**
 * The key pair from wp-config.php constants when either is defined, otherwise from the saved option.
 *
 * @return array Key pair as stored; callers check it with valid_keys().
 */
function credentials() {
  if (managed_credentials()) {
    return [
      'public' => defined('AETHERFRAME_PUBLIC_KEY') ? AETHERFRAME_PUBLIC_KEY : '',
      'secret' => defined('AETHERFRAME_SECRET_KEY') ? AETHERFRAME_SECRET_KEY : '',
    ];
  }

  $saved = get_option(KEYS_OPTION, []);

  return is_array($saved) ? $saved : [];
}

/**
 * Whether the pair has the issued shape: 64 lowercase hex characters and an afsk_ secret.
 *
 * @param mixed $keys Candidate key pair.
 * @return bool
 */
function valid_keys($keys) {
  return is_array($keys)
    && is_string($keys['public'] ?? null)
    && is_string($keys['secret'] ?? null)
    && preg_match('/\A[0-9a-f]{64}\z/', $keys['public'])
    && preg_match('/\Aafsk_[0-9a-f]{64}\z/', $keys['secret']);
}

/**
 * A provider URL written with characters outside ASCII, with every such byte after its host
 * percent-encoded, as a browser sends the path and query. The host stays as written: the service
 * maps it under the URL Standard, so every site sends the same bytes whatever PHP extensions it
 * has. An ASCII URL comes back as given, and so does one that is not UTF-8, which valid_source()
 * refuses.
 *
 * @param mixed $url Candidate provider URL.
 * @return mixed
 */
function source_url($url) {
  if (!is_string($url) || !preg_match('/[^\x00-\x7f]/', $url) || !preg_match('//u', $url)) {
    return $url;
  }

  if (!preg_match('~\A([a-z][a-z0-9+.\-]*://[^/?#]*)([/?#].*)?\z~is', $url, $parts)) {
    return $url;
  }

  $rest = preg_replace_callback(
    '/[\x80-\xff]/',
    static function ($byte) {
      return '%' . strtoupper(bin2hex($byte[0]));
    },
    $parts[2] ?? ''
  );

  return $parts[1] . $rest;
}

/**
 * Whether the URL is a credential-free, fragment-free HTTP(S) source the service accepts. Only the
 * host may hold characters outside ASCII (source_url() encodes the rest), and PHP's URL filter,
 * which knows ASCII alone, reads each of them as a letter; the service judges them under the URL
 * Standard.
 *
 * @param mixed $url Candidate provider URL.
 * @return bool
 */
function valid_source($url) {
  if (
    !is_string($url)
      || strlen($url) > 2048
      || !preg_match('//u', $url)
      || preg_match('~[\x00-\x20\x7f<>"\x27\x60\x5c]~', $url)
  ) {
    return false;
  }

  $parts = wp_parse_url($url);

  if (
    !is_array($parts)
      || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
      || empty($parts['host'])
      || isset($parts['user'])
      || isset($parts['pass'])
      || isset($parts['fragment'])
  ) {
    return false;
  }

  $host = $parts['host'];
  $start = strlen($parts['scheme'] . '://');
  $end = $start + strlen($host);

  // without credentials the host follows the scheme, and nothing after it holds bytes outside ascii
  if (substr($url, $start, strlen($host)) !== $host || preg_match('/[^\x00-\x7f]/', substr($url, $end))) {
    return false;
  }

  $probe = substr_replace($url, preg_replace('/[^\x00-\x7f]/u', 'a', $host), $start, strlen($host));

  return (bool) filter_var($probe, FILTER_VALIDATE_URL);
}

/**
 * Unpadded base64url, as RFC 7515 encodes JWT segments.
 *
 * @param string $bytes Raw bytes.
 * @return string
 */
function base64url($bytes) {
  // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7515 encodes the JWT header, claims and signature in base64url.
  return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/**
 * Sign the claims as an HS256 JWT with the secret key.
 *
 * @param array $claims Token claims.
 * @param array $keys   Valid key pair.
 * @return string
 */
function signed_token($claims, $keys) {
  $input = base64url('{"alg":"HS256","typ":"JWT"}') . '.' . base64url(wp_json_encode($claims));

  return $input . '.' . base64url(hash_hmac('sha256', $input, substr($keys['secret'], 5), true));
}

/**
 * The issue and expiry times of a token, four minutes apart. The token is dated a minute back, so
 * the service, which accepts an issue time at most a minute ahead of its own clock, accepts it from
 * a server whose clock runs up to two minutes fast, and until three minutes after a slow one sent
 * it. The service allows five minutes at most.
 *
 * @return array `iat` and `exp`.
 */
function token_times() {
  $now = time();

  return [
    'iat' => $now - MINUTE_IN_SECONDS,
    'exp' => $now + 3 * MINUTE_IN_SECONDS,
  ];
}

/**
 * Each empty-body POST carries a fresh token bound to exactly one source URL.
 *
 * @param array  $keys          Valid key pair.
 * @param string $url           Provider URL.
 * @param bool   $existing_only Whether the request may only look up an embed the account already owns.
 * @return string HS256 JWT.
 */
function request_token($keys, $url, $existing_only = false) {
  $claims = [
    'iss' => 'aetherframe-sdk',
    'aud' => 'aetherframe:v1:embed',
    'publicKey' => $keys['public'],
    'url' => $url,
  ] + token_times() + [
    'jti' => wp_generate_uuid4(),
  ];

  if ($existing_only) {
    $claims['existingOnly'] = true;
  }

  return signed_token($claims, $keys);
}

/**
 * Match optional metadata to the v1 wire format before accepting the saved permalink.
 *
 * @param array $data Decoded response body.
 * @return bool
 */
function valid_metadata($data) {
  $fields = ['provider', 'title', 'width', 'height', 'embedType', 'aetherframeUrl', 'aetherframeHtml'];
  $provider = $data['provider'] ?? null;

  if (
    array_diff(array_keys($data), $fields)
      || !is_array($provider)
      || array_diff(array_keys($provider), ['name', 'url'])
      || !is_string($provider['name'] ?? null)
      || !preg_match('/\A.{1,100}\z/us', $provider['name'])
  ) {
    return false;
  }

  if (
    array_key_exists('title', $data)
      && (!is_string($data['title']) || !preg_match('/\A.{0,512}\z/us', $data['title']))
  ) {
    return false;
  }

  if (array_key_exists('url', $provider)) {
    $url = $provider['url'];

    if (!valid_source($url) || !preg_match('~\Ahttps://[^/?#@]+\z~', $url)) {
      return false;
    }
  }

  return in_array($data['embedType'] ?? '', ['video', 'photo', 'rich', 'link'], true);
}

/**
 * Accept the issued permalink only when the dimensions, response metadata and markup agree.
 *
 * @param array $data Decoded response body.
 * @return string|null The permalink, or null for a response outside the contract.
 */
function response_permalink($data) {
  $url = $data['aetherframeUrl'] ?? null;
  $size = dimensions($url);

  if (
    !$size
      || strpos($url, '&t=') !== false
      || !valid_metadata($data)
      || $size !== [$data['width'] ?? null, $data['height'] ?? null]
      || !is_string($data['aetherframeHtml'] ?? null)
  ) {
    return null;
  }

  $html = $data['aetherframeHtml'];
  $w = $size[0];
  $h = $size[1];

  $rule = '~\A<iframe data-aef-src="' . preg_quote($url, '~')
    . '" width="' . $w . '" height="' . $h
    . '" title="aetherframe embed" style="width:100%;aspect-ratio:' . $w . ' / ' . $h
    . ';border:none;height:auto;display:block(?:;max-width:([1-9][0-9]{0,3})px;margin:0 auto)?" loading="lazy"></iframe>\z~';

  return preg_match($rule, $html, $m) && (!isset($m[1]) || (int) $m[1] <= 8000) ? $url : null;
}

/**
 * A REST-ready error carrying its HTTP status and the retry delay in seconds.
 *
 * @param string $code    Error code.
 * @param string $message Translated message.
 * @param int    $status  HTTP status.
 * @param int    $retry   Seconds before a retry can succeed, or 0.
 * @return \WP_Error
 */
function failure($code, $message, $status, $retry = 0) {
  return new \WP_Error(
    $code,
    $message,
    [
      'status' => $status,
      'retryAfter' => $retry,
    ]
  );
}

/**
 * The status of a refusal, as failure() records it.
 *
 * @param \WP_Error $refusal Refusal.
 * @return int
 */
function refusal_status($refusal) {
  $data = $refusal->get_error_data();

  return is_array($data) ? (int) ($data['status'] ?? 0) : 0;
}

/**
 * Seconds to wait that the refusal's response asked for: its `Retry-After` header, the rate limit
 * reset in `X-RateLimit-Reset` and the `resetTime` of its body, whichever is latest.
 *
 * @param array|\WP_Error $result Response from the HTTP API.
 * @param mixed           $data   Decoded response body.
 * @return int
 */
function requested_wait($result, $data) {
  $now = time();
  $header = wp_remote_retrieve_header($result, 'retry-after');
  $retry = 0;

  // Retry-After carries seconds or an HTTP date
  if (is_numeric($header)) {
    $retry = max(0, (int) $header);
  } elseif (is_string($header) && $header !== '' && strtotime($header) !== false) {
    $retry = max(0, strtotime($header) - $now);
  }

  $reset = wp_remote_retrieve_header($result, 'x-ratelimit-reset');

  if (is_numeric($reset)) {
    $retry = max($retry, (int) $reset - $now);
  }

  if (is_array($data) && is_string($data['resetTime'] ?? null)) {
    $retry = max($retry, (int) strtotime($data['resetTime']) - $now);
  }

  return min(31 * DAY_IN_SECONDS, $retry);
}

/**
 * Ask the service for one source. The record keeps the provider identity and title for the
 * frame's accessible name beside the validated permalink.
 *
 * @param array  $keys          Valid key pair.
 * @param string $url           Provider URL.
 * @param bool   $existing_only Whether the request may only look up an embed the account already owns.
 * @return array|\WP_Error Frame record with src, provider, type and title, or the refusal.
 */
function fetch_frame($keys, $url, $existing_only) {
  $result = wp_safe_remote_post(
    'https://aetherframe.io/v1/embed',
    [
      'timeout' => 8,
      'redirection' => 0,
      // the largest response body the platform sends
      'limit_response_size' => 65536,
      'headers' => [
        'Accept' => 'application/json',
        'Authorization' => 'Bearer ' . request_token($keys, $url, $existing_only),
      ],
    ]
  );

  // the transport's own message can name hosts, proxies and certificates, so editors get this one
  if (is_wp_error($result)) {
    return failure(
      'connection_failed',
      __('WordPress could not reach aetherframe. check outbound https and try again.', 'aetherframe'),
      502
    );
  }

  $status = (int) wp_remote_retrieve_response_code($result);
  $data = json_decode(wp_remote_retrieve_body($result), true);

  if ($status >= 200 && $status < 300) {
    // a body that is no json object comes from whatever stands between the site and the service,
    // and pauses every request; a json frame outside the contract concerns its source alone
    if (!is_array($data)) {
      return failure('invalid_response', __('the service returned an unreadable answer.', 'aetherframe'), 502);
    }

    $src = response_permalink($data);

    if (!$src) {
      return failure('invalid_frame', __('the service returned an invalid frame.', 'aetherframe'), 502);
    }

    return [
      'src' => $src,
      'provider' => $data['provider']['name'],
      'type' => $data['embedType'],
      'title' => $data['title'] ?? '',
    ];
  }

  $messages = [
    400 => __('this url could not be embedded. check the provider link.', 'aetherframe'),
    401 => __('check the saved live key pair and the WordPress server clock.', 'aetherframe'),
    402 => __('check billing for the connected account.', 'aetherframe'),
    403 => __('the connected account needs api access to look up or create embeds.', 'aetherframe'),
    404 => __('no matching embed was found in the connected account.', 'aetherframe'),
    429 => __('the account or network reached a usage limit.', 'aetherframe'),
    503 => __('the service is temporarily unavailable.', 'aetherframe'),
  ];

  $code = is_array($data) ? ($data['code'] ?? '') : '';
  $code = is_string($code) && preg_match('/\A[A-Z][A-Z0-9_]{1,79}\z/', $code) ? $code : 'service_refusal';

  return failure(
    $code,
    $messages[$status] ?? __('the service could not complete this request.', 'aetherframe'),
    isset($messages[$status]) ? $status : 502,
    requested_wait($result, $data)
  );
}

/**
 * Take a lock, waiting while another request holds it. The requests of one editor arrive together:
 * opening a post previews each of its embeds, and an embed block asks core's oEmbed proxy and the
 * plugin's preview for the same source at once. The later request waits for the earlier one, and
 * gives up after $wait seconds. A holder that died releases the lock after $hold seconds.
 *
 * @param string    $name Lock name, as WP_Upgrader::create_lock() takes it.
 * @param int       $hold Seconds after which a held lock counts as abandoned.
 * @param int|float $wait Seconds to wait for the holder; 0 tries once.
 * @return bool Whether this request holds the lock.
 */
function take_lock($name, $hold, $wait) {
  require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

  $until = microtime(true) + $wait;

  while (!\WP_Upgrader::create_lock($name, $hold)) {
    if (microtime(true) >= $until) {
      return false;
    }

    usleep(100000);
  }

  return true;
}

/**
 * Count one request in a window that lasts a minute from its first request, per user and for the
 * site. The window is an option, which a persistent object cache cannot evict early, read fresh
 * because the caller holds the budget lock.
 *
 * @param string $name     Window option name.
 * @param int    $per_user Requests one user may make in the window.
 * @param int    $per_site Requests the site may make in the window.
 * @param string $code     Error code of a refusal.
 * @param string $message  Translated message of a refusal.
 * @return true|\WP_Error
 */
function count_in_window($name, $per_user, $per_site, $code, $message) {
  $now = time();
  $window = fresh_option($name);

  if (
    !is_array($window)
      || !is_int($window['until'] ?? null)
      || !is_int($window['total'] ?? null)
      || !is_array($window['users'] ?? null)
      || $window['until'] <= $now
  ) {
    $window = [
      'until' => $now + MINUTE_IN_SECONDS,
      'total' => 0,
      'users' => [],
    ];
  }

  $id = get_current_user_id();
  $count = (int) ($window['users'][$id] ?? 0);
  $remaining = $window['until'] - $now;

  if ($window['total'] >= $per_site || $count >= $per_user) {
    return failure($code, $message, 429, $remaining);
  }

  $window['total'] += 1;
  $window['users'][$id] = $count + 1;
  update_option($name, $window, false);

  return true;
}

/**
 * Embeds the site asked aetherframe to create today, in the site's time zone. The holder of the
 * budget lock reads the count fresh, so another request's creation is included.
 *
 * @param bool $fresh Whether to read the database past this request's copy.
 * @return int
 */
function creations_today($fresh = false) {
  $saved = $fresh ? fresh_option(CREATIONS_OPTION) : get_option(CREATIONS_OPTION);

  if (!is_array($saved) || ($saved['day'] ?? '') !== wp_date('Y-m-d') || !is_int($saved['count'] ?? null)) {
    return 0;
  }

  return $saved['count'];
}

/**
 * Seconds until the site's day ends and its creation count starts over.
 *
 * @return int
 */
function seconds_until_tomorrow() {
  $tomorrow = new \DateTimeImmutable('tomorrow', wp_timezone());

  return max(1, $tomorrow->getTimestamp() - time());
}

/**
 * Whether the site created as many embeds today as its daily limit allows.
 *
 * @return bool
 */
function daily_limit_reached() {
  $limit = embed_policy()['daily'];

  return $limit > 0 && creations_today() >= $limit;
}

/**
 * Whether the last answer for the current key pair leaves its plan a creation. Nothing asks for a
 * creation before an answer names the pair's account and its counts, or after its details lost
 * their shape.
 *
 * @return bool
 */
function plan_allows_creation() {
  $keys = credentials();
  $account = valid_keys($keys) ? saved_account($keys) : null;

  return $account !== null && creations_left($account['embedCreates']);
}

/**
 * Why a request in this context may not ask the service to create an embed, or null when it may.
 * Readers never create during a page view; the background queue creates for them in creation
 * mode. An editor creates with the capability the settings choose. Nothing, the dashboard test
 * included, asks for a creation the account's plan or the site's daily limit has no room for.
 *
 * @param string $context Request context, as resolve_source() takes it.
 * @return \WP_Error|null
 */
function creation_refusal($context) {
  if (in_array($context, ['preview', 'insert'], true) && !current_user_can(embed_policy()['creators'])) {
    return failure('creation_role', __('your role cannot create embeds on this site.', 'aetherframe'), 403);
  }

  if (!plan_allows_creation()) {
    return failure(
      'plan_creations',
      __('the account has no embed creations left in its plan’s period, or aetherframe has not answered for these keys yet.', 'aetherframe'),
      403
    );
  }

  if (daily_limit_reached()) {
    return failure(
      'daily_limit',
      __('this site reached its daily limit for new embeds.', 'aetherframe'),
      429,
      seconds_until_tomorrow()
    );
  }

  return null;
}

/**
 * Whether a request in this context may ask the service to create an embed (creation_refusal()).
 *
 * @param string $context Request context, as resolve_source() takes it.
 * @return bool
 */
function may_create($context) {
  return creation_refusal($context) === null;
}

/**
 * Reserve one request to the service. An editor's requests count per user and per site each
 * minute, lookups and creations apart, and every creation counts toward the site's daily limit,
 * which binds every context. A creation the service refuses gives its count back
 * (refund_creation()).
 *
 * @param string $context  Request context, as resolve_source() takes it.
 * @param bool   $creation Whether the request may create an embed.
 * @return true|\WP_Error
 */
function reserve_request($context, $creation) {
  $editor = in_array($context, ['preview', 'insert'], true);

  if (!$editor && !$creation) {
    return true;
  }

  // the budget lock covers a few option reads and writes, so a short wait always outlasts it
  if (!take_lock('aetherframe_create', 5, 3)) {
    return failure('creation_busy', __('please try again in a moment.', 'aetherframe'), 429, 2);
  }

  try {
    if ($editor && $creation) {
      $window = count_in_window(
        'aetherframe_budget',
        10,
        40,
        'creation_limit',
        __('please wait before creating another embed.', 'aetherframe')
      );
    } elseif ($editor) {
      // opening a post previews each of its embeds, so lookups get a wider window
      $window = count_in_window(
        'aetherframe_budget_lookup',
        60,
        240,
        'lookup_limit',
        __('please wait before looking up another embed.', 'aetherframe')
      );
    } else {
      $window = true;
    }

    if (is_wp_error($window) || !$creation) {
      return $window;
    }

    $count = creations_today(true);
    $limit = embed_policy()['daily'];

    if ($limit > 0 && $count >= $limit) {
      return failure(
        'daily_limit',
        __('this site reached its daily limit for new embeds.', 'aetherframe'),
        429,
        seconds_until_tomorrow()
      );
    }

    update_option(
      CREATIONS_OPTION,
      [
        'day' => wp_date('Y-m-d'),
        'count' => $count + 1,
      ],
      false
    );

    return true;
  } finally {
    \WP_Upgrader::release_lock('aetherframe_create');
  }
}

/**
 * Give back the daily count of a creation the service refused with a 4xx answer, which created
 * nothing. After a transport failure or a server error the embed may exist, so the count stays.
 * When the budget lock stays busy the count stays too, which errs toward the limit.
 *
 * @param \WP_Error $refusal Refusal of the creation request.
 */
function refund_creation($refusal) {
  $status = refusal_status($refusal);

  if ($status < 400 || $status >= 500 || $refusal->get_error_code() === 'connection_failed') {
    return;
  }

  if (!take_lock('aetherframe_create', 5, 3)) {
    return;
  }

  try {
    $count = creations_today(true);

    if ($count > 0) {
      update_option(
        CREATIONS_OPTION,
        [
          'day' => wp_date('Y-m-d'),
          'count' => $count - 1,
        ],
        false
      );
    }
  } finally {
    \WP_Upgrader::release_lock('aetherframe_create');
  }
}

/**
 * Pause later requests after a refusal that applies beyond one source: a transport failure, a rate
 * limit, a server error or an answer that is no json object. The pause lasts as long as the
 * response asked, at least a minute after a failure and five seconds after a rate limit, and at most
 * PAUSE_LIMIT. Creation refusals pause creation only, whatever their status, for at most an hour,
 * so a plan upgrade takes effect without waiting for the month to end; a plan without creation
 * pauses it for that hour, and the account check that finds creations ends it early. Provider
 * refusals and a json frame outside the contract stay with their source.
 *
 * @param \WP_Error $refusal Refusal from fetch_frame().
 * @param string    $account Public key of the account.
 */
function record_pause($refusal, $account) {
  $code = $refusal->get_error_code();
  $status = refusal_status($refusal);
  $creation = in_array($code, CREATION_REFUSALS, true);

  if (!$creation && !pauses_requests($code, $status)) {
    return;
  }

  $floor = $status === 429 ? 5 : MINUTE_IN_SECONDS;

  if ($code === 'EMBED_CREATE_ENTITLEMENT_MISSING') {
    $floor = HOUR_IN_SECONDS;
  }

  $name = $creation ? 'aetherframe_pause_create' : 'aetherframe_pause';
  $asked = (int) ($refusal->get_error_data()['retryAfter'] ?? 0);
  $delay = max($floor, $asked);
  $delay = min($creation ? HOUR_IN_SECONDS : PAUSE_LIMIT, $delay);

  // an option, which a persistent object cache cannot evict before the wait the service asked for
  update_option(
    $name,
    [
      'account' => $account,
      'until' => time() + $delay,
    ],
    false
  );
}

/**
 * Whether a refusal outside the creation limits pauses every request: a transport failure, a rate
 * limit, or a server error that no provider and no single frame explains.
 *
 * @param string $code   Refusal code.
 * @param int    $status Refusal status.
 * @return bool
 */
function pauses_requests($code, $status) {
  if (in_array($code, SOURCE_REFUSALS, true) || $code === 'invalid_frame') {
    return false;
  }

  return $code === 'connection_failed' || $status === 429 || $status >= 500;
}

/**
 * End every service pause: a new key pair, an answer from the service, or an administrator's check.
 *
 * @param bool $creation Whether the creation pause ends too.
 */
function clear_pauses($creation = true) {
  delete_option('aetherframe_pause');

  if ($creation) {
    delete_option('aetherframe_pause_create');
  }
}

/**
 * The end of a pause that applies to this account, or 0.
 *
 * @param string $name    Pause option name.
 * @param string $account Public key of the account.
 * @return int
 */
function pause_until($name, $account) {
  $pause = get_option($name);

  if (!is_array($pause) || ($pause['account'] ?? '') !== $account || !is_int($pause['until'] ?? null)) {
    return 0;
  }

  return $pause['until'] > time() ? $pause['until'] : 0;
}

/**
 * Seconds left in a service pause that applies to this account and operation.
 *
 * @param string $account       Public key of the account.
 * @param bool   $existing_only Whether the request only looks up an existing embed.
 * @return int
 */
function pause_remaining($account, $existing_only) {
  $until = pause_until('aetherframe_pause', $account);

  if (!$existing_only) {
    $until = max($until, pause_until('aetherframe_pause_create', $account));
  }

  return max(0, $until - time());
}

/**
 * The option that remembers a source's refusal: lookups and creations remember their answers
 * apart.
 *
 * @param string $id     Source identifier from source_id().
 * @param bool   $lookup Whether the answer was to a lookup.
 * @return string
 */
function miss_name($id, $lookup) {
  return MISS_PREFIX . $id . ($lookup ? '_lookup' : '');
}

/**
 * Remember a source's refusal for miss_ttl() (refusal_entry() reads it back).
 *
 * @param string    $miss    Option name from miss_name().
 * @param \WP_Error $refusal Refusal from fetch_frame().
 */
function remember_refusal($miss, $refusal) {
  update_option($miss, sprintf('%d %d %s', time() + miss_ttl($refusal), refusal_status($refusal), $refusal->get_error_code()), false);
  schedule_sweep();
}

/**
 * Forget the refusals a source remembers.
 *
 * @param string $id Source identifier from source_id().
 */
function forget_refusals($id) {
  delete_option(miss_name($id, false));
  delete_option(miss_name($id, true));
}

/**
 * A remembered refusal while it lasts: its status and code, or null once it expired or lost its
 * shape.
 *
 * @param mixed $value Stored `<expires_at> <status> <code>`.
 * @return array|null `status` and `code`.
 */
function refusal_entry($value) {
  $parts = is_string($value) ? explode(' ', $value, 3) : [];

  if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || $parts[2] === '') {
    return null;
  }

  if ((int) $parts[0] <= time()) {
    return null;
  }

  return [
    'status' => (int) $parts[1],
    'code' => $parts[2],
  ];
}

/**
 * How long a source remembers a refusal: hours for an embed the account does not hold, the wait a
 * limit or an outage asked for, a minute for a refused key pair, whose account check decides what
 * happens next, and an hour for a frame outside the contract and any other refusal.
 *
 * @param \WP_Error $refusal Refusal from fetch_frame().
 * @return int
 */
function miss_ttl($refusal) {
  $status = refusal_status($refusal);

  if ($refusal->get_error_code() === 'EMBED_NOT_FOUND') {
    return MISS_TTL;
  }

  if ($refusal->get_error_code() === 'invalid_frame') {
    return HOUR_IN_SECONDS;
  }

  if ($status === 429 || $status >= 500) {
    return min(PAUSE_LIMIT, max(MINUTE_IN_SECONDS, (int) ($refusal->get_error_data()['retryAfter'] ?? 0)));
  }

  if (in_array($status, [401, 402, 403], true)) {
    return MINUTE_IN_SECONDS;
  }

  return HOUR_IN_SECONDS;
}

/**
 * The refusal a source remembers, with its original status.
 *
 * @param string $miss Option name from miss_name().
 * @return \WP_Error|null
 */
function cached_refusal($miss) {
  $cached = refusal_entry(get_option($miss));

  if ($cached === null) {
    return null;
  }

  if ($cached['code'] === 'EMBED_NOT_FOUND') {
    return failure(
      'EMBED_NOT_FOUND',
      __('no matching embed was found in the connected account.', 'aetherframe'),
      404
    );
  }

  $status = $cached['status'];

  return failure(
    'recent_refusal',
    __('this embed is temporarily unavailable.', 'aetherframe'),
    $status >= 400 && $status < 600 ? $status : 503
  );
}

/**
 * Keep serving a stored frame while the service cannot answer its recheck: a pause, a busy lock,
 * a transport failure or a 429 or 5xx answer. Any other refusal stands, and a lookup miss has
 * already removed the stored frame.
 *
 * @param array|null $stored  Stored frame record, or null.
 * @param \WP_Error  $failure Refusal of the recheck.
 * @return array|\WP_Error
 */
function stored_or_failure($stored, $failure) {
  $status = refusal_status($failure);

  if ($stored !== null && ($status === 429 || $status >= 500)) {
    return $stored + ['created' => false];
  }

  return $failure;
}

/**
 * The queued sources, without entries that lost their shape.
 *
 * @return array Url => scope and queued time.
 */
function queued_sources() {
  $saved = get_option(QUEUE_OPTION, []);
  $queue = [];

  if (!is_array($saved)) {
    return $queue;
  }

  foreach ($saved as $url => $item) {
    if (
      valid_source($url)
        && is_array($item)
        && in_array($item['scope'] ?? '', SCOPES, true)
        && is_int($item['at'] ?? null)
    ) {
      $queue[$url] = [
        'scope' => $item['scope'],
        'at' => $item['at'],
      ];
    }
  }

  return $queue;
}

/**
 * A non-autoloaded option read from the database, so another request's writes are included.
 *
 * @param string $name Option name.
 * @return mixed The option, or false when it is missing.
 */
function fresh_option($name) {
  wp_cache_delete($name, 'options');

  // an earlier read in this request may have recorded the option as missing
  $missing = wp_cache_get('notoptions', 'options');

  if (is_array($missing) && isset($missing[$name])) {
    unset($missing[$name]);
    wp_cache_set('notoptions', $missing, 'options');
  }

  return get_option($name);
}

/**
 * The queued sources read from the database, so another request's writes are included.
 *
 * @return array
 */
function fresh_queue() {
  fresh_option(QUEUE_OPTION);

  return queued_sources();
}

/**
 * Sources this request queues. A call without arguments takes them.
 *
 * @param string|null $url   Provider URL to queue.
 * @param string      $scope Scope whose mode resolves it.
 * @return array Url => scope, when taking.
 */
function pending_sources($url = null, $scope = '') {
  static $pending = [];

  if ($url === null) {
    $taken = $pending;
    $pending = [];

    return $taken;
  }

  // an editor's preview only looks the source up, so a page view's scope replaces it
  if (!isset($pending[$url]) || $pending[$url] === 'editor') {
    $pending[$url] = $scope;
  }

  return [];
}

/**
 * Queue a source for the background run. Its write happens once, when the request ends. A full
 * queue takes no new source: a later view queues it once the background run made room.
 *
 * @param string $url   Provider URL.
 * @param string $scope Scope whose mode resolves it.
 * @return int When the source was first queued, or 0 when the full queue left it out.
 */
function queue_source($url, $scope) {
  $queue = queued_sources();

  if (isset($queue[$url]) && ($queue[$url]['scope'] !== 'editor' || $scope === 'editor')) {
    return $queue[$url]['at'];
  }

  if (!isset($queue[$url]) && count($queue) >= QUEUE_LIMIT) {
    return 0;
  }

  pending_sources($url, $scope);
  add_action('shutdown', __NAMESPACE__ . '\\write_queue');

  return $queue[$url]['at'] ?? time();
}

/**
 * Add this request's sources to the queue, up to QUEUE_LIMIT, and schedule the background run.
 * Requests that write at once can overwrite each other's additions; a later view queues them again.
 */
function write_queue() {
  $pending = pending_sources();

  if (!$pending) {
    return;
  }

  $queue = fresh_queue();
  $changed = false;

  foreach ($pending as $url => $scope) {
    $known = isset($queue[$url]);

    if ($known && ($queue[$url]['scope'] !== 'editor' || $scope === 'editor')) {
      continue;
    }

    if (!$known && count($queue) >= QUEUE_LIMIT) {
      continue;
    }

    $queue[$url] = [
      'scope' => $scope,
      'at' => $queue[$url]['at'] ?? time(),
    ];

    $changed = true;
  }

  if ($changed) {
    update_option(QUEUE_OPTION, $queue, false);
  }

  schedule_drain(time());
}

/**
 * Schedule the background run, unless one is already scheduled.
 *
 * @param int $when Timestamp of the run.
 */
function schedule_drain($when) {
  if (wp_next_scheduled(DRAIN_HOOK) === false) {
    wp_schedule_single_event($when, DRAIN_HOOK);
  }
}

/**
 * Resolve queued sources, oldest first, under the mode their scope has when the run starts. A run
 * stops early while the service pauses requests or refuses the keys, and the queue keeps its
 * sources: a pause schedules the next run for its end, and the account check that ends a refusal
 * schedules it too. While another run holds the lock, this one schedules a run a minute later, so
 * the queue never waits for the next view of a page or the periodic account check.
 *
 * @param int $batch   Most sources this run resolves.
 * @param int $seconds Seconds after which the run starts no new source.
 * @return int Sources this run resolved.
 */
function drain_queue($batch = DRAIN_BATCH, $seconds = DRAIN_SECONDS) {
  require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

  if (!\WP_Upgrader::create_lock('aetherframe_drain', 5 * MINUTE_IN_SECONDS)) {
    schedule_drain(time() + MINUTE_IN_SECONDS);

    return 0;
  }

  $started = microtime(true);
  $done = 0;
  $more = true;

  try {
    while ($done < $batch && microtime(true) - $started < $seconds) {
      $queue = fresh_queue();
      $keys = credentials();

      if (!$queue) {
        $more = false;

        break;
      }

      if (!valid_keys($keys)) {
        delete_option(QUEUE_OPTION);
        $more = false;

        break;
      }

      if (pipeline_stop(connection($keys)) !== null) {
        $more = false;

        break;
      }

      $paused = pause_remaining($keys['public'], true);

      if ($paused > 0) {
        schedule_drain(time() + $paused);
        $more = false;

        break;
      }

      $url = array_key_first($queue);
      $scope = $queue[$url]['scope'];

      unset($queue[$url]);
      update_option(QUEUE_OPTION, $queue, false);

      $mode = scope_mode($scope);

      if ($mode !== 'native') {
        resolve_source($url, $mode, 'sync', $scope);
      }

      $done += 1;
    }
  } finally {
    \WP_Upgrader::release_lock('aetherframe_drain');
  }

  if ($more && fresh_queue()) {
    schedule_drain(time());
  }

  return $done;
}

add_action(
  DRAIN_HOOK,
  static function () {
    drain_queue();
  }
);

/**
 * Ask the service for one source, one request per source at a time, and store what it confirms. A
 * refusal is remembered for miss_ttl(), and a lookup miss removes the stored frame. The dashboard
 * test and an explicit insert ask again past a remembered refusal; previews and background runs
 * reuse it.
 *
 * @param array  $keys    Valid key pair.
 * @param string $url     Provider URL.
 * @param bool   $lookup  Whether the request may only look up an embed the account already owns.
 * @param string $context Request context, as resolve_source() takes it.
 * @return array|\WP_Error Frame record with src, provider, type, title and created, or the refusal.
 */
function request_frame($keys, $url, $lookup, $context) {
  $account = $keys['public'];
  $id = source_id($url);
  $paused = pause_remaining($account, $lookup);

  if ($paused > 0) {
    return failure(
      'retry_later',
      __('the service asked this site to wait before trying again.', 'aetherframe'),
      429,
      $paused
    );
  }

  $miss = miss_name($id, $lookup);

  if (!in_array($context, ['test', 'insert'], true)) {
    $refusal = cached_refusal($miss);

    if ($refusal !== null) {
      return $refusal;
    }
  }

  $lock = 'aetherframe_frame_lock_' . $id;

  // an editor or the dashboard test waits out the request in flight, which takes at most the
  // 8-second request timeout, and then reads its answer. the background run moves on at once
  $wait = $context === 'sync' ? 0 : 10;

  if (!take_lock($lock, 30, $wait)) {
    return failure(
      'creation_busy',
      __('another request for this embed is in progress. try again in a moment.', 'aetherframe'),
      429,
      2
    );
  }

  try {
    // the dashboard test always asks the service
    if ($context !== 'test') {
      // another worker can finish between the first read and this lock. dropping this request's
      // cached copy and core's cached misses lets `get_option()` see the newly stored frame
      wp_cache_delete('notoptions', 'options');
      wp_cache_delete(frame_name($id), 'options');

      $state = connection($keys);
      $current = stored_frame($state, $id);

      if ($current !== null && is_current($current, $state)) {
        return $current + ['created' => false];
      }
    }

    if (!in_array($context, ['test', 'insert'], true)) {
      $refusal = cached_refusal($miss);

      if ($refusal !== null) {
        return $refusal;
      }
    }

    $budget = reserve_request($context, !$lookup);

    if (is_wp_error($budget)) {
      return $budget;
    }

    $record = fetch_frame($keys, $url, $lookup);

    if (is_wp_error($record)) {
      record_pause($record, $account);

      if (!$lookup) {
        refund_creation($record);
      }

      $status = refusal_status($record);

      // the account check decides whether these refusals stop every request
      if (in_array($status, [401, 402, 403], true)) {
        queue_account_check();
      }

      if ($lookup && $status === 404 && $record->get_error_code() === 'EMBED_NOT_FOUND') {
        forget_frame($id);
      }

      remember_refusal($miss, $record);

      return $record;
    }

    $record['verified_at'] = time();

    // the service answered: a pause it set has ended, and a creation proves its quota too
    clear_pauses(!$lookup);
    store_frame($id, $record, $url);
    forget_refusals($id);

    return $record + ['created' => !$lookup];
  } finally {
    \WP_Upgrader::release_lock($lock);
  }
}

/**
 * The refusal a source remembers that the background run would meet too, or null. In creation
 * mode a lookup miss leads on to creation, so only the creation's own refusal counts, and every
 * other lookup refusal still does.
 *
 * @param string $id    Source identifier from source_id().
 * @param string $scope Scope whose mode resolves the source.
 * @return \WP_Error|null
 */
function remembered_refusal($id, $scope) {
  $lookup = cached_refusal(miss_name($id, true));

  $create = scope_mode($scope) === 'create'
    && may_create('sync')
    && pause_until('aetherframe_pause_create', credentials()['public']) === 0;

  if (!$create || ($lookup !== null && $lookup->get_error_code() !== 'EMBED_NOT_FOUND')) {
    return $lookup;
  }

  return cached_refusal(miss_name($id, false));
}

/**
 * A page view's answer for a source the site holds no current frame for. The view never waits on
 * the service: it shows a stored frame past its recheck interval, or the fallback, while the
 * source waits in the queue. A refusal the source remembers keeps it out of the queue.
 *
 * @param string     $url    Provider URL.
 * @param string     $id     Source identifier from source_id().
 * @param array|null $stored Stored frame record, or null.
 * @param string     $scope  Scope whose mode resolves the source.
 * @return array|\WP_Error
 */
function render_source($url, $id, $stored, $scope) {
  if ($stored === null) {
    $refusal = remembered_refusal($id, $scope);

    if ($refusal !== null) {
      return $refusal;
    }
  }

  $queued = queue_source($url, $scope);

  if ($stored !== null) {
    return $stored + ['created' => false];
  }

  return pending($queued);
}

/**
 * A page view's answer for a source that waits for the background: its lookup, or the account
 * check that comes first. While `queued` is under ten minutes old the page stays out of page caches
 * (keep_out_of_page_cache()).
 *
 * @param int $queued When the wait began, or 0 when page caches may keep the page.
 * @return \WP_Error
 */
function pending($queued) {
  return new \WP_Error(
    'pending',
    __('aetherframe looks up this embed in the background.', 'aetherframe'),
    [
      'status' => 202,
      'retryAfter' => 0,
      'queued' => $queued,
    ]
  );
}

/**
 * When a page view's wait for the first account check of its keys began: the time of the queued
 * check, which keeps its time while wp-cron does not run, so the ten minutes of
 * keep_out_of_page_cache() bound the wait. Once a check has finished, or with no check queued,
 * page caches may keep the page.
 *
 * @param array $state Connection state.
 * @return int
 */
function account_wait($state) {
  $queued = wp_next_scheduled(CHECK_HOOK, [true]);

  return $state['checked_at'] === 0 && $queued !== false ? (int) $queued : 0;
}

/**
 * Resolve a source under the administrator's policy for this context.
 *
 * A page view never asks the service: it reads the stored frame, and the background queue resolves
 * a source with no current frame. Requests that ask the service look the source up first, and in
 * creation mode create it when the account does not hold it. While the service refuses the keys or
 * the plan, no request is made and stored frames show until they expire.
 *
 * Until an answer names the account of the keys, stored frames stay hidden and nothing is queued
 * or asked: a page view shows the fallback and stays out of page caches until the first check has
 * finished, for ten minutes at most (account_wait()), and a request that would ask the service
 * checks the account first, at most once a minute.
 *
 * @param mixed  $url     Permalink or provider URL.
 * @param string $mode    Embed mode: native, existing or create.
 * @param string $context `render` for a page view, `preview` for an editor's preview of one source,
 *                        `insert` for an editor's insert control, `test` for the dashboard test,
 *                        which asks the service for a fresh answer, or `sync` for the background
 *                        queue and direct calls.
 * @param string $scope   Scope of a page view: published, archive or editor.
 * @return array|\WP_Error Frame record with src, provider, type, title and created, or the refusal.
 */
function resolve_source($url, $mode, $context = 'sync', $scope = 'published') {
  if (dimensions($url)) {
    return [
      'src' => $url,
      'provider' => 'aetherframe',
      'type' => 'rich',
      'title' => '',
      'created' => false,
    ];
  }

  $url = source_url($url);

  if (!valid_source($url) || strtolower((string) wp_parse_url($url, PHP_URL_HOST)) === 'aef.to') {
    return failure(
      'invalid_url',
      __('paste a complete aef.to permalink or a public provider url.', 'aetherframe'),
      400
    );
  }

  $keys = credentials();

  if (!valid_keys($keys)) {
    return failure(
      'missing_credentials',
      __('save a live key pair in Settings → aetherframe, or use an existing aef.to permalink.', 'aetherframe'),
      409
    );
  }

  // a page view never writes the connection state; the account check it queues does
  $state = connection($keys, $context !== 'render');

  if ($context !== 'render' && $state['account'] === null && $state['checked_at'] <= time() - MINUTE_IN_SECONDS) {
    $state = check_account() ?? $state;
  }

  $id = source_id($url);
  $stored = null;

  if ($context !== 'test') {
    $stored = stored_frame($state, $id);
  }

  $stop = pipeline_stop($state);

  if ($stop !== null && $stored !== null) {
    return $stored + ['created' => false];
  }

  if ($stop !== null && $context === 'render' && $stop->get_error_code() === 'account_pending') {
    return pending(account_wait($state));
  }

  if ($stop !== null) {
    return $stop;
  }

  if ($stored !== null && is_current($stored, $state)) {
    return $stored + ['created' => false];
  }

  if ($context === 'render') {
    return render_source($url, $id, $stored, $scope);
  }

  $found = request_frame($keys, $url, true, $context);

  if (!is_wp_error($found)) {
    return $found;
  }

  if ($mode !== 'create' || $found->get_error_code() !== 'EMBED_NOT_FOUND') {
    return stored_or_failure($stored, $found);
  }

  // the dashboard test reads the account before it decides, so a plan upgrade shows at once, and
  // reports why it creates nothing
  if ($context === 'test' && (!plan_allows_creation() || pause_remaining($keys['public'], false) > 0)) {
    check_account();
  }

  $refusal = creation_refusal($context);

  if ($refusal !== null) {
    return $context === 'test' ? $refusal : stored_or_failure($stored, $found);
  }

  return request_frame($keys, $url, false, $context);
}

/**
 * Whether the current user may have embeds created from the editor right now.
 *
 * @return bool
 */
function editor_can_create() {
  return embed_policy()['editor'] === 'create' && may_create('insert');
}

/**
 * REST callback shared by the dashboard test and the editors' preview and insert controls. A
 * preview only looks the source up; an insert follows the editor mode.
 *
 * @param \WP_REST_Request $request Request with url and, from a post editor, the post ID.
 * @return \WP_REST_Response|\WP_Error
 */
function resolve_embed($request) {
  $test = $request->get_route() === '/aetherframe/v1/test';
  $preview = !$test && (bool) $request['lookup'];
  $mode = embed_policy()['editor'];

  if ($test) {
    $context = 'test';
  } elseif ($preview) {
    $context = 'preview';
    $mode = $mode === 'native' ? 'native' : 'existing';
  } else {
    $context = 'insert';
  }

  $frame = resolve_source($request['url'], $mode, $context, 'editor');

  if (is_wp_error($frame)) {
    if (!$test && $frame->get_error_code() === 'EMBED_NOT_FOUND' && native_provider_url($request['url'])) {
      // the original url goes into a standard wordpress block or shortcode, whose renderer
      // applies the current fallback and can find a later account attachment
      return rest_ensure_response(
        [
          'nativeUrl' => $request['url'],
          'canCreate' => editor_can_create(),
        ]
      );
    }

    return $frame;
  }

  return rest_ensure_response(
    [
      'src' => $frame['src'],
      'created' => $frame['created'],
      'title' => $frame['title'] ?? '',
    ]
  );
}

/**
 * Register the administrator test route and the editors' route. From a post editor the editors'
 * route checks the post; the site and widget editors send no post and need the theme capability.
 */
function register_routes() {
  $args = [
    'methods' => \WP_REST_Server::CREATABLE,
    'callback' => __NAMESPACE__ . '\\resolve_embed',
    'args' => [
      'url' => [
        'type' => 'string',
        'required' => true,
      ],
    ],
    'permission_callback' => static function () {
      return current_user_can('manage_options');
    },
  ];

  register_rest_route('aetherframe/v1', '/test', $args);

  $args['args']['post'] = [
    'type' => 'integer',
    'minimum' => 1,
  ];

  $args['args']['lookup'] = [
    'type' => 'boolean',
    'default' => false,
  ];

  $args['permission_callback'] = static function ($request) {
    if ($request['post'] === null) {
      return current_user_can('edit_theme_options');
    }

    return current_user_can('edit_post', $request['post']);
  };

  register_rest_route('aetherframe/v1', '/resolve', $args);
}

add_action('rest_api_init', __NAMESPACE__ . '\\register_routes');
