(() => {
  'use strict'

  const { wp, document, URL } = globalThis
  const { __, _n, sprintf } = wp.i18n

  /** The frames runtime, or one that knows no permalink when its script did not load. */
  function frames() {
    return globalThis.AetherframeFrames ?? { dimensions: () => null, observeDocument: () => {} }
  }

  function retryHint(seconds) {
    // translators: %d: seconds until the service accepts another request.
    const template = _n(
      'retry in %d second.',
      'retry in %d seconds.',
      seconds,
      'aetherframe'
    )

    return sprintf(template, seconds)
  }

  /** Whether a parsed url is a plain http(s) provider url, which an aef.to permalink is not. */
  function isProviderUrl(parsed) {
    if (!['https:', 'http:'].includes(parsed.protocol)) {
      return false
    }

    if (parsed.username || parsed.password || parsed.hash) {
      return false
    }

    return parsed.hostname !== 'aef.to'
  }

  /**
   * The url the server receives: the browser's form, which settles the scheme's case, the default
   * port and the encoding of the path and query. The browser turns a host written outside ascii
   * into its ascii form, so such a host goes as written, the form the plugin sends for the url
   * whichever way it arrives; aetherframe reads both forms as one host.
   */
  function sentUrl(input, parsed) {
    const authority = /^[a-z][a-z0-9+.-]*:\/\/([^/?#]*)/i.exec(input)?.[1] ?? ''
    const host = authority.slice(authority.lastIndexOf('@') + 1).replace(/:\d*$/, '')

    if (!/[^\p{ASCII}]/u.test(host)) {
      return parsed.href
    }

    const port = parsed.port ? ':' + parsed.port : ''

    return parsed.protocol + '//' + host + port + parsed.pathname + parsed.search
  }

  /** The request body: the post goes along only as a positive integer, as the route takes it. */
  function requestData(url, post, lookup) {
    const data = { url }
    const id = Number(post)

    if (Number.isSafeInteger(id) && id > 0) {
      data.post = id
    }

    if (lookup) {
      data.lookup = true
    }

    return data
  }

  /** The error a failed request reports, with its code and how long to wait. */
  function requestError(error) {
    const wait = Number(error.data?.retryAfter)
    const message = error.message || __('the request failed.', 'aetherframe')
    const hint = wait > 0 ? retryHint(wait) : ''
    const details = [message, error.code, hint].filter(Boolean).join(' ')

    return new Error(details, { cause: error })
  }

  /**
   * Resolve what an editor entered. A permalink needs no request. A provider url goes to the
   * server, which checks the editor's capability: `lookup` only finds an embed the account holds,
   * and otherwise the editor mode may create it. `test` runs the administrator's test instead.
   */
  async function resolve(input, options = {}) {
    const { post = 0, signal, test = false, lookup = false } = options
    const url = input.trim()

    if (frames().dimensions(url)) {
      return { src: url, created: false, title: '' }
    }

    let parsed

    try {
      parsed = new URL(url)
    } catch {
      throw new Error(__('enter a complete url.', 'aetherframe'))
    }

    if (!isProviderUrl(parsed)) {
      const message = __(
        'check the url, including the width and height on aef.to permalinks.',
        'aetherframe'
      )

      throw new Error(message)
    }

    const sent = sentUrl(url, parsed)

    let result

    try {
      const path = test ? '/aetherframe/v1/test' : '/aetherframe/v1/resolve'
      const data = test ? { url: sent } : requestData(sent, post, lookup)

      result = await wp.apiFetch({ path, method: 'POST', signal, data })
    } catch (error) {
      throw requestError(error)
    }

    if (!test && result?.nativeUrl === sent) {
      return { nativeUrl: sent, canCreate: result.canCreate === true }
    }

    if (!frames().dimensions(result?.src)) {
      throw new Error(__('WordPress returned an invalid frame.', 'aetherframe'))
    }

    const title = typeof result.title === 'string' ? result.title : ''

    return { ...result, title }
  }

  /** The accessible name of a frame and the text of its link, from its title when it has one. */
  function labels(title) {
    if (typeof title !== 'string' || title.trim() === '') {
      return [__('embedded content', 'aetherframe'), __('open embed', 'aetherframe')]
    }

    // translators: %s: the embedded content's title, as its provider names it.
    return [title.trim(), sprintf(__('open %s', 'aetherframe'), title.trim())]
  }

  function preview(src, title = '') {
    const slot = document.createElement('div')
    const link = document.createElement('a')
    const [name, text] = labels(title)

    slot.dataset.aefSrc = src
    slot.dataset.frameTitle = name
    link.href = src
    link.textContent = text
    slot.append(link)

    return slot
  }

  globalThis.AetherframePicker = { resolve, preview, labels, frames }
})()
