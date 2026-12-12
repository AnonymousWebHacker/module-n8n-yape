/* Exercise the actual extension bundle through its registered company-settings entry. */
const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')

async function test() {
  const mounts = []
  const calls = []
  let navigated
  let settings
  let legacySettings
  const booting = []
  const window = {
    __invoiceshelf_vue: {
      h: (tag, props, children) => ({ tag, props, children }),
      ref: (value) => ({ value }),
      onMounted: (fn) => mounts.push(fn),
      onBeforeUnmount() {},
      watch() {},
    },
    InvoiceShelf: { booting: (fn) => booting.push(fn) },
    location: { assign: (url) => { navigated = url } },
  }
  vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../dist/init.js'), 'utf8'), { window, URL })
  const router = { currentRoute: { value: { path: '/admin/settings/payment-gateway-manager', query: {} } } }
  const client = {
    get: async (url) => ({
      data: url.endsWith('/mercado-pago/settings')
        ? { configured: true, connected: false, environment: 'test' }
        : { enabled: false, has_token: false, review_pending: 0 },
    }),
    put: async (url, body) => {
      calls.push(['PUT', url, body.enabled, body.rotate_token])
      return { data: {
        enabled: false, has_token: true,
        token: 'fixture-token-once', webhook_url: 'https://saldar.test/webhook',
      } }
    },
    post: async (url) => {
      calls.push(['POST', url])
      return { data: { authorization_url: 'https://auth.mercadopago.com.pe/authorization?client_id=test' } }
    },
  }
  booting[0](null, router, {
    addMessages() {}, registerPage() {}, registerEntityPanel() {},
    registerAdminSettingsPage: (candidate) => { legacySettings = candidate },
    registerCompanySettingsPage: (candidate) => { settings = candidate },
    on: () => () => {},
    client,
  })
  assert.equal(legacySettings.visible(), false)
  assert.equal(settings.path, 'payment-gateway-manager')
  assert.equal(settings.meta.isOwner, true)
  const render = settings.component.setup()
  mounts[0]()
  await new Promise(setImmediate)
  const flatten = (nodes) => nodes.flat(Infinity).flatMap(node => {
    if (!node) return []
    if (typeof node !== 'object') return [node]
    return [node, ...flatten(Array.isArray(node.children) ? node.children : [node.children ?? node.props])]
  })
  const button = (label) => flatten([render()]).find(node => node?.tag === 'button' && node.children === label)
  assert.equal(button('Activar receptor').props.disabled, true)
  await button('Generar token').props.onClick()
  assert.deepEqual(calls[0], ['PUT', '/api/v1/payment-gateway-manager/notifications/settings', false, true])
  assert.ok(flatten([render()]).some(node => node?.props?.value === 'fixture-token-once'))
  await button('Conectar Mercado Pago').props.onClick()
  assert.deepEqual(calls[1], ['POST', '/api/v1/payment-gateway-manager/mercado-pago/connect'])
  assert.equal(new URL(navigated).host, 'auth.mercadopago.com.pe')
  console.log('Company gateway UI registered and interactive.')
}
test().catch(error => { console.error(error); process.exitCode = 1 })
