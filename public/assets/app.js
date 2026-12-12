document.addEventListener('click', (event) => {
  const el = event.target.closest('[data-confirm]');
  if (el && !window.confirm(el.getAttribute('data-confirm'))) {
    event.preventDefault();
    event.stopPropagation();
  }
});

document.addEventListener('change', (event) => {
  const input = event.target;
  if (input.matches('input[type=file][data-count]')) {
    const target = document.querySelector(input.getAttribute('data-count'));
    if (target) {
      const n = input.files.length;
      target.textContent = n === 0 ? 'No files chosen' : n + (n === 1 ? ' file selected' : ' files selected');
    }
  }
});

document.addEventListener('submit', (event) => {
  const form = event.target;
  if (form.matches('[data-busy]')) {
    form.querySelectorAll('button[type=submit]').forEach((b) => {
      b.disabled = true;
      b.dataset.label = b.textContent;
      b.textContent = 'Working…';
    });
  }
});
