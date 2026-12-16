(() => {
  'use strict'

  const {
    wp,
    URL,
    AbortController,
    aetherframeEditor: config,
    AetherframePicker: picker,
  } = globalThis

  const { createElement: el, Fragment, useEffect, useState } = wp.element
  const { Button, Notice, SandBox } = wp.components
  const { __ } = wp.i18n
  const hosts = config?.hosts ?? { exact: [], domains: [] }

  // what a lookup answered for each url in this editor session: a frame, or a url the account
  // does not hold. a failed request is not kept, so the next time the block loses focus asks again
  const answers = new Map()

  function isProviderHost(host) {
    if (hosts.exact.includes(host)) {
      return true
    }

    return hosts.domains.some((domain) => domain === host || host.endsWith('.' + domain))
  }

  function supported(url) {
    if (!/^https?:\/\/[^\s<>"'\\]+$/i.test(url)) {
      return false
    }

    if (picker.frames().dimensions(url)) {
      return true
    }

    try {
      const parsed = new URL(url)
      const host = parsed.hostname.replace(/^www\.(?!www\.)/, '')
      const web = ['https:', 'http:'].includes(parsed.protocol)
      const bare = !parsed.username && !parsed.password && !parsed.hash

      return web && bare && isProviderHost(host)
    } catch {
      return false
    }
  }

  function shortcodeUrl(text) {
    for (const tag of ['embed', 'video', 'audio']) {
      const match = wp.shortcode.next(tag, text)

      if (match && match.content === text) {
        const { content, attrs } = match.shortcode
        const source = tag === 'embed' ? content : attrs.named.src

        return (source || '').trim().replaceAll('&amp;', '&')
      }
    }

    return ''
  }

  function observeOwnerDocument(node) {
    if (node) {
      picker.frames().observeDocument(node.ownerDocument)
    }
  }

  /** The id of the post being edited, or 0 in the site and widget editors. */
  function currentPostId() {
    const editor = wp.data.select('core/editor')

    if (!editor || typeof editor.getCurrentPostId !== 'function') {
      return 0
    }

    const id = editor.getCurrentPostId()

    return Number.isSafeInteger(id) && id > 0 ? id : 0
  }

  function Frame({ src, title }) {
    const [name, text] = picker.labels(title)

    const props = {
      'data-aef-src': src,
      'data-frame-title': name,
      'ref': observeOwnerDocument,
    }

    return el('div', props, el('a', { href: src }, text))
  }

  /** What the editor can report for a url the connected account does not hold: the lookup and the fallback setting. */
  function missText() {
    if (config?.fallback === 'html') {
      return __(
        'the connected account has no embed for this url. the configured fallback is custom html.',
        'aetherframe'
      )
    }

    return __(
      'the connected account has no embed for this url. the configured fallback is the provider’s own embed.',
      'aetherframe'
    )
  }

  function Miss({ url, answer, onAnswer, embedBlock }) {
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')

    async function create() {
      setBusy(true)
      setError('')

      try {
        const result = await picker.resolve(url, { post: currentPostId() })

        answers.set(url, result)
        onAnswer(result)

        // the embed block shows the editor's own preview of the url, which now finds the embed
        if (embedBlock && result.src) {
          wp.data.dispatch('core').invalidateResolution('getEmbedPreview', [url])
        }
      } catch (reason) {
        setError(reason.message)
      } finally {
        setBusy(false)
      }
    }

    const buttonProps = {
      variant: 'secondary',
      isBusy: busy,
      disabled: busy,
      __next40pxDefaultSize: true,
      onClick: create,
    }

    const label = busy ? __('creating embed…', 'aetherframe') : __('create embed', 'aetherframe')
    const button = answer.canCreate && el(Button, buttonProps, label)
    const failure = error && el('p', null, error)
    const notice = { status: 'info', isDismissible: false }

    return el(Notice, notice, el('p', null, missText()), failure, button)
  }

  /**
   * The aetherframe preview of a url in a paragraph or a shortcode. Nothing is asked while the
   * block has focus, so a url being typed sends no request. Once the block loses focus, the url
   * is looked up in the account, and a miss offers creation to editors who may create. Under an
   * embed block, whose url is complete once it shows, only the miss is shown: the block previews
   * the frame itself.
   */
  function LookupPreview({ url, selected, embedBlock = false }) {
    const [answer, setAnswer] = useState(() => answers.get(url))
    const [error, setError] = useState('')

    function lookUp() {
      setAnswer(answers.get(url))
      setError('')

      if (selected || answers.has(url)) {
        return undefined
      }

      const request = new AbortController()
      const options = { post: currentPostId(), signal: request.signal, lookup: true }

      const found = (result) => {
        answers.set(url, result)
        setAnswer(result)
      }

      const failed = (reason) => {
        if (!request.signal.aborted) {
          setError(reason.message)
        }
      }

      picker.resolve(url, options).then(found, failed)

      return () => request.abort()
    }

    useEffect(lookUp, [url, selected])

    if (answer?.src) {
      return embedBlock ? null : el(Frame, { src: answer.src, title: answer.title })
    }

    if (answer?.nativeUrl) {
      return el(Miss, { url, answer, onAnswer: setAnswer, embedBlock })
    }

    if (error && !selected) {
      return el(Notice, { status: 'warning', isDismissible: false }, error)
    }

    return null
  }

  /**
   * Without a key pair no lookup can run, and the preview shows the fallback html that readers
   * see, through the editor's embed preview, once the block loses focus.
   */
  function FallbackPreview({ url, selected }) {
    const selectPreview = (select) => {
      if (selected) {
        return undefined
      }

      return select('core').getEmbedPreview(url)
    }

    const preview = wp.data.useSelect(selectPreview, [url, selected])

    if (typeof preview?.html !== 'string' || preview.html === '') {
      return null
    }

    return el(SandBox, { html: preview.html, title: url, scripts: preview.scripts })
  }

  function NativePreview({ url, selected }) {
    if (picker.frames().dimensions(url)) {
      return el(Frame, { src: url, title: '' })
    }

    if (config?.lookups) {
      return el(LookupPreview, { url, selected })
    }

    return el(FallbackPreview, { url, selected })
  }

  /** The provider url a native shortcode or paragraph holds, or an empty string. */
  function sourceUrlOf(props) {
    if (props.name === 'core/shortcode') {
      return shortcodeUrl((props.attributes.text || '').trim())
    }

    if (props.name === 'core/paragraph') {
      const content = String(props.attributes.content || '')

      return content.trim().replaceAll('&amp;', '&')
    }

    return ''
  }

  /**
   * Whether an embed block hides its own provider preview for a url this plugin previews. Some
   * native variations disable it, and the aetherframe preview works in the regular embed canvas.
   */
  function hidesPreview(props) {
    if (props.name !== 'core/embed' || props.attributes.previewable !== false) {
      return false
    }

    return supported(props.attributes.url)
  }

  /** The embed block with its preview on. The display override stays out of saved attributes. */
  function previewableEmbed(BlockEdit, props) {
    const attributes = { ...props.attributes, previewable: true }

    const setAttributes = (changes) => {
      if (Object.hasOwn(changes, 'previewable')) {
        props.setAttributes({ ...changes, previewable: false })
      } else {
        props.setAttributes(changes)
      }
    }

    return el(BlockEdit, { ...props, attributes, setAttributes })
  }

  /**
   * The creation offer under an embed block. The block's own preview asks the server first, and the
   * server looks the url up for it. The offer waits until that preview settles: a preview with an
   * aetherframe frame needs no offer, and any other reads the miss the preview's lookup left, so an
   * embed block sends its requests one after the other, never two for one url at once.
   */
  function EmbedOffer({ url }) {
    const settled = wp.data.useSelect(
      (select) => select('core').hasFinishedResolution('getEmbedPreview', [url]),
      [url]
    )

    const preview = wp.data.useSelect((select) => select('core').getEmbedPreview(url), [url])

    if (!settled || preview?.aetherframe) {
      return null
    }

    return el(LookupPreview, { url, selected: false, embedBlock: true })
  }

  /** An embed block, with the creation offer for a provider url the account does not hold. */
  function embedBlockWithOffer(BlockEdit, props) {
    const block = hidesPreview(props) ? previewableEmbed(BlockEdit, props) : el(BlockEdit, props)
    const url = String(props.attributes.url || '')

    if (!config?.lookups || !supported(url) || picker.frames().dimensions(url)) {
      return block
    }

    return el(Fragment, null, block, el(EmbedOffer, { url }))
  }

  function withNativePreview(BlockEdit) {
    return (props) => {
      if (props.name === 'core/embed') {
        return embedBlockWithOffer(BlockEdit, props)
      }

      const original = el(BlockEdit, props)
      const url = sourceUrlOf(props)

      if (!url || !supported(url)) {
        return original
      }

      const preview = el(NativePreview, { url, selected: Boolean(props.isSelected) })

      return el(Fragment, null, original, preview)
    }
  }

  wp.hooks.addFilter('editor.BlockEdit', 'aetherframe/native-preview', withNativePreview)
})()
