(function () {
  'use strict';
  function initPicker(root) {
    const dialog = root.querySelector('.wpie-map-dialog');
    const mapNode = root.querySelector('.wpie-map-canvas');
    const openButton = root.querySelector('.wpie-map-open');
    const closeButton = root.querySelector('.wpie-map-close');
    const status = root.querySelector('.wpie-map-status');
    const locateButton = root.querySelector('.wpie-map-locate');
    const addressInput = root.querySelector('input[name="wpie_fields[address]"]');
    if (!dialog || !mapNode || !openButton || !addressInput || !window.L) return;
    let map = null, marker = null, requestNumber = 0, lastLookupAt = 0, lookupTimer = null, queuedPoint = null;

    function setStatus(message, busy) {
      status.textContent = message;
      status.setAttribute('aria-live', 'polite');
      status.classList.toggle('is-loading', !!busy);
    }
    function readableAddress(data) {
      if (data && typeof data.display_name === 'string' && data.display_name.trim()) {
        return data.display_name.trim();
      }
      const a = data && data.address ? data.address : {};
      return [a.road, a.house_number, a.suburb || a.neighbourhood, a.city || a.town || a.village,
        a.state, a.postcode, a.country].filter(Boolean).join(', ');
    }
    async function resolvePoint(latlng) {
      const currentRequest = requestNumber;
      setStatus('Identificando o endereço do ponto selecionado…', true);
      try {
        const url = new URL('https://nominatim.openstreetmap.org/reverse');
        url.search = new URLSearchParams({
          format: 'jsonv2', lat: String(latlng.lat), lon: String(latlng.lng),
          addressdetails: '1', 'accept-language': 'pt-BR'
        }).toString();
        const response = await fetch(url.toString(), {
          method: 'GET', headers: { 'Accept': 'application/json' }, credentials: 'omit'
        });
        if (!response.ok) throw new Error('O serviço de endereços não respondeu corretamente.');
        const data = await response.json();
        if (currentRequest !== requestNumber) return;
        const address = readableAddress(data);
        if (!address) throw new Error('Não foi encontrado um endereço para este ponto. Tente clicar em uma rua ou local próximo.');
        addressInput.value = address;
        addressInput.dispatchEvent(new Event('input', { bubbles: true }));
        addressInput.dispatchEvent(new Event('change', { bubbles: true }));
        setStatus('Endereço preenchido: ' + address, false);
        if (dialog.open) dialog.close();
      } catch (error) {
        if (currentRequest === requestNumber) setStatus(error.message || 'Não foi possível identificar o endereço. Tente outro ponto.', false);
      }
    }
    function addMarker(latlng) {
      requestNumber++;
      if (marker) marker.setLatLng(latlng);
      else marker = window.L.marker(latlng).addTo(map);
      queuedPoint = latlng;
      if (lookupTimer) window.clearTimeout(lookupTimer);
      const wait = Math.max(0, 1100 - (Date.now() - lastLookupAt));
      lookupTimer = window.setTimeout(function () {
        if (!queuedPoint) return;
        const point = queuedPoint;
        queuedPoint = null;
        lastLookupAt = Date.now();
        resolvePoint(point);
      }, wait);
    }
    function openMap() {
      if (!window.L) { setStatus('O mapa não foi carregado. Atualize a página e tente novamente.', false); return; }
      if (typeof dialog.showModal === 'function') dialog.showModal();
      else dialog.setAttribute('open', '');
      setStatus('Clique no mapa para selecionar o endereço.', false);
      if (!map) {
        map = window.L.map(mapNode, { scrollWheelZoom: true }).setView([-14.2, -51.9], 4);
        window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
          maxZoom: 19,
          attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
        }).addTo(map);
        map.on('click', function (event) { addMarker(event.latlng); });
      }
      window.setTimeout(function () { map.invalidateSize(); }, 100);
    }
    openButton.addEventListener('click', openMap);
    if (locateButton) locateButton.addEventListener('click', function () {
      if (!navigator.geolocation) { setStatus('A localização não está disponível neste navegador.', false); return; }
      setStatus('Obtendo sua localização…', true);
      navigator.geolocation.getCurrentPosition(function (position) {
        const point = [position.coords.latitude, position.coords.longitude];
        map.setView(point, 16);
        setStatus('Agora clique no ponto exato do evento.', false);
      }, function () { setStatus('Não foi possível acessar sua localização. Você ainda pode navegar pelo mapa manualmente.', false); }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 300000 });
    });
    closeButton.addEventListener('click', function () { if (dialog.open) dialog.close(); else dialog.removeAttribute('open'); });
    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', function () {
      requestNumber++;
      if (lookupTimer) window.clearTimeout(lookupTimer);
      lookupTimer = null;
      queuedPoint = null;
    });
  }
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.wpie-address-picker').forEach(initPicker);
  });
})();
