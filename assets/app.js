document.addEventListener('DOMContentLoaded', () => {
  const app = document.getElementById('app');
  const burger = document.getElementById('burger');
  if (burger && app) {
    burger.addEventListener('click', () => {
      const open = app.classList.toggle('open');
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }
  const ov = document.getElementById('ov');
  if (ov && app) ov.addEventListener('click', () => {
    app.classList.remove('open');
    if (burger) burger.setAttribute('aria-expanded', 'false');
  });

  const flash = document.querySelector('.flash');
  if (flash) setTimeout(() => { flash.style.transition = 'opacity .4s'; flash.style.opacity = '0'; setTimeout(() => flash.remove(), 450); }, 7000);

  const form = document.getElementById('examForm');
  if (!form) return;
  const cards = [...form.querySelectorAll('.qcard')];
  const navs = [...form.querySelectorAll('.qn')];
  const clock = document.getElementById('clock');
  const state = document.getElementById('savestate');
  const tokenInput = form.querySelector('input[name="_t"]');
  const token = tokenInput ? tokenInput.value : '';
  const rawRemaining = form.dataset.remaining;
  const untimed = rawRemaining === '' || rawRemaining === undefined || rawRemaining === null;
  let i = 0, rem = untimed ? 0 : parseInt(rawRemaining || '0', 10), done = false;

  const fmt = s => String(Math.floor(Math.max(0, s) / 60)).padStart(2, '0') + ':' + String(Math.max(0, s) % 60).padStart(2, '0');
  const paint = () => {
    if (clock && !untimed) {
      clock.textContent = fmt(rem);
      clock.classList.toggle('low', rem <= 60);
    }
  };

  function answered(card) {
    return [...card.querySelectorAll('input')].some(x => x.type === 'checkbox' ? x.checked : x.type === 'radio' ? (x.checked && x.value !== '') : x.value.trim() !== '');
  }
  function refresh() {
    navs.forEach((b, idx) => b.classList.toggle('done', answered(cards[idx])));
  }
  function show(n) {
    i = Math.max(0, Math.min(cards.length - 1, n));
    cards.forEach((c, idx) => c.classList.toggle('on', idx === i));
    navs.forEach((b, idx) => b.classList.toggle('on', idx === i));
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  navs.forEach(b => b.addEventListener('click', () => show(+b.dataset.goto)));
  const prev = document.getElementById('prev'), next = document.getElementById('next'), flag = document.getElementById('flag');
  if (prev) prev.addEventListener('click', () => show(i - 1));
  if (next) next.addEventListener('click', () => show(i + 1));
  if (flag) flag.addEventListener('click', () => {
    cards[i].classList.toggle('flag');
    navs[i].classList.toggle('flag');
  });

  let saveTimer;
  async function save() {
    try {
      if (state) state.textContent = 'Saving…';
      const r = await fetch(form.dataset.save, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'fetch' } });
      const j = await r.json();
      if (j.submitted) { done = true; location.href = j.url; return; }
      if (j.remaining !== undefined && j.remaining !== null) { rem = j.remaining; paint(); }
      if (state) state.textContent = 'Saved ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    } catch (e) {
      if (state) state.textContent = 'Offline — retrying';
    }
  }
  const schedule = () => { clearTimeout(saveTimer); saveTimer = setTimeout(save, 1400); };
  form.addEventListener('change', () => { refresh(); schedule(); });
  form.addEventListener('input', () => { refresh(); schedule(); });

  if (!untimed) {
    setInterval(() => {
      if (done) return;
      rem--;
      paint();
      if (rem <= 0) {
        done = true;
        clearTimeout(saveTimer);
        if (state) state.textContent = 'Time is up — submitting…';
        form.submit();
      }
    }, 1000);
  }
  setInterval(() => { if (!done) save(); }, 15000);

  form.addEventListener('submit', e => {
    if (done) return;
    if (!confirm('Submit your exam now? You cannot change answers after this.')) { e.preventDefault(); return; }
    done = true;
  });

  window.addEventListener('beforeunload', e => {
    if (!done) { e.preventDefault(); e.returnValue = ''; }
  });

  /* Practice mode: check one answer at a time. */
  document.querySelectorAll('.checkbtn').forEach(btn => {
    btn.addEventListener('click', async () => {
      const card = btn.closest('.qcard');
      const out = card.querySelector('.checkresult');
      const body = new URLSearchParams();
      body.append('_t', token);
      const checked = [...card.querySelectorAll('input')].filter(x => x.type === 'checkbox' ? x.checked : (x.type === 'radio' ? x.checked && x.value !== '' : x.value.trim() !== ''));
      if (!checked.length) { out.className = 'checkresult bad'; out.textContent = 'Choose an answer first.'; return; }
      checked.forEach(x => {
        if (x.type === 'checkbox') body.append('answer[]', x.value);
        else body.append('answer', x.value);
      });
      btn.disabled = true;
      out.className = 'checkresult';
      out.textContent = 'Checking…';
      try {
        const r = await fetch(btn.dataset.check, { method: 'POST', body, headers: { 'X-Requested-With': 'fetch' } });
        const j = await r.json();
        if (j.error) { out.className = 'checkresult bad'; out.textContent = j.error; }
        else if (j.ok) { out.className = 'checkresult good'; out.textContent = 'Correct.' + (j.feedback ? ' ' + j.feedback : ''); }
        else { out.className = 'checkresult bad'; out.textContent = 'Not quite. Correct answer: ' + j.answer + '.' + (j.feedback ? ' ' + j.feedback : ''); }
      } catch (e) { out.className = 'checkresult bad'; out.textContent = 'Could not check — you appear to be offline.'; }
      btn.disabled = false;
    });
  });

  paint();
  refresh();
});
