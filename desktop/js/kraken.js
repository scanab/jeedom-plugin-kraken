;(function () {
  const type = document.getElementById('krakenEquipmentType')
  const wallet = document.getElementById('krakenWallet')
  const credentials = document.getElementById('krakenCredentials')
  const valuation = document.getElementById('krakenValuation')
  const select = document.getElementById('krakenQuoteCurrency')
  const status = document.getElementById('krakenQuoteStatus')
  let quoteRequest = 0

  function updateEquipmentFields() {
    const isValuation = type.value === 'valuation'
    credentials.hidden = isValuation
    valuation.hidden = !isValuation
  }

  async function loadQuotes(savedQuote) {
    const request = ++quoteRequest
    select.options.length = 1
    if (savedQuote) {
      select.add(new Option(savedQuote, savedQuote))
      select.value = savedQuote
    }
    status.textContent = ''

    if (!wallet.value || type.value !== 'valuation') return

    status.textContent = status.dataset.loading
    try {
      const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
        method: 'POST',
        body: new URLSearchParams({ action: 'getQuoteCurrencies', walletId: wallet.value })
      })
      if (!response.ok) throw new Error(status.dataset.error)
      const data = await response.json()
      if (request !== quoteRequest || !select.isConnected) return
      if (data.state !== 'ok' || !Array.isArray(data.result)) {
        throw new Error(typeof data.result === 'string' ? data.result : status.dataset.error)
      }

      const quotes = new Set(data.result)
      if (savedQuote) quotes.add(savedQuote)
      select.options.length = 1
      for (const symbol of Array.from(quotes).sort()) {
        select.add(new Option(symbol, symbol))
      }
      select.value = savedQuote || ''
      status.textContent = data.result.length === 0 ? status.dataset.empty : ''
    } catch (error) {
      if (request === quoteRequest && select.isConnected) {
        status.textContent = error.message || status.dataset.error
      }
    }
  }

  type.addEventListener('change', () => {
    updateEquipmentFields()
    loadQuotes()
  })
  wallet.addEventListener('change', () => loadQuotes())

  window.printEqLogic = function (data) {
    const configuration = data.configuration
    type.disabled = Boolean(configuration && (configuration.walletCredentials || configuration.walletId))
    updateEquipmentFields()
    loadQuotes(configuration && configuration.quoteCurrency)
  }
})()
