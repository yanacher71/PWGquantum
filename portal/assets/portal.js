'use strict';
document.querySelectorAll('[data-table-search]').forEach((input) => {
  input.addEventListener('input', () => {
    const term = input.value.trim().toLocaleLowerCase();
    input.closest('.panel').querySelectorAll('tbody tr').forEach((row) => {
      row.hidden = !row.textContent.toLocaleLowerCase().includes(term);
    });
  });
});
document.querySelectorAll('form').forEach((form) => {
  const customer = form.querySelector('[data-customer-select]');
  const order = form.querySelector('[data-order-select]');
  if (!customer || !order) return;
  const filter = () => {
    Array.from(order.options).forEach((option) => {
      const hidden = option.value !== '' && option.dataset.customer !== customer.value;
      option.hidden = hidden;
      option.disabled = hidden;
      if (hidden && option.selected) order.value = '';
    });
  };
  customer.addEventListener('change', filter);
  filter();
});

// Password visibility is local to each field and defaults to hidden.
document.querySelectorAll('input[type="password"]').forEach((input) => {
  const wrapper = document.createElement('span');
  wrapper.className = 'password-field';
  input.before(wrapper);
  wrapper.append(input);
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'password-toggle';
  button.setAttribute('aria-label', 'Show password');
  button.setAttribute('aria-pressed', 'false');
  button.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="eye-slash" d="M3 3l18 18"/></svg>';
  wrapper.append(button);
  button.addEventListener('click', () => {
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(show));
    button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  });
});
