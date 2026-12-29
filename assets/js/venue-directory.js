(function () {
  'use strict';
  document.querySelectorAll('.wpie-submission[data-venue-ajax]').forEach(function (form) {
    const input = form.querySelector('#wpie-event-venue');
    const list = form.querySelector('#wpie-venue-suggestions');
    const toggle = form.querySelector('.wpie-venue-save-toggle');
    const panel = form.querySelector('.wpie-venue-save-panel');
    const address = form.querySelector('#wpie-venue-address');
    const save = form.querySelector('.wpie-venue-save');
    const feedback = form.querySelector('.wpie-venue-feedback');
    if (!input || !list || !toggle || !panel || !address || !save) return;
    const ajaxUrl = form.dataset.venueAjax;
    const nonce = form.dataset.venueNonce;
    let timer = null;
    let lastTerm = '';
    function request(action, data) {
      const body = new URLSearchParams(Object.assign({ action: action, nonce: nonce }, data || {}));
      return fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() })
        .then(function (response) { return response.json(); });
    }
    input.addEventListener('input', function () {
      const term = input.value.trim();
      if (term.length < 2 || term === lastTerm) return;
      window.clearTimeout(timer);
      timer = window.setTimeout(function () {
        lastTerm = term;
        request('wpie_venue_search', { term: term }).then(function (result) {
          if (!result || !result.success || input.value.trim() !== term) return;
          list.replaceChildren();
          (result.data || []).forEach(function (venue) {
            const option = document.createElement('option');
            option.value = venue.name;
            option.label = venue.address ? venue.name + ' — ' + venue.address : venue.name;
            option.dataset.address = venue.address || '';
            list.appendChild(option);
          });
        }).catch(function () {});
      }, 300);
    });
    input.addEventListener('change', function () {
      const option = Array.from(list.options).find(function (item) { return item.value === input.value; });
      if (option && option.dataset.address) {
        address.value = option.dataset.address;
        const eventAddress = form.querySelector('#wpie-event-address');
        if (eventAddress) { eventAddress.value = option.dataset.address; eventAddress.dispatchEvent(new Event('input', { bubbles: true })); }
      }
    });
    toggle.addEventListener('click', function () {
      const opening = panel.hidden;
      panel.hidden = !opening;
      toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) {
        const existingAddress = form.querySelector('#wpie-event-address');
        if (!address.value && existingAddress) address.value = existingAddress.value;
        address.focus();
      }
    });
    save.addEventListener('click', function () {
      const name = input.value.trim();
      const locationAddress = address.value.trim();
      if (name.length < 2 || locationAddress.length < 5) {
        feedback.textContent = 'Informe o nome e o endereço completo do local.';
        return;
      }
      save.disabled = true;
      feedback.textContent = 'Salvando local…';
      request('wpie_venue_save', { name: name, address: locationAddress }).then(function (result) {
        if (!result || !result.success) throw new Error(result && result.data && result.data.message ? result.data.message : 'Não foi possível salvar o local.');
        input.value = result.data.name;
        const existingAddress = form.querySelector('#wpie-event-address');
        if (existingAddress) { existingAddress.value = result.data.address; existingAddress.dispatchEvent(new Event('input', { bubbles: true })); }
        feedback.textContent = result.data.message;
        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
      }).catch(function (error) {
        feedback.textContent = error.message || 'Falha ao salvar o local.';
      }).finally(function () { save.disabled = false; });
    });
  });
})();
