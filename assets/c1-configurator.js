(() => {
  'use strict';

  const form = document.querySelector('#c1-configuration-form');
  const fields = form.elements;
  const cableLength = fields.namedItem('length');
  const layers = document.querySelector('#c1-plating-layers');
  const layerTemplate = document.querySelector('#c1-layer-template');
  const addLayer = document.querySelector('#c1-add-layer');
  const output = document.querySelector('#c1-part-number');
  const status = document.querySelector('#c1-configuration-status');
  const quote = document.querySelector('#c1-quote-request');
  const maxPartNumberLength = 64;

  function updatePartNumber() {
    const termination = fields.termination.value;
    cableLength.required = termination !== 'RAW';

    let message = '';
    let partNumber = '';
    if (!cableLength.validity.valid) {
      message = 'Enter a whole length from 1 to 9999 mm, or leave it blank for RAW.';
    } else if (Array.from(layers.querySelectorAll('input')).some((input) =>
      !input.validity.valid || !Number.isSafeInteger(Math.round(input.valueAsNumber * 1000))
    )) {
      message = 'Enter a positive thickness for each layer in increments of 0.001 µm.';
    } else {
      const segments = ['PWG', 'C1', fields.geometry.value, termination];
      if (cableLength.value) {
        segments.push(String(cableLength.valueAsNumber).padStart(4, '0'));
      }
      for (const option of ['nm', 'ln', 'ps']) {
        if (fields[option].checked) segments.push(option.toUpperCase());
      }
      if (fields.inner.value) segments.push('I' + fields.inner.value);
      if (fields.outer.value) segments.push('O' + fields.outer.value);

      const coating = Array.from(layers.children, (layer) => {
        const metal = layer.querySelector('select').value;
        const thickness = layer.querySelector('input').valueAsNumber;
        return metal + Math.round(thickness * 1000);
      });
      if (coating.length) segments.push('PL' + coating.join(''));

      const candidate = segments.join('-');
      if (candidate.length > maxPartNumberLength) {
        message = 'This configuration exceeds the 64-character part number limit. Contact PWG with your layer stack for a quote.';
      } else {
        partNumber = candidate;
        if (termination === 'MIXED') {
          message = 'Specify the connector for each end in the quote email.';
        }
      }
    }

    output.value = partNumber;
    status.textContent = message;
    quote.disabled = !partNumber;
  }

  addLayer.addEventListener('click', () => {
    const layer = layerTemplate.content.firstElementChild.cloneNode(true);
    const remove = layer.querySelector('button');
    remove.addEventListener('click', () => {
      const nextLayer = layer.nextElementSibling || layer.previousElementSibling;
      layer.remove();
      updatePartNumber();
      (nextLayer ? nextLayer.querySelector('button') : addLayer).focus();
    });
    layers.append(layer);
    updatePartNumber();
    layer.querySelector('select').focus();
  });

  form.addEventListener('input', updatePartNumber);
  form.addEventListener('change', updatePartNumber);
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    updatePartNumber();
    if (!output.value) return;

    const subject = 'Quote Request - ' + output.value;
    const body = ['Please quote this cable configuration.', '', 'Part number: ' + output.value];
    if (fields.termination.value === 'MIXED') {
      body.push('', 'Connector A: ', 'Connector B: ');
    }
    window.location.href = 'mailto:info@PWGquantum.com?subject=' + encodeURIComponent(subject)
      + '&body=' + encodeURIComponent(body.join('\n'));
  });

  updatePartNumber();
  form.hidden = false;
})();
