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
    const command = section.querySelector('[data-history-command]')
    if (!command) continue
    const host = section.querySelector('[data-history-chart]')
    const status = section.querySelector('[data-history-status]')
    let chart
    let request = 0

    function loadHistory() {
      const current = ++request
      const active = () => current === request && panel.isConnected
      if (chart) {
        chart.destroy()
        chart = null
      }
      host.hidden = true
      status.textContent = panel.dataset.loading
      jeedom.history.get({
        cmd_id: command.value,
        dateStart: '',
        dateEnd: '',
        error: error => {
          if (active()) status.textContent = error.message || panel.dataset.error
        },
        success: result => {
          if (!active()) return
          if (!Array.isArray(result?.data)) {
            status.textContent = panel.dataset.error
            return
          }
          if (result.data.length === 0) {
            status.textContent = panel.dataset.noData
            return
          }
          status.textContent = ''
          host.hidden = false
          const unit = result.unite || ''
          chart = Highcharts.chart(host, {
            chart: { type: 'line', backgroundColor: 'transparent', zoomType: 'x' },
            title: { text: null },
            credits: { enabled: false },
            legend: { enabled: false },
            xAxis: { type: 'datetime' },
            yAxis: { title: { text: unit } },
            tooltip: { valueSuffix: unit ? ' ' + unit : '' },
            series: [{ name: result.cmd_name, data: result.data }]
          })
        }
      })
    }

    command.addEventListener('change', loadHistory)
    loadHistory()
  }
})()
