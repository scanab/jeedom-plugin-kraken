;(function () {
  const panel = document.getElementById('krakenPanel')
  const valuation = panel.querySelector('#krakenPanelValuation')
  const allocation = panel.querySelector('#krakenPanelAllocationSelect')

  function showPanel(allocationId) {
    const params = new URLSearchParams({ v: 'd', m: 'kraken', p: 'krakenPanel', valuation: valuation.value })
    if (allocationId) params.set('allocation', allocationId)
    jeedomUtils.loadPage('index.php?' + params)
  }

  valuation.addEventListener('change', () => showPanel())
  allocation?.addEventListener('change', () => showPanel(allocation.value))
  jeedomUI.setHistoryModalHandler()

  const historySections = panel.querySelectorAll('[data-history]')
  if (typeof Highcharts === 'undefined') {
    panel.querySelectorAll('[data-history-status]').forEach(status => {
      status.textContent = panel.dataset.noCharts
    })
    return
  }

  document.body.addEventListener('jeedom_page_load', function disposeCharts() {
    if (panel.isConnected) return
    Highcharts.charts.forEach(chart => {
      if (chart && panel.contains(chart.renderTo)) chart.destroy()
    })
    document.body.removeEventListener('jeedom_page_load', disposeCharts)
  })

  for (const section of historySections) {
    const commands = Array.from(section.querySelectorAll('[data-history-command]'))
    if (commands.length === 0) continue
    const stacked = section.hasAttribute('data-history-stacked')
    const host = section.querySelector('[data-history-chart]')
    const status = section.querySelector('[data-history-status]')
    let chart
    let request = 0

    async function loadHistory() {
      const current = ++request
      const active = () => current === request && panel.isConnected
      if (chart) {
        chart.destroy()
        chart = null
      }
      host.hidden = true
      status.textContent = panel.dataset.loading
      try {
        const results = await Promise.all(commands.map(command => new Promise((resolve, reject) => {
          jeedom.history.get({
            cmd_id: command.value,
            dateStart: '',
            dateEnd: '',
            addFirstPreviousValue: stacked,
            error: reject,
            success: resolve
          })
        })))
        if (!active()) return
        if (results.some(result => !Array.isArray(result?.data))) throw new Error(panel.dataset.error)
        const populated = results.filter(result => result.data.length > 0)
        if (populated.length === 0) {
          status.textContent = panel.dataset.noData
          return
        }
        const unit = populated[0].unite || ''
        if (populated.some(result => (result.unite || '') !== unit)) throw new Error(panel.dataset.error)
        const series = populated.map(result => ({ name: result.cmd_name, data: result.data }))
        if (stacked) {
          const latestValue = item => {
            for (let index = item.data.length - 1; index >= 0; index--) {
              if (item.data[index][1] !== null) return item.data[index][1]
            }
            return 0
          }
          series.sort((left, right) => latestValue(right) - latestValue(left))
          // Les commandes Jeedom peuvent être historisées à des instants différents.
          const times = Array.from(new Set(series.flatMap(series => series.data.map(point => point[0])))).sort((a, b) => a - b)
          for (const item of series) {
            let index = 0
            let value = null
            item.data = times.map(time => {
              while (index < item.data.length && item.data[index][0] <= time) {
                value = item.data[index++][1]
              }
              return [time, value]
            })
          }
        }
        const emptyNames = results.filter(result => result.data.length === 0).map(result => result.cmd_name)
        status.textContent = emptyNames.length ? panel.dataset.noData + ' ' + emptyNames.join(', ') : ''
        host.hidden = false
        chart = Highcharts.chart(host, {
          chart: { type: stacked ? 'area' : 'line', backgroundColor: 'transparent', zoomType: 'x' },
          title: { text: null },
          credits: { enabled: false },
          legend: { enabled: stacked },
          xAxis: { type: 'datetime' },
          yAxis: { title: { text: unit }, reversedStacks: false },
          tooltip: { shared: stacked, valueSuffix: unit ? ' ' + unit : '' },
          plotOptions: { area: { stacking: 'normal', step: 'left', marker: { enabled: false } } },
          series
        })
      } catch (error) {
        if (active()) status.textContent = error.message || panel.dataset.error
      }
    }

    for (const command of commands) command.addEventListener('change', loadHistory)
    loadHistory()
  }
})()
