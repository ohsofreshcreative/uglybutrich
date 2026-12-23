<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Pipeline\PipelineCatalog;
use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\Database\Tables;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitClient;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitError;
use App\Ubr\Infrastructure\Queue\AsyncWorker;
use App\Ubr\Infrastructure\Repositories\MemberRepository;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Repositories\PipelineRepository;
use App\Ubr\Services\Sequences\CampaignService;
use App\Ubr\Services\Sequences\SequenceService;
use App\Ubr\Support\Lock;
use App\Ubr\Support\Redactor;
use App\Ubr\Support\UbrException;
use Throwable;

/**
 * Etap szansy w Sales Pipeline OnOrbit → status w Pipeline Ugly but Rich (kierunek OnOrbit → UBR, bez pętli: aplikacja
 * nigdy nie zmienia etapu ani listy szansy w OnOrbit).
 *
 * - Odczyt w tle (co ~5 min): `GET /sales/opportunities?updated_since=` tokenem organizacji (OnOrbitConnectionService).
 *   Szansa ↔ firma wyłącznie przez zapisane powiązanie eksportu (`task_id`), nigdy po nazwie.
 * - Wyzwalacz = lista Cold Mail (rola listy folderu, w niej szansa ma etap Cold / Contacting) albo etap lejka.
 * - Ostatni widziany wyzwalacz = `ubr_onorbit_exports.stage` / `list_kind` — reguła działa tylko przy ZMIANIE w OnOrbit,
 *   więc ręczna zmiana statusu w aplikacji nie jest nadpisywana przy każdej edycji szansy. Zmiana = zdarzenie `onorbit_stage`.
 * - Reguła: wyzwalacz → status Pipeline + opcjonalnie SZKIC sekwencji z kampanii (nigdy uruchomienie wysyłki).
 * - Pierwszy odczyt połączenia ustawia punkt startowy (bez zmian wstecz). Domyślnie WYŁĄCZONE (włącza owner/admin).
 */
class OnOrbitStageSyncService
{
	public const SETTINGS_KEY = 'onorbit_stage_sync';

	public const STATE_OPTION = 'ubr_oo_stage_sync_';

	public const INTERVAL = 300;

	private const MAX_PAGES = 5;

	/** Wyzwalacz „lista Cold Mail” (rola listy folderu handlowca — w OnOrbit Cold Mail to lista, nie etap). */
	public const COLD_MAIL = 'cold_mail';

	public const STAGE_LABELS = [
		'cold' => 'Cold', 'contacting' => 'Contacting', 'qualified' => 'Qualified', 'consultation' => 'Consultation',
		'concept_workshop' => 'Concept Workshop', 'offer_preparation' => 'Offer Preparation', 'offer_sent' => 'Offer Sent',
		'negotiation' => 'Negotiation', 'on_hold' => 'On Hold', 'acquired' => 'Acquired', 'lost' => 'Lost', 'disqualified' => 'Disqualified',
		self::COLD_MAIL => 'Lista Cold Mail',
	];

	/** Domyślne reguły (do zmiany w Ustawieniach). Brak wpisu = etap bez zmiany statusu. */
	public const DEFAULT_RULES = [
		self::COLD_MAIL => 'mailing',
		'contacting' => 'contacted',
		'consultation' => 'in_discussion',
		'concept_workshop' => 'in_discussion',
		'offer_preparation' => 'in_discussion',
		'offer_sent' => 'proposal_sent',
		'negotiation' => 'in_discussion',
		'acquired' => 'won',
		'lost' => 'lost',
		'disqualified' => 'not_a_fit',
	];

	public function __construct(
		private Db $db,
		private OnOrbitRepository $repo,
		private OnOrbitClient $client,
		private OnOrbitConnectionService $connections,
		private OrganizationRepository $orgs,
		private PipelineRepository $pipeline,
		private AsyncWorker $worker,
	) {
	}

	/* ------------------------------------------------------------------ konfiguracja (Settings) */

	/**
	 * @return array<string, mixed>
	 */
	public function status(TenantContext $ctx): array
	{
		$cfg = $this->config($ctx->organizationId);
		$state = $this->state($ctx->organizationId);
		$rules = [];

		foreach (self::STAGE_LABELS as $key => $label) {
			$rule = $cfg['rules'][$key] ?? ['pipeline_status' => null, 'campaign_id' => null];
			$rules[] = ['trigger' => $key, 'label' => $label, 'pipeline_status' => $rule['pipeline_status'], 'campaign_id' => $rule['campaign_id']];
		}

		return [
			'enabled' => $cfg['enabled'],
			'rules' => $rules,
			'can_manage' => $ctx->can('organization.update'),
			'connections' => count($this->repo->connectedFor($ctx->organizationId)),
			'pipeline_statuses' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v['label']], array_keys(PipelineCatalog::STATUSES), PipelineCatalog::STATUSES),
			'campaigns' => array_map(fn ($c) => ['id' => $c['id'], 'name' => $c['name']], array_values(array_filter(app(CampaignService::class)->list($ctx, ['status' => 'active']), fn ($c) => ($c['status'] ?? '') === 'active'))),
			'last_run_at' => $state['last_run_at'] ? gmdate('c', (int) $state['last_run_at']) : null,
			'last_error' => $state['last_error'],
			'applied' => (int) $state['applied'],
			'drafts' => (int) $state['drafts'],
		];
	}

	/**
	 * @param array<string, mixed> $input enabled, rules[{trigger, pipeline_status, campaign_id}]
	 * @return array<string, mixed>
	 */
	public function save(TenantContext $ctx, array $input): array
	{
		if (! $ctx->can('organization.update')) {
			throw UbrException::forbidden('Synchronizację etapów ustawia właściciel lub administrator organizacji.');
		}

		$cfg = $this->config($ctx->organizationId);

		if (isset($input['rules']) && is_array($input['rules'])) {
			$rules = [];

			foreach (array_slice($input['rules'], 0, 30) as $r) {
				$trigger = sanitize_key((string) ($r['trigger'] ?? ''));
				$status = sanitize_key((string) ($r['pipeline_status'] ?? ''));

				if (! isset(self::STAGE_LABELS[$trigger])) {
					continue;
				}

				if ($status !== '' && ! PipelineCatalog::isStatus($status)) {
					throw UbrException::invalid('Nieznany status Pipeline w regule „' . self::STAGE_LABELS[$trigger] . '”.');
				}

				$campaignId = (int) ($r['campaign_id'] ?? 0);

				if ($campaignId > 0 && (app(CampaignService::class)->visible($ctx, $campaignId)['status'] ?? '') !== 'active') {
					throw UbrException::invalid('Kampania w regule „' . self::STAGE_LABELS[$trigger] . '” nie jest aktywna.');
				}

				$rules[$trigger] = ['pipeline_status' => $status ?: null, 'campaign_id' => $campaignId ?: null];
			}

			$cfg['rules'] = $rules;
		}

		if (array_key_exists('enabled', $input)) {
			$cfg['enabled'] = (bool) $input['enabled'];
		}

		$settings = (array) ($this->orgs->find($ctx->organizationId)['settings'] ?? []);
		$settings[self::SETTINGS_KEY] = $cfg;
		$this->orgs->update($ctx->organizationId, ['settings' => $settings]);

		return $this->status($ctx);
	}

	/** „Sprawdź teraz” — zlecenie w tle (żądanie użytkownika niczego nie pobiera z OnOrbit). */
	public function runSoon(TenantContext $ctx): array
	{
		if (! $ctx->can('organization.update')) {
			throw UbrException::forbidden();
		}

		$state = $this->state($ctx->organizationId);
		$state['due_now'] = true;
		$this->saveState($ctx->organizationId, $state);
		$this->worker->dispatchJob('onorbit_stage', 0);

		return ['queued' => true, 'message' => 'Sprawdzanie etapów OnOrbit zlecone — wynik pojawi się za chwilę.'];
	}

	/* ------------------------------------------------------------------ worker */

	public function kick(): bool
	{
		foreach ($this->enabledOrganizations() as $orgId) {
			if ($this->isDue($orgId)) {
				return $this->worker->dispatchJob('onorbit_stage', 0);
			}
		}

		return false;
	}

	/** @return array{processed: int, applied: int, drafts: int} */
	public function tick(): array
	{
		$out = ['processed' => 0, 'applied' => 0, 'drafts' => 0];

		if (! Lock::acquire('ubr_oo_stage_sync')) {
			return $out;
		}

		try {
			foreach ($this->enabledOrganizations() as $orgId) {
				if (! $this->isDue($orgId)) {
					continue;
				}

				$r = $this->sync($orgId);
				$out['processed'] += $r['processed'];
				$out['applied'] += $r['applied'];
				$out['drafts'] += $r['drafts'];
			}
		} finally {
			Lock::release('ubr_oo_stage_sync');
		}

		return $out;
	}

	/** @return array{processed: int, applied: int, drafts: int} */
	public function sync(int $orgId): array
	{
		$out = ['processed' => 0, 'applied' => 0, 'drafts' => 0];
		$cfg = $this->config($orgId);
		$state = $this->state($orgId);
		$state['last_run_at'] = time();
		$state['due_now'] = false;
		$state['last_error'] = null;
		$connections = $this->repo->connectedFor($orgId);

		if (! $cfg['enabled'] || ! $connections) {
			$state['last_error'] = $cfg['enabled'] ? 'Nikt w organizacji nie ma aktywnego połączenia z OnOrbit.' : null;
			$this->saveState($orgId, $state);

			return $out;
		}

		// Role list (lista → leads / cold_mail / …) ze wszystkich folderów handlowców organizacji.
		$kinds = [];

		foreach ($connections as $c) {
			foreach ((array) ($c['folder']['folders'] ?? []) as $f) {
				foreach ((array) ($f['lists'] ?? []) as $kind => $listId) {
					$kinds[(int) $listId] = (string) $kind;
				}
			}
		}

		foreach ($connections as $connection) {
			$token = $this->connections->token($connection);
			$ctx = $token ? $this->context($orgId, (int) $connection['user_id']) : null;

			if (! $ctx) {
				continue;
			}

			$key = (string) $connection['id'];
			$since = $state['cursors'][$key] ?? null;

			// Pierwszy odczyt połączenia = punkt startowy (bez zmian wstecz).
			if (! $since) {
				$state['cursors'][$key] = gmdate('c');
				continue;
			}

			$startedAt = gmdate('c');
			$cursor = null;
			$failed = false;

			for ($page = 0; $page < self::MAX_PAGES; $page++) {
				// Minuta zapasu na różnicę zegarów — powtórzony wiersz nic nie zmienia (porównanie z ostatnim wyzwalaczem).
				// Format „Y-m-d H:i:s” UTC — OnOrbit porównuje go wprost z tasks.updated_at (ISO z „T” porównałby się tekstowo źle).
				$query = ['updated_since' => gmdate('Y-m-d H:i:s', strtotime((string) $since) - 60), 'per_page' => 100] + ($cursor ? ['cursor' => $cursor] : []);
				$r = $this->client->opportunities($token, $query, $orgId);

				if ($r['error']) {
					$this->handleError($connection, $r['error'], $state);
					$failed = true;
					break;
				}

				foreach ((array) $r['data'] as $row) {
					$out['processed']++;

					try {
						$res = $this->applyOpportunity($ctx, $orgId, (array) $row, $kinds, $cfg['rules']);
						$out['applied'] += $res['applied'];
						$out['drafts'] += $res['draft'];
					} catch (Throwable $e) {
						Redactor::log('OnOrbit stage sync row failed: ' . $e->getMessage());
						$state['last_error'] = 'Nie udało się przetworzyć części szans: ' . mb_substr($e->getMessage(), 0, 200);
					}
				}

				$cursor = $r['meta']['next_cursor'] ?? null;

				if (! $cursor) {
					break;
				}
			}

			if (! $failed && ! $cursor) {
				$state['cursors'][$key] = $startedAt;
			}
		}

		$state['applied'] = (int) $state['applied'] + $out['applied'];
		$state['drafts'] = (int) $state['drafts'] + $out['drafts'];
		$this->saveState($orgId, $state);

		return $out;
	}

	/**
	 * @param array<string, mixed> $row wiersz GET /sales/opportunities (id, list_id, stage, updated_at, …)
	 * @param array<int, string> $kinds lista → rola listy
	 * @param array<string, array{pipeline_status: ?string, campaign_id: ?int}> $rules
	 * @return array{applied: int, draft: int}
	 */
	public function applyOpportunity(TenantContext $ctx, int $orgId, array $row, array $kinds, array $rules): array
	{
		$res = ['applied' => 0, 'draft' => 0];
		$taskId = (int) ($row['id'] ?? 0);
		$export = $taskId > 0 ? $this->repo->exportByTask($orgId, $taskId) : null;

		if (! $export) {
			return $res;
		}

		$listId = (int) ($row['list_id'] ?? 0);
		$kind = $kinds[$listId] ?? null;
		$stage = is_string($row['stage'] ?? null) ? (string) $row['stage'] : null;
		$trigger = $kind === self::COLD_MAIL ? self::COLD_MAIL : $stage;
		$previous = $export['list_kind'] === self::COLD_MAIL ? self::COLD_MAIL : $export['stage'];
		$update = ['stage' => $stage, 'list_kind' => $kind, 'remote_updated_at' => OnOrbitRunner::utc($row['updated_at'] ?? null), 'last_synced_at' => Db::now()];

		if ($listId > 0 && $listId !== (int) $export['list_id']) {
			$update['list_id'] = $listId;
			$update['task_url'] = OnOrbitClient::taskUrl((int) $export['workspace_id'], $listId, $taskId) ?? $export['task_url'];
		}

		$this->repo->updateExport((int) $export['id'], $update);

		if ($trigger === null || $trigger === $previous) {
			return $res; // szansa zmieniona, ale etap / lista te same — nic nie robimy
		}

		$prospect = $this->pipeline->prospectForCompany($orgId, (int) $export['company_id']);

		if (! $prospect || $prospect['archived_at']) {
			return $res;
		}

		$prospectId = (int) $prospect['id'];
		$label = fn (?string $t) => $t ? (self::STAGE_LABELS[$t] ?? $t) : null;
		$this->pipeline->event($orgId, $prospectId, null, 'onorbit_stage', $label($previous), (string) $label($trigger), ['task_id' => $taskId]);
		$rule = $rules[$trigger] ?? null;

		if (! $rule) {
			return $res;
		}

		if ($rule['pipeline_status'] && $rule['pipeline_status'] !== $prospect['status']) {
			app(PipelineService::class)->update($ctx, $prospectId, ['status' => $rule['pipeline_status']]);
			$res['applied'] = 1;
		}

		if ($rule['campaign_id'] && ! (int) $prospect['do_not_contact']) {
			$res['draft'] = $this->draft($orgId, (int) $export['company_id'], $prospect, (int) $rule['campaign_id'], $ctx) ? 1 : 0;
		}

		return $res;
	}

	/**
	 * Szkic sekwencji z kampanii dla opiekuna firmy — tylko gdy firma nie ma szkicu ani trwającej sekwencji.
	 * Odbiorca: pierwszy decydent z e-mailem bez blokad, inaczej ogólny e-mail firmy; brak = szkic bez odbiorcy.
	 *
	 * @param array<string, mixed> $prospect
	 */
	private function draft(int $orgId, int $companyId, array $prospect, int $campaignId, TenantContext $fallback): bool
	{
		$existing = (int) $this->db->value("SELECT COUNT(*) FROM {$this->db->table(Tables::SEQ_SEQUENCES)} WHERE organization_id = %d AND company_id = %d AND status IN ('draft','scheduled','active','paused','error')", $orgId, $companyId);

		if ($existing) {
			return false;
		}

		$ctx = ($prospect['owner_user_id'] ? $this->context($orgId, (int) $prospect['owner_user_id']) : null) ?? $fallback;
		$sequences = app(SequenceService::class);
		$recipient = null;

		foreach ($sequences->recipients($ctx, $companyId)['options'] as $o) {
			if (! $o['blockers'] && ! $o['conflict']) {
				$recipient = ['source' => $o['source'], 'email' => $o['email'], 'contact_id' => $o['contact_id']];

				if ($o['source'] === 'contact') {
					break;
				}
			}
		}

		$sequences->create($ctx, $companyId, ['campaign_id' => $campaignId] + ($recipient ? ['recipient' => $recipient] : []));

		return true;
	}

	/* ------------------------------------------------------------------ pomocnicze */

	/**
	 * Zapisana konfiguracja albo domyślne reguły (synchronizacja domyślnie wyłączona).
	 *
	 * @return array{enabled: bool, rules: array<string, array{pipeline_status: ?string, campaign_id: ?int}>}
	 */
	public function config(int $orgId): array
	{
		$raw = ($this->orgs->find($orgId)['settings'] ?? [])[self::SETTINGS_KEY] ?? null;

		if (! is_array($raw)) {
			return ['enabled' => false, 'rules' => array_map(fn ($s) => ['pipeline_status' => $s, 'campaign_id' => null], self::DEFAULT_RULES)];
		}

		$rules = [];

		foreach ((array) ($raw['rules'] ?? []) as $trigger => $r) {
			if (isset(self::STAGE_LABELS[$trigger]) && is_array($r)) {
				$rules[$trigger] = ['pipeline_status' => $r['pipeline_status'] ?? null, 'campaign_id' => isset($r['campaign_id']) ? (int) $r['campaign_id'] : null];
			}
		}

		return ['enabled' => ! empty($raw['enabled']), 'rules' => $rules];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function state(int $orgId): array
	{
		return (array) get_option(self::STATE_OPTION . $orgId, []) + ['cursors' => [], 'last_run_at' => null, 'last_error' => null, 'applied' => 0, 'drafts' => 0, 'due_now' => false];
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function saveState(int $orgId, array $state): void
	{
		update_option(self::STATE_OPTION . $orgId, $state, false);
	}

	private function isDue(int $orgId): bool
	{
		$s = $this->state($orgId);

		return ! empty($s['due_now']) || ! $s['last_run_at'] || (int) $s['last_run_at'] <= time() - self::INTERVAL;
	}

	/** @return list<int> */
	private function enabledOrganizations(): array
	{
		return array_values(array_filter($this->repo->organizationsWithConnections(), fn ($id) => $this->config($id)['enabled']));
	}

	private function context(int $orgId, int $userId): ?TenantContext
	{
		$role = app(MemberRepository::class)->role($orgId, $userId);

		return $role ? new TenantContext($userId, $orgId, $role, $this->orgs->find($orgId) ?? ['id' => $orgId]) : null;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @param array<string, mixed> $state
	 */
	private function handleError(array $connection, OnOrbitError $e, array &$state): void
	{
		if ($e->needsReconnect()) {
			$this->connections->markReconnect((int) $connection['id'], $e->getMessage());
		}

		$state['last_error'] = $e->getMessage();
	}
}
