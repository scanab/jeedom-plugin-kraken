;(function () {
  const type = document.getElementById('krakenEquipmentType')
  const wallet = document.getElementById('krakenWallet')
  const credentials = document.getElementById('krakenCredentials')
  const valuation = document.getElementById('krakenValuation')
  const allocation = document.getElementById('krakenAllocation')
  const sortAssetCommands = document.getElementById('krakenSortAssetCommands')
  const select = document.getElementById('krakenQuoteCurrency')
  const status = document.getElementById('krakenQuoteStatus')
  let quoteRequest = 0

  function updateEquipmentFields() {
    const isValuation = type.value === 'valuation'
    credentials.hidden = type.value !== 'wallet'
    valuation.hidden = !isValuation
    allocation.hidden = type.value !== 'allocation'
    sortAssetCommands.hidden = !isValuation && type.value !== 'allocation'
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
      let data
      for (let attempt = 0; attempt < 5; attempt++) {
        const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
          method: 'POST',
          body: new URLSearchParams({ action: 'getQuoteCurrencies', walletId: wallet.value })
        })
        if (!response.ok) throw new Error(status.dataset.error)
        data = await response.json()
        if (request !== quoteRequest || !select.isConnected) return
        if (data.state === 'ok' && Array.isArray(data.result)) break

        const errorMessage = typeof data.result === 'string'
          ? new DOMParser().parseFromString(data.result, 'text/html').body.textContent.trim()
          : status.dataset.error
        if (!/actualisation Kraken est déjà en cours/i.test(errorMessage) || attempt === 4) {
          throw new Error(errorMessage || status.dataset.error)
        }
        status.textContent = status.dataset.busy
        await new Promise(resolve => setTimeout(resolve, 500 * (2 ** attempt)))
      }
      if (data.state !== 'ok' || !Array.isArray(data.result)) throw new Error(status.dataset.error)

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

  document.getElementById('krakenAddEquipment').addEventListener('click', () => {
    const form = document.querySelector('.eqLogic')
    form.querySelectorAll('.eqLogicAttr').jeeValue('')
    form.querySelector('[data-l1key="isEnable"]').checked = true
    document.getElementById('table_cmd').querySelectorAll('.cmd').forEach(command => command.remove())
    document.querySelectorAll('.eqLogicThumbnailDisplay').forEach(element => { element.style.display = 'none' })
    form.style.display = ''
    form.querySelector('a[href="#eqlogictab"]').click()
    window.printEqLogic({ configuration: {} })
  })

  window.printEqLogic = function (data) {
    const configuration = data.configuration
    if (configuration && !configuration.equipmentType && configuration.walletCredentials) {
      type.value = 'wallet'
    }
    type.disabled = Boolean(configuration && (configuration.walletCredentials || configuration.walletId || configuration.valuationId))
    updateEquipmentFields()
    loadQuotes(configuration && configuration.quoteCurrency)
  }
})()
