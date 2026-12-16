(() => {
  'use strict'

  const {
    document,
    wp,
    performance,
    AbortController,
    AetherframePicker,
  } = globalThis

  // purging asks first: the card's button only opens the confirmation, whose own form purges
  const purge = document.getElementById('af-purge')
  const confirmPurge = document.getElementById('af-purge-confirm')

  if (purge && confirmPurge) {
    purge.addEventListener('click', () => confirmPurge.showModal())
  }

  const form = document.getElementById('aetherframe-test')

  if (!form) {
    return
  }

  const { __, sprintf } = wp.i18n
  const output = document.getElementById('af-test-status')
  const preview = document.getElementById('af-test-preview')

  let generation = 0
  let request

  /** What the lookup found, which the status line reports before the frame answers. */
  function resultPrefix(result, input) {
    if (result.created) {
      return __('creation request accepted.', 'aetherframe')
    }

    if (AetherframePicker.frames().dimensions(input)) {
      return __('permalink accepted.', 'aetherframe')
    }

    return __('existing account embed found.', 'aetherframe')
  }

  function handshakeStatus(detail) {
    if (detail === 'ready') {
      return __('frame connected.', 'aetherframe')
    }

    return __(
      'the frame did not connect. check allowed domains and the page’s frame policy.',
      'aetherframe'
    )
  }

  async function runTest(event) {
    event.preventDefault()
    generation += 1

    const current = generation

    if (request) {
      request.abort()
    }

    request = new AbortController()
    preview.replaceChildren()

    const started = performance.now()

    output.textContent = __('checking url…', 'aetherframe')

    try {
      const input = document.getElementById('af-test-url').value.trim()
      const result = await AetherframePicker.resolve(input, { signal: request.signal, test: true })

      if (current !== generation) {
        return
      }

      const prefix = resultPrefix(result, input)
      const slot = AetherframePicker.preview(result.src, result.title)

      const reportHandshake = ({ detail }) => {
        if (current !== generation) {
          return
        }

        const status = handshakeStatus(detail)
        const elapsed = Math.round(performance.now() - started)
        // translators: 1: lookup or creation result, 2: frame handshake result, 3: elapsed milliseconds.
        const template = __('%1$s %2$s (%3$d ms)', 'aetherframe')

        output.textContent = sprintf(template, prefix, status, elapsed)
      }

      slot.addEventListener('aetherframe-status', reportHandshake)
      output.textContent = prefix + ' ' + __('waiting for the frame handshake…', 'aetherframe')
      preview.append(slot)
    } catch (error) {
      if (current === generation) {
        output.textContent = error.message
      }
    }
  }

  form.addEventListener('submit', runTest)
})()
