;(function () {
  const type = document.getElementById('krakenEquipmentType')
  const wallet = document.getElementById('krakenWallet')
  const credentials = document.getElementById('krakenCredentials')
  const valuation = document.getElementById('krakenValuation')
  const allocation = document.getElementById('krakenAllocation')
  const sortAssetCommands = document.getElementById('krakenSortAssetCommands')
  const select = document.getElementById('krakenQuoteCurrency')
  const status = document.getElementById('krakenQuoteStatus')
  const prices = document.getElementById('krakenPrices')
  const taxReport = document.getElementById('krakenTaxReport')
  const autoRefresh = document.getElementById('krakenAutoRefreshGroup')
  const priceCurrency = document.getElementById('krakenPriceCurrency')
  const priceCurrencyStatus = document.getElementById('krakenPriceCurrencyStatus')
  const priceCommandControls = document.getElementById('krakenPriceCommandControls')
  const priceCommandStatus = document.getElementById('krakenPriceCommandStatus')
  const addPriceCommand = document.getElementById('krakenAddPriceCommand')
  const table = document.getElementById('table_cmd')
  const commandRow = document.getElementById('krakenCommandRow')
  const currencyNamesUnavailable = '{{Libellés Kraken indisponibles. Seuls les codes sont affichés.}}'
  const pricePrefix = 'price:'
  const commandTypeLabels = new Map([
    ['action/other', '{{Action / Défaut}}'],
    ['info/numeric', '{{Info / Numérique}}'],
    ['info/string', '{{Info / Autre}}']
  ])
  let quoteRequest = 0
  let marketRequest = 0
  let assetRequest = 0

  function currencyLabel(symbol, names) {
    const name = names?.[symbol]
    return typeof name === 'string' && name !== symbol ? `${symbol} - ${name}` : symbol
  }

  function hasCurrencyResult(data) {
    const result = data?.result
    return data?.state === 'ok' && Array.isArray(result?.symbols)
      && (result.names === null || (typeof result.names === 'object' && !Array.isArray(result.names)))
  }

  function updateEquipmentFields() {
    const isValuation = type.value === 'valuation'
    const isPriceTracker = type.value === 'prices'
    const isTaxReport = type.value === 'taxReport'
    credentials.hidden = type.value !== 'wallet'
    valuation.hidden = !isValuation
    allocation.hidden = type.value !== 'allocation'
    sortAssetCommands.hidden = !isValuation && type.value !== 'allocation'
    prices.hidden = !isPriceTracker
    taxReport.hidden = !isTaxReport
    autoRefresh.hidden = isTaxReport
    priceCommandControls.hidden = !isPriceTracker
    document.getElementById('krakenAutomaticCommandHelp').hidden = isPriceTracker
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
      const maxAttempts = 5
      for (let attempt = 0; attempt < maxAttempts; attempt++) {
        const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
          method: 'POST',
          body: new URLSearchParams({ action: 'getQuoteCurrencies', walletId: wallet.value })
        })
        if (!response.ok) throw new Error(status.dataset.error)
        data = await response.json()
        if (request !== quoteRequest || !select.isConnected) return
        if (hasCurrencyResult(data)) break

        const errorMessage = typeof data.result === 'string'
          ? new DOMParser().parseFromString(data.result, 'text/html').body.textContent.trim()
          : status.dataset.error
        if (!/actualisation Kraken est déjà en cours/i.test(errorMessage) || attempt === maxAttempts - 1) {
          throw new Error(errorMessage || status.dataset.error)
        }
        status.textContent = status.dataset.busy
        await new Promise(resolve => setTimeout(resolve, 500 * (2 ** attempt)))
      }
      const { symbols, names } = data.result
      const quotes = new Set(symbols)
      if (savedQuote) quotes.add(savedQuote)
      select.options.length = 1
      for (const symbol of Array.from(quotes).sort()) {
        select.add(new Option(currencyLabel(symbol, names), symbol))
      }
      select.value = savedQuote || ''
      status.textContent = symbols.length === 0 ? status.dataset.empty : (names === null ? currencyNamesUnavailable : '')
    } catch (error) {
      if (request === quoteRequest && select.isConnected) {
        status.textContent = error.message || status.dataset.error
      }
    }
  }

  async function fetchMarketCurrencies(currency = '') {
    const error = '{{Impossible de charger les marchés Kraken.}}'
    const response = await fetch('plugins/kraken/core/ajax/kraken.ajax.php', {
      method: 'POST',
      body: new URLSearchParams({ action: 'getMarketCurrencies', currency })
    })
    if (!response.ok) throw new Error(error)
    const data = await response.json()
    if (hasCurrencyResult(data)) return data.result
    const message = typeof data.result === 'string'
      ? new DOMParser().parseFromString(data.result, 'text/html').body.textContent.trim()
      : ''
    throw new Error(message || error)
  }

  async function loadPriceCurrencies(savedCurrency) {
    const request = ++marketRequest
    priceCurrency.options.length = 1
    if (savedCurrency) {
      priceCurrency.add(new Option(savedCurrency, savedCurrency, true, true))
    }
    priceCurrencyStatus.textContent = ''
    resetPriceCommandPicker()
    if (type.value !== 'prices') return

    priceCurrencyStatus.textContent = '{{Chargement des devises disponibles…}}'
    try {
      const { symbols, names } = await fetchMarketCurrencies()
      if (request !== marketRequest || !priceCurrency.isConnected) return
      const selected = priceCurrency.value
      priceCurrency.options.length = 1
      for (const symbol of Array.from(new Set([...symbols, selected].filter(Boolean))).sort()) {
        priceCurrency.add(new Option(currencyLabel(symbol, names), symbol))
      }
      priceCurrency.value = selected
      priceCurrencyStatus.textContent = names === null ? currencyNamesUnavailable : ''
    } catch (error) {
      if (request === marketRequest && priceCurrency.isConnected) priceCurrencyStatus.textContent = error.message
    }
  }

  function resetPriceCommandPicker() {
    assetRequest++
    priceCommandStatus.textContent = ''
    addPriceCommand.disabled = false
  }

  function trackedPrices() {
    return new Set(Array.from(table.querySelectorAll('.kraken-price-command [data-l1key="logicalId"]'), field => field.value))
  }

  addPriceCommand.addEventListener('click', async () => {
    const currency = priceCurrency.value
    if (!currency) {
      priceCommandStatus.textContent = '{{Choisissez une devise de référence dans l’onglet Équipement.}}'
      return
    }
    const request = ++assetRequest
    const isCurrent = () => request === assetRequest && addPriceCommand.isConnected
    addPriceCommand.disabled = true
    priceCommandStatus.textContent = '{{Chargement des actifs disponibles…}}'
    try {
      const { symbols, names } = await fetchMarketCurrencies(currency)
      if (!isCurrent()) return
      const tracked = trackedPrices()
      const choices = symbols.filter(symbol => !tracked.has(pricePrefix + symbol))
      if (choices.length === 0) {
        priceCommandStatus.textContent = '{{Aucun autre actif disponible pour cette devise.}}'
        return
      }
      priceCommandStatus.textContent = names === null ? currencyNamesUnavailable : ''
      jeeDialog.prompt({
        title: '{{Choisir un actif à suivre}}',
        inputType: 'select',
        inputOptions: choices.map(symbol => ({ text: currencyLabel(symbol, names), value: symbol }))
      }, symbol => {
        if (!symbol || !isCurrent() || trackedPrices().has(pricePrefix + symbol)) return
        window.addCmdToTable({
          logicalId: pricePrefix + symbol,
          name: '{{Cours}} ' + symbol,
          type: 'info',
          subType: 'numeric',
          isVisible: 1,
          isHistorized: 1
        })
        jeeFrontEnd.modifyWithoutSave = true
        window.modifyWithoutSave = true
      })
    } catch (error) {
      if (isCurrent()) priceCommandStatus.textContent = error.message
    } finally {
      if (isCurrent()) addPriceCommand.disabled = false
    }
  })

  window.addCmdToTable = function (command) {
    const row = commandRow.content.firstElementChild.cloneNode(true)
    const isPriceCommand = command.logicalId?.startsWith(pricePrefix)
    const isInfo = command.type === 'info'
    row.classList.toggle('kraken-price-command', Boolean(isPriceCommand))
    row.querySelector('.kraken-command-type').textContent =
      commandTypeLabels.get(`${command.type}/${command.subType}`) ?? `${command.type} / ${command.subType}`
    row.querySelector('.kraken-command-logical-id').textContent = command.logicalId
    if (!isInfo || isPriceCommand) row.querySelector('[data-l1key="unite"]').remove()
    if (!isInfo) row.querySelector('.kraken-command-history').remove()
    if (!isPriceCommand) row.querySelector('[data-action="remove"]').remove()
    table.tBodies[0].appendChild(row)
    row.setJeeValues(command, '.cmdAttr')
    if (command.id) {
      row.dataset.cmd_id = command.id
      row.querySelector('.kraken-command-saved-actions').classList.remove('hidden')
    }
  }

  type.addEventListener('change', () => {
    if (type.value === 'prices') {
      wallet.value = ''
      document.getElementById('krakenSourceValuation').value = ''
    } else {
      table.querySelectorAll('.kraken-price-command').forEach(row => row.remove())
    }
    updateEquipmentFields()
    loadQuotes()
    loadPriceCurrencies()
  })
  wallet.addEventListener('change', () => loadQuotes())
  priceCurrency.addEventListener('change', resetPriceCommandPicker)

  document.getElementById('krakenAddEquipment').addEventListener('click', () => {
    const form = document.querySelector('.eqLogic')
    form.querySelectorAll('.eqLogicAttr').jeeValue('')
    form.querySelector('[data-l1key="isEnable"]').checked = true
    table.querySelectorAll('.cmd').forEach(command => command.remove())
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
    type.disabled = Boolean(configuration && (configuration.walletCredentials || configuration.walletId
      || configuration.taxWalletId || configuration.valuationId || configuration.priceCurrency))
    updateEquipmentFields()
    loadQuotes(configuration && configuration.quoteCurrency)
    loadPriceCurrencies(configuration && configuration.priceCurrency)
  }
})()
