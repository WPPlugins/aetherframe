(() => {
  'use strict'

  const { wp, AbortController, AetherframePicker: picker } = globalThis
  const { registerBlockType, createBlock } = wp.blocks
  const { createElement: el, useEffect, useRef, useState } = wp.element
  const { Button, TextControl, Notice } = wp.components
  const { __ } = wp.i18n
  const type = 'aetherframe/embed'
  const dimensions = (src) => picker.frames().dimensions(src)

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

  function Edit({ attributes, setAttributes, clientId }) {
    const [editing, setEditing] = useState(false)
    const [input, setInput] = useState(attributes.sourceUrl || attributes.src)
    const [error, setError] = useState('')
    const [busy, setBusy] = useState(false)
    const request = useRef(null)
    const blockProps = wp.blockEditor.useBlockProps()

    function cancelRequest() {
      if (request.current) {
        request.current.abort()
      }
    }

    useEffect(() => cancelRequest, [])

    async function submit(event) {
      event.preventDefault()
      cancelRequest()

      const current = new AbortController()

      request.current = current
      setBusy(true)
      setError('')

      try {
        const options = { post: currentPostId(), signal: current.signal }
        const result = await picker.resolve(input, options)

        if (current.signal.aborted) {
          return
        }

        if (result.nativeUrl) {
          const nativeBlock = createBlock('core/embed', { url: result.nativeUrl })

          wp.data.dispatch('core/block-editor').replaceBlocks(clientId, nativeBlock)

          return
        }

        const { src, title } = result
        const entered = input.trim()
        const sourceUrl = entered === src ? '' : entered

        setAttributes({ src, sourceUrl, title })
        setEditing(false)
      } catch (reason) {
        if (!current.signal.aborted) {
          setError(reason.message)
        }
      } finally {
        if (!current.signal.aborted) {
          setBusy(false)
        }
      }
    }

    function cancelEdit() {
      cancelRequest()
      setBusy(false)
      setEditing(false)
    }

    function replaceEmbed() {
      setInput(attributes.sourceUrl || attributes.src)
      setError('')
      setEditing(true)
    }

    function removeBlock() {
      wp.data.dispatch('core/block-editor').removeBlock(clientId)
    }

    if (editing || !dimensions(attributes.src)) {
      const inputProps = {
        label: __('permalink or provider url', 'aetherframe'),
        type: 'url',
        required: true,
        help: __('provider urls follow the embed settings for this editor.', 'aetherframe'),
        value: input,
        disabled: busy,
        // the sizes the editor's components default to from wordpress 7.1, opted into on 6.9
        __next40pxDefaultSize: true,
        __nextHasNoMarginBottom: true,
        onChange: setInput,
      }

      const submitProps = {
        type: 'submit',
        variant: 'primary',
        disabled: busy,
        __next40pxDefaultSize: true,
      }

      const idleLabel = editing ? __('replace embed', 'aetherframe') : __('insert embed', 'aetherframe')
      const submitLabel = busy ? __('loading…', 'aetherframe') : idleLabel
      const notice = error && el(Notice, { status: 'error', isDismissible: false }, error)
      const cancelProps = { __next40pxDefaultSize: true, onClick: cancelEdit }
      const cancel = editing && el(Button, cancelProps, __('cancel', 'aetherframe'))
      const field = el(TextControl, inputProps)
      const submitButton = el(Button, submitProps, submitLabel)
      const form = el('form', { onSubmit: submit }, field, notice, submitButton, cancel)

      return el('div', blockProps, form)
    }

    const [frameTitle, linkText] = picker.labels(attributes.title)

    const previewProps = {
      'key': attributes.src,
      'data-aef-src': attributes.src,
      'data-frame-title': frameTitle,
      'ref': observeOwnerDocument,
    }

    const replaceProps = {
      variant: 'secondary',
      __next40pxDefaultSize: true,
      onClick: replaceEmbed,
    }

    const removeProps = {
      isDestructive: true,
      __next40pxDefaultSize: true,
      onClick: removeBlock,
    }

    const link = el('a', { href: attributes.src }, linkText)
    const frame = el('div', previewProps, link)
    const replace = el(Button, replaceProps, __('replace embed', 'aetherframe'))
    const remove = el(Button, removeProps, __('remove embed', 'aetherframe'))

    return el('div', blockProps, frame, replace, remove)
  }

  function isPermalinkParagraph(node) {
    return node.nodeName === 'P' && Boolean(dimensions(node.textContent.trim()))
  }

  function paragraphToFrame(node) {
    return createBlock(type, { src: node.textContent.trim() })
  }

  function embedToFrame({ url }) {
    if (dimensions(url)) {
      return createBlock(type, { src: url })
    }

    return createBlock(type, { sourceUrl: url })
  }

  function save({ attributes }) {
    if (!dimensions(attributes.src)) {
      return null
    }

    return el('a', { href: attributes.src }, attributes.src)
  }

  const shortcodeSource = { type: 'string', shortcode: ({ named }) => named.src || '' }
  const shortcodeTitle = { type: 'string', shortcode: ({ named }) => named.title || '' }

  const transforms = {
    from: [
      {
        type: 'raw',
        isMatch: isPermalinkParagraph,
        transform: paragraphToFrame,
      },

      { type: 'block', blocks: ['core/embed'], transform: embedToFrame },

      {
        type: 'shortcode',
        tag: 'aetherframe',
        attributes: { src: shortcodeSource, title: shortcodeTitle },
      },
    ],
  }

  registerBlockType(type, { transforms, edit: Edit, save })
})()
