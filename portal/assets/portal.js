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
