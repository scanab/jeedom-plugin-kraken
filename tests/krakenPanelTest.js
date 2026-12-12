const assert = require('node:assert/strict')
const fs = require('node:fs')
const vm = require('node:vm')
const { test } = require('node:test')

const script = fs.readFileSync(__dirname + '/../desktop/js/krakenPanel.js', 'utf8')

function render(stacked, count = 2) {
  const requests = []
  const charts = []
  const host = { hidden: true }
  const status = {}
  const commands = Array.from({ length: count }, (_, index) => ({
    value: String(index + 1),
    addEventListener() {}
  }))
  const section = {
    hasAttribute: () => stacked,
    querySelectorAll: () => commands,
    querySelector: selector => selector === '[data-history-chart]' ? host : status
  }
  const panel = {
    isConnected: true,
    dataset: { loading: 'loading', noData: 'no data', error: 'error' },
    querySelector: selector => selector === '#krakenPanelTax' ? null : { addEventListener() {} },
    querySelectorAll: () => [section]
  }
  vm.runInNewContext(script, {
    document: { getElementById: () => panel, body: { addEventListener() {} } },
    jeedomUI: { setHistoryModalHandler() {} },
    jeedom: { history: { get: request => requests.push(request) } },
    Highcharts: { chart: (host, config) => charts.push(config) }
  })
  return { requests, charts, host, status, panel }
}

const result = (name, data, unit = '%') => ({ cmd_name: name, data, unite: unit })
const settled = () => new Promise(resolve => setImmediate(resolve))

test('all assets are aligned and stacked largest first without renormalizing percentages', async () => {
  const { requests, charts, host } = render(true, 3)
  assert.equal(requests.length, 3)
  assert.ok(requests.every(request => request.addFirstPreviousValue))
  requests[2].success(result('empty', []))
  requests[1].success(result('BTC', [[1, 80], [3, 70]]))
  await settled()
  assert.equal(charts.length, 0)
  requests[0].success(result('ETH', [[2, 20], [3, 30]]))
  await settled()
  const config = JSON.parse(JSON.stringify(charts[0]))
  assert.equal(host.hidden, false)
  assert.equal(config.chart.type, 'area')
  assert.equal(config.plotOptions.area.stacking, 'normal')
  assert.equal(config.yAxis.reversedStacks, false)
  assert.equal(config.legend.enabled, true)
  assert.deepEqual(config.series, [
    { name: 'BTC', data: [[1, 80], [2, 80], [3, 70]] },
    { name: 'ETH', data: [[1, null], [2, 20], [3, 30]] }
  ])
})

test('a failed asset prevents a misleading partial stack', async () => {
  const { requests, charts, host, status } = render(true)
  requests[0].success(result('BTC', [[1, 80]]))
  requests[1].error({ message: 'history failed' })
  await settled()
  assert.equal(charts.length, 0)
  assert.equal(host.hidden, true)
  assert.equal(status.textContent, 'history failed')
})

test('empty histories are reported without drawing an empty chart', async () => {
  const { requests, charts, status } = render(true)
  requests.forEach(request => request.success(result('empty', [])))
  await settled()
  assert.equal(charts.length, 0)
  assert.equal(status.textContent, 'no data')
})

test('unlike units cannot be stacked together', async () => {
  const { requests, charts, status } = render(true)
  requests[0].success(result('BTC', [[1, 80]], 'EUR'))
  requests[1].success(result('ETH', [[1, 20]], 'BTC'))
  await settled()
  assert.equal(charts.length, 0)
  assert.equal(status.textContent, 'error')
})

test('total and balance histories remain single line charts', async () => {
  const { requests, charts } = render(false, 1)
  requests[0].success(result('Solde BTC', [[1, 0.5]], 'BTC'))
  await settled()
  assert.equal(charts[0].chart.type, 'line')
  assert.equal(charts[0].legend.enabled, false)
  assert.equal(charts[0].series.length, 1)
})

test('fiscal estimates show progress only while the current request is running', async () => {
  const callbacks = {}
  const requests = []
  const respond = []
  const rows = () => ({
    values: [],
    replaceChildren() { this.values = [] },
    insertRow() {
      const cells = []
      this.values.push(cells)
      return { insertCell: () => { const cell = {}; cells.push(cell); return cell } }
    }
  })
  const button = {}
  const elements = {
    '[data-tax-form]': { addEventListener: (event, callback) => { callbacks[event] = callback }, querySelector: () => button },
    '#krakenTaxWallet': { value: '5' },
    '#krakenTaxExclusive': { checked: false },
    '[data-tax-status]': {},
    '[data-tax-progress]': { hidden: true },
    '[data-tax-results]': { hidden: true },
    '[data-tax-years]': rows(),
    '[data-tax-portfolio]': rows(),
    '[data-tax-details]': { replaceChildren() {} }
  }
  const tax = {
    dataset: { loading: 'loading', error: 'failed', unavailable: 'unavailable', unconfirmed: 'unconfirmed', provisional: 'provisional', asOf: 'calculated' },
    querySelector: selector => elements[selector]
  }
  const panel = {
    isConnected: true,
    querySelector: selector => selector === '#krakenPanelTax' ? tax : null,
    querySelectorAll: () => []
  }
  vm.runInNewContext(script, {
    document: { getElementById: () => panel },
    jeedomUI: { setHistoryModalHandler() {} },
    URLSearchParams,
    fetch: (_url, { body }) => {
      requests.push(Object.fromEntries(body))
      return new Promise(resolve => respond.push(resolve))
    }
  })
  const progress = elements['[data-tax-progress]']
  const submit = () => callbacks.submit({ preventDefault() {} })
  assert.equal(requests.length, 0)
  assert.equal(progress.hidden, true)
  const first = submit()
  assert.equal(progress.hidden, false)
  assert.equal(elements['#krakenTaxWallet'].disabled, true)
  assert.equal(elements['#krakenTaxExclusive'].disabled, true)
  await submit()
  callbacks.change()
  assert.equal(requests.length, 1)
  assert.equal(progress.hidden, false)
  respond.shift()({
    ok: true,
    json: async () => ({ state: 'ok', result: { asOf: '12/12/2026 12:00:00', years: [
      { year: 2026, provisional: true, proceeds: 200, fees: 0, recovered: null, gain: null, status: 'unconfirmed',
        deposits: 500, withdrawals: 300, purchases: 400, basis: null, value: 500, sales: [] }
    ] } })
  })
  await first
  assert.deepEqual(requests, [{ action: 'getAnnualTaxReport', walletId: '5', exclusive: '0' }])
  const row = elements['[data-tax-years]'].values[0].map(cell => cell.textContent)
  assert.equal(row[0], '2026 (provisional)')
  assert.deepEqual(row.slice(-3), ['unavailable', 'unavailable', 'unconfirmed'])
  assert.equal(elements['[data-tax-results]'].hidden, false)
  assert.equal(progress.hidden, true)
  assert.equal(elements['#krakenTaxWallet'].disabled, false)
  assert.equal(elements['#krakenTaxExclusive'].disabled, false)
  callbacks.change()
  assert.equal(elements['[data-tax-results]'].hidden, true)

  const current = submit()
  callbacks.change()
  await submit()
  assert.equal(requests.length, 2)
  assert.equal(progress.hidden, false)
  respond.shift()({ ok: false })
  await current
  assert.equal(elements['[data-tax-status]'].textContent, 'failed')
  assert.equal(progress.hidden, true)
  assert.equal(button.disabled, false)
})
