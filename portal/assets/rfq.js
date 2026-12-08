(() => {
  'use strict';
  const form = document.querySelector('#rfq-line');
  if (!form) return;
  const submit = document.querySelector('#rfq-submit');
  const lines = document.querySelector('#rfq-lines');
  const status = document.querySelector('#rfq-status');
  const layers = document.querySelector('#rfq-layers');
  const template = document.querySelector('#rfq-layer-template');
  const addLayer = document.querySelector('#rfq-add-layer');
  const add = document.querySelector('#rfq-add-cable');
  const cancel = document.querySelector('#rfq-cancel-edit');
  const payload = submit.elements.items;
  const field = (name) => form.elements.namedItem(name);
  const choices = Object.fromEntries(['geometry', 'inner', 'outer', 'end_a', 'end_b'].map(name =>
    [name, Object.fromEntries(Array.from(field(name).options, option => [option.value, option.textContent]))]));
  let rows = [];
  let edit = -1;
  try {
    const previous = JSON.parse(payload.value);
    if (Array.isArray(previous)) rows = previous.slice(0, 30).filter(row => row && Array.isArray(row.features) && Array.isArray(row.plating));
  } catch {}
  const text = (tag, value) => {
    const element = document.createElement(tag);
    element.textContent = value;
    return element;
  };
  function button(label, handler) {
    const element = text('button', label);
    element.type = 'button';
    element.className = 'button small secondary';
    element.addEventListener('click', handler);
    return element;
  }
  function sync() {
    payload.value = JSON.stringify(rows);
    document.querySelector('#rfq-send').disabled = rows.length === 0;
    add.disabled = rows.length >= 30 && edit < 0;
    status.textContent = rows.length ? `${rows.length} configuration${rows.length === 1 ? '' : 's'} in your request.` : 'No cables added yet.';
  }
  function updateLayers() { addLayer.disabled = layers.children.length >= 6; }
  function plate(values) {
    if (layers.children.length >= 6) return;
    const node = template.content.firstElementChild.cloneNode(true);
    if (values) {
      node.querySelector('select').value = values.metal;
      node.querySelector('input').value = values.thickness;
    }
    node.querySelector('button').addEventListener('click', () => {
      node.remove(); updateLayers(); addLayer.focus();
    });
    layers.append(node);
    updateLayers();
    if (!values) node.querySelector('select').focus();
  }
  function reset() {
    edit = -1;
    form.reset();
    layers.replaceChildren();
    updateLayers();
    cancel.hidden = true;
    add.textContent = 'Add cable to list';
  }
  function render() {
    lines.replaceChildren();
    rows.forEach((row, index) => {
      const tr = document.createElement('tr');
      const name = document.createElement('td');
      name.append(text('strong', 'C1 · ' + (choices.geometry[row.geometry] || row.geometry)));
      const spec = text('span', [choices.inner[row.inner] + ' / ' + choices.outer[row.outer],
        ...row.features, ...row.plating.map(item => item.metal + ' ' + item.thickness + ' µm')].join(' · '));
      spec.className = 'cell-note';
      name.append(spec);
      const connectors = text('td', choices.end_a[row.end_a] + ' / ' + choices.end_b[row.end_b]);
      const length = text('td', row.length + ' mm');
      const count = document.createElement('td');
      const qty = document.createElement('input');
      Object.assign(qty, {type:'number', min:'1', max:'99999', step:'1', value:row.quantity, required:true});
      qty.setAttribute('form', 'rfq-submit');
      qty.setAttribute('aria-label', `Quantity for cable ${index + 1}`);
      qty.addEventListener('input', () => { row.quantity = qty.value; sync(); });
      count.append(qty);
      const actions = document.createElement('td');
      actions.append(button('Edit', () => {
        reset();
        edit = index;
        for (const key of ['geometry', 'length', 'inner', 'outer', 'end_a', 'end_b']) field(key).value = row[key];
        form.querySelectorAll('[name=features]').forEach(input => { input.checked = row.features.includes(input.value); });
        row.plating.forEach(plate);
        add.textContent = 'Save configuration';
        cancel.hidden = false;
        sync();
        field('geometry').focus();
      }), ' ', button('Remove', () => {
        rows.splice(index, 1);
        reset();
        render();
        const next = lines.querySelectorAll('button')[Math.min(index * 2, Math.max(0, rows.length * 2 - 2))];
        (next || add).focus();
      }));
      tr.append(name, length, connectors, count, actions);
      lines.append(tr);
    });
    sync();
  }
  addLayer.addEventListener('click', () => plate());
  cancel.addEventListener('click', () => { reset(); sync(); field('geometry').focus(); });
  form.addEventListener('submit', event => {
    event.preventDefault();
    if (rows.length >= 30 && edit < 0) return;
    const row = Object.fromEntries(['geometry','length','inner','outer','end_a','end_b'].map(key => [key, field(key).value]));
    row.features = Array.from(form.querySelectorAll('[name=features]:checked'), input => input.value);
    row.plating = Array.from(layers.children, layer => ({metal:layer.querySelector('select').value, thickness:layer.querySelector('input').value}));
    row.quantity = edit < 0 ? '1' : rows[edit].quantity;
    if (edit < 0) rows.push(row); else rows[edit] = row;
    reset(); render();
    const quantities = lines.querySelectorAll('input');
    quantities[quantities.length - 1]?.focus();
  });
  submit.addEventListener('submit', event => {
    if (!rows.length || edit >= 0) {
      event.preventDefault();
      status.textContent = edit >= 0 ? 'Save or cancel the current edit before sending.' : 'Add at least one cable.';
      add.focus();
      return;
    }
    sync();
    document.querySelector('#rfq-send').disabled = true;
  });
  window.addEventListener('pageshow', sync);
  render();
})();
