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
    querySelector: () => ({ addEventListener() {} }),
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
