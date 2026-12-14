const { h, onBeforeUnmount, onMounted, ref, watch } = window.__invoiceshelf_vue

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
      visible: () => false,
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

  /* Company settings. The legacy global Yape receiver above is unchanged. */
  if (typeof extensions.registerCompanySettingsPage === 'function') {
    const notifySettings = '/api/v1/payment-gateway-manager/notifications/settings'
    const notifyReview = '/api/v1/payment-gateway-manager/notifications/review'
    const mercadoBase = '/api/v1/payment-gateway-manager/mercado-pago'
    const button = 'rounded-md border border-line-default px-3 py-2 text-sm font-medium text-heading disabled:opacity-50'
    const primary = 'rounded-md bg-btn-primary px-3 py-2 text-sm font-semibold text-white disabled:opacity-50'
    const card = 'space-y-4 rounded-xl border border-line-default bg-surface p-5'
    const badge = 'rounded-full bg-surface-tertiary px-2.5 py-1 text-xs font-medium text-heading'
    const GatewaySettings = {
      setup() {
        const notice = ref(null)
        const review = ref([])
        const mercado = ref(null)
        const token = ref('')
        const noticeError = ref('')
        const mercadoError = ref('')
        const info = ref('')
        const noticeBusy = ref(false)
        const mercadoBusy = ref(false)
        let revision = 0

        function reset() {
          revision += 1
          notice.value = mercado.value = null
          review.value = []
          token.value = noticeError.value = mercadoError.value = info.value = ''
          noticeBusy.value = mercadoBusy.value = false
        }

        async function load() {
          reset()
          const current = revision
          await Promise.all([
            extensions.client.get(notifySettings).then(({ data }) => {
              if (current === revision) notice.value = data
            }).catch(() => {
              if (current === revision) noticeError.value = 'No se pudo cargar el receptor de esta empresa.'
            }),
            extensions.client.get(mercadoBase + '/settings').then(({ data }) => {
              if (current === revision) mercado.value = data
            }).catch(() => {
              if (current === revision) mercadoError.value = 'No se pudo cargar la conexión de Mercado Pago.'
            }),
          ])
        }

        async function saveNotice(enabled, rotate) {
          if (!notice.value) return
          if (rotate && notice.value.has_token && !window.confirm('El token anterior dejará de funcionar. ¿Generar otro?')) return
          const current = revision
          noticeBusy.value = true
          noticeError.value = info.value = token.value = ''
          try {
            const { data } = await extensions.client.put(notifySettings, { enabled, rotate_token: rotate })
            if (current !== revision) return
            const { token: issued, ...safe } = data
            notice.value = safe
            token.value = issued || ''
            info.value = 'Configuración guardada.'
          } catch {
            if (current === revision) noticeError.value = 'No se pudieron guardar los cambios del receptor.'
          } finally {
            if (current === revision) noticeBusy.value = false
          }
        }

        async function loadReview() {
          const current = revision
          noticeError.value = ''
          try {
            const { data } = await extensions.client.get(notifyReview)
            if (current === revision) review.value = Array.isArray(data) ? data : (data.data ?? data.notices ?? [])
          } catch {
            if (current === revision) noticeError.value = 'No se pudieron cargar los avisos de Plin.'
          }
        }

        async function connect() {
          const current = revision
          mercadoBusy.value = true
          mercadoError.value = ''
          try {
            const { data } = await extensions.client.post(mercadoBase + '/connect')
            if (current !== revision) return
            const url = new URL(data.authorization_url)
            if (url.protocol !== 'https:' || !['auth.mercadopago.com.pe', 'auth.mercadopago.com'].includes(url.host)
              || url.pathname !== '/authorization' || url.username || url.password) throw new Error('Invalid authorization URL')
            window.location.assign(url.href)
          } catch {
            if (current === revision) mercadoError.value = 'No se pudo iniciar la autorización de Mercado Pago.'
          } finally {
            if (current === revision) mercadoBusy.value = false
          }
        }

        async function disconnect() {
          if (!window.confirm('No se crearán nuevos cobros con esta cuenta. ¿Desconectar Mercado Pago?')) return
          const current = revision
          mercadoBusy.value = true
          mercadoError.value = ''
          try {
            await extensions.client.delete(mercadoBase + '/connection')
            if (current === revision) await load()
          } catch {
            if (current === revision) mercadoError.value = 'No se pudo desconectar la cuenta.'
          } finally {
            if (current === revision) mercadoBusy.value = false
          }
        }

        const stopChanging = extensions.on('company:changing', reset)
        const stopChanged = extensions.on('company:changed', load)
        onMounted(() => {
          load()
          const route = router.currentRoute.value
          const result = route.query.mercado_pago
          if (typeof result === 'string') {
            const messages = {
              connected: 'Autorización recibida. Comprueba la cuenta receptora.',
              cancelled: 'Mercado Pago devolvió una autorización incompleta. Vuelve a conectar tu cuenta.',
              already_connected: 'Esa cuenta está vinculada o la empresa ya tiene una conexión.',
              error: 'Saldar no pudo canjear el código de autorización de Mercado Pago. Vuelve a conectar tu cuenta.',
            }
            if (Object.hasOwn(messages, result)) info.value = messages[result]
            const { mercado_pago: _discard, ...query } = route.query
            router.replace({ path: route.path, query, hash: route.hash })
          }
        })
        onBeforeUnmount(() => { reset(); stopChanging(); stopChanged() })
        const banner = (value) => value && h('p', { role: 'alert', class: 'text-sm text-status-red' }, value)
        const action = (label, fn, options = {}) => h('button', {
          class: options.primary ? primary : button, type: 'button', disabled: options.disabled, onClick: fn,
        }, label)

        return () => h('section', { class: 'max-w-3xl space-y-5' }, [
          h('h1', { class: 'text-2xl font-semibold text-heading' }, 'Pasarelas de pago'),
          h('p', { class: 'text-sm text-muted' }, 'Cada empresa conecta sus propias cuentas. Los fondos no pasan por Saldar.'),
          info.value && h('p', { role: 'status', class: 'text-sm text-heading' }, info.value),
          h('article', { class: card }, [
            h('div', { class: 'flex flex-wrap items-center justify-between gap-2' }, [
              h('h2', { class: 'text-lg font-semibold text-heading' }, 'Yape y Plin por notificaciones'),
              notice.value && h('span', { class: badge }, notice.value.enabled ? 'Receptor activo' : 'Receptor desactivado'),
            ]),
            h('p', { class: 'text-sm text-muted' }, 'La app de notificaciones envía los avisos a n8n. n8n envía a Saldar los datos del pago. Yape puede conciliarse por código; los avisos de Plin quedan para revisión.'),
            banner(noticeError.value),
            !notice.value && noticeError.value && action('Reintentar', load),
            notice.value && [
              h('label', { class: 'block space-y-1 text-sm text-heading' }, [
                h('span', 'Webhook de esta empresa'),
                h('input', { readonly: true, value: notice.value.webhook_url ?? '', class: 'block w-full rounded-md font-mono text-xs' }),
              ]),
              token.value && h('label', { class: 'block space-y-1 text-sm text-heading' }, [
                h('span', 'Token Bearer · se muestra una sola vez'),
                h('input', { readonly: true, autocomplete: 'off', spellcheck: false, value: token.value, class: 'block w-full rounded-md font-mono text-xs' }),
                h('span', { class: 'text-muted' }, 'Guárdalo como credencial de n8n. No lo envíes por chat ni correo.'),
              ]),
              h('div', { class: 'flex flex-wrap gap-2' }, [
                action(notice.value.has_token ? 'Rotar token' : 'Generar token', () => saveNotice(notice.value.enabled, true), { disabled: noticeBusy.value }),
                action(notice.value.enabled ? 'Desactivar receptor' : 'Activar receptor', () => saveNotice(!notice.value.enabled, false), {
                  primary: !notice.value.enabled, disabled: noticeBusy.value || !notice.value.has_token,
                }),
                action('Ver avisos de Plin' + (notice.value.review_pending ? ' (' + notice.value.review_pending + ')' : ''), loadReview, { disabled: noticeBusy.value }),
              ]),
              review.value.length > 0 && h('ul', { class: 'divide-y divide-line-default rounded-md border border-line-default text-sm text-heading' },
                review.value.map((row) => h('li', { key: row.id ?? row.event_id, class: 'flex flex-wrap justify-between gap-3 p-3' }, [
                  h('span', typeof row.amount_minor === 'number' ? ('S/ ' + (row.amount_minor / 100).toFixed(2)) : 'Aviso de Plin'),
                  row.occurred_at && h('time', { datetime: row.occurred_at }, row.occurred_at),
                  row.operation_reference && h('span', 'Referencia: ' + row.operation_reference),
                  h('span', 'Por revisar'),
                ]))),
            ],
          ]),
          h('article', { class: card }, [
            h('div', { class: 'flex flex-wrap items-center justify-between gap-2' }, [
              h('h2', { class: 'inline-flex rounded-md bg-white px-3 py-2' }, [
                h('img', { src: mercadoBase + '/assets/logo-v1.png', alt: 'Mercado Pago', width: 1049, height: 426, class: 'block h-9 w-auto' }),
              ]),
              mercado.value && h('span', { class: badge }, mercado.value.connected ? 'Cuenta conectada' : 'Sin conectar'),
            ]),
            banner(mercadoError.value),
            !mercado.value && mercadoError.value && action('Reintentar', load),
            mercado.value && !mercado.value.configured && h('p', { class: 'text-sm text-muted' }, 'El botón se habilita cuando se configuren las credenciales de la app de Saldar en el servidor. No tienes que pegar tu token aquí.'),
            mercado.value?.connected && h('p', { class: 'text-sm text-heading' },
              'Cuenta receptora: ' + mercado.value.merchant_id + ' · ' + (['live', 'production'].includes(mercado.value.environment) ? 'Producción' : 'Pruebas')),
            mercado.value && (mercado.value.connected
              ? action('Desconectar', disconnect, { disabled: mercadoBusy.value })
              : action('Conectar Mercado Pago', connect, { primary: true, disabled: mercadoBusy.value || !mercado.value.configured })),
          ]),
        ])
      },
    }


    if (typeof extensions.registerEntityPanel === 'function') {
      extensions.registerEntityPanel('invoice', {
        id: 'payment-gateway-manager.mercado-pago-checkout',
        component: {
          props: { context: { type: Object, required: true } },
          setup(props) {
            const connected = ref(false)
            const enabled = ref(false)
            const yapeEnabled = ref(false)
            const linkProvider = ref('')
            const live = ref(false)
            const busy = ref(false)
            const link = ref('')
            const error = ref('')
            let run = 0
            const state = async () => {
              const current = ++run
              link.value = error.value = ''
              connected.value = enabled.value = yapeEnabled.value = live.value = busy.value = false
              const invoice = props.context.record()
              if (!invoice || !['SENT', 'VIEWED'].includes(invoice.status) || invoice.type === 'CREDIT_NOTE'
                || !(invoice.due_amount > 0) || invoice.currency_code !== 'PEN') return
              await Promise.all([
                extensions.client.get(mercadoBase + '/settings').then(({ data }) => {
                  if (current !== run) return
                  connected.value = Boolean(data.configured && data.connected)
                  live.value = ['live', 'production'].includes(data.environment)
                  enabled.value = connected.value
                }).catch(() => {}),
                extensions.client.get(notifySettings).then(({ data }) => {
                  if (current === run) yapeEnabled.value = Boolean(data.enabled && data.has_token)
                }).catch(() => {}),
              ])
            }
            watch(() => props.context.record()?.id, state, { immediate: true })
            const stopChanging = extensions.on('company:changing', () => {
              run += 1
              connected.value = enabled.value = yapeEnabled.value = busy.value = false
              link.value = error.value = ''
            })
            onBeforeUnmount(() => { run += 1; stopChanging() })
            async function generate(provider) {
              const invoice = props.context.record()
              if (!invoice || !(provider === 'yape' ? yapeEnabled.value : enabled.value)) return
              const current = run
              busy.value = true
              error.value = ''
              try {
                const base = provider === 'yape' ? '/api/v1/payment-gateway-manager/yape' : mercadoBase
                const { data } = await extensions.client.post(base + '/invoices/' + invoice.id + '/checkout')
                if (current !== run) return
                const url = new URL(data.checkout_url)
                const allowed = provider === 'yape'
                  ? url.origin === window.location.origin && /^\/yape\/[A-Za-z0-9]{48}$/.test(url.pathname)
                  : ['www.mercadopago.com.pe', 'www.mercadopago.com', 'sandbox.mercadopago.com.pe', 'sandbox.mercadopago.com'].includes(url.host)
                if (url.protocol !== 'https:' || url.username || url.password || !allowed) {
                  throw new Error('Invalid checkout URL')
                }
                linkProvider.value = provider
                link.value = url.href
              } catch {
                if (current === run) error.value = provider === 'yape'
                  ? 'No se pudo crear el enlace. Revisa el saldo, el QR y el receptor Yape de la empresa.'
                  : 'No se pudo crear el enlace. Revisa el saldo y la conexión de esta empresa.'
              } finally {
                if (current === run) busy.value = false
              }
            }
            function copy() {
              navigator.clipboard.writeText(link.value)
                .then(() => extensions.notify('success', 'Enlace copiado.'))
                .catch(() => { error.value = 'No se pudo copiar automáticamente. Selecciona y copia el enlace.' })
            }
            return () => (connected.value || yapeEnabled.value) && h('section', { class: card }, [
              h('h2', { class: 'text-base font-semibold text-heading' }, 'Enlace de cobro'),
              h('p', { class: 'text-sm text-muted' }, 'Genera y comparte un enlace para esta factura sin reemplazar el que ya tenga. No envíes dos enlaces de cobro para la misma factura.'),
              connected.value && !live.value && h('p', { class: 'text-sm text-muted' }, 'Mercado Pago está en pruebas. No compartas sus enlaces de prueba con clientes.'),
              error.value && h('p', { role: 'alert', class: 'text-sm text-status-red' }, error.value),
              !link.value && h('div', { class: 'flex flex-wrap gap-2' }, [
                yapeEnabled.value && action('Generar enlace Yape', () => generate('yape'), { disabled: busy.value }),
                enabled.value && action('Generar enlace Mercado Pago', () => generate('mercado'), { disabled: busy.value }),
              ]),
              link.value && h('div', { class: 'flex flex-wrap gap-2' }, [
                h('input', { readonly: true, value: link.value, 'aria-label': linkProvider.value === 'yape' ? 'Enlace de Yape' : 'Enlace de Mercado Pago', class: 'min-w-0 flex-1 rounded-md text-sm' }),
                action('Copiar enlace', copy),
              ]),
            ])
          },
        },
      })
    }

    extensions.addMessages({
      en: { payment_gateway_manager: { company_title: 'Payment gateways' } },
      es: { payment_gateway_manager: { company_title: 'Pasarelas de pago' } },
    })
    extensions.registerCompanySettingsPage({
      id: 'payment-gateway-manager.company',
      path: 'payment-gateway-manager',
      title: 'payment_gateway_manager.company_title',
      icon: 'CreditCardIcon',
      component: GatewaySettings,
      meta: { requiresAuth: true, isOwner: true },
    })
  }
})
