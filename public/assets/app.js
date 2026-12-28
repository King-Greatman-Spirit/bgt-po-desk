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

/* Password visibility toggle -------------------------------------- */

document.addEventListener('click', (event) => {
  const button = event.target.closest('[data-password-toggle]');
  if (!button) return;
  const input = document.getElementById(button.getAttribute('data-password-toggle'));
  if (!input) return;
  const visible = input.type === 'password';
  input.type = visible ? 'text' : 'password';
  button.setAttribute('aria-pressed', visible ? 'true' : 'false');
  button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
  button.setAttribute('title', visible ? 'Hide password' : 'Show password');
  const open = button.querySelector('.eye-open');
  const closed = button.querySelector('.eye-closed');
  if (open) open.toggleAttribute('hidden', visible);
  if (closed) closed.toggleAttribute('hidden', !visible);
});

/* Quote line editor: add a blank line ----------------------------- */

document.addEventListener('click', (event) => {
  const button = event.target.closest('[data-add-line]');
  if (!button) return;
  const target = document.getElementById(button.getAttribute('data-add-line'));
  if (!target) return;
  const line = 'New item | 1 | unit | 0.00 | 0.00';
  target.value = target.value.trimEnd();
  target.value = (target.value ? target.value + '\n' : '') + line;
  target.focus();
  target.setSelectionRange(target.value.length - line.length, target.value.length - line.length);
});

/* Vendor list: select all + live count --------------------------- */

const selectAll = document.querySelector('#select-all');
const rowChecks = [...document.querySelectorAll('.row-check')];
const bulkCount = document.querySelector('#bulk-count');

const updateBulkCount = () => {
  const n = rowChecks.filter((c) => c.checked).length;
  if (bulkCount) bulkCount.textContent = n + ' selected';
  if (selectAll) selectAll.checked = n > 0 && n === rowChecks.length;
};

selectAll?.addEventListener('change', () => {
  rowChecks.forEach((c) => { c.checked = selectAll.checked; });
  updateBulkCount();
});

rowChecks.forEach((c) => c.addEventListener('change', updateBulkCount));

/* Help guide audio ------------------------------------------------ */

const players = [...document.querySelectorAll('.audio-block audio')];

players.forEach((audio) => {
  const block = audio.closest('.audio-block');
  const label = block?.querySelector('.audio-label');

  audio.addEventListener('loadedmetadata', () => {
    if (!label || !isFinite(audio.duration)) return;
    const m = Math.floor(audio.duration / 60);
    const s = Math.round(audio.duration % 60);
    label.textContent = 'Listen · ' + m + ':' + String(s).padStart(2, '0');
  });

  audio.addEventListener('error', () => block?.classList.add('failed'));

  /* Only one section speaks at a time. */
  audio.addEventListener('play', () => {
    players.forEach((other) => {
      if (other !== audio) other.pause();
    });
  });
});

/* Deep link: arriving on #overview should make that section obvious. */
if (/^#[A-Za-z][\w-]*$/.test(window.location.hash)) {
  const target = document.querySelector(window.location.hash);
  if (target) {
    target.classList.add('flash');
    setTimeout(() => target.classList.remove('flash'), 1600);
  }
}
