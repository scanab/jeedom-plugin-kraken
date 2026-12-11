function updateKrakenEquipmentFields() {
  const isValuation = document.getElementById('krakenEquipmentType').value === 'valuation'
  document.getElementById('krakenCredentials').hidden = isValuation
  document.getElementById('krakenValuation').hidden = !isValuation
}

document.getElementById('krakenEquipmentType').addEventListener('change', updateKrakenEquipmentFields)

function printEqLogic(data) {
  const type = document.getElementById('krakenEquipmentType')
  if (type !== null) {
    type.disabled = Boolean(data.configuration && (data.configuration.walletCredentials || data.configuration.walletId))
    updateKrakenEquipmentFields()
  }
}
