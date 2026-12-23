<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\Http\UrlGuard;
use App\Ubr\Infrastructure\Repositories\CompanyRepository;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Repositories\PipelineRepository;
use App\Ubr\Support\UbrException;

/**
 * Eksport firm do Sales Pipeline OnOrbit — WYŁĄCZNIE przez kolejkę (OnOrbitRunner), nigdy w żądaniu użytkownika.
 *
 * - Jedna szansa na firmę w organizacji (`ubr_onorbit_exports` UNIQUE org + firma); ponowny eksport = aktualizacja.
 * - Token organizacji (OnOrbitConnectionService); szansa trafia do folderu OPIEKUNA firmy (przypisanie handlowca →
 *   folder w Sales Pipeline); firma bez opiekuna → folder osoby, która eksportuje. Bez folderu → komunikat, bez eksportu.
 * - Po „Przejmij firmę” (ustawienie organizacji, domyślnie wyłączone) szansa powstaje automatycznie w tle.
 */
class OnOrbitExportService
{
	public const BULK_MAX = 20;

	public const SETTING_ON_CLAIM = 'onorbit_on_claim';

	public const STATUS_LABELS = [
		'queued' => 'W kolejce', 'running' => 'W toku', 'success' => 'Sukces', 'failed' => 'Błąd',
		'skipped_duplicate' => 'Pominięto (już jest)', 'cancelled' => 'Anulowano', 'skipped' => 'Pominięto',
	];

	public function __construct(
		private OnOrbitRepository $repo,
		private CompanyRepository $companies,
		private PipelineRepository $pipeline,
		private OnOrbitConnectionService $connections,
		private OnOrbitRunner $runner,
	) {
	}

	public static function dailyLimit(?int $organizationId = null): int
	{
		$limit = defined('UBR_ONORBIT_DAILY_NEW_TASKS') ? (int) UBR_ONORBIT_DAILY_NEW_TASKS : 100;

		return max(1, (int) apply_filters('ubr/onorbit/daily_new_tasks', $limit, $organizationId));
	}

	/**
	 * Ręczny eksport (karta firmy / zaznaczone wiersze).
	 *
	 * @param list<int> $companyIds
	 * @param string $mode create (nowa szansa albo pominięcie, gdy już jest) | update (odśwież dane w istniejącej)
	 * @return array<string, mixed>
	 */
	public function request(TenantContext $ctx, array $companyIds, string $mode = 'create'): array
	{
		$this->assert($ctx, 'onorbit.export');
		$companyIds = array_values(array_unique(array_filter(array_map('intval', $companyIds))));

		if ($companyIds === []) {
			throw UbrException::invalid('Nie wybrano firm.');
		}

		if (count($companyIds) > self::BULK_MAX) {
			throw UbrException::invalid(sprintf('Jednorazowo można wyeksportować maks. %d firm.', self::BULK_MAX));
		}

		if (! in_array($mode, ['create', 'update'], true)) {
			throw UbrException::invalid('Nieznany tryb eksportu.');
		}

		if (! OnOrbitConnectionService::enabled()) {
			throw UbrException::invalid('Integracja OnOrbit nie jest skonfigurowana (UBR_ONORBIT_URL w wp-config.php).');
		}

		$batch = count($companyIds) > 1 ? wp_generate_uuid4() : null;
		$queued = [];
		$skipped = [];
		$newCount = 0;
		$left = self::dailyLimit($ctx->organizationId) - $this->repo->countNewSince($ctx->organizationId, gmdate('Y-m-d 00:00:00'));

		foreach ($companyIds as $companyId) {
			$company = $this->companies->find($companyId);

			if (! $company || ! $this->companies->isVisibleTo($companyId, $ctx->organizationId)) {
				if (count($companyIds) === 1) {
					throw UbrException::notFound('Nie znaleziono firmy.');
				}

				$skipped[] = ['company_id' => $companyId, 'reason' => 'not_found'];
				continue;
			}

			$prospect = $this->pipeline->prospectForCompany($ctx->organizationId, $companyId);

			if ($prospect && $prospect['archived_at']) {
				$skipped[] = ['company_id' => $companyId, 'name' => $company['name'], 'reason' => 'archived', 'message' => 'Firma zarchiwizowana — nie eksportujemy.'];
				continue;
			}

			$result = $this->plan($ctx, $company, $prospect, $mode, $batch, $newCount, $left);

			if (isset($result['job_id'])) {
				$queued[] = $result;
			} else {
				$skipped[] = $result;
			}
		}

		if ($queued) {
			$this->runner->kick();
		}

		$labels = ['already_exported' => 'już w OnOrbit', 'in_progress' => 'eksport w toku', 'not_exported' => 'brak wcześniejszego eksportu', 'archived' => 'zarchiwizowane', 'not_found' => 'firma niedostępna', 'limit' => 'dzienny limit nowych szans', 'no_connection' => 'OnOrbit nie jest połączony', 'no_folder' => 'opiekun bez folderu w OnOrbit'];
		$summary = [];

		foreach ($skipped as $s) {
			$summary[$s['reason']] = ($summary[$s['reason']] ?? 0) + 1;
		}

		return [
			'queued' => $queued,
			'skipped' => $skipped,
			'batch_id' => $batch,
			'message' => count($companyIds) === 1 && $skipped
				? (string) ($skipped[0]['message'] ?? 'Pominięto.')
				: trim(sprintf('Zlecono operacji OnOrbit: %d.', count($queued)) . ($summary ? ' Pominięto: ' . implode(', ', array_map(fn ($k, $n) => ($labels[$k] ?? $k) . ' (' . $n . ')', array_keys($summary), $summary)) . '.' : '')),
		];
	}

	/**
	 * Połączenie organizacji i folder, do którego trafi firma: opiekuna, a bez opiekuna — osoby eksportującej.
	 * `connection` = null, gdy brak gotowego połączenia albo ta osoba nie ma folderu (`reason` mówi, które).
	 *
	 * @param array<string, mixed>|null $prospect
	 * @return array{connection: ?array<string, mixed>, user_id: int, folder: ?array<string, mixed>, reason: ?string, message: ?string}
	 */
	public function connectionFor(TenantContext $ctx, ?array $prospect): array
	{
		$userId = $prospect && ! empty($prospect['owner_user_id']) ? (int) $prospect['owner_user_id'] : $ctx->userId;
		$c = $this->connections->connection($ctx->organizationId);

		if (! $c || $c['status'] !== 'connected' || ! $this->connections->token($c)) {
			$message = $c ? 'Połączenie z OnOrbit wymaga nowego tokenu — właściciel lub administrator wkleja go w Ustawieniach → OnOrbit.' : 'OnOrbit nie jest połączony — właściciel lub administrator łączy go w Ustawieniach → OnOrbit.';

			return ['connection' => null, 'user_id' => $userId, 'folder' => null, 'reason' => 'no_connection', 'message' => $message];
		}

		$folder = $this->connections->assignment($c, $ctx->organizationId, $userId)['folder'];

		if (! $folder) {
			$who = $userId === $ctx->userId ? 'Nie masz' : sprintf('Opiekun firmy (%s) nie ma', app(PipelineService::class)->userBrief($userId)['name'] ?? '#' . $userId);

			return ['connection' => null, 'user_id' => $userId, 'folder' => null, 'reason' => 'no_folder', 'message' => $who . ' przypisanego folderu w Sales Pipeline OnOrbit — przypisanie ustawia właściciel lub administrator (Ustawienia → OnOrbit).'];
		}

		return ['connection' => $c, 'user_id' => $userId, 'folder' => $folder, 'reason' => null, 'message' => null];
	}

	/**
	 * @param array<string, mixed> $company
	 * @param array<string, mixed>|null $prospect
	 * @return array<string, mixed>
	 */
	private function plan(TenantContext $ctx, array $company, ?array $prospect, string $mode, ?string $batch, int &$newCount, int $left): array
	{
		$companyId = (int) $company['id'];
		$base = ['company_id' => $companyId, 'name' => $company['name']];
		$existing = $this->repo->exportFor($ctx->organizationId, $companyId);

		if ($existing && in_array($existing['export_status'], ['queued', 'running'], true)) {
			return $base + ['reason' => 'in_progress', 'message' => 'Eksport tej firmy już trwa.', 'export_id' => (int) $existing['id']];
		}

		$found = $this->connectionFor($ctx, $prospect);
		$connection = $found['connection'];

		if (! $connection) {
			return $base + ['reason' => $found['reason'], 'message' => $found['message']];
		}

		// Zadanie w imieniu handlowca, do którego folderu trafia szansa (kontekst danych i pole „Właściciel”).
		$job = fn (string $operation, int $exportId) => $this->repo->createJob([
			'organization_id' => $ctx->organizationId, 'user_id' => $found['user_id'], 'connection_id' => (int) $connection['id'], 'export_id' => $exportId,
			'company_id' => $companyId, 'operation' => $operation, 'trigger_type' => $batch ? 'bulk' : 'manual', 'batch_id' => $batch,
		]);

		if ($existing && $existing['export_status'] === 'success' && $existing['task_id']) {
			if ($mode === 'create') {
				return $base + ['reason' => 'already_exported', 'message' => 'Firma jest już w OnOrbit.', 'task_url' => UrlGuard::httpUrl($existing['task_url']), 'export_id' => (int) $existing['id']];
			}

			if ($this->repo->hasActiveJob($ctx->organizationId, $companyId, 'update')) {
				return $base + ['reason' => 'in_progress', 'message' => 'Aktualizacja już trwa.'];
			}

			return $base + ['job_id' => $job('update', (int) $existing['id']), 'export_id' => (int) $existing['id'], 'operation' => 'update'];
		}

		if ($mode === 'update') {
			return $base + ['reason' => 'not_exported', 'message' => 'Firma nie ma jeszcze szansy w OnOrbit.'];
		}

		if ($newCount >= $left) {
			return $base + ['reason' => 'limit', 'message' => sprintf('Dzienny limit nowych szans OnOrbit (%d) wyczerpany.', self::dailyLimit($ctx->organizationId))];
		}

		$exportId = $this->reserve($ctx->organizationId, $companyId, $prospect, $connection, $found['user_id'], $existing);

		if ($exportId === null) {
			return $base + ['reason' => 'in_progress', 'message' => 'Eksport tej firmy został już zlecony (równoległe kliknięcie).'];
		}

		$newCount++;

		return $base + ['job_id' => $job('create', $exportId), 'export_id' => $exportId, 'operation' => 'create'];
	}

	/**
	 * Rekord eksportu: nowy albo ten sam po jednoznacznym błędzie (bez nowego klucza idempotencji — ponowienie tego samego
	 * żądania nie może utworzyć drugiej szansy).
	 *
	 * @param array<string, mixed>|null $prospect
	 * @param array<string, mixed> $connection
	 * @param int $userId handlowiec, do którego folderu trafia szansa
	 * @param array<string, mixed>|null $existing
	 */
	private function reserve(int $orgId, int $companyId, ?array $prospect, array $connection, int $userId, ?array $existing): ?int
	{
		$data = ['user_id' => $userId, 'connection_id' => (int) $connection['id'], 'workspace_id' => $connection['workspace_id'] !== null ? (int) $connection['workspace_id'] : null, 'last_error' => null];

		if ($existing) {
			$this->repo->updateExport((int) $existing['id'], $data + ['export_status' => 'queued', 'prospect_id' => $prospect ? (int) $prospect['id'] : $existing['prospect_id']]);

			return (int) $existing['id'];
		}

		return $this->repo->reserveExport($data + [
			'organization_id' => $orgId, 'company_id' => $companyId, 'prospect_id' => $prospect ? (int) $prospect['id'] : null,
			'idempotency_key' => 'ubr-' . $orgId . '-' . $companyId . '-' . bin2hex(random_bytes(6)),
		]);
	}

	/**
	 * Stan OnOrbit dla firmy (karta firmy / sekcja Sprzedaż).
	 *
	 * @return array<string, mixed>
	 */
	public function forCompany(TenantContext $ctx, int $companyId): array
	{
		if (! $ctx->can('pipeline.view')) {
			throw UbrException::forbidden();
		}

		if (! $this->companies->isVisibleTo($companyId, $ctx->organizationId)) {
			throw UbrException::notFound('Nie znaleziono firmy.');
		}

		$prospect = $this->pipeline->prospectForCompany($ctx->organizationId, $companyId);
		$found = $this->connectionFor($ctx, $prospect);
		$export = $this->repo->exportFor($ctx->organizationId, $companyId);

		return [
			'configured' => OnOrbitConnectionService::enabled(),
			'connection' => $found['connection'] ? ['folder' => $found['folder']['name'] ?? null, 'user' => app(PipelineService::class)->userBrief($found['user_id']), 'mine' => $found['user_id'] === $ctx->userId] : null,
			'missing' => $found['connection'] ? null : ['reason' => $found['reason'], 'message' => $found['message']],
			'current' => $export ? $this->presentExport($export) : null,
			'history' => array_map(fn ($j) => $this->presentJob($j), $this->repo->jobsForCompany($ctx->organizationId, $companyId)),
			'can_export' => $ctx->can('onorbit.export'),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function batch(TenantContext $ctx, string $batchId): array
	{
		$this->assert($ctx, 'onorbit.export');
		$counts = $this->repo->batchCounts($ctx->organizationId, preg_replace('/[^a-f0-9-]/', '', $batchId) ?? '');
		$active = ($counts['queued'] ?? 0) + ($counts['running'] ?? 0);

		return ['counts' => $counts, 'done' => $active === 0, 'total' => array_sum($counts)];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function recent(TenantContext $ctx): array
	{
		$this->assert($ctx, 'onorbit.export');

		return array_map(fn ($j) => $this->presentJob($j) + ['company' => ['id' => (int) $j['company_id'], 'name' => $j['company_name']]], $this->repo->recentJobs($ctx->organizationId));
	}

	/** Automatyczna szansa w OnOrbit po przejęciu firmy (ustawienie organizacji albo UBR_ONORBIT_ON_CLAIM; domyślnie wyłączone). */
	public static function claimEnabled(int $organizationId): bool
	{
		$org = app(OrganizationRepository::class)->find($organizationId);
		$setting = $org['settings'][self::SETTING_ON_CLAIM] ?? null;
		$default = defined('UBR_ONORBIT_ON_CLAIM') && constant('UBR_ONORBIT_ON_CLAIM');

		return (bool) apply_filters('ubr/onorbit/on_claim', $setting === null ? $default : (bool) $setting, $organizationId);
	}

	/**
	 * @return array{enabled: bool, can_manage: bool}
	 */
	public function claimSyncStatus(TenantContext $ctx): array
	{
		return ['enabled' => self::claimEnabled($ctx->organizationId), 'can_manage' => $ctx->can('organization.update')];
	}

	/**
	 * @param array<string, mixed> $input enabled (bool)
	 * @return array{enabled: bool, can_manage: bool}
	 */
	public function saveClaimSync(TenantContext $ctx, array $input): array
	{
		if (! $ctx->can('organization.update')) {
			throw UbrException::forbidden();
		}

		$orgs = app(OrganizationRepository::class);
		$settings = (array) ($orgs->find($ctx->organizationId)['settings'] ?? []);
		$settings[self::SETTING_ON_CLAIM] = ! empty($input['enabled']);
		$orgs->update($ctx->organizationId, ['settings' => $settings]);

		return $this->claimSyncStatus($ctx);
	}

	/**
	 * Szansa w OnOrbit po „Przejmij firmę” (w tle). Nigdy nie rzuca wyjątku — brak konfiguracji lub błąd OnOrbit
	 * nie może zablokować przejęcia. Istniejąca szansa → aktualizacja danych.
	 *
	 * @return array{status: string, message: string, job_id?: int}
	 */
	public function queueForClaim(TenantContext $ctx, int $companyId, ?int $prospectId = null): array
	{
		try {
			if (! OnOrbitConnectionService::enabled()) {
				return ['status' => 'needs_config', 'message' => 'Integracja OnOrbit nie jest skonfigurowana.'];
			}

			if (! self::claimEnabled($ctx->organizationId)) {
				return ['status' => 'disabled', 'message' => 'Automatyczne szanse w OnOrbit po przejęciu są wyłączone.'];
			}

			if (! $ctx->can('onorbit.export')) {
				return ['status' => 'needs_config', 'message' => 'Brak uprawnienia do eksportu OnOrbit.'];
			}

			// Po przejęciu opiekunem jest przejmujący — jego folder handlowca.
			$found = $this->connectionFor($ctx, ['owner_user_id' => $ctx->userId]);
			$connection = $found['connection'];

			if (! $connection) {
				return ['status' => 'needs_config', 'message' => (string) $found['message']];
			}

			$existing = $this->repo->exportFor($ctx->organizationId, $companyId);
			$job = fn (string $operation, int $exportId) => $this->repo->createJob(['organization_id' => $ctx->organizationId, 'user_id' => $ctx->userId, 'connection_id' => (int) $connection['id'], 'export_id' => $exportId, 'company_id' => $companyId, 'operation' => $operation, 'trigger_type' => 'claim']);

			if ($existing && $existing['export_status'] === 'success' && $existing['task_id']) {
				if ($this->repo->hasActiveJob($ctx->organizationId, $companyId, 'update')) {
					return ['status' => 'linked', 'message' => 'Firma ma już szansę w OnOrbit.'];
				}

				$id = $job('update', (int) $existing['id']);
				$this->runner->kick();

				return ['status' => 'linked', 'message' => 'Firma ma już szansę w OnOrbit — dane zostaną zaktualizowane.', 'job_id' => $id];
			}

			if ($existing && in_array($existing['export_status'], ['queued', 'running'], true)) {
				return ['status' => 'in_progress', 'message' => 'Synchronizacja z OnOrbit już trwa.'];
			}

			if ($this->repo->countNewSince($ctx->organizationId, gmdate('Y-m-d 00:00:00')) >= self::dailyLimit($ctx->organizationId)) {
				return ['status' => 'limit', 'message' => sprintf('Dzienny limit nowych szans OnOrbit (%d) wyczerpany — wyślij jutro z karty firmy.', self::dailyLimit($ctx->organizationId))];
			}

			$prospect = $prospectId ? ['id' => $prospectId] : $this->pipeline->prospectForCompany($ctx->organizationId, $companyId);
			$exportId = $this->reserve($ctx->organizationId, $companyId, $prospect, $connection, $ctx->userId, $existing);

			if ($exportId === null) {
				return ['status' => 'in_progress', 'message' => 'Synchronizacja z OnOrbit już trwa.'];
			}

			$id = $job('create', $exportId);
			$this->runner->kick();

			return ['status' => 'queued', 'message' => 'Szansa w OnOrbit zostanie utworzona w tle.', 'job_id' => $id];
		} catch (\Throwable $e) {
			error_log('[ubr] OnOrbit claim export for company #' . $companyId . ' not queued: ' . $e->getMessage());

			return ['status' => 'error', 'message' => 'Nie udało się zlecić eksportu do OnOrbit — spróbuj z karty firmy.'];
		}
	}

	/**
	 * Po zmianie danych firmy (np. zakończona analiza decydenta) — aktualizacja istniejących szans (bez tworzenia nowych).
	 */
	public function queueUpdate(int $companyId): int
	{
		$queued = 0;

		foreach ($this->repo->exportsForCompanyAllOrgs($companyId) as $export) {
			if ($export['export_status'] !== 'success' || ! $export['task_id'] || ! $export['connection_id']) {
				continue;
			}

			if ($this->repo->hasActiveJob((int) $export['organization_id'], $companyId, 'update')) {
				continue;
			}

			$this->repo->createJob(['organization_id' => (int) $export['organization_id'], 'user_id' => (int) $export['user_id'], 'connection_id' => (int) $export['connection_id'], 'export_id' => (int) $export['id'], 'company_id' => $companyId, 'operation' => 'update', 'trigger_type' => 'auto']);
			$queued++;
		}

		if ($queued) {
			$this->runner->kick();
		}

		return $queued;
	}

	/**
	 * Status w karcie przejętej firmy (panel przejęcia).
	 *
	 * @return array{key: string, label: string, task_url: ?string, conflicts: list<mixed>, message: ?string}
	 */
	public function claimStatus(TenantContext $ctx, int $companyId): array
	{
		$out = fn (string $key, string $label, ?string $url = null, ?string $message = null) => ['key' => $key, 'label' => $label, 'task_url' => $url, 'conflicts' => [], 'message' => $message];

		if (! self::claimEnabled($ctx->organizationId)) {
			return $out('disabled', 'Wyłączone', null, 'Szanse w OnOrbit po przejęciu są wyłączone — włącza je właściciel lub administrator (Ustawienia → OnOrbit).');
		}

		$export = $this->repo->exportFor($ctx->organizationId, $companyId);

		if (! $export) {
			$found = $this->connectionFor($ctx, ['owner_user_id' => $ctx->userId]);

			return $found['connection'] ? $out('none', 'Oczekuje na synchronizację') : $out('needs_config', 'Wymaga konfiguracji', null, $found['message']);
		}

		$url = UrlGuard::httpUrl($export['task_url'] ?? null);

		return match ($export['export_status']) {
			'success' => $out('added', 'Dodano do OnOrbit', $url),
			'queued' => $out('queued', 'Oczekuje na synchronizację', $url),
			'running' => $out('running', 'Synchronizacja w toku', $url),
			default => $out('error', 'Błąd synchronizacji', $url, $export['last_error'] ?: null),
		};
	}

	/**
	 * @param array<string, mixed> $e
	 * @return array<string, mixed>
	 */
	public function presentExport(array $e): array
	{
		return [
			'id' => (int) $e['id'],
			'status' => $e['export_status'],
			'status_label' => self::STATUS_LABELS[$e['export_status']] ?? $e['export_status'],
			'task_url' => UrlGuard::httpUrl($e['task_url'] ?? null),
			'stage' => $e['stage'],
			'stage_label' => $e['stage'] ? (OnOrbitStageSyncService::STAGE_LABELS[$e['stage']] ?? $e['stage']) : null,
			'list_kind' => $e['list_kind'],
			'user' => app(PipelineService::class)->userBrief($e['user_id'] ? (int) $e['user_id'] : null),
			'exported_at' => $e['exported_at'] ? gmdate('c', strtotime($e['exported_at'] . ' UTC')) : null,
			'last_synced_at' => $e['last_synced_at'] ? gmdate('c', strtotime($e['last_synced_at'] . ' UTC')) : null,
			'error' => $e['last_error'],
		];
	}

	/**
	 * @param array<string, mixed> $j
	 * @return array<string, mixed>
	 */
	private function presentJob(array $j): array
	{
		return [
			'id' => (int) $j['id'],
			'operation' => $j['operation'],
			'operation_label' => ['create' => 'Eksport', 'update' => 'Aktualizacja szansy'][$j['operation']] ?? $j['operation'],
			'status' => $j['status'],
			'status_label' => self::STATUS_LABELS[$j['status']] ?? $j['status'],
			'trigger' => $j['trigger_type'],
			'attempts' => (int) $j['attempts'],
			'user' => app(PipelineService::class)->userBrief($j['user_id'] ? (int) $j['user_id'] : null),
			'error' => $j['error_message'],
			'at' => gmdate('c', strtotime(($j['finished_at'] ?: $j['created_at']) . ' UTC')),
		];
	}

	private function assert(TenantContext $ctx, string $ability): void
	{
		if (! $ctx->can($ability)) {
			throw UbrException::forbidden();
		}
	}
}
