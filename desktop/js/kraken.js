function updateKrakenEquipmentFields() {
  const isValuation = document.getElementById('krakenEquipmentType').value === 'valuation'
  document.getElementById('krakenCredentials').hidden = isValuation
  document.getElementById('krakenValuation').hidden = !isValuation
}

let krakenQuoteRequest = 0

async function loadKrakenQuotes(savedQuote) {
  const request = ++krakenQuoteRequest
  const wallet = document.getElementById('krakenWallet').value
  const select = document.getElementById('krakenQuoteCurrency')
  const status = document.getElementById('krakenQuoteStatus')
  select.options.length = 1
  if (savedQuote) {
    select.add(new Option(savedQuote, savedQuote))
    select.value = savedQuote
  }
  status.textContent = ''

  if (!wallet || document.getElementById('krakenEquipmentType').value !== 'valuation') return

  status.textContent = status.dataset.loading
  try {
    const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
      method: 'POST',
      body: new URLSearchParams({ action: 'getQuoteCurrencies', walletId: wallet })
    })
    if (!response.ok) throw new Error(status.dataset.error)
    const data = await response.json()
    if (request !== krakenQuoteRequest || !select.isConnected) return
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
    if (request === krakenQuoteRequest && select.isConnected) {
      status.textContent = error.message || status.dataset.error
    }
  }
}

document.getElementById('krakenEquipmentType').addEventListener('change', () => {
  updateKrakenEquipmentFields()
  loadKrakenQuotes()
})
document.getElementById('krakenWallet').addEventListener('change', () => loadKrakenQuotes())

function printEqLogic(data) {
  const type = document.getElementById('krakenEquipmentType')
  if (type !== null) {
    type.disabled = Boolean(data.configuration && (data.configuration.walletCredentials || data.configuration.walletId))
    updateKrakenEquipmentFields()
    loadKrakenQuotes(data.configuration && data.configuration.quoteCurrency)
  }
}
