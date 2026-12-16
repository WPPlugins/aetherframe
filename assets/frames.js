// every editor canvas runs the sdk in the document that owns its iframe
(() => {
  'use strict'

  const { document, CustomEvent, MutationObserver, URL } = globalThis

  if (globalThis.AetherframeFrames) {
    return
  }

  /** The address as an absolute url, or null. */
  function address(value) {
    if (typeof value !== 'string' || value === '') {
      return null
    }

    try {
      return new URL(value, document.baseURI)
    } catch {
      return null
    }
  }

  // the page passes both addresses before this script runs. a script this runtime adds to an
  // editor canvas carries them as attributes, and its own address is the last resort
  const config = globalThis.aetherframeRuntime ?? {}
  const current = document.currentScript
  const runtimeData = current ? current.dataset : {}
  const scriptUrl = address(config.script) ?? address(current?.src)

  /** The sdk entry: the entry module carries the release query, so each release loads its own. */
  function sdkAddress() {
    const given = address(config.sdk) ?? address(runtimeData.aetherframeSdk)

    if (given || !scriptUrl) {
      return given
    }

    const derived = new URL('vendor/browser.js', scriptUrl)

    derived.search = scriptUrl.search

    return derived
  }

  const sdkUrl = sdkAddress()

  const selector = '.aetherframe-native, figure[data-aef-src], div[data-aef-src]'
  const bindings = new WeakMap()
  const visibility = watchVisibility()

  let sdk

  function revealVisible(entries) {
    for (const entry of entries) {
      if (entry.isIntersecting) {
        open(entry.target, true)
      }
    }
  }

  /** An observer that opens lazy server-rendered frames near the viewport, where the browser has one. */
  function watchVisibility() {
    if (typeof globalThis.IntersectionObserver !== 'function') {
      return null
    }

    return new globalThis.IntersectionObserver(revealVisible, { rootMargin: '200px' })
  }

  function dimensions(src) {
    if (typeof src !== 'string') {
      return null
    }

    const match = /^https:\/\/aef\.to\/[a-zA-Z0-9]{6}(?:\+[a-zA-Z0-9]{4})?\?w=([1-9]\d{0,3})&h=([1-9]\d{0,3})(?:&t=(?:dark|light|ethereal|[a-zA-Z0-9]{2}))?$/.exec(src)

    if (!match || match[0] !== src) {
      return null
    }

    const width = Number(match[1])
    const height = Number(match[2])
    const longest = Math.max(width, height)

    if (longest > 8000 || longest > 20 * Math.min(width, height)) {
      return null
    }

    return { width, height }
  }

  function notify(slot, state) {
    slot.dispatchEvent(new CustomEvent('aetherframe-status', { bubbles: true, detail: state }))
  }

  function dispose(slot) {
    if (visibility) {
      visibility.unobserve(slot)
    }

    const entry = bindings.get(slot)

    if (!entry) {
      return
    }

    bindings.delete(slot)

    if (entry.instance) {
      entry.instance.destroy()
    }

    if (entry.native) {
      entry.frame.removeAttribute('src')
      entry.frame.removeAttribute('data-aef')
    } else {
      entry.frame.remove()
    }

    if (entry.link) {
      entry.link.hidden = false
    }
  }

  /** Whether a lazy server-rendered frame waits until it scrolls near the viewport. */
  function waitsForView(native, inView) {
    if (!native || !visibility || inView === true) {
      return false
    }

    return native.loading === 'lazy' && !native.hasAttribute('src')
  }

  async function open(slot, inView = false) {
    const native = slot.matches('.aetherframe-native') && slot.querySelector('iframe[data-aef-src]')
    const src = (native || slot).dataset.aefSrc
    const existing = bindings.get(slot)

    if (existing && existing.src === src) {
      if (existing.reconnect && existing.frame.contentWindow !== existing.window) {
        existing.reconnect()
      }

      return
    }

    dispose(slot)

    const size = dimensions(src)

    if (!size || !document.contains(slot)) {
      return
    }

    if (waitsForView(native, inView)) {
      visibility.observe(slot)

      return
    }

    const link = slot.querySelector('a')

    // a theme may already have mounted the server-rendered iframe with the classic sdk
    if (native && native.getAttribute('src') === src && globalThis.aetherframe) {
      if (link) {
        link.hidden = true
      }

      return
    }

    const frame = native || document.createElement('iframe')

    const entry = {
      src,
      frame,
      link,
      native,
      instance: null,
      window: null,
      reconnect: null,
    }

    bindings.set(slot, entry)

    if (native) {
      frame.dataset.aef = 'manual'
    } else {
      frame.title = slot.dataset.frameTitle || 'aetherframe'
      frame.width = String(size.width)
      frame.height = String(size.height)
      frame.style.cssText = `display:block;width:100%;height:auto;border:0;aspect-ratio:${size.width}/${size.height}`
      frame.loading = 'lazy'
    }

    function failed() {
      if (bindings.get(slot) !== entry) {
        return
      }

      entry.reconnect = null
      frame.remove()

      if (link) {
        link.hidden = false
      }

      notify(slot, 'failed')
    }

    function failOnFatal(event) {
      if (event.type === 'fatal') {
        failed()
      }
    }

    try {
      sdk ??= import(sdkUrl.href).catch((error) => {
        sdk = undefined
        throw error
      })

      const { init, mount } = await sdk

      if (bindings.get(slot) !== entry || !document.contains(slot)) {
        return
      }

      if (!native) {
        slot.append(frame)
      }

      if (link) {
        link.hidden = true
      }

      const options = {
        lazy: true,
        onReady: () => notify(slot, 'ready'),
        onError: failOnFatal,
      }

      entry.instance = mount(frame, src, options)
      entry.window = frame.contentWindow

      // moving a rendered block can replace its browsing context while the slot stays connected
      entry.reconnect = () => {
        entry.instance.destroy()

        if (!slot.contains(frame)) {
          failed()

          return
        }

        try {
          entry.instance = init(frame, options)
          entry.window = frame.contentWindow
        } catch {
          failed()
        }
      }
    } catch {
      failed()
    }
  }

  function visit(node, callback) {
    if (node.nodeType !== 1) {
      return
    }

    if (node.matches(selector)) {
      callback(node)
    }

    node.querySelectorAll(selector).forEach((slot) => callback(slot))
  }

  /** Whether the document already runs this runtime, or is loading it. */
  function hasRuntime(doc) {
    if (doc === document || doc.defaultView?.AetherframeFrames) {
      return true
    }

    return doc.querySelector('script[data-aetherframe-runtime]') !== null
  }

  function observeDocument(doc) {
    if (!scriptUrl || hasRuntime(doc)) {
      return
    }

    const script = doc.createElement('script')

    script.src = scriptUrl.href
    script.dataset.aetherframeRuntime = ''
    script.dataset.aetherframeSdk = sdkUrl.href
    doc.head.append(script)
  }

  function disposeDetached(slot) {
    if (!document.contains(slot)) {
      dispose(slot)
    }
  }

  function track(records) {
    for (const record of records) {
      if (record.type === 'attributes') {
        if (record.target.matches(selector)) {
          open(record.target)
        } else {
          dispose(record.target)
        }
      }

      record.removedNodes.forEach((node) => visit(node, disposeDetached))
      record.addedNodes.forEach((node) => visit(node, open))
    }
  }

  globalThis.AetherframeFrames = { dimensions, observeDocument }

  // without an sdk address every slot keeps its link
  if (!sdkUrl) {
    return
  }

  // editor preview sandboxes redraw with `document.open()`, which keeps this window, and with it the
  // runtime, but replaces the root element. observing the document itself keeps redrawn slots in view
  const watched = {
    childList: true,
    subtree: true,
    attributes: true,
    attributeFilter: ['data-aef-src'],
  }

  const observer = new MutationObserver(track)

  observer.observe(document, watched)
  document.querySelectorAll(selector).forEach(open)
})()
