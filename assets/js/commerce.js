(function () {
  const money = cents => new Intl.NumberFormat('pt-BR', {style:'currency',currency:'BRL'}).format(cents/100);
  document.addEventListener('click', event => {
    const button = event.target.closest('.wpie-qty-minus,.wpie-qty-plus');
    if (!button) return;
    const row = button.closest('.wpie-purchase-item');
    const output = row.querySelector('output');
    const input = row.querySelector('input[type=hidden]');
    let quantity = Math.max(0, parseInt(input.value || '0', 10) + (button.classList.contains('wpie-qty-plus') ? 1 : -1));
    quantity = Math.min(20, quantity);
    input.value = String(quantity); output.textContent = String(quantity);
    updateTotal(row.closest('form'));
  });
  function updateTotal(form) {
    if (!form) return;
    let total = 0;
    form.querySelectorAll('.wpie-purchase-item').forEach(row => {
      const qty = parseInt(row.querySelector('input[type=hidden]').value || '0', 10);
      total += qty * parseInt(row.dataset.unit || '0', 10);
    });
    const output = form.querySelector('.wpie-cart-total');
    if (output) output.textContent = money(total);
  }
  function parsePayload(value) {
    try {
      const url = new URL(value);
      const serial = url.searchParams.get('ticket') || url.searchParams.get('wpie_ticket');
      const key = url.searchParams.get('key') || url.searchParams.get('wpie_key');
      return serial && key ? {serial, key} : null;
    } catch (_) { return null; }
  }
  async function validate(value) {
    const result = document.getElementById('wpie-scan-result');
    const payload = parsePayload(value);
    if (!payload || !window.WPIECheckin) { if (result) result.textContent = 'QR Code inválido.'; return; }
    if (result) result.textContent = 'Validando ingresso…';
    try {
      const response = await fetch(WPIECheckin.endpoint, {method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':WPIECheckin.nonce},body:JSON.stringify(payload)});
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Ingresso não autorizado.');
      if (result) result.textContent = 'ENTRADA LIBERADA — ' + data.serial + ' — ' + data.event + ' — ' + data.sector;
    } catch (error) { if (result) result.textContent = 'ENTRADA NEGADA — ' + error.message; }
  }
  document.addEventListener('click', async event => {
    if (event.target.id === 'wpie-validate-manual') {
      const input = document.getElementById('wpie-manual-qr'); if (input) validate(input.value);
    }
    if (event.target.id === 'wpie-start-scan') {
      const video = document.getElementById('wpie-camera');
      if (!video || !('BarcodeDetector' in window)) {
        const result = document.getElementById('wpie-scan-result');
        if (result) result.textContent = 'Leitura pela câmera não suportada neste navegador. Use o campo manual ou outro navegador compatível.';
        return;
      }
      try {
        const stream = await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'}}});
        video.srcObject = stream; await video.play();
        const detector = new BarcodeDetector({formats:['qr_code']});
        const scan = async () => {
          if (video.readyState >= 2) {
            const codes = await detector.detect(video);
            if (codes.length) { stream.getTracks().forEach(track=>track.stop()); validate(codes[0].rawValue); return; }
          }
          if (video.srcObject) requestAnimationFrame(scan);
        };
        scan();
      } catch (error) {
        const result = document.getElementById('wpie-scan-result');
        if (result) result.textContent = 'Não foi possível abrir a câmera: ' + error.message;
      }
    }
  });
})();