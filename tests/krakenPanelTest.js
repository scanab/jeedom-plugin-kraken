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

function renderTax(storage = new Map(), savedEquipmentFixture = null) {
  const callbacks = {}
  const requests = []
  const respond = []
  const timers = []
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
  button.dataset = { taxRecalculateSaved: 'recalculate and save', taxCalculateTemporary: 'calculate' }
  const savedEquipment = savedEquipmentFixture ?? {
    value: '',
    options: [{ value: '', dataset: {}, hidden: false }],
    selectedIndex: 0,
    addEventListener() {}
  }
  if (!Object.hasOwn(savedEquipment, 'selectedIndex')) {
    Object.defineProperty(savedEquipment, 'selectedIndex', {
      get() { return Math.max(0, this.options.findIndex(option => option.value === this.value)) }
    })
  }
  const elements = {
    '[data-tax-form]': { addEventListener: (event, callback) => { callbacks[event] = callback }, querySelector: () => button },
    '#krakenTaxWallet': { value: '5', addEventListener() {} },
    '#krakenTaxExclusive': { checked: false },
    '#krakenTaxSavedEquipment': savedEquipment,
    '[data-tax-status]': {},
    '[data-tax-progress]': { hidden: true },
    '[data-tax-results]': { hidden: true },
    '[data-tax-years]': rows(),
    '[data-tax-opening-basis]': { hidden: true },
    '[data-tax-margin]': { hidden: true },
    '[data-tax-problems]': { hidden: true },
    '[data-tax-problems-rows]': rows(),
    '[data-tax-problems-empty]': { hidden: true },
    '[data-tax-problems-table]': { hidden: true },
    '[data-tax-staking-rewards]': { hidden: true },
    '[data-tax-staking-rewards-rows]': rows(),
    '[data-tax-staking-rewards-empty]': { hidden: true },
    '[data-tax-staking-rewards-table]': { hidden: true },
    '[data-tax-airdrops]': { hidden: true },
    '[data-tax-airdrops-rows]': rows(),
    '[data-tax-airdrops-empty]': { hidden: true },
    '[data-tax-airdrops-table]': { hidden: true },
    '[data-tax-margin-summary]': { hidden: true },
    '[data-tax-margin-summary-rows]': rows(),
    '[data-tax-staking-transfers]': { hidden: true },
    '[data-tax-staking-transfers-rows]': rows(),
    '[data-tax-staking-transfers-empty]': { hidden: true },
    '[data-tax-staking-transfers-table]': { hidden: true },
    '[data-tax-delisting]': { hidden: true },
    '[data-tax-delisting-rows]': rows(),
    '[data-tax-delisting-empty]': { hidden: true },
    '[data-tax-delisting-table]': { hidden: true },
    '[data-tax-fiscal-review]': { hidden: true },
    '[data-tax-fiscal-review-rows]': rows(),
    '[data-tax-portfolio]': rows(),
    '[data-tax-crypto-transfers]': { hidden: true, dataset: { deposit: 'Dépôt', withdrawal: 'Retrait' } },
    '[data-tax-crypto-transfers-rows]': rows(),
    '[data-tax-crypto-transfers-empty]': { hidden: true },
    '[data-tax-crypto-transfers-table]': { hidden: true },
    '[data-tax-details]': { replaceChildren() {} }
  }
  const tax = {
    dataset: { loading: 'loading', queued: 'queued', following: 'following', otherScope: 'other scope', error: 'failed', unavailable: 'unavailable', partialValue: 'subtotal', missingRates: 'missing rates', chartSource: 'Kraken chart (daily)', unconfirmed: 'unconfirmed', provisional: 'provisional', asOf: 'calculated', saved: 'saved', savedLoading: 'loading saved', noSaved: 'no saved report', beforeTaxRegime: 'before 2086' },
    querySelector: selector => elements[selector]
  }
  const panel = {
    isConnected: true,
    querySelector: selector => selector === '#krakenPanelTax' ? tax : null,
    querySelectorAll: () => []
  }
  Object.assign(tax.dataset, { openingBasis: 'opening basis', noSales: 'no EUR sales', incomplete: 'incomplete' })
  vm.runInNewContext(script, {
    document: { getElementById: () => panel },
    jeedomUI: { setHistoryModalHandler() {} },
    URLSearchParams,
    setTimeout: callback => timers.push(callback),
    sessionStorage: {
      getItem: key => storage.get(key) ?? null,
      setItem: (key, value) => storage.set(key, value),
      removeItem: key => storage.delete(key)
    },
    DOMParser: class {
      parseFromString(text) { return { body: { textContent: text } } }
    },
    fetch: (_url, { body }) => {
      requests.push(Object.fromEntries(body))
      return new Promise(resolve => respond.push(resolve))
    }
  })
  return {
    callbacks, requests, respond, timers, button, elements, panel, storage,
    submit: () => callbacks.submit({ preventDefault() {} }),
    async reply(job) {
      respond.shift()({ ok: true, json: async () => ({ state: 'ok', result: job }) })
      await settled()
    },
    async tick() {
      timers.shift()()
      await settled()
    }
  }
}

const taxReport = { asOf: '12/12/2026 12:00:00', years: [
  { year: 2026, provisional: true, proceeds: 200, fees: 0, recovered: null, gain: null, status: 'unconfirmed',
    deposits: 500, withdrawals: 300, purchases: 400, basis: null, value: 500, sales: [] }
] }

test('fiscal polling keeps progress visible and displays the completed background report without restarting it', async () => {
  const ui = renderTax()
  const { elements, callbacks, requests, submit, button } = ui
  const progress = elements['[data-tax-progress]']
  assert.deepEqual(requests, [{ action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '0' }])
  assert.equal(progress.hidden, true)
  await ui.reply(null)
  const first = submit()
  assert.equal(progress.hidden, false)
  assert.equal(elements['#krakenTaxWallet'].disabled, true)
  assert.equal(elements['#krakenTaxExclusive'].disabled, true)
  await submit()
  callbacks.change()
  assert.equal(requests.length, 2)
  assert.equal(progress.hidden, false)
  await ui.reply({ jobId: 'job1', status: 'pending' })
  assert.equal(progress.hidden, false)
  assert.equal(elements['[data-tax-status]'].textContent, 'queued')
  await ui.tick()
  await ui.reply({ jobId: 'job1', status: 'running', progress: 'Page 8 lue, écritures cumulées : 400.' })
  assert.equal(elements['[data-tax-status]'].textContent, 'Page 8 lue, écritures cumulées : 400.')
  assert.equal(progress.hidden, false)
  await ui.tick()
  await ui.reply({ jobId: 'job1', status: 'running', progress: 'Cours vérifiés : 5 — actif : XXBT, année : 2026 ; sans cours : 1.' })
  assert.equal(elements['[data-tax-status]'].textContent, 'Cours vérifiés : 5 — actif : XXBT, année : 2026 ; sans cours : 1.')
  assert.equal(progress.hidden, false)
  await ui.tick()
  await ui.reply({ jobId: 'job1', status: 'done', report: taxReport })
  await first
  assert.deepEqual(requests, [
    { action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '0' },
    { action: 'startAnnualTaxReport', walletId: '5', exclusive: '0' },
    { action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '0', jobId: 'job1' },
    { action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '0', jobId: 'job1' },
    { action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '0', jobId: 'job1' }
  ])
  const row = elements['[data-tax-years]'].values[0].map(cell => cell.textContent)
  assert.equal(row[0], '2026 (provisional)')
  assert.deepEqual(row.slice(-3), ['unavailable', 'unavailable', 'unconfirmed'])
  assert.equal(elements['[data-tax-results]'].hidden, false)
  assert.equal(elements['[data-tax-status]'].textContent, `calculated ${taxReport.asOf} (Europe/Paris)`)
  assert.equal(progress.hidden, true)
  assert.equal(elements['#krakenTaxWallet'].disabled, false)
  assert.equal(elements['#krakenTaxExclusive'].disabled, false)
  assert.equal(button.disabled, false)
  assert.equal(ui.storage.size, 0)
  callbacks.change()
  assert.equal(elements['[data-tax-results]'].hidden, true)
  await ui.reply(null)
})

test('a selected persistent report is loaded from Jeedom without starting a Kraken calculation', async () => {
  const savedEquipment = {
    value: '77',
    options: [
      { value: '', dataset: {}, hidden: false },
      { value: '77', dataset: { walletId: '5', exclusive: '1' }, hidden: false }
    ],
    addEventListener() {}
  }
  const ui = renderTax(new Map(), savedEquipment)
  assert.deepEqual(ui.requests[0], { action: 'getSavedAnnualTaxReport', equipmentId: '77' })
  assert.deepEqual(ui.requests[1], { action: 'getAnnualTaxReportStatus', walletId: '5', exclusive: '1' })
  assert.equal(ui.elements['#krakenTaxExclusive'].checked, true)
  assert.equal(ui.elements['#krakenTaxExclusive'].disabled, true)
  await ui.reply(taxReport)
  assert.equal(ui.elements['[data-tax-results]'].hidden, false)
  assert.equal(ui.elements['[data-tax-status]'].textContent, `saved ${taxReport.asOf} (Europe/Paris)`)
  assert.equal(ui.requests.some(request => request.action === 'startAnnualTaxReport'), false)
})

test('recalculating a selected persistent report uses its equipment as the destination', async () => {
  const savedEquipment = {
    value: '77',
    options: [
      { value: '', dataset: {}, hidden: false },
      { value: '77', dataset: { walletId: '5', exclusive: '0' }, hidden: false }
    ],
    addEventListener() {}
  }
  const ui = renderTax(new Map(), savedEquipment)
  ui.submit()
  await settled()
  assert.deepEqual(ui.requests.at(-1), {
    action: 'startAnnualTaxReportForEquipment',
    walletId: '5',
    exclusive: '0',
    equipmentId: '77'
  })
})

test('a failed status request can resume the same completed job instead of starting another calculation', async () => {
  const ui = renderTax()
  await ui.reply(null)
  const first = ui.submit()
  await ui.reply({ jobId: 'job1', status: 'running' })
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'following')
  await ui.tick()
  ui.respond.shift()({ ok: false })
  await first
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'failed')
  assert.equal(ui.elements['[data-tax-progress]'].hidden, true)
  const retry = ui.submit()
  assert.equal(ui.requests.at(-1).action, 'getAnnualTaxReportStatus')
  assert.equal(ui.requests.at(-1).jobId, 'job1')
  await ui.reply({ jobId: 'job1', status: 'done', report: taxReport })
  await retry
  assert.equal(ui.elements['[data-tax-results]'].hidden, false)
  assert.equal(ui.requests.filter(request => request.action === 'startAnnualTaxReport').length, 1)
})

test('pre-2019 movements appear in the portfolio but not in the tax estimates', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  const historical = { year: 2018, status: 'historical', provisional: false, deposits: 500, withdrawals: 50,
    purchases: 400, proceeds: 200, basis: null, value: null, partialValue: 650, missingRates: ['ETH.S', 'XYZ'], valueSource: 'chart', sales: [] }
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, years: [...taxReport.years, historical] } })
  const taxYears = ui.elements['[data-tax-years]'].values
  const portfolioYears = ui.elements['[data-tax-portfolio]'].values
  assert.deepEqual(taxYears.map(row => row[0].textContent), ['2026 (provisional)'])
  assert.deepEqual(portfolioYears[1].map(cell => cell.textContent),
    ['2018', '500,00', '50,00', '450,00', '400,00', '200,00', 'before 2086', 'subtotal : 650,00 — missing rates : ETH.S, XYZ (Kraken chart (daily))'])
  assert.equal(ui.elements['[data-tax-crypto-transfers]'].hidden, true)
})

test('an opening basis blocker is shown once without hiding the absence of identified sales', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  const reason = 'unsupported margin'
  const year = { ...taxReport.years[0], status: 'incomplete', reason }
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, openingBasisReason: reason,
    years: [year, { ...year, year: 2025, reason: 'later blocker' }] } })
  assert.equal(ui.elements['[data-tax-opening-basis]'].hidden, false)
  assert.equal(ui.elements['[data-tax-opening-basis]'].textContent, 'opening basis — unsupported margin')
  assert.deepEqual(ui.elements['[data-tax-years]'].values.map(row => row.at(-1).textContent),
    ['no EUR sales', 'no EUR sales — later blocker'])
})

test('a successfully reconciled margin report displays its calculation caveat', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, marginReconciled: true } })
  assert.equal(ui.elements['[data-tax-margin]'].hidden, false)
})

test('problem transactions display amounts and fees in their own units alongside the rejection reason', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, problemTransactions: [
    { date: '26/04/2018 19:45:44', source: 'TradesHistory', type: 'buy', asset: 'XXBTZEUR', reason: 'short close',
      details: 'postxid present; closing marker present', movements: [
        { asset: 'XXBT', amount: '0.1234567890123456789', fee: null },
        { asset: 'ZEUR', amount: '50', fee: '0.05' }
      ] },
    { date: '26/04/2018 19:45:44', source: 'Ledgers', type: 'margin', asset: 'ZEUR', reason: 'global reconciliation not validated',
      movements: [{ asset: 'ZEUR', amount: '0', fee: '0.00000001' }] },
    { date: '26/04/2018 19:45:44', source: 'Ledgers', type: 'transfer', asset: 'XETH', reason: 'unsupported transfer' }
  ] } })
  assert.equal(ui.elements['[data-tax-problems]'].hidden, false)
  assert.equal(ui.elements['[data-tax-problems-table]'].hidden, false)
  assert.equal(ui.elements['[data-tax-problems-empty]'].hidden, true)
  assert.deepEqual(ui.elements['[data-tax-problems-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['26/04/2018 19:45:44', 'TradesHistory', 'buy', 'XXBTZEUR', '0,1234567890123456789 XXBT ; 50 ZEUR', '0,05 ZEUR', 'short close', 'postxid present; closing marker present'],
    ['26/04/2018 19:45:44', 'Ledgers', 'margin', 'ZEUR', '0 ZEUR', '0,00000001 ZEUR', 'global reconciliation not validated', '—'],
    ['26/04/2018 19:45:44', 'Ledgers', 'transfer', 'XETH', '—', '—', 'unsupported transfer', '—']
  ])
})

test('an empty problem list shows the cautious empty state rather than an empty table', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, problemTransactions: [] } })
  assert.equal(ui.elements['[data-tax-problems]'].hidden, false)
  assert.equal(ui.elements['[data-tax-problems-table]'].hidden, true)
  assert.equal(ui.elements['[data-tax-problems-empty]'].hidden, false)
  assert.deepEqual(ui.elements['[data-tax-problems-rows]'].values, [])
})

test('recognized operations keep asset-denominated fees in their own fiscal review table', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, problemTransactions: [], fiscalReview: [
    { date: '13/05/2026 12:27:23', asset: 'USDC / XXBT', reason: 'frais à vérifier', movements: [
      { asset: 'USDC', amount: '-200', fee: '0' },
      { asset: 'XXBT', amount: '0.003', fee: '0.0000075' }
    ] }
  ] } })
  assert.equal(ui.elements['[data-tax-fiscal-review]'].hidden, false)
  assert.deepEqual(ui.elements['[data-tax-fiscal-review-rows]'].values[0].map(cell => cell.textContent),
    ['13/05/2026 12:27:23', 'USDC / XXBT', '-200 USDC ; 0,003 XXBT', '0 USDC ; 0,0000075 XXBT', 'frais à vérifier'])
  assert.deepEqual(ui.elements['[data-tax-problems-rows]'].values, [])
})

test('staking rewards display annual quantities and counts separately from the fiscal issues', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, stakingRewards: [
    { year: 2026, provisional: true, asset: 'ATOM', count: 25, amount: '1.000000000000000001' },
    { year: 2022, provisional: false, asset: 'DOT', count: 1, amount: '0.1' }
  ], problemTransactions: [] } })
  assert.equal(ui.elements['[data-tax-staking-rewards]'].hidden, false)
  assert.equal(ui.elements['[data-tax-staking-rewards-table]'].hidden, false)
  assert.equal(ui.elements['[data-tax-staking-rewards-empty]'].hidden, true)
  assert.deepEqual(ui.elements['[data-tax-staking-rewards-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['2026 (provisional)', 'ATOM', 25, '1,000000000000000001'],
    ['2022', 'DOT', 1, '0,1']
  ])
  assert.deepEqual(ui.elements['[data-tax-problems-rows]'].values, [])
})

test('a report without staking rewards shows an explicit empty state', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, stakingRewards: [] } })
  assert.equal(ui.elements['[data-tax-staking-rewards]'].hidden, false)
  assert.equal(ui.elements['[data-tax-staking-rewards-table]'].hidden, true)
  assert.equal(ui.elements['[data-tax-staking-rewards-empty]'].hidden, false)
  assert.equal(ui.elements['[data-tax-airdrops]'].hidden, true)
})

test('airdrop credits are displayed separately from staking rewards', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, stakingRewards: [], airdrops: [
    { year: 2024, provisional: false, asset: 'FLR', count: 2, amount: '2.1502' }
  ] } })
  assert.equal(ui.elements['[data-tax-airdrops]'].hidden, false)
  assert.equal(ui.elements['[data-tax-airdrops-table]'].hidden, false)
  assert.equal(ui.elements['[data-tax-airdrops-empty]'].hidden, true)
  assert.deepEqual(ui.elements['[data-tax-airdrops-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['2024', 'FLR', 2, '2,1502']
  ])
  assert.deepEqual(ui.elements['[data-tax-staking-rewards-rows]'].values, [])
})

test('margin ledger profit and financing fees are displayed separately from spot sales', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, marginSummary: [
    { year: 2018, provisional: false, asset: 'ZEUR', count: 6, gross: 0.1068, fees: 0.066, rollover: 0.006, net: 0.0348 }
  ] } })
  assert.equal(ui.elements['[data-tax-margin-summary]'].hidden, false)
  assert.deepEqual(ui.elements['[data-tax-margin-summary-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['2018', 'ZEUR', 6, '0,1068', '0,066', '0,006', '0,0348']
  ])
})

test('matched staking transfers have a separate audit table and do not appear as problems', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, stakingRewards: [], stakingTransfers: [
    { date: '17/04/2026 04:39:58', year: 2026, asset: 'NEAR', amount: '1.50005181',
      spotAsset: 'NEAR', stakedAsset: 'NEAR.B' },
    { date: '17/04/2026 08:00:00', year: 2026, asset: 'XXBT', amount: '0.125',
      debitAsset: 'XXBT.F', creditAsset: 'XXBT' }
  ], problemTransactions: [] } })
  assert.equal(ui.elements['[data-tax-staking-transfers]'].hidden, false)
  assert.equal(ui.elements['[data-tax-staking-transfers-table]'].hidden, false)
  assert.equal(ui.elements['[data-tax-staking-transfers-empty]'].hidden, true)
  assert.deepEqual(ui.elements['[data-tax-staking-transfers-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['17/04/2026 04:39:58', 'NEAR', '1,50005181', 'NEAR', 'NEAR.B'],
    ['17/04/2026 08:00:00', 'XXBT', '0,125', 'XXBT.F', 'XXBT']
  ])
  assert.deepEqual(ui.elements['[data-tax-problems-rows]'].values, [])
})

test('delisting conversions show both assets and distinct quantities without treating them as staking', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, delistingConversions: [
    { date: '01/04/2025 08:13:03', debitAsset: 'USDT.F', creditAsset: 'USDC',
      debitAmount: '0.00051', creditAmount: '0.00050969' }
  ] } })
  assert.equal(ui.elements['[data-tax-delisting]'].hidden, false)
  assert.equal(ui.elements['[data-tax-delisting-table]'].hidden, false)
  assert.equal(ui.elements['[data-tax-delisting-empty]'].hidden, true)
  assert.deepEqual(ui.elements['[data-tax-delisting-rows]'].values.map(row => row.map(cell => cell.textContent)), [
    ['01/04/2025 08:13:03', 'USDT.F', '0,00051', 'USDC', '0,00050969']
  ])
})

test('an empty delisting list has an explicit empty state', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, delistingConversions: [] } })
  assert.equal(ui.elements['[data-tax-delisting]'].hidden, false)
  assert.equal(ui.elements['[data-tax-delisting-table]'].hidden, true)
  assert.equal(ui.elements['[data-tax-delisting-empty]'].hidden, false)
})

test('crypto transfers appear separately with quantities and fees in the asset unit', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'job1']]))
  await ui.reply({ jobId: 'job1', status: 'done', report: { ...taxReport, cryptoTransfers: [
    { date: '26/04/2018 18:45:44', type: 'withdrawal', asset: 'XXBT', amount: 0.5, fee: 0.00000001 }
  ] } })
  assert.equal(ui.elements['[data-tax-crypto-transfers]'].hidden, false)
  assert.equal(ui.elements['[data-tax-crypto-transfers-table]'].hidden, false)
  assert.deepEqual(ui.elements['[data-tax-crypto-transfers-rows]'].values[0].map(cell => cell.textContent),
    ['26/04/2018 18:45:44', 'Retrait', 'XXBT', '0,5', '0,00000001'])
})

test('reloading the panel preserves the background job identifier and recovers its report', async () => {
  const ui = renderTax()
  await ui.reply(null)
  const first = ui.submit()
  await ui.reply({ jobId: 'job1', status: 'running' })
  ui.panel.isConnected = false
  await ui.tick()
  await first
  const reloaded = renderTax(ui.storage)
  assert.equal(reloaded.requests[0].action, 'getAnnualTaxReportStatus')
  assert.equal(reloaded.requests[0].jobId, 'job1')
  await reloaded.reply({ jobId: 'job1', status: 'done', report: taxReport })
  assert.equal(reloaded.elements['[data-tax-results]'].hidden, false)
  assert.equal(reloaded.elements['[data-tax-staking-rewards]'].hidden, true)
  assert.equal(reloaded.requests.length, 1)
})

test('background errors are displayed and clear the identifier so an explicit retry can start a new job', async () => {
  const ui = renderTax()
  await ui.reply(null)
  const first = ui.submit()
  await ui.reply({ jobId: 'job1', status: 'error', error: 'Kraken refused the ledger permission' })
  await first
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'Kraken refused the ledger permission')
  assert.equal(ui.storage.size, 0)
  assert.equal(ui.elements['[data-tax-results]'].hidden, true)
  assert.equal(ui.button.disabled, false)
})

test('loading a panel follows an existing compatible calculation and shows progress without launching a job', async () => {
  const ui = renderTax()
  await ui.reply({ jobId: 'job1', status: 'running', exclusive: false, progress: 'Page 3 lue.' })
  assert.equal(ui.elements['[data-tax-progress]'].hidden, false)
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'Page 3 lue.')
  assert.equal(ui.button.disabled, true)
  await ui.tick()
  await ui.reply({ jobId: 'job1', status: 'done', report: taxReport })
  assert.equal(ui.elements['[data-tax-results]'].hidden, false)
  assert.equal(ui.elements['[data-tax-progress]'].hidden, true)
  assert.ok(ui.requests.every(request => request.action === 'getAnnualTaxReportStatus'))
})

test('an existing calculation with another scope shows progress without confirming the scope or exposing its report', async () => {
  const ui = renderTax()
  await ui.reply({ jobId: 'job1', status: 'running', exclusive: true })
  assert.equal(ui.elements['[data-tax-progress]'].hidden, false)
  assert.equal(ui.elements['#krakenTaxExclusive'].checked, false)
  assert.equal(ui.elements['#krakenTaxExclusive'].disabled, false)
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'other scope')
  assert.equal(ui.elements['[data-tax-results]'].hidden, true)
  await ui.tick()
  await ui.reply(null)
  assert.equal(ui.elements['[data-tax-progress]'].hidden, true)
  assert.ok(ui.requests.every(request => request.action === 'getAnnualTaxReportStatus' && !request.jobId))
})

test('an expired saved job reports the error on load without starting another calculation automatically', async () => {
  const ui = renderTax(new Map([['kraken.taxReport:5:0', 'expired']]))
  ui.respond.shift()({ ok: true, json: async () => ({ state: 'error', result: 'expired job', code: 410 }) })
  await settled()
  assert.equal(ui.elements['[data-tax-status]'].textContent, 'expired job')
  assert.equal(ui.storage.size, 0)
  assert.equal(ui.requests.length, 1)
  assert.equal(ui.elements['[data-tax-progress]'].hidden, true)
})

test('changing wallets checks the new wallet and stops observing the previous mismatched job', async () => {
  const ui = renderTax()
  await ui.reply({ jobId: 'job1', status: 'running', exclusive: true })
  ui.elements['#krakenTaxWallet'].value = '6'
  ui.callbacks.change()
  assert.equal(ui.requests.at(-1).walletId, '6')
  await ui.reply(null)
  await ui.tick()
  assert.equal(ui.requests.length, 2)
  assert.equal(ui.elements['[data-tax-progress]'].hidden, true)
  assert.ok(ui.requests.every(request => request.action === 'getAnnualTaxReportStatus'))
})
