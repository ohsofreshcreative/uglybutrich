/**
 * Sales Pipeline + ClickUp — stan UI (Alpine). Logika, uprawnienia i walidacja są po stronie serwera (REST ubr/v1);
 * tutaj tylko wywołania API i prezentacja. Treści użytkownika wyświetlamy wyłącznie przez x-text (bez x-html).
 */
import { api } from './api.js';
import { SEQ_TONES } from './sequences.js';

const can = (ability) => (window.UBR?.abilities || []).includes(ability);

export const PRIORITY_BADGE = { low: 'ubr-badge-unavailable', medium: 'ubr-badge-declared', high: 'ubr-badge-uncertain', urgent: 'ubr-badge-danger' };
export const EXPORT_BADGE = {
  success: 'ubr-badge-confirmed',
  queued: 'ubr-badge-uncertain',
  running: 'ubr-badge-uncertain',
  failed: 'ubr-badge-danger',
  unknown: 'ubr-badge-danger',
  skipped_duplicate: 'ubr-badge-unavailable',
  skipped: 'ubr-badge-unavailable',
  cancelled: 'ubr-badge-unavailable',
};
const QUAL_BADGE = { good_candidate: 'ubr-badge-confirmed', needs_review: 'ubr-badge-uncertain', low_potential: 'ubr-badge-unavailable', not_a_fit: 'ubr-badge-danger' };
const CALLBACK = {
  connected: ['Połączono konto ClickUp.', 'info'],
  invalid_state: ['Autoryzacja ClickUp wygasła albo jest nieprawidłowa — spróbuj ponownie.', 'error'],
  wrong_user: ['Autoryzację rozpoczął inny użytkownik — zaloguj się na właściwe konto i spróbuj ponownie.', 'error'],
  not_member: ['Nie należysz już do organizacji, dla której rozpoczęto autoryzację.', 'error'],
  denied: ['Autoryzacja ClickUp została anulowana.', 'error'],
  missing_code: ['ClickUp nie zwrócił kodu autoryzacji.', 'error'],
  not_configured: ['Integracja ClickUp nie jest skonfigurowana na serwerze.', 'error'],
  exchange_failed: ['Nie udało się wymienić kodu autoryzacji na token ClickUp. Spróbuj ponownie.', 'error'],
};

/** Lokalny czas (YYYY-MM-DDTHH:mm) dla pól datetime-local. */
/**
 * Wartość <input type="datetime-local"> (czas lokalny PRZEGLĄDARKI, bez strefy) → ISO z offsetem. Serwer przyjmuje
 * ISO z offsetem; bez niego interpretował wartość w strefie WordPressa — przy innej strefie przeglądarki (np. WP w UTC,
 * użytkownik w Warszawie) termin przesuwał się o różnicę, a aktywność „teraz” była odrzucana jako „w przyszłości”.
 */
export const isoFromLocalInput = (value) => {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/.test(value)) return value || null;
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? value : d.toISOString();
};

export const localInput = (date = new Date()) => {
  const d = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return d.toISOString().slice(0, 16);
};

/* ======================================================================================
 * Metody sklepu $store.ubr (szuflada firmy: zakładka „Sprzedaż” + ClickUp, eksport zbiorczy).
 * ==================================================================================== */
/** Integracja CRM w UI: OnOrbit zastępuje ClickUp, gdy jest skonfigurowany na serwerze (UBR.crm). */
export const crm = () => (window.UBR?.crm === 'onorbit' ? 'onorbit' : 'clickup');
export const crmName = () => (crm() === 'onorbit' ? 'OnOrbit' : 'ClickUp');

export const salesStore = () => ({
  clickupBatch: null,

  crmName,

  priorityBadge: (v) => PRIORITY_BADGE[v] || 'ubr-badge-unavailable',
  exportBadge: (v) => EXPORT_BADGE[v] || 'ubr-badge-unavailable',
  qualificationBadge: (v) => QUAL_BADGE[v] || 'ubr-badge-unavailable',
  dateOnly(iso) {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString('pl-PL', { day: '2-digit', month: '2-digit', year: 'numeric' });
  },

  async loadSales() {
    const id = this.drawer.company?.id;
    if (!id) return;
    this.drawer.salesLoading = true;
    try {
      const data = await api(`/companies/${id}/sales`);
      if (this.drawer.company?.id === id) this.drawer.sales = data;
    } catch (e) {
      this.drawer.error = e.message;
    } finally {
      this.drawer.salesLoading = false;
    }
    this.loadClickup();
    // Lista kontaktów do wyboru „wybranego kontaktu” (widok organizacji — bez odrzuconych / wykluczonych).
    if (!this.drawer.contacts) this.loadContacts();
  },

  async loadClickup(poll = false) {
    const id = this.drawer.company?.id;
    if (!id) return;
    try {
      // drawer.clickup = dane aktywnej integracji CRM (ClickUp albo OnOrbit — różne pola, osobne sekcje widoku).
      const data = await api(`/companies/${id}/${crm()}`);
      if (this.drawer.company?.id !== id) return;
      this.drawer.clickup = data;
      clearTimeout(this._clickupTimer);
      const active = (data.history || []).some((j) => ['queued', 'running'].includes(j.status));
      if (active && this.drawer.open) this._clickupTimer = setTimeout(() => this.loadClickup(true), 4000);
      else if (poll) this.loadSales();
    } catch (e) {
      this.drawer.clickup = null;
    }
  },

  async salesCall(fn, success) {
    this.drawer.saving = true;
    try {
      const data = await fn();
      if (data && data.company_id === this.drawer.company?.id) this.drawer.sales = data;
      if (success) this.toast(success);
      window.dispatchEvent(new CustomEvent('ubr:pipeline-changed', { detail: { companyId: this.drawer.company?.id } }));
      return true;
    } catch (e) {
      this.error(e);
      return false;
    } finally {
      this.drawer.saving = false;
    }
  },

  updateProspect(fields, success = 'Zapisano.') {
    const pid = this.drawer.sales?.prospect?.id;
    if (!pid) return false;
    return this.salesCall(() => api(`/prospects/${pid}`, { method: 'POST', body: fields }), success);
  },
  addNote(body) {
    return this.salesCall(() => api(`/prospects/${this.drawer.sales.prospect.id}/notes`, { method: 'POST', body: { body } }), 'Dodano notatkę (prywatna dla organizacji).');
  },
  saveNote(note, body) {
    return this.salesCall(() => api(`/notes/${note.id}`, { method: 'POST', body: { body } }), 'Zapisano notatkę.');
  },
  deleteNote(note) {
    return this.salesCall(() => api(`/notes/${note.id}`, { method: 'DELETE' }), 'Usunięto notatkę.');
  },
  addActivity(form) {
    const body = { ...form, occurred_at: isoFromLocalInput(form.occurred_at) };
    return this.salesCall(() => api(`/prospects/${this.drawer.sales.prospect.id}/activities`, { method: 'POST', body }), 'Zapisano aktywność.');
  },
  addFollowup(form) {
    const body = { ...form, due_at: isoFromLocalInput(form.due_at) };
    return this.salesCall(() => api(`/prospects/${this.drawer.sales.prospect.id}/followups`, { method: 'POST', body }), 'Zaplanowano działanie.');
  },
  setFollowup(f, status) {
    return this.salesCall(() => api(`/followups/${f.id}`, { method: 'POST', body: { status } }), status === 'completed' ? 'Oznaczono jako wykonane.' : 'Zapisano.');
  },
  archiveProspect(restore = false) {
    const pid = this.drawer.sales?.prospect?.id;
    return this.salesCall(() => api(`/prospects/${pid}/archive`, { method: 'POST', body: { restore } }), restore ? 'Przywrócono do Prospects.' : 'Zarchiwizowano.');
  },

  /** Eksport do ClickUp / OnOrbit (UBR.crm) — zawsze w tle; zbiorczy z paskiem postępu. mode: create | update | new (tylko ClickUp) */
  async exportClickup(companyIds, mode = 'create') {
    const ids = [].concat(companyIds);
    try {
      const res = await api(`/${crm()}/exports`, { method: 'POST', body: { company_ids: ids, mode } });
      const dup = res.skipped.find((s) => s.reason === 'already_exported');
      this.toast(ids.length === 1 && dup ? `Already exported — firma jest już w ${crmName()}.` : res.message, res.queued.length || dup ? 'info' : 'error');
      if (res.batch_id) this.watchBatch(res.batch_id, res.queued.length);
      if (this.drawer.open && this.drawer.company && ids.includes(this.drawer.company.id)) this.loadClickup();
      window.dispatchEvent(new CustomEvent('ubr:clickup-changed', { detail: { companyIds: ids } }));
      return res;
    } catch (e) {
      this.error(e);
      return null;
    }
  },

  async watchBatch(batchId, total) {
    this.clickupBatch = { id: batchId, total, counts: {}, done: false };
    for (let i = 0; i < 120; i++) {
      await new Promise((r) => setTimeout(r, 3000));
      if (this.clickupBatch?.id !== batchId) return;
      try {
        const b = await api(`/${crm()}/batches/${batchId}`);
        this.clickupBatch = { id: batchId, total: b.total, counts: b.counts, done: b.done };
        if (b.done) {
          window.dispatchEvent(new CustomEvent('ubr:clickup-changed', { detail: {} }));
          return;
        }
      } catch (e) {
        return;
      }
    }
  },

  async reconcileClickup(exp, action, task = '') {
    try {
      this.drawer.clickup = await api(`/clickup/exports/${exp.id}/reconcile`, { method: 'POST', body: { action, task } });
      this.toast('Zapisano rozstrzygnięcie.');
      window.dispatchEvent(new CustomEvent('ubr:clickup-changed', { detail: {} }));
    } catch (e) {
      this.error(e);
    }
  },
});

/* ======================================================================================
 * Komponenty stron.
 * ==================================================================================== */
export function registerPipeline(Alpine) {
  /* -------------------------- Tablica (Board View) -------------------------- */
  /* Pipeline = leady w statusie Mailing + ich sekwencje; przypisanie kampanii tworzy szkic, wysyłka tylko po podglądzie w karcie firmy. */
  Alpine.data('ubrPipeline', () => ({
    status: 'mailing',
    filters: { search: '', owner: '' },
    items: [],
    total: 0,
    members: [],
    loading: true,
    loadingMore: false,
    error: null,
    tab: 'all',
    tabs: [
      { key: 'all', label: 'Wszystkie' },
      { key: 'none', label: 'Bez sekwencji' },
      { key: 'draft', label: 'Szkic — do wysłania' },
      { key: 'running', label: 'W trakcie' },
      { key: 'done', label: 'Zakończone' },
    ],
    campaigns: [],
    mailboxes: [],
    form: null,
    busy: false,
    perPage: 50,

    group(card) {
      const s = card.sequence?.status;
      if (!s) return 'none';
      if (s === 'draft') return 'draft';
      return ['completed', 'cancelled'].includes(s) ? 'done' : 'running';
    },
    count(key) {
      return key === 'all' ? this.total : this.items.filter((c) => this.group(c) === key).length;
    },
    get visible() {
      return this.tab === 'all' ? this.items : this.items.filter((c) => this.group(c) === this.tab);
    },
    seqBadge(s) {
      return this.$store.ubr.stageBadge(SEQ_TONES[s.status] || 'muted');
    },
    optionKey(o) {
      return o.source + ':' + (o.contact_id || o.email);
    },
    query(extra = {}) {
      const f = { ...this.filters };
      if (f.owner === 'me') f.owner = String(window.UBR.userId);
      return { ...f, status: this.status, per_column: this.perPage, ...extra };
    },

    init() {
      this.load();
      window.addEventListener('ubr:pipeline-changed', () => this.load(true));
      window.addEventListener('ubr:clickup-changed', () => this.load(true));
      window.addEventListener('ubr:sequences-changed', () => this.load(true));
    },

    async load(silent = false) {
      if (!silent) this.loading = true;
      this.error = null;
      try {
        const data = await api('/pipeline/board', { query: this.query() });
        const col = data.columns[0] || { items: [], total: 0 };
        this.items = col.items;
        this.total = col.total;
        this.members = data.members;
      } catch (e) {
        this.error = e.message;
      } finally {
        this.loading = false;
      }
    },
    async more() {
      this.loadingMore = true;
      try {
        const data = await api('/pipeline/board', { query: this.query({ offset: this.items.length }) });
        const col = data.columns[0];
        const known = new Set(this.items.map((i) => i.prospect_id));
        this.items.push(...col.items.filter((i) => !known.has(i.prospect_id)));
        this.total = col.total;
      } catch (e) {
        this.$store.ubr.error(e);
      } finally {
        this.loadingMore = false;
      }
    },

    // Podgląd, harmonogram, zatwierdzenie i start — wyłącznie w zakładce Mailing karty firmy (bez kopii logiki wysyłki).
    openMailing(card) {
      this.$store.ubr.drawer.tab = 'mailing';
      this.$store.ubr.openCompany(card.company_id);
    },

    async startAssign(card) {
      this.form = { prospect_id: card.prospect_id, campaign_id: '', recipient_key: 'manual', manual_email: '', mailbox_id: '', options: [], loading: true };
      try {
        const [c, m, r] = await Promise.all([
          this.campaigns.length ? null : api('/sequences/campaigns', { query: { status: 'active' } }),
          this.mailboxes.length ? null : api('/sequences/mailboxes'),
          api(`/companies/${card.company_id}/sequence-recipients`),
        ]);
        if (c) this.campaigns = c.items;
        if (m) this.mailboxes = m.items;
        if (this.form?.prospect_id !== card.prospect_id) return;
        const free = r.options.filter((o) => !o.blockers.length && !o.conflict);
        const first = free.find((o) => o.source === 'contact') || free[0];
        Object.assign(this.form, {
          options: r.options,
          recipient_key: first ? this.optionKey(first) : 'manual',
          campaign_id: this.campaigns.length === 1 ? String(this.campaigns[0].id) : '',
          mailbox_id: String((this.mailboxes.find((x) => x.is_default) || this.mailboxes[0])?.id || ''),
          loading: false,
        });
      } catch (e) {
        this.$store.ubr.error(e);
        this.form = null;
      }
    },
    async createDraft(card) {
      const f = this.form;
      if (!f.campaign_id) return this.$store.ubr.toast('Wybierz kampanię.', 'error');
      const opt = f.options.find((o) => this.optionKey(o) === f.recipient_key);
      const recipient = f.recipient_key === 'manual' ? { source: 'manual', email: f.manual_email.trim() } : opt && { source: opt.source, email: opt.email, contact_id: opt.contact_id };
      if (!recipient || !recipient.email) return this.$store.ubr.toast('Wybierz lub wpisz adres odbiorcy.', 'error');
      if (!f.mailbox_id) return this.$store.ubr.toast('Podłącz własną skrzynkę w Sequences → Mailboxes.', 'error');
      this.busy = true;
      try {
        await api(`/companies/${card.company_id}/sequences`, { method: 'POST', body: { campaign_id: Number(f.campaign_id), recipient, mailbox_id: Number(f.mailbox_id) } });
        this.form = null;
        this.$store.ubr.toast('Utworzono szkic sekwencji. Nic nie zostało wysłane — kliknij „Zaplanuj / wyślij…”, żeby sprawdzić treść i uruchomić.');
        await this.load(true);
      } catch (e) {
        this.$store.ubr.error(e);
      } finally {
        this.busy = false;
      }
    },
  }));

  /* -------------------------- Settings → Integrations → OnOrbit -------------------------- */
  // Token API wklejany przez użytkownika — wysyłany raz do serwera (szyfrowany tam), nigdy nie wraca do przeglądarki.
  Alpine.data('ubrOnOrbit', () => ({
    status: null,
    stageSync: null,
    stageRules: [],
    recent: [],
    loading: true,
    busy: false,
    token: '',
    testResult: null,
    confirmDisconnect: false,
    // user_id → '' (automatycznie po e-mailu) | '0' (bez eksportu) | id osoby w OnOrbit
    assign: {},

    get canConnect() {
      return can('onorbit.connect');
    },

    async init() {
      await this.load();
      if (window.location.hash === '#onorbit') this.$nextTick(() => this.$el.scrollIntoView({ block: 'start' }));
    },

    async load() {
      if (!this.canConnect) {
        this.loading = false;
        return;
      }
      try {
        const [status, stageSync] = await Promise.all([api('/onorbit/status'), api('/onorbit/stage-sync')]);
        this.setStatus(status);
        this.setStageSync(stageSync);
        if (status.connected && can('onorbit.export')) this.recent = (await api('/onorbit/exports/recent')).items;
      } catch (e) {
        this.$store.ubr.error(e);
      } finally {
        this.loading = false;
      }
    },

    setStatus(data) {
      this.status = data;
      this.assign = Object.fromEntries((data?.members || []).map((m) => [m.user_id, m.source === 'manual' ? String(m.onorbit_user_id || 0) : '']));
    },

    setStageSync(data) {
      this.stageSync = data;
      this.stageRules = (data?.rules || []).map((r) => ({ ...r, pipeline_status: r.pipeline_status || '', campaign_id: r.campaign_id ? String(r.campaign_id) : '' }));
    },

    async run(fn, success) {
      this.busy = true;
      try {
        const r = await fn();
        if (success) this.$store.ubr.toast(success);
        return r;
      } catch (e) {
        this.$store.ubr.error(e);
        return null;
      } finally {
        this.busy = false;
      }
    },

    async connect() {
      const token = this.token.trim();
      this.token = '';
      if (!token) return;
      const r = await this.run(() => api('/onorbit/connect', { method: 'POST', body: { token } }), 'Połączono OnOrbit dla organizacji.');
      if (r) {
        this.setStatus(r);
        this.testResult = null;
        this.load();
      }
    },
    async test() {
      this.testResult = await this.run(() => api('/onorbit/test', { method: 'POST' }));
      await this.load();
    },
    async disconnect() {
      const r = await this.run(() => api('/onorbit/disconnect', { method: 'POST' }), 'Rozłączono OnOrbit. Zaplanowane eksporty zostały anulowane.');
      if (r) {
        this.setStatus(r);
        this.confirmDisconnect = false;
        this.recent = [];
      }
    },
    async saveMembers() {
      const members = Object.entries(this.assign).map(([userId, v]) => ({ user_id: Number(userId), onorbit_user_id: v === '' ? null : Number(v) }));
      const r = await this.run(() => api('/onorbit/members', { method: 'POST', body: { members } }), 'Zapisano przypisania handlowców.');
      if (r) this.setStatus(r);
    },
    async saveClaimSync(body) {
      const r = await this.run(() => api('/onorbit/claim-sync', { method: 'POST', body }), 'Zapisano.');
      if (r && this.status) this.status.claim_sync = r;
    },
    async saveStageSync(extra = {}) {
      const rules = this.stageRules.map((r) => ({ trigger: r.trigger, pipeline_status: r.pipeline_status, campaign_id: r.campaign_id ? Number(r.campaign_id) : null }));
      const r = await this.run(() => api('/onorbit/stage-sync', { method: 'POST', body: { rules, ...extra } }), 'Zapisano synchronizację etapów.');
      if (r) this.setStageSync(r);
    },
    async runStageSync() {
      const r = await this.run(() => api('/onorbit/stage-sync/run', { method: 'POST' }));
      if (r) this.$store.ubr.toast(r.message);
    },
  }));

  /* -------------------------- Settings → Integrations → ClickUp -------------------------- */
  Alpine.data('ubrClickUp', () => ({
    status: null,
    loading: true,
    busy: false,
    testResult: null,
    picker: { open: false, teams: [], spaces: [], folders: [], lists: [], team: '', space: '', folder: '', list: '', loading: '', error: null },
    template: '',
    fields: null,
    mapping: {},
    mappable: [
      ['company_name', 'Company Name'],
      ['website', 'Website'],
      ['relevance_score', 'Relevance Score'],
      ['opportunity_score', 'Opportunity Score'],
      ['contact_priority_score', 'Contact Priority Score'],
      ['pipeline_status', 'Pipeline Status'],
      ['priority', 'Priority'],
      // Prompt 10.4.3 — pola listy leadów (zadanie po przejęciu, aktualizacja po znalezieniu decydenta).
      ['contact', 'Contact (imię i nazwisko decydenta)'],
      ['contact_number', 'Contact number (telefon firmowy)'],
      ['decision_maker_phone', 'Decision maker phone (telefon decydenta)'],
      ['lead_email', 'Lead email (ogólny e-mail firmy)'],
      ['source', 'Source (Ugly but Rich)'],
      ['funnel_step', 'Funnel step (Leads)'],
      ['lead_potential_score', 'Lead Potential Score'],
      ['company_card_url', 'Karta firmy w Ugly but Rich'],
    ],
    fieldSuggestions: null,
    rules: { rules: [], can_manage: false, conditions: {} },
    ruleForm: null,
    statusSync: null,
    syncRules: [],
    preview: {},
    confirm: {},
    recent: [],

    get canConnect() {
      return can('clickup.connect');
    },
    get canRules() {
      return can('clickup.rules');
    },
    get connected() {
      return this.status?.connected;
    },

    async init() {
      const params = new URLSearchParams(window.location.search);
      const code = params.get('clickup');
      if (code && CALLBACK[code]) {
        this.$store.ubr.toast(...CALLBACK[code]);
        params.delete('clickup');
        history.replaceState(null, '', window.location.pathname + (params.toString() ? '?' + params : '') + window.location.hash);
      }
      await this.load();
      // Link „Settings → Integrations → ClickUp” (#clickup): przewinięcie po wczytaniu treści.
      if (window.location.hash === '#clickup') this.$nextTick(() => this.$el.scrollIntoView({ block: 'start' }));
    },

    async load() {
      if (!this.canConnect) {
        this.loading = false;
        return;
      }
      try {
        this.status = await api('/clickup/status');
        this.template = this.status.settings.task_name_template;
        this.mapping = Object.fromEntries(Object.entries(this.status.settings.field_mapping || {}).map(([k, m]) => [k, m.field_id]));
        if (this.connected) {
          const [rules, recent] = await Promise.all([api('/clickup/rules'), api('/clickup/exports/recent')]);
          this.rules = rules;
          this.recent = recent;
          this.loadStatusSync();
        }
      } catch (e) {
        this.$store.ubr.error(e);
      } finally {
        this.loading = false;
      }
    },

    async run(fn, success) {
      this.busy = true;
      try {
        const r = await fn();
        if (success) this.$store.ubr.toast(typeof success === 'function' ? success(r) : success);
        return r;
      } catch (e) {
        this.$store.ubr.error(e);
        return null;
      } finally {
        this.busy = false;
      }
    },

    async connect() {
      const r = await this.run(() => api('/clickup/oauth/start', { method: 'POST' }));
      // Przekierowanie do ClickUp (state jednorazowy, ważny 10 min, przypisany do Ciebie i organizacji).
      if (r?.authorize_url) window.location.href = r.authorize_url;
    },
    async test() {
      this.testResult = await this.run(() => api('/clickup/test', { method: 'POST' }));
      await this.load();
    },
    async disconnect() {
      const r = await this.run(() => api('/clickup/disconnect', { method: 'POST' }), 'Rozłączono konto ClickUp. Reguły korzystające z tego połączenia zostały wyłączone.');
      if (r) {
        this.status = r;
        this.confirm = {};
        this.rules = { rules: [], can_manage: false, conditions: {} };
      }
    },

    /* --- Miejsce eksportu: Workspace → Space → Folder (opcjonalny) → List (dane na żywo z ClickUp) --- */
    async options(level, parentId = '') {
      this.picker.loading = level;
      this.picker.error = null;
      try {
        return (await api('/clickup/options', { query: { level, parent_id: parentId } })).items;
      } catch (e) {
        this.picker.error = e.message;
        return [];
      } finally {
        this.picker.loading = '';
      }
    },
    async openPicker() {
      this.picker = { open: true, teams: [], spaces: [], folders: [], lists: [], team: '', space: '', folder: '', list: '', loading: '', error: null };
      this.picker.teams = await this.options('teams');
    },
    async pickTeam() {
      Object.assign(this.picker, { spaces: [], folders: [], lists: [], space: '', folder: '', list: '' });
      if (this.picker.team) this.picker.spaces = await this.options('spaces', this.picker.team);
    },
    async pickSpace() {
      Object.assign(this.picker, { folders: [], lists: [], folder: '', list: '' });
      if (!this.picker.space) return;
      const [folders, lists] = await Promise.all([this.options('folders', this.picker.space), this.options('folderless_lists', this.picker.space)]);
      this.picker.folders = folders;
      this.picker.lists = lists;
    },
    async pickFolder() {
      Object.assign(this.picker, { lists: [], list: '' });
      this.picker.lists = this.picker.folder ? await this.options('folder_lists', this.picker.folder) : await this.options('folderless_lists', this.picker.space);
    },
    async saveDestination() {
      const p = this.picker;
      const name = (arr, id) => arr.find((x) => x.id === id)?.name || '';
      const r = await this.run(
        () =>
          api('/clickup/destination', {
            method: 'POST',
            body: { team_id: p.team, team_name: name(p.teams, p.team), space_id: p.space, space_name: name(p.spaces, p.space), folder_id: p.folder, folder_name: name(p.folders, p.folder), list_id: p.list, list_name: name(p.lists, p.list) },
          }),
        'Zapisano miejsce eksportu.',
      );
      if (r) {
        this.status = r;
        this.picker.open = false;
        this.fields = null;
        this.mapping = {};
      }
    },

    async saveTemplate() {
      const r = await this.run(() => api('/clickup/settings', { method: 'POST', body: { task_name_template: this.template } }), 'Zapisano szablon nazwy zadania.');
      if (r) this.status = r;
    },
    async loadFields() {
      if (!this.status?.destination?.list_id) return;
      this.picker.loading = 'fields';
      this.picker.error = null;
      try {
        const res = await api('/clickup/options', { query: { level: 'fields', parent_id: this.status.destination.list_id } });
        this.fields = res.items;
        this.fieldSuggestions = { suggested: res.suggested || {}, missing: res.missing || [] };
        // Propozycja mapowania po nazwach pól (tylko puste pozycje; zapis wymaga kliknięcia „Zapisz mapowanie”).
        const saved = this.status.settings?.field_mapping || {};
        for (const [key, fieldId] of Object.entries(this.fieldSuggestions.suggested)) {
          if (!this.mapping[key] && !saved[key]) this.mapping[key] = fieldId;
        }
        for (const [key, m] of Object.entries(saved)) if (!this.mapping[key]) this.mapping[key] = m.field_id;
      } catch (e) {
        this.picker.error = e.message;
        this.fields = [];
      } finally {
        this.picker.loading = '';
      }
    },
    compatible(key) {
      const types = {
        company_name: ['short_text', 'text'],
        website: ['url', 'short_text', 'text'],
        relevance_score: ['number', 'short_text', 'text'],
        opportunity_score: ['number', 'short_text', 'text'],
        contact_priority_score: ['number', 'short_text', 'text'],
        pipeline_status: ['short_text', 'text', 'drop_down'],
        priority: ['short_text', 'text', 'drop_down'],
        contact: ['short_text', 'text'],
        contact_number: ['phone', 'short_text', 'text'],
        decision_maker_phone: ['phone', 'short_text', 'text'],
        lead_email: ['email', 'short_text', 'text'],
        source: ['drop_down', 'short_text', 'text', 'labels'],
        funnel_step: ['drop_down', 'short_text', 'text'],
        lead_potential_score: ['number', 'short_text', 'text'],
        company_card_url: ['url', 'short_text', 'text'],
      }[key] || [];
      return (this.fields || []).filter((f) => types.includes(f.type));
    },
    /* --- Statusy ClickUp → Pipeline (+ szkic sekwencji) --- */
    async loadStatusSync() {
      try {
        this.statusSync = await api('/clickup/status-sync');
        this.syncRules = (this.statusSync.rules || []).map((r) => ({ clickup_status: r.clickup_status, pipeline_status: r.pipeline_status || '', campaign_id: r.campaign_id ? String(r.campaign_id) : '' }));
      } catch (e) {
        this.statusSync = null;
      }
    },
    addSyncRule() {
      this.syncRules.push({ clickup_status: '', pipeline_status: 'mailing', campaign_id: '' });
    },
    async saveStatusSync(extra = {}) {
      const rules = this.syncRules.filter((r) => r.clickup_status).map((r) => ({ ...r, campaign_id: r.campaign_id ? Number(r.campaign_id) : null }));
      const r = await this.run(() => api('/clickup/status-sync', { method: 'POST', body: { rules, ...extra } }), 'Zapisano synchronizację statusów.');
      if (r) {
        this.statusSync = r;
        this.syncRules = (r.rules || []).map((x) => ({ clickup_status: x.clickup_status, pipeline_status: x.pipeline_status || '', campaign_id: x.campaign_id ? String(x.campaign_id) : '' }));
      } else {
        this.loadStatusSync();
      }
    },
    async runStatusSync() {
      const r = await this.run(() => api('/clickup/status-sync/run', { method: 'POST' }), (x) => x.message);
      if (r) setTimeout(() => this.loadStatusSync(), 8000);
    },
    async saveClaimSync(body) {
      const r = await this.run(() => api('/clickup/claim-sync', { method: 'POST', body }), 'Zapisano ustawienie zadań po przejęciu.');
      // Po błędzie odświeżenie widoku przywraca stan pól wyboru z serwera.
      if (this.status) this.status = r ? { ...this.status, claim_sync: r } : { ...this.status };
    },
    async saveMapping() {
      const r = await this.run(() => api('/clickup/settings', { method: 'POST', body: { field_mapping: this.mapping } }), 'Zapisano mapowanie pól (tylko istniejące pola listy).');
      if (r) this.status = r;
    },

    /* --- Reguły automatycznego eksportu (domyślnie wyłączone) --- */
    newRule() {
      this.ruleForm = { id: null, name: '', daily_limit: 10, conditions: { verified: true, domain_confirmed: true, min_relevance: '', min_opportunity: '', min_contact_score: '', min_contacts: '', prospect_statuses: [], priorities: [] } };
    },
    editRule(r) {
      this.ruleForm = { id: r.id, name: r.name, daily_limit: r.daily_limit, conditions: { verified: false, domain_confirmed: false, min_relevance: '', min_opportunity: '', min_contact_score: '', min_contacts: '', prospect_statuses: [], priorities: [], ...r.conditions } };
    },
    async saveRule() {
      const f = this.ruleForm;
      const body = { name: f.name, daily_limit: f.daily_limit, conditions: f.conditions };
      const r = await this.run(() => (f.id ? api(`/clickup/rules/${f.id}`, { method: 'POST', body }) : api('/clickup/rules', { method: 'POST', body })), f.id ? 'Zapisano regułę (wymaga ponownego włączenia, jeśli zmieniono warunki).' : 'Utworzono regułę — jest WYŁĄCZONA. Wykonaj podgląd i potwierdź włączenie.');
      if (r) {
        this.ruleForm = null;
        await this.loadRules();
        await this.dryRun(r);
      }
    },
    async loadRules() {
      this.rules = await api('/clickup/rules');
    },
    async dryRun(rule) {
      const r = await this.run(() => api(`/clickup/rules/${rule.id}/preview`, { method: 'POST' }));
      if (r) this.preview = { ...this.preview, [rule.id]: r };
    },
    async enable(rule) {
      const r = await this.run(() => api(`/clickup/rules/${rule.id}/enable`, { method: 'POST', body: { confirm: true } }), 'Reguła włączona — działa dla NOWYCH zdarzeń.');
      this.confirm = {};
      if (r) await this.loadRules();
    },
    async disable(rule) {
      const r = await this.run(() => api(`/clickup/rules/${rule.id}/disable`, { method: 'POST' }), 'Reguła wyłączona.');
      if (r) await this.loadRules();
    },
    async remove(rule) {
      const r = await this.run(() => api(`/clickup/rules/${rule.id}`, { method: 'DELETE' }), 'Usunięto regułę.');
      this.confirm = {};
      if (r) await this.loadRules();
    },
    async backfill(rule) {
      const r = await this.run(() => api(`/clickup/rules/${rule.id}/backfill`, { method: 'POST', body: { confirm: true } }));
      this.confirm = {};
      if (r) {
        this.$store.ubr.toast(r.message);
        await this.loadRules();
      }
    },
    toggleIn(list, value) {
      const i = list.indexOf(value);
      if (i === -1) list.push(value);
      else list.splice(i, 1);
    },
  }));
}
