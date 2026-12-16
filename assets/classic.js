(() => {
  'use strict'

  const { document, wp, AbortController, AetherframePicker } = globalThis

  const { __ } = wp.i18n
  const insert = document.getElementById('aetherframe-insert')

  /** The shortcode that inserts a resolved frame, or a native embed of its provider url. */
  function shortcodeFor(result) {
    if (result.nativeUrl) {
      const source = result.nativeUrl
        .replaceAll('&', '&amp;')
        .replaceAll('[', '%5B')
        .replaceAll(']', '%5D')

      return wp.shortcode.string({ tag: 'embed', type: 'closed', content: source })
    }

    const attrs = { src: result.src }

    // a quote or a bracket would end the attribute or the shortcode, so they go in as entities,
    // which the title's escaping keeps
    if (result.title) {
      attrs.title = result.title
        .replaceAll('&', '&amp;')
        .replaceAll('"', '&quot;')
        .replaceAll('[', '&#91;')
        .replaceAll(']', '&#93;')
    }

    return wp.shortcode.string({ tag: 'aetherframe', type: 'single', attrs })
  }

  /**
   * The insert dialog. Editing a shortcode opens it in its replacement flow with the shortcode's
   * permalink and title; the title stays when the permalink does, since a permalink resolves
   * without one.
   */
  function pick(initial, onInsert, { initialTitle = '', replacing = false } = {}) {
    const dialog = document.createElement('dialog')
    const form = document.createElement('form')
    const title = document.createElement('h2')
    const label = document.createElement('label')
    const input = document.createElement('input')
    const help = document.createElement('p')
    const status = document.createElement('p')
    const submit = document.createElement('button')
    const cancel = document.createElement('button')
    const gap = document.createTextNode(' ')
    const request = new AbortController()

    title.id = 'af-picker-heading'

    title.textContent = replacing
      ? __('replace aetherframe', 'aetherframe')
      : __('insert aetherframe', 'aetherframe')

    dialog.setAttribute('aria-labelledby', title.id)

    label.textContent = __('permalink or provider url', 'aetherframe')
    input.className = 'widefat'
    input.type = 'url'
    input.required = true
    input.value = initial
    label.append(input)

    help.id = 'af-picker-help'
    help.textContent = __('provider urls follow the embed settings for this editor.', 'aetherframe')
    input.setAttribute('aria-describedby', help.id)
    status.setAttribute('role', 'status')

    submit.className = 'button button-primary'
    submit.type = 'submit'

    submit.textContent = replacing
      ? __('replace embed', 'aetherframe')
      : __('insert embed', 'aetherframe')

    cancel.className = 'button'
    cancel.type = 'button'
    cancel.textContent = __('cancel', 'aetherframe')

    function closed() {
      request.abort()
      dialog.remove()
    }

    async function submitted(event) {
      event.preventDefault()

      if (submit.disabled) {
        return
      }

      submit.disabled = true
      status.textContent = __('checking url…', 'aetherframe')

      try {
        const post = Number(document.getElementById('post_ID')?.value)
        const options = { post, signal: request.signal }
        const result = await AetherframePicker.resolve(input.value, options)

        if (request.signal.aborted || !dialog.open) {
          return
        }

        const kept = result.src === initial ? initialTitle : ''

        dialog.close()
        onInsert(shortcodeFor({ ...result, title: result.title || kept }))
      } catch (error) {
        status.textContent = error.message
        submit.disabled = false
      }
    }

    const once = { once: true }

    cancel.addEventListener('click', () => dialog.close())
    dialog.addEventListener('close', closed, once)
    form.addEventListener('submit', submitted)
    form.append(title, label, help, status, submit, gap, cancel)
    dialog.append(form)
    document.body.append(dialog)
    dialog.showModal()
    input.focus()
  }

  function insertFromButton() {
    // `wp.media` inserts through the editor's active visual or text tab
    globalThis.wpActiveEditor = 'content'
    pick('', (shortcode) => wp.media.editor.insert(shortcode))
  }

  if (insert) {
    insert.addEventListener('click', insertFromButton)
  }

  /** The text of a shortcode attribute, with the entities shortcodeFor() wrote turned back. */
  function decodeEntities(text) {
    const area = document.createElement('textarea')

    area.innerHTML = text

    return area.value
  }

  const views = wp.mce?.views

  if (!views) {
    return
  }

  const view = {
    getContent() {
      const named = this.shortcode.attrs.named
      const src = (named.src || '').replaceAll('&amp;', '&')
      const title = decodeEntities(named.title || '')

      if (AetherframePicker.frames().dimensions(src)) {
        return AetherframePicker.preview(src, title).outerHTML
      }

      const notice = document.createElement('p')

      notice.textContent = __('this shortcode has no valid aetherframe permalink.', 'aetherframe')

      return notice.outerHTML
    },

    bindNode(_editor, node) {
      AetherframePicker.frames().observeDocument(node.ownerDocument)
    },

    edit(text, update) {
      const current = wp.shortcode.next('aetherframe', text)
      const named = current ? current.shortcode.attrs.named : {}
      const src = (named.src || '').replaceAll('&amp;', '&')
      const initialTitle = decodeEntities(named.title || '')
      const options = { initialTitle, replacing: true }

      pick(src, update, options)
    },
  }

  views.register('aetherframe', view)
})()
