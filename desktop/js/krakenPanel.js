;(function () {
  const panel = document.getElementById('krakenPanel')
  const valuation = panel.querySelector('#krakenPanelValuation')
  const allocation = panel.querySelector('#krakenPanelAllocationSelect')
  const tax = panel.querySelector('#krakenPanelTax')

  if (tax) {
    const form = tax.querySelector('[data-tax-form]')
    if (form) {
      const status = tax.querySelector('[data-tax-status]')
      const progress = tax.querySelector('[data-tax-progress]')
      const wallet = tax.querySelector('#krakenTaxWallet')
      const exclusive = tax.querySelector('#krakenTaxExclusive')
      const savedEquipment = tax.querySelector('#krakenTaxSavedEquipment')
      const button = form.querySelector('button')
      const results = tax.querySelector('[data-tax-results]')
      const years = tax.querySelector('[data-tax-years]')
      const openingBasis = tax.querySelector('[data-tax-opening-basis]')
      const marginNote = tax.querySelector('[data-tax-margin]')
      const problems = tax.querySelector('[data-tax-problems]')
      const problemRows = tax.querySelector('[data-tax-problems-rows]')
      const problemTable = tax.querySelector('[data-tax-problems-table]')
      const noProblems = tax.querySelector('[data-tax-problems-empty]')
      const stakingTransfers = tax.querySelector('[data-tax-staking-transfers]')
      const stakingTransferRows = tax.querySelector('[data-tax-staking-transfers-rows]')
      const stakingTransferTable = tax.querySelector('[data-tax-staking-transfers-table]')
      const noStakingTransfers = tax.querySelector('[data-tax-staking-transfers-empty]')
      const delisting = tax.querySelector('[data-tax-delisting]')
      const delistingRows = tax.querySelector('[data-tax-delisting-rows]')
      const delistingTable = tax.querySelector('[data-tax-delisting-table]')
      const noDelisting = tax.querySelector('[data-tax-delisting-empty]')
      const portfolio = tax.querySelector('[data-tax-portfolio]')
      const cryptoTransfers = tax.querySelector('[data-tax-crypto-transfers]')
      const transferRows = tax.querySelector('[data-tax-crypto-transfers-rows]')
      const transferTable = tax.querySelector('[data-tax-crypto-transfers-table]')
      const noTransfers = tax.querySelector('[data-tax-crypto-transfers-empty]')
      const details = tax.querySelector('[data-tax-details]')
      const template = tax.querySelector('[data-tax-detail-template]')
      const format = new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
      const money = value => Number.isFinite(value) ? format.format(value) : tax.dataset.unavailable
      const quantity = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 20 })
      const yearLabel = row => row.year + (row.provisional ? ` (${tax.dataset.provisional})` : '')
      let request = 0
      let savedLoadRequest = 0
      let savedReport = null
      let savedLoadFailed = false
      let calculating = false

      function appendRow(table, values) {
        const row = table.insertRow()
        for (const value of values) row.insertCell().textContent = value
      }

      function problemAmounts(problem, field) {
        return problem.movements
          ?.filter(movement => typeof movement[field] === 'string')
          .map(movement => `${quantity.format(movement[field])} ${movement.asset}`)
          .join(' ; ') || '—'
      }

      function setCalculating(active) {
        button.disabled = active
        progress.hidden = !active
        wallet.disabled = active
        exclusive.disabled = active || Boolean(savedEquipment?.value)
        if (savedEquipment) savedEquipment.disabled = active
      }

      const storageKey = () => `kraken.taxReport:${wallet.value}:${exclusive.checked ? '1' : '0'}`
        + (savedEquipment?.value ? `:${savedEquipment.value}` : '')

      async function queryJob(action, jobId) {
        const body = new URLSearchParams({
          action, walletId: wallet.value, exclusive: exclusive.checked ? '1' : '0'
        })
        if (action === 'startAnnualTaxReportForEquipment' && savedEquipment?.value) {
          body.set('equipmentId', savedEquipment.value)
        }
        if (jobId) body.set('jobId', jobId)
        const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', { method: 'POST', body })
        if (!response.ok) throw new Error(tax.dataset.error)
        const data = await response.json()
        if (data?.state !== 'ok') {
          const message = typeof data?.result === 'string'
            ? new DOMParser().parseFromString(data.result, 'text/html').body.textContent.trim()
            : ''
          const error = new Error(message || tax.dataset.error)
          error.code = data?.code
          throw error
        }
        if (action === 'getAnnualTaxReportStatus' && !jobId && data.result === null) return null
        if (typeof data.result?.jobId !== 'string' || !['pending', 'running', 'done', 'error'].includes(data.result.status)) {
          throw new Error(tax.dataset.error)
        }
        return data.result
      }

      function renderCryptoCredits(name, credits) {
        const section = tax.querySelector(`[data-tax-${name}]`)
        const rows = tax.querySelector(`[data-tax-${name}-rows]`)
        rows.replaceChildren()
        section.hidden = !Array.isArray(credits)
        if (!section.hidden) {
          tax.querySelector(`[data-tax-${name}-empty]`).hidden = credits.length !== 0
          tax.querySelector(`[data-tax-${name}-table]`).hidden = credits.length === 0
          for (const credit of credits) {
            appendRow(rows, [yearLabel(credit), credit.asset, credit.count, quantity.format(credit.amount)])
          }
        }
      }

      function renderReport(report, saved = false) {
        years.replaceChildren()
        openingBasis.hidden = !report.openingBasisReason
        openingBasis.textContent = openingBasis.hidden ? '' : `${tax.dataset.openingBasis} — ${report.openingBasisReason}`
        marginNote.hidden = report.marginReconciled !== true
        renderCryptoCredits('staking-rewards', report.stakingRewards)
        renderCryptoCredits('airdrops', report.airdrops)
        const marginSummary = tax.querySelector('[data-tax-margin-summary]')
        const marginRows = tax.querySelector('[data-tax-margin-summary-rows]')
        marginRows.replaceChildren()
        marginSummary.hidden = !Array.isArray(report.marginSummary) || report.marginSummary.length === 0
        if (!marginSummary.hidden) {
          for (const margin of report.marginSummary) {
            appendRow(marginRows, [yearLabel(margin), margin.asset, margin.count,
              ...['gross', 'fees', 'rollover', 'net'].map(key => quantity.format(margin[key]))])
          }
        }
        stakingTransferRows.replaceChildren()
        stakingTransfers.hidden = !Array.isArray(report.stakingTransfers)
        if (!stakingTransfers.hidden) {
          const transfers = report.stakingTransfers
          noStakingTransfers.hidden = transfers.length !== 0
          stakingTransferTable.hidden = transfers.length === 0
          for (const transfer of transfers) {
            appendRow(stakingTransferRows, [transfer.date, transfer.asset, quantity.format(transfer.amount),
              transfer.debitAsset ?? transfer.spotAsset, transfer.creditAsset ?? transfer.stakedAsset])
          }
        }
        delistingRows.replaceChildren()
        delisting.hidden = !Array.isArray(report.delistingConversions)
        if (!delisting.hidden) {
          noDelisting.hidden = report.delistingConversions.length !== 0
          delistingTable.hidden = report.delistingConversions.length === 0
          for (const conversion of report.delistingConversions) {
            appendRow(delistingRows, [conversion.date, conversion.debitAsset, quantity.format(conversion.debitAmount),
              conversion.creditAsset, quantity.format(conversion.creditAmount)])
          }
        }
        const fiscalReview = tax.querySelector('[data-tax-fiscal-review]')
        const fiscalReviewRows = tax.querySelector('[data-tax-fiscal-review-rows]')
        fiscalReviewRows.replaceChildren()
        fiscalReview.hidden = !Array.isArray(report.fiscalReview) || report.fiscalReview.length === 0
        if (!fiscalReview.hidden) {
          for (const operation of report.fiscalReview) {
            appendRow(fiscalReviewRows, [operation.date, operation.asset, problemAmounts(operation, 'amount'),
              problemAmounts(operation, 'fee'), operation.reason])
          }
        }
        problemRows.replaceChildren()
        problems.hidden = !Array.isArray(report.problemTransactions)
        if (!problems.hidden) {
          noProblems.hidden = report.problemTransactions.length !== 0
          problemTable.hidden = report.problemTransactions.length === 0
          for (const problem of report.problemTransactions) {
            appendRow(problemRows, [problem.date, problem.source, problem.type, problem.asset,
              problemAmounts(problem, 'amount'), problemAmounts(problem, 'fee'), problem.reason, problem.details || '—'])
          }
        }
        portfolio.replaceChildren()
        details.replaceChildren()
        transferRows.replaceChildren()
        cryptoTransfers.hidden = !Array.isArray(report.cryptoTransfers)
        if (!cryptoTransfers.hidden) {
          noTransfers.hidden = report.cryptoTransfers.length !== 0
          transferTable.hidden = report.cryptoTransfers.length === 0
          for (const transfer of report.cryptoTransfers) {
            appendRow(transferRows, [transfer.date, cryptoTransfers.dataset[transfer.type], transfer.asset,
              quantity.format(transfer.amount), quantity.format(transfer.fee)])
          }
        }
        for (const year of report.years) {
          const label = yearLabel(year)
          const historical = year.status === 'historical'
          const reason = year.reason === report.openingBasisReason ? null : year.reason
          const portfolioLabel = historical && reason ? `${label} — ${reason}` : label
          let value = year.value === null && year.valueReason ? `${tax.dataset.unavailable} — ${year.valueReason}` : money(year.value)
          if (year.missingRates?.length) {
            const estimate = year.partialValue === null ? tax.dataset.unavailable : `${tax.dataset.partialValue} : ${money(year.partialValue)}`
            value = `${estimate} — ${tax.dataset.missingRates} : ${year.missingRates.join(', ')}`
          }
          if (year.valueSource === 'chart' && (year.value !== null || year.partialValue !== null)) {
            value += ` (${tax.dataset.chartSource})`
          }
          appendRow(portfolio, [portfolioLabel, money(year.deposits), money(year.withdrawals), money(year.deposits - year.withdrawals),
            money(year.purchases), money(year.proceeds), historical ? tax.dataset.beforeTaxRegime : money(year.basis), value])
          if (historical) continue
          const outcome = !year.sales.length && (year.status === 'noSales' || year.status === 'incomplete')
            ? tax.dataset.noSales
            : tax.dataset[year.status] || tax.dataset.error
          appendRow(years, [label, money(year.proceeds), money(year.fees), money(year.recovered), money(year.gain),
            reason ? `${outcome} — ${reason}` : outcome])
          if (year.sales.length === 0) continue
          const detail = document.createElement('details')
          const summary = document.createElement('summary')
          summary.textContent = label
          const scroll = document.createElement('div')
          scroll.className = 'table-responsive'
          const table = template.cloneNode(true)
          table.removeAttribute('data-tax-detail-template')
          table.hidden = false
          for (const sale of year.sales) {
            appendRow(table.tBodies[0], [sale.date, sale.asset, ...['gross', 'fee', 'net', 'portfolio', 'basis', 'recovered', 'gain']
              .map(key => money(sale[key]))])
          }
          scroll.append(table)
          detail.append(summary, scroll)
          details.append(detail)
        }
        status.textContent = `${saved ? tax.dataset.saved : tax.dataset.asOf} ${report.asOf} (Europe/Paris)`
        results.hidden = false
      }

      async function loadSavedReport() {
        if (!savedEquipment || !savedEquipment.value) return
        const current = ++savedLoadRequest
        const selectedEquipment = savedEquipment.value
        savedReport = null
        savedLoadFailed = false
        status.textContent = tax.dataset.savedLoading
        try {
          const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
            method: 'POST',
            body: new URLSearchParams({ action: 'getSavedAnnualTaxReport', equipmentId: selectedEquipment })
          })
          if (!response.ok) throw new Error(tax.dataset.error)
          const data = await response.json()
          if (current !== savedLoadRequest || savedEquipment.value !== selectedEquipment || !panel.isConnected) return
          if (data?.state !== 'ok') throw new Error(tax.dataset.error)
          if (data.result === null) {
            results.hidden = true
            status.textContent = tax.dataset.noSaved
            return
          }
          if (typeof data.result?.asOf !== 'string' || !Array.isArray(data.result.years)) {
            throw new Error(tax.dataset.error)
          }
          savedReport = data.result
          renderReport(savedReport, true)
        } catch (error) {
          if (current === savedLoadRequest && savedEquipment.value === selectedEquipment && panel.isConnected) {
            savedLoadFailed = true
            results.hidden = true
            status.textContent = error.message || tax.dataset.error
          }
        }
      }

      form.addEventListener('change', () => {
        if (calculating) return
        request++
        setCalculating(false)
        results.hidden = true
        status.textContent = ''
        if (savedEquipment?.value) {
          savedReport = null
          loadSavedReport()
        }
        resume()
      })

      function syncSavedEquipment() {
        if (!savedEquipment) return
        const selected = savedEquipment.options[savedEquipment.selectedIndex]
        const hasSavedEquipment = Boolean(savedEquipment.value)
        exclusive.checked = hasSavedEquipment && selected.dataset.exclusive === '1'
        exclusive.disabled = hasSavedEquipment
        button.textContent = hasSavedEquipment ? button.dataset.taxRecalculateSaved : button.dataset.taxCalculateTemporary
      }

      function filterSavedEquipments() {
        if (!savedEquipment) return
        const options = Array.from(savedEquipment.options)
        for (const option of options) {
          option.hidden = Boolean(option.value && option.dataset.walletId !== wallet.value)
        }
        const current = options.find(option => option.value === savedEquipment.value)
        if (current?.hidden) {
          const replacement = options.find(option => option.value && !option.hidden)
          savedEquipment.value = replacement?.value || ''
        }
        syncSavedEquipment()
      }

      wallet.addEventListener('change', () => {
        filterSavedEquipments()
      })
      savedEquipment?.addEventListener('change', () => {
        syncSavedEquipment()
      })

      form.addEventListener('submit', async event => {
        event.preventDefault()
        await followReport()
      })

      async function followReport(initialJob) {
        if (calculating) return
        savedLoadRequest++
        calculating = true
        const current = ++request
        setCalculating(true)
        results.hidden = true
        status.textContent = tax.dataset.loading
        try {
          const key = storageKey()
          const isSavedReport = initialJob?.saved === true
          const savedJobId = isSavedReport ? null : sessionStorage.getItem(key)
          let job = initialJob
          if (isSavedReport) {
            job = initialJob
          } else if (job) {
            sessionStorage.setItem(key, job.jobId)
          } else if (savedJobId) {
            try {
              job = await queryJob('getAnnualTaxReportStatus', savedJobId)
            } catch (error) {
              if (error.code !== 410) throw error
              sessionStorage.removeItem(key)
              job = await queryJob(savedEquipment?.value ? 'startAnnualTaxReportForEquipment' : 'startAnnualTaxReport')
            }
          } else {
            job = await queryJob(savedEquipment?.value ? 'startAnnualTaxReportForEquipment' : 'startAnnualTaxReport')
          }
          if (!isSavedReport) sessionStorage.setItem(key, job.jobId)
          while (job.status === 'pending' || job.status === 'running') {
            if (current !== request || !panel.isConnected) return
            const message = job.status === 'pending' ? tax.dataset.queued
              : (typeof job.progress === 'string' && job.progress ? job.progress : tax.dataset.following)
            if (status.textContent !== message) status.textContent = message
            await new Promise(resolve => setTimeout(resolve, 2000))
            if (current !== request || !panel.isConnected) return
            job = await queryJob('getAnnualTaxReportStatus', job.jobId)
          }
          if (current !== request || !panel.isConnected) return
          if (job.status === 'error') {
            sessionStorage.removeItem(key)
            throw new Error(job.error || tax.dataset.error)
          }
          const report = job.report
          if (typeof report?.asOf !== 'string' || !Array.isArray(report.years)) {
            throw new Error(tax.dataset.error)
          }
          renderReport(report, Boolean(savedEquipment?.value))
          savedReport = savedEquipment?.value ? report : null
          if (!isSavedReport) sessionStorage.removeItem(key)
        } catch (error) {
          if (current === request && panel.isConnected) status.textContent = error.message || tax.dataset.error
        } finally {
          if (current === request) {
            calculating = false
            setCalculating(false)
          }
        }
      }

      async function resume() {
        const current = request
        const key = storageKey()
        try {
          const savedJobId = sessionStorage.getItem(key)
          let job = await queryJob('getAnnualTaxReportStatus', savedJobId)
          while (current === request && panel.isConnected && !calculating && job) {
            const expectedEquipment = savedEquipment?.value || null
            if (savedJobId || (job.exclusive === exclusive.checked
              && (job.taxReportEquipmentId ?? null) === (expectedEquipment === null ? null : Number(expectedEquipment)))) {
              await followReport(job)
              return
            }
            progress.hidden = false
            status.textContent = tax.dataset.otherScope
            await new Promise(resolve => setTimeout(resolve, 2000))
            if (current !== request || !panel.isConnected || calculating) return
            job = await queryJob('getAnnualTaxReportStatus')
          }
          if (current === request && panel.isConnected && !calculating) {
            progress.hidden = true
            if (savedEquipment?.value) {
              if (savedReport) {
                renderReport(savedReport, true)
              } else if (!savedLoadFailed) {
                results.hidden = true
                status.textContent = tax.dataset.noSaved
              }
            } else {
              status.textContent = ''
            }
          }
        } catch (error) {
          if (current === request && panel.isConnected && !calculating) {
            if (error.code === 410) sessionStorage.removeItem(key)
            progress.hidden = true
            status.textContent = error.message || tax.dataset.error
          }
        }
      }

      filterSavedEquipments()
      loadSavedReport()
      resume()
    }
  }

  function showPanel(allocationId) {
    const params = new URLSearchParams({ v: 'd', m: 'kraken', p: 'krakenPanel', valuation: valuation.value })
    if (allocationId) params.set('allocation', allocationId)
    jeedomUtils.loadPage('index.php?' + params)
  }

  valuation?.addEventListener('change', () => showPanel())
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
