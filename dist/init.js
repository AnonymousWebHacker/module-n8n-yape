const { h, onMounted, ref } = window.__invoiceshelf_vue

window.InvoiceShelf.booting((_app, router, extensions) => {
  const endpoint = '/api/v1/super-admin/payment-gateway-manager/settings'
  const component = {
    setup() {
      const settings = ref(null)
      const enabled = ref(false)
      const receiverCompanyId = ref('')
      const n8nWebhookUrl = ref('')
      const token = ref('')
      const busy = ref(false)
      const error = ref('')
      const status = ref('')

      function applySettings(data) {
        settings.value = data
        enabled.value = data.enabled
        receiverCompanyId.value = data.receiver_company_id ?? ''
        n8nWebhookUrl.value = data.n8n_webhook_url ?? ''
      }

      async function load() {
        error.value = ''
        try {
          const { data } = await extensions.client.get(endpoint)
          applySettings(data)
        } catch {
          error.value = 'Could not load the n8n settings.'
        }
      }

      function generateToken() {
        const bytes = crypto.getRandomValues(new Uint8Array(32))
        token.value = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
        status.value = ''
      }

      async function save(event) {
        event.preventDefault()
        busy.value = true
        error.value = ''
        status.value = ''
        try {
          const { data } = await extensions.client.put(endpoint, {
            enabled: enabled.value,
            receiver_company_id: receiverCompanyId.value || null,
            n8n_webhook_url: n8nWebhookUrl.value.trim() || null,
            token: token.value || null,
          })
          applySettings(data)
          token.value = ''
          status.value = 'Settings saved.'
        } catch (requestError) {
          const errors = requestError.response?.data?.errors
          error.value = errors?.receiver_company_id?.[0] || errors?.n8n_webhook_url?.[0] || errors?.token?.[0] || 'Could not save the n8n settings.'
        } finally {
          busy.value = false
        }
      }

      async function testConnection() {
        busy.value = true
        error.value = ''
        status.value = ''
        try {
          const url = new URL(n8nWebhookUrl.value.trim())
          if (url.protocol !== 'https:' || url.username || url.password) {
            throw new Error('Enter an HTTPS webhook URL without embedded credentials.')
          }

          const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ mode: 'connection_test' }),
            credentials: 'omit',
            redirect: 'error',
            referrerPolicy: 'no-referrer',
            signal: AbortSignal.timeout(8000),
          })

          if (!response.ok) {
            throw new Error('n8n returned HTTP ' + response.status + '.')
          }

          const result = await response.json().catch(() => null)
          if (result?.status !== 'connection_ok') {
            throw new Error('The webhook did not return the expected test confirmation.')
          }

          status.value = 'n8n connection verified.'
        } catch (testError) {
          error.value = testError instanceof TypeError || testError?.name === 'TimeoutError'
            ? 'Could not reach the webhook. Check the URL, HTTPS, and allowed origins in n8n.'
            : testError.message
        } finally {
          busy.value = false
        }
      }

      onMounted(load)

      const buttonClass = 'rounded-md border border-line-default px-3 py-2 text-sm font-medium text-heading'
      return () => h('section', { class: 'max-w-2xl space-y-4' }, [
        h('h1', { class: 'text-2xl font-semibold text-heading' }, 'Configure n8n'),
        h('p', { class: 'text-sm text-muted' }, 'Receive Yape payment notices through n8n and reconcile them with checkout codes.'),
        error.value && h('p', { role: 'alert', class: 'text-sm text-status-red' }, error.value),
        status.value && h('p', { role: 'status', class: 'text-sm text-body' }, status.value),
        !settings.value && error.value && h('button', { class: buttonClass, type: 'button', onClick: load }, 'Retry'),
        settings.value && h('form', { class: 'space-y-4 rounded-xl border border-line-default bg-surface p-5', onSubmit: save }, [
          h('label', { class: 'block space-y-1 text-sm text-heading' }, [
            h('span', 'n8n webhook URL'),
            h('input', {
              class: 'block w-full rounded-md', type: 'url', maxlength: 2048,
              placeholder: 'https://n8n.example.com/webhook/…', value: n8nWebhookUrl.value,
              disabled: busy.value, onInput: (event) => { n8nWebhookUrl.value = event.target.value },
            }),
            h('span', { class: 'block text-sm text-muted' }, 'Use a dedicated n8n webhook for connection tests.'),
          ]),
          h('label', { class: 'block space-y-1 text-sm text-heading' }, [
            h('span', 'Saldar payment-notice URL'),
            h('input', { class: 'block w-full rounded-md', readonly: true, value: settings.value.webhook_url }),
          ]),
          h('label', { class: 'block space-y-1 text-sm text-heading' }, [
            h('span', 'Yape receiving company ID'),
            h('input', {
              class: 'block w-full rounded-md', type: 'number', min: 1,
              value: receiverCompanyId.value, disabled: busy.value,
              onInput: (event) => { receiverCompanyId.value = event.target.value },
            }),
          ]),
          h('label', { class: 'flex items-center gap-2 text-sm text-heading' }, [
            h('input', { type: 'checkbox', checked: enabled.value, disabled: busy.value, onChange: (event) => { enabled.value = event.target.checked } }),
            'Enable receiver',
          ]),
          h('label', { class: 'block space-y-1 text-sm text-heading' }, [
            h('span', settings.value.has_token ? 'Replace Bearer token' : 'Bearer token'),
            h('input', {
              class: 'block w-full rounded-md', type: token.value ? 'text' : 'password',
              autocomplete: 'new-password', spellcheck: false, maxlength: 128, value: token.value,
              disabled: busy.value, onInput: (event) => { token.value = event.target.value },
            }),
          ]),
          h('p', { class: 'text-sm text-muted' }, 'Copy the new token into n8n before saving. Saved tokens are hidden.'),
          h('div', { class: 'flex flex-wrap gap-2' }, [
            h('button', { class: buttonClass, type: 'button', disabled: busy.value || !n8nWebhookUrl.value.trim(), onClick: testConnection }, 'Test connection'),
            h('button', { class: buttonClass, type: 'button', disabled: busy.value, onClick: generateToken }, 'Generate token'),
            h('button', { class: 'rounded-md bg-btn-primary px-3 py-2 text-sm font-semibold text-white', type: 'submit', disabled: busy.value }, 'Save settings'),
          ]),
        ]),
      ])
    },
  }

  const settingsId = 'payment-gateway-manager.settings'
  const meta = { title: 'Payment Gateway Manager', isSuperAdmin: true, usesAdminBootstrap: true }
  let modulePage = component

  if (typeof extensions.registerAdminSettingsPage === 'function') {
    extensions.addMessages({
      en: { payment_gateway_manager: { settings_title: 'Payment Gateway Manager' } },
      es: { payment_gateway_manager: { settings_title: 'Payment Gateway Manager' } },
    })
    extensions.registerAdminSettingsPage({
      id: settingsId,
      path: 'payment-gateway-manager',
      title: 'payment_gateway_manager.settings_title',
      icon: 'CreditCardIcon',
      component,
      meta,
    })

    modulePage = {
      setup() {
        onMounted(() => router.replace({ name: 'extension.admin.settings.' + settingsId }))
        return () => null
      },
    }
  }

  extensions.registerPage({
    id: 'configure-n8n',
    module: 'payment-gateway-manager',
    path: 'configure-n8n',
    component: modulePage,
    meta,
  })
})
