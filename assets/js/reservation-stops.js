/** Quick, per-date booking intake. No reservation records are edited here. */
document.addEventListener('DOMContentLoaded', () => {
  const root = document.getElementById('wto-res-stop');
  const cfg = window.wtoPortalConfig;
  if (!root || !cfg?.hours_api) return;
  const date = document.getElementById('wto-res-stop-date');
  const scope = document.getElementById('wto-res-stop-scope');
  const save = document.getElementById('wto-res-stop-save');
  const reload = document.getElementById('wto-res-stop-reload');
  const status = document.getElementById('wto-res-stop-status');
  const badge = document.getElementById('wto-res-stop-badge');
  const labels = {open:'Anfragen möglich', all:'Ganztägig gestoppt', lunch:'Mittag gestoppt', dinner:'Abend gestoppt'};
  let snapshot = null, generation = 0, loading = false, saving = false, stale = false;
  const today = () => new Intl.DateTimeFormat('sv-SE',{timeZone:'Europe/Vienna',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
  function dateBounds() {
    date.min = today();
    const limit = new Date(date.min+'T12:00:00Z');limit.setUTCDate(limit.getUTCDate()+90);date.max=limit.toISOString().slice(0,10);
  }
  const validDate = value => /^\d{4}-\d{2}-\d{2}$/.test(value) && !Number.isNaN(Date.parse(value+'T12:00:00Z')) && new Date(value+'T12:00:00Z').toISOString().slice(0,10) === value;
  function feedback(text, error = false) {
    status.textContent = text;
    status.setAttribute('role',error ? 'alert' : 'status');
  }
  function controls() {
    const ready = snapshot && snapshot.date === date.value && snapshot.can_edit === true;
    date.disabled = saving;
    scope.disabled = !ready || loading || saving || stale;
    save.disabled = !ready || loading || saving || stale || scope.value === snapshot.scope;
    reload.disabled = saving || loading;
    save.textContent = saving ? 'Wird gespeichert …' : 'Übernehmen';
  }
  function accept(data, expectedDate) {
    if (data.date !== expectedDate || !Object.hasOwn(labels,data.scope) || typeof data.revision !== 'string' || typeof data.can_edit !== 'boolean') throw new Error('Ungültiger Reservierungsstand.');
    snapshot = data; stale = false; scope.value = data.scope;
    const [y,m,d] = expectedDate.split('-');
    badge.textContent = `${d}.${m}. · ${data.scope === 'open' ? 'Aus' : 'Aktiv'}`;
    badge.title = `${d}.${m}.${y} · ${labels[data.scope]}`;
    badge.setAttribute('aria-label',badge.title);
    root.querySelector('summary').setAttribute('aria-label','Annahmestopp: '+badge.title);
    root.dataset.state = data.scope === 'open' ? 'open' : 'stopped';
  }
  async function request(method, body) {
    const response = await fetch(cfg.hours_api+'reservation-stop'+(method === 'GET' ? '?date='+encodeURIComponent(body.date) : ''), {
      method,cache:'no-store',signal:AbortSignal.timeout(20000),headers:{'X-WP-Nonce':cfg.nonce,'Content-Type':'application/json'},
      ...(method === 'PUT' ? {body:JSON.stringify(body)} : {})
    });
    const data = await response.json();
    if (!response.ok) {const error = new Error(data.message || 'Reservierungsstand konnte nicht geladen werden.');error.status=response.status;throw error;}
    return data;
  }
  async function load() {
    if (saving) return;
    dateBounds();
    const current = ++generation, target = date.value;
    snapshot = null; loading = true; badge.textContent = '…'; badge.removeAttribute('title'); badge.setAttribute('aria-label','Stand wird geladen'); controls();
    if (!validDate(target) || target < date.min || target > date.max) {
      loading = false; feedback('Bitte ein Datum innerhalb der nächsten 90 Tage wählen.',true); controls(); return;
    }
    feedback('Aktueller Stand wird geladen …');
    try {
      const data = await request('GET',{date:target});
      if (current !== generation || date.value !== target) return;
      accept(data,target); feedback('Aktuell: '+labels[data.scope]+'.');
    } catch (error) {
      if (current !== generation) return;
      badge.textContent = '?'; badge.setAttribute('aria-label','Stand unbekannt'); feedback(error.message+' Bitte neu laden.',true);
    } finally {if (current === generation) {loading=false;controls();}}
  }
  save.addEventListener('click',async () => {
    if (save.disabled || saving || !snapshot) return;
    const body = {date:date.value,scope:scope.value,revision:snapshot.revision};
    saving = true; controls(); feedback('Änderung wird gespeichert …');
    try {
      const data = await request('PUT',body); accept(data,body.date);
      feedback('Gespeichert: '+labels[data.scope]+'. Bestehende Reservierungen bleiben erhalten.');
      document.dispatchEvent(new CustomEvent('wowthai:reservation-stops-saved',{detail:{date:body.date}}));
    } catch (error) {
      if (error.status === 409) {stale=true;feedback('Dieser Tag wurde inzwischen geändert. Bitte „Neu laden“ und erneut wählen.',true);}
      else feedback(error.message+' Ihre Auswahl bleibt erhalten.',true);
    } finally {saving=false;controls();}
  });
  scope.addEventListener('change',() => {controls();feedback('Auswahl noch nicht gespeichert. Mit „Übernehmen“ bestätigen.');});
  date.addEventListener('change',load);
  reload.addEventListener('click',load);
  root.addEventListener('toggle',() => {if(root.open && !snapshot && !loading) load();});
  const picker = document.getElementById('wto-res-date-input');
  picker?.addEventListener('change',() => {if(!saving) {date.value=picker.value || today();load();}});
  dateBounds();
  date.value = picker?.value || date.min; controls();
  document.addEventListener('wowthai:portal-view',event=>{if(event.detail.view==='reservations' && !loading && !saving) load();});
  if(document.getElementById('wto-view-reservations')?.classList.contains('active')) load();
});
