<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitClient;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitError;
use App\Ubr\Infrastructure\Queue\AsyncWorker;
use App\Ubr\Infrastructure\Repositories\MemberRepository;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Repositories\PipelineRepository;
use App\Ubr\Support\Lock;
use App\Ubr\Support\Redactor;
use Throwable;

/**
 * Kolejka operacji OnOrbit (create / update szansy w Sales Pipeline) — worker loopback (`ubr_job_worker`, zadanie
 * 'onorbit'), WP-Cron `ubr_onorbit_tick`, healthcheck. Jedna operacja na krok, blokada rekordu, limit prób (3)
 * z Retry-After przy 429. Tworzenie z Idempotency-Key eksportu — ponowienie po timeoucie nie tworzy duplikatu.
 *
 * Treść: ten sam blok opisu co dla ClickUp (ClickUpTaskBuilder — tylko dane faktycznie znane) + pola sprzedażowe
 * OnOrbit rozpoznawane po `options.sales_key` (company, contact, industry, source, owner). Aktualizacja zmienia tylko
 * blok między znacznikami (gdy nie był edytowany ręcznie) i uzupełnia PUSTE pola — nigdy statusu, etapu ani listy.
 */
class OnOrbitRunner
{
	public const CRON_HOOK = 'ubr_onorbit_tick';

	public const MAX_ATTEMPTS = 3;

	public function __construct(
		private OnOrbitRepository $repo,
		private OnOrbitClient $client,
		private OnOrbitConnectionService $connections,
		private ClickUpTaskBuilder $builder,
		private PipelineRepository $pipeline,
		private AsyncWorker $worker,
	) {
	}

	/**
	 * @return array{processed: int, status: ?string, remaining_due: int}
	 */
	public function tick(bool $chain = true, int $max = 5): array
	{
		if (! Lock::acquire('ubr_onorbit_lock')) {
			return ['processed' => 0, 'status' => null, 'remaining_due' => $this->repo->countDue()];
		}

		$processed = 0;
		$status = null;

		try {
			foreach ($this->repo->failExhausted(self::MAX_ATTEMPTS + 1) as $dead) {
				$this->failExport($dead, 'Operacja przerwana — proces workera został zakończony po kilku próbach.');
				$this->finish($dead, 'failed', 'Operacja przerwana — proces workera został zakończony po kilku próbach.', OnOrbitError::NETWORK);
			}

			while ($processed < $max && ($job = $this->repo->claim(90))) {
				$processed++;

				try {
					$status = $this->process($job);
				} catch (Throwable $e) {
					Redactor::log('OnOrbit job #' . $job['id'] . ' failed: ' . $e->getMessage());
					$this->failExport($job, 'Nieoczekiwany błąd operacji.');
					$status = $this->finish($job, 'failed', 'Nieoczekiwany błąd operacji.', OnOrbitError::INVALID);
				}
			}
		} finally {
			Lock::release('ubr_onorbit_lock');
		}

		$due = $this->repo->countDue();

		if ($chain && $due > 0) {
			$this->worker->dispatchJob('onorbit', 0);
		}

		return ['processed' => $processed, 'status' => $status, 'remaining_due' => $due];
	}

	public function kick(): bool
	{
		if ($this->repo->countDue() === 0) {
			return false;
		}

		if (! wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_single_event(time() + 60, self::CRON_HOOK);
		}

		return $this->worker->dispatchJob('onorbit', 0);
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private function process(array $job): string
	{
		$export = $job['export_id'] ? $this->repo->export((int) $job['organization_id'], (int) $job['export_id']) : null;

		if (! $export) {
			return $this->finish($job, 'cancelled', 'Rekord eksportu nie istnieje.');
		}

		// Zawsze aktualne połączenie organizacji (nowy token administratora przejmuje zaplanowane operacje).
		$connection = $this->connections->connection((int) $job['organization_id']);

		if (! $connection) {
			$this->failExport($job, 'OnOrbit nie jest połączony (rozłączono).');

			return $this->finish($job, 'failed', 'OnOrbit nie jest połączony (rozłączono).', OnOrbitError::AUTH);
		}

		$token = $this->connections->token($connection);

		if (! $token) {
			$this->failExport($job, 'Połączenie OnOrbit wymaga nowego tokenu.');

			return $this->finish($job, 'failed', 'Połączenie OnOrbit wymaga nowego tokenu.', OnOrbitError::AUTH);
		}

		$ctx = $this->context($job);

		if (! $ctx) {
			return $this->finish($job, 'cancelled', 'Użytkownik nie należy już do organizacji.');
		}

		// Handlowiec szansy → osoba i folder w OnOrbit (przypisanie z ustawień organizacji).
		$target = $this->connections->assignment($connection, (int) $job['organization_id'], (int) ($export['user_id'] ?: $job['user_id']));

		return $job['operation'] === 'update'
			? $this->update($job, $export, $connection, $target, $token, $ctx)
			: $this->create($job, $export, $connection, $target, $token, $ctx);
	}

	/**
	 * @param array<string, mixed> $job
	 * @param array<string, mixed> $export
	 * @param array<string, mixed> $connection
	 * @param array<string, mixed> $target OnOrbitConnectionService::assignment()
	 */
	private function create(array $job, array $export, array $connection, array $target, string $token, TenantContext $ctx): string
	{
		if ($export['export_status'] === 'success' && $export['task_id']) {
			return $this->finish($job, 'skipped_duplicate', 'Firma ma już szansę w OnOrbit.');
		}

		$orgId = (int) $job['organization_id'];
		$lists = (array) ($target['folder']['lists'] ?? []);
		$prospect = $this->pipeline->prospectForCompany($orgId, (int) $export['company_id']);
		// Firma w Mailing (Cold Mail) → lista Cold Mail folderu, inaczej Leads.
		$kind = ($prospect['status'] ?? '') === 'mailing' && ! empty($lists['cold_mail']) ? 'cold_mail' : 'leads';
		$listId = (int) ($lists[$kind] ?? 0);

		if ($listId <= 0) {
			return $this->handleError($job, $export, $connection, new OnOrbitError(OnOrbitError::CONFIG, $target['folder'] ? 'Folder handlowca w OnOrbit nie ma listy „Leads” — kliknij „Testuj / odśwież foldery” w Ustawieniach → OnOrbit.' : 'Handlowiec nie ma przypisanego folderu OnOrbit (Ustawienia → OnOrbit).'));
		}

		$this->repo->updateExport((int) $export['id'], ['export_status' => 'running']);
		$list = $this->client->getList($token, $listId, $orgId);

		if ($list['error']) {
			return $this->handleError($job, $export, $connection, $list['error']);
		}

		$statusId = self::coldStatus((array) ($list['data']['statuses'] ?? []));

		if (! $statusId) {
			return $this->handleError($job, $export, $connection, new OnOrbitError(OnOrbitError::CONFIG, 'Lista w OnOrbit nie ma otwartego statusu.'));
		}

		$content = $this->content($ctx, (int) $export['company_id']);
		$payload = [
			'list_id' => $listId,
			'title' => mb_substr($content['name'], 0, 255),
			'status_id' => $statusId,
			'description' => $content['block'],
		];

		// Szansa z „Przejmij firmę” → termin = dzień przejęcia (czas lokalny WP). Data z chwili zlecenia, nie wykonania:
		// ponowienie z tym samym Idempotency-Key musi wysłać identyczną treść także po północy.
		if (($job['trigger_type'] ?? '') === 'claim') {
			$claimedAt = strtotime((string) ($job['created_at'] ?? '') . ' UTC');
			$payload['due_date'] = wp_date('Y-m-d', $claimedAt ?: time());
		}

		// Przypisanie do handlowca = osoba OnOrbit z tym samym e-mailem (jak pole „Właściciel”); bez dopasowania — bez przypisania.
		if (! empty($target['onorbit_user_id'])) {
			$payload['assignee_ids'] = [(int) $target['onorbit_user_id']];
		}

		$values = self::salesValues((array) ($list['data']['fields'] ?? []), $content, $target, []);

		if ($values) {
			$payload['custom_values'] = $values;
		}

		$res = $this->client->createTask($token, $payload, (string) $export['idempotency_key'], $orgId);

		if ($res['error']) {
			return $this->handleError($job, $export, $connection, $res['error']);
		}

		$task = (array) $res['data'];
		$taskId = (int) ($task['id'] ?? 0);

		if ($taskId <= 0) {
			return $this->handleError($job, $export, $connection, new OnOrbitError(OnOrbitError::SERVER, 'OnOrbit nie zwrócił identyfikatora szansy.'));
		}

		$workspaceId = (int) ($task['workspace_id'] ?? $connection['workspace_id'] ?? 0);
		$url = mb_substr((string) OnOrbitClient::taskUrl($workspaceId, (int) ($task['list_id'] ?? $listId), $taskId), 0, 255);
		$this->repo->updateExport((int) $export['id'], [
			'export_status' => 'success', 'task_id' => $taskId, 'task_url' => $url ?: null, 'workspace_id' => $workspaceId ?: null, 'list_id' => (int) ($task['list_id'] ?? $listId),
			'list_kind' => $kind, 'stage' => 'cold', 'managed_hash' => $content['hash'], 'remote_updated_at' => self::utc($task['updated_at'] ?? null),
			'exported_at' => Db::now(), 'last_synced_at' => Db::now(), 'last_error' => null,
		]);

		if ($export['prospect_id'] || $prospect) {
			$this->pipeline->event($orgId, (int) ($export['prospect_id'] ?: $prospect['id']), (int) $job['user_id'], 'onorbit_export', null, $url ?: ('#' . $taskId));
		}

		app(PipelineService::class)->forgetStats($orgId);
		$this->repo->updateConnection((int) $connection['id'], ['last_error' => null]);

		return $this->finish($job, 'success', null, null);
	}

	/**
	 * Aktualizacja: blok opisu zarządzany przez integrację (jeśli nie zmieniony ręcznie) + uzupełnienie pustych pól.
	 *
	 * @param array<string, mixed> $job
	 * @param array<string, mixed> $export
	 * @param array<string, mixed> $connection
	 * @param array<string, mixed> $target OnOrbitConnectionService::assignment()
	 */
	private function update(array $job, array $export, array $connection, array $target, string $token, TenantContext $ctx): string
	{
		$orgId = (int) $job['organization_id'];
		$res = $this->client->getTask($token, (int) $export['task_id'], $orgId);

		if ($res['error']) {
			if ($res['error']->kind === OnOrbitError::NOT_FOUND) {
				$this->repo->updateExport((int) $export['id'], ['last_error' => 'Szansa nie istnieje w OnOrbit albo właściciel tokenu jej nie widzi.']);
			}

			return $this->handleError($job, $export, $connection, $res['error'], false);
		}

		$task = (array) $res['data'];
		$content = $this->content($ctx, (int) $export['company_id']);
		$current = (string) ($task['description'] ?? '');
		$replaced = ClickUpTaskBuilder::replaceBlock($current, $content['block'], $export['managed_hash']);
		$notes = [];
		$payload = ['version' => (int) ($task['version'] ?? 0)];

		if ($replaced === null) {
			$notes[] = str_contains($current, ClickUpTaskBuilder::START) ? 'Sekcja Ugly but Rich w opisie zmieniona ręcznie — nie nadpisano.' : 'Opis szansy nie ma sekcji Ugly but Rich — nie nadpisano.';
		} elseif ($replaced !== $current) {
			$payload['description'] = $replaced;
		}

		$list = $this->client->getList($token, (int) ($task['list_id'] ?? $export['list_id']), $orgId);
		$values = $list['error'] ? [] : self::salesValues((array) ($list['data']['fields'] ?? []), $content, $target, (array) ($task['custom_values'] ?? []));

		if ($values) {
			$payload['custom_values'] = $values;
		}

		if (count($payload) === 1) {
			$this->repo->updateExport((int) $export['id'], ['last_synced_at' => Db::now(), 'last_error' => null]);

			return $this->finish($job, 'success', $notes ? implode(' ', $notes) : 'Bez zmian.');
		}

		$saved = $this->client->updateTask($token, (int) $export['task_id'], $payload, $orgId);

		if ($saved['error']) {
			// Nieaktualna wersja (ktoś właśnie zmienił szansę) — ponowienie z nowym odczytem.
			if ($saved['error']->kind === OnOrbitError::CONFLICT && (int) $job['attempts'] < self::MAX_ATTEMPTS) {
				return $this->retry($job, $saved['error'], 30);
			}

			return $this->handleError($job, $export, $connection, $saved['error'], false);
		}

		$this->repo->updateExport((int) $export['id'], array_filter([
			'managed_hash' => isset($payload['description']) ? $content['hash'] : null,
			'remote_updated_at' => self::utc($saved['data']['updated_at'] ?? null),
		]) + ['last_synced_at' => Db::now(), 'last_error' => null]);

		return $this->finish($job, 'success', $notes ? implode(' ', $notes) : null);
	}

	/**
	 * Treść szansy: blok opisu i dane leadu (ClickUpTaskBuilder) + branża firmy (pole „Branża” — tylko z rekordu firmy).
	 *
	 * @return array<string, mixed>
	 */
	private function content(TenantContext $ctx, int $companyId): array
	{
		$content = $this->builder->build($ctx, $companyId, ['task_name_template' => '{company}']);
		$company = app(\App\Ubr\Infrastructure\Repositories\CompanyRepository::class)->find($companyId) ?? [];
		$industry = $company['industry'] ?? null;
		// Klucz katalogu → etykieta (dopasowanie do opcji pola „Branża” po nazwie); inaczej wartość ze źródła.
		$content['industry'] = \App\Ubr\Domain\Discovery\IndustryCatalog::get($industry)['label'] ?? $industry;
		$content['website'] = \App\Ubr\Infrastructure\Http\UrlGuard::httpUrl($company['website_url'] ?? null);

		return $content;
	}

	/**
	 * Status nowej szansy: etap „cold” listy, a bez mapowania etapów — pierwszy otwarty status.
	 *
	 * @param list<array<string, mixed>> $statuses
	 */
	public static function coldStatus(array $statuses): ?int
	{
		foreach ($statuses as $s) {
			if (($s['sales_stage'] ?? null) === 'cold') {
				return (int) $s['id'];
			}
		}

		foreach ($statuses as $s) {
			if (($s['type'] ?? '') === 'open' && empty($s['is_closed'])) {
				return (int) $s['id'];
			}
		}

		return isset($statuses[0]['id']) ? (int) $statuses[0]['id'] : null;
	}

	/**
	 * Wartości pól sprzedażowych OnOrbit (rozpoznawanych po options.sales_key). Tylko to, co wiemy; pola już wypełnione
	 * w OnOrbit ($current) nie są nadpisywane. Lista wyboru: opcja o tej samej nazwie (bez tworzenia nowych opcji).
	 *
	 * @param list<array<string, mixed>> $fields pola listy (GET /lists/{id})
	 * @param array<string, mixed> $content wynik ClickUpTaskBuilder::build()
	 * @param array<string, mixed> $target osoba w OnOrbit (onorbit_user_id → pole „Właściciel”)
	 * @param array<string, mixed> $current custom_values zadania
	 * @return array<string, mixed> id pola => wartość
	 */
	public static function salesValues(array $fields, array $content, array $target, array $current): array
	{
		$lead = (array) ($content['lead'] ?? []);
		$company = (string) ($content['name'] ?? '');
		$wanted = [
			'company' => $company !== '' ? mb_substr($company, 0, 255) : null,
			'contact' => $lead['contact'] ?? null,
			'industry' => $content['industry'] ?? null,
			'source' => 'Ugly but Rich',
			'owner' => ! empty($target['onorbit_user_id']) ? [(int) $target['onorbit_user_id']] : null,
		];
		$out = [];

		foreach ($fields as $f) {
			$key = is_array($f['options'] ?? null) ? ($f['options']['sales_key'] ?? null) : null;
			$id = (string) ($f['id'] ?? '');

			if (! is_string($key) || ! array_key_exists($key, $wanted) || $wanted[$key] === null || $id === '' || ! empty($f['restricted'])) {
				continue;
			}

			$existing = $current[$id] ?? null;

			if ($existing !== null && $existing !== '' && $existing !== []) {
				continue;
			}

			$value = $wanted[$key];

			if (($f['type'] ?? '') === 'dropdown') {
				$value = null;

				foreach ((array) ($f['options']['choices'] ?? []) as $choice) {
					if (mb_strtolower(trim((string) ($choice['name'] ?? ''))) === mb_strtolower(trim((string) $wanted[$key]))) {
						$value = (string) $choice['id'];
						break;
					}
				}
			} elseif (($f['type'] ?? '') !== 'people' && ! is_string($value)) {
				$value = null;
			}

			if ($value !== null) {
				$out[$id] = $value;
			}
		}

		return $out + self::contactValues($fields, $content, $current);
	}

	/** Zwykłe pola listy (bez sales_key) na dane kontaktowe firmy: klucz => [nazwy pól, typy OnOrbit]. */
	public const CONTACT_FIELDS = [
		'decision_maker_phone' => [['telefon decydenta', 'decision maker phone', 'dm phone', 'direct phone'], ['phone', 'text']],
		'contact_number' => [['telefon', 'contact number', 'phone', 'numer telefonu', 'telefon firmy', 'company phone', 'tel', 'tel.'], ['phone', 'text']],
		'lead_email' => [['e-mail', 'email', 'mail', 'lead email', 'company email', 'adres e-mail'], ['email', 'text']],
		'website' => [['www', 'strona', 'strona www', 'website', 'url', 'strona internetowa'], ['url', 'text']],
	];

	/**
	 * Telefon firmy, telefon decydenta, e-mail ogólny i strona WWW do zwykłych pól listy „Leads”: najpierw po nazwie
	 * (zgodny typ), potem jedyne pole danego typu (telefon / e-mail / url). Telefon decydenta tylko po nazwie.
	 * Wypełnione pola nie są nadpisywane; wartość niezgodna z walidacją OnOrbit jest pomijana (inaczej 422 całej szansy).
	 *
	 * @param list<array<string, mixed>> $fields
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $current
	 * @return array<string, string>
	 */
	public static function contactValues(array $fields, array $content, array $current): array
	{
		$lead = (array) ($content['lead'] ?? []);
		$email = is_string($lead['lead_email'] ?? null) ? trim($lead['lead_email']) : '';
		$wanted = [
			'decision_maker_phone' => self::phoneValue($lead['decision_maker_phone'] ?? null),
			'contact_number' => self::phoneValue($lead['contact_number'] ?? null),
			'lead_email' => $email !== '' && mb_strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
			'website' => is_string($content['website'] ?? null) && mb_strlen($content['website']) <= 2000 ? $content['website'] : null,
		];
		$free = [];

		foreach ($fields as $f) {
			$id = (string) ($f['id'] ?? '');

			if ($id === '' || ! empty($f['restricted']) || (is_array($f['options'] ?? null) && isset($f['options']['sales_key']))) {
				continue;
			}

			$free[$id] = ['name' => mb_strtolower(trim((string) ($f['name'] ?? ''))), 'type' => (string) ($f['type'] ?? '')];
		}

		$picked = [];

		foreach (self::CONTACT_FIELDS as $key => [$names, $types]) {
			foreach ($free as $id => $f) {
				if (! isset($picked[$id]) && ! in_array($key, $picked, true) && in_array($f['name'], $names, true) && in_array($f['type'], $types, true)) {
					$picked[$id] = $key;
				}
			}
		}

		foreach (['contact_number' => 'phone', 'lead_email' => 'email', 'website' => 'url'] as $key => $type) {
			// Pole „LinkedIn” / „Telefon decydenta” itp. nie jest polem firmy — tylko nazwy neutralne.
			$ofType = array_keys(array_filter($free, fn ($f) => $f['type'] === $type && ! preg_match('/linkedin|facebook|instagram|decyd|decision|prywat/u', $f['name'])));

			if (! in_array($key, $picked, true) && count($ofType) === 1 && ! isset($picked[$ofType[0]])) {
				$picked[$ofType[0]] = $key;
			}
		}

		$out = [];

		foreach ($picked as $id => $key) {
			$existing = $current[$id] ?? null;

			if ($wanted[$key] !== null && ($existing === null || $existing === '' || $existing === [])) {
				$out[(string) $id] = $wanted[$key];
			}
		}

		return $out;
	}

	private static function phoneValue(mixed $phone): ?string
	{
		$phone = is_string($phone) ? trim($phone) : '';

		return preg_match('/^\+?[0-9 ()\-.\/]{3,40}$/', $phone) && preg_match_all('/\d/', $phone) >= 3 ? $phone : null;
	}

	/**
	 * @param array<string, mixed> $job
	 * @param array<string, mixed> $export
	 * @param array<string, mixed> $connection
	 */
	private function handleError(array $job, array $export, array $connection, OnOrbitError $e, bool $isCreate = true): string
	{
		if ($e->needsReconnect()) {
			$this->connections->markReconnect((int) $connection['id'], $e->getMessage());
		}

		if ($e->temporary() && (int) $job['attempts'] < self::MAX_ATTEMPTS) {
			if ($isCreate) {
				$this->repo->updateExport((int) $export['id'], ['export_status' => 'queued', 'last_error' => $e->getMessage()]);
			}

			return $this->retry($job, $e, $e->kind === OnOrbitError::RATE_LIMITED ? $e->retryAfter : 60 * (2 ** max(0, (int) $job['attempts'] - 1)));
		}

		$message = $e->apiCode === 'idempotency_key_reused'
			? 'OnOrbit odrzucił ponowienie (zmieniona treść przy tym samym kluczu) — sprawdź, czy szansa nie powstała w folderze handlowca.'
			: $e->getMessage();

		if ($isCreate) {
			$this->repo->updateExport((int) $export['id'], ['export_status' => 'failed', 'last_error' => mb_substr($message, 0, 500)]);
		} else {
			$this->repo->updateExport((int) $export['id'], ['last_error' => mb_substr($message, 0, 500)]);
		}

		return $this->finish($job, 'failed', $message, $e->kind, $e->httpStatus);
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private function retry(array $job, OnOrbitError $e, int $delay): string
	{
		$this->repo->updateJob((int) $job['id'], ['status' => 'queued', 'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + max(5, $delay)), 'locked_until' => null, 'error_kind' => $e->kind, 'error_message' => mb_substr($e->getMessage() . ' Ponowienie automatyczne.', 0, 500), 'http_status' => $e->httpStatus]);

		return 'queued';
	}

	/**
	 * Eksport w trakcie tworzenia → failed (tylko operacja create; aktualizacja nie zmienia stanu istniejącej szansy).
	 *
	 * @param array<string, mixed> $job
	 */
	private function failExport(array $job, string $message): void
	{
		if (! $job['export_id'] || $job['operation'] !== 'create') {
			return;
		}

		$export = $this->repo->export((int) $job['organization_id'], (int) $job['export_id']);

		if ($export && in_array($export['export_status'], ['queued', 'running'], true)) {
			$this->repo->updateExport((int) $export['id'], ['export_status' => 'failed', 'last_error' => $message]);
		}
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private function finish(array $job, string $status, ?string $message, ?string $kind = null, ?int $http = null): string
	{
		$this->repo->updateJob((int) $job['id'], ['status' => $status, 'error_message' => $message ? mb_substr(Redactor::redact($message), 0, 500) : null, 'error_kind' => $kind, 'http_status' => $http, 'finished_at' => Db::now(), 'locked_until' => null]);

		return $status;
	}

	/**
	 * Kontekst organizacji dla zadania w tle (rola z bazy — użytkownik musi nadal być członkiem).
	 *
	 * @param array<string, mixed> $job
	 */
	private function context(array $job): ?TenantContext
	{
		$userId = (int) $job['user_id'];
		$orgId = (int) $job['organization_id'];
		$role = app(MemberRepository::class)->role($orgId, $userId);

		if (! $role) {
			return null;
		}

		return new TenantContext($userId, $orgId, $role, app(OrganizationRepository::class)->find($orgId) ?? ['id' => $orgId]);
	}

	public static function utc(mixed $iso): ?string
	{
		$ts = is_string($iso) && $iso !== '' ? strtotime($iso) : false;

		return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
	}
}
