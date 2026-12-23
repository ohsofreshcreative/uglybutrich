<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitClient;
use App\Ubr\Infrastructure\Repositories\MemberRepository;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Security\SecretBox;
use App\Ubr\Support\Redactor;
use App\Ubr\Support\UbrException;

/**
 * Połączenie z OnOrbit dla CAŁEJ organizacji: właściciel / administrator wkleja jeden token API (np. swój — administrator
 * OnOrbit widzi foldery wszystkich handlowców). Handlowcy niczego nie konfigurują.
 *
 * Przypisanie handlowca: członek organizacji → osoba w OnOrbit → jej folder w Sales Pipeline (`owner_id`). Domyślnie
 * po adresie e-mail (porównanie skrótów — adresów z OnOrbit nie zapisujemy), ręczna zmiana w ustawieniach organizacji
 * (`onorbit_members`: user_id → id osoby w OnOrbit, 0 = bez eksportu). Szansa trafia do folderu opiekuna firmy.
 *
 * Konfiguracja (wp-config.php, nie w repozytorium i nie w bazie): `UBR_ONORBIT_URL` (adres instalacji OnOrbit).
 * Token z zakresami REQUIRED_SCOPES, zapis tylko zaszyfrowany (SecretBox); nigdy w odpowiedziach, HTML, JS ani logach.
 * Foldery i osoby z OnOrbit są zapamiętywane przy połączeniu i odświeżane przyciskiem „Testuj / odśwież”.
 */
class OnOrbitConnectionService
{
	public const REQUIRED_SCOPES = ['tasks:read', 'tasks:write', 'lists:read', 'sales:read', 'users:read'];

	public const SETTING_MEMBERS = 'onorbit_members';

	/** Ostrzeżenie o wygasającym tokenie (dni). */
	private const EXPIRY_WARNING_DAYS = 7;

	/** Maks. stron listy osób OnOrbit (po 100). */
	private const PEOPLE_PAGES = 10;

	public function __construct(
		private OnOrbitRepository $repo,
		private OnOrbitClient $client,
		private SecretBox $box,
	) {
	}

	/**
	 * @return array{configured: bool, missing: list<string>, url: ?string}
	 */
	public static function configuration(): array
	{
		$missing = [];

		if (! OnOrbitClient::baseUrl()) {
			$missing[] = wp_get_environment_type() === 'production' ? 'UBR_ONORBIT_URL (adres https://… instalacji OnOrbit)' : 'UBR_ONORBIT_URL (adres instalacji OnOrbit)';
		}

		if (! SecretBox::available()) {
			$missing[] = 'UBR_ENCRYPTION_KEY (lub AUTH_KEY / SECURE_AUTH_KEY w wp-config.php)';
		}

		return ['configured' => $missing === [], 'missing' => $missing, 'url' => OnOrbitClient::baseUrl()];
	}

	/** Czy integracja OnOrbit jest skonfigurowana na tym serwerze (zastępuje wtedy ClickUp w interfejsie). */
	public static function enabled(): bool
	{
		return self::configuration()['configured'];
	}

	/**
	 * Połączenie organizacji tokenem: sprawdza token (GET /token), zakresy, foldery Sales Pipeline i osoby; zapisuje
	 * zaszyfrowany. Zastępuje wcześniejsze połączenie organizacji (także wklejone przez innego administratora).
	 *
	 * @return array<string, mixed> stan połączenia (jak status())
	 */
	public function connect(TenantContext $ctx, string $token): array
	{
		$this->assertManage($ctx);
		$config = self::configuration();

		if (! $config['configured']) {
			throw UbrException::invalid('Integracja OnOrbit nie jest skonfigurowana: brak ' . implode(', ', $config['missing']) . '.');
		}

		$token = trim($token);

		// Format tokenu OnOrbit: „oo_” + 48 znaków. Nie wysyłamy niczego, co tokenem być nie może.
		if (! preg_match('/^oo_[A-Za-z0-9]{48}$/', $token)) {
			throw UbrException::invalid('To nie wygląda na token OnOrbit (oczekiwany format: oo_ i 48 znaków).');
		}

		$found = $this->inspect($token, $ctx->organizationId);

		if ($found['error']) {
			throw UbrException::invalid($found['error']);
		}

		$this->repo->saveConnection($ctx->organizationId, $ctx->userId, $found['fields'] + [
			'status' => 'connected',
			'token_ciphertext' => $this->box->encrypt($token),
			'key_id' => SecretBox::keyId(),
			'connected_at' => Db::now(),
			'last_checked_at' => Db::now(),
		]);
		// Jedno połączenie na organizację; zaplanowane eksporty działają dalej nowym tokenem (OnOrbitRunner bierze połączenie organizacji).
		$this->repo->deleteOrgConnections($ctx->organizationId, $ctx->userId);

		return $this->status($ctx);
	}

	/**
	 * Token aktywnego połączenia (odszyfrowany tylko na czas wywołania API).
	 *
	 * @param array<string, mixed> $connection
	 */
	public function token(array $connection): ?string
	{
		if (($connection['status'] ?? '') !== 'connected') {
			return null;
		}

		return $this->box->decrypt($connection['token_ciphertext'] ?? null);
	}

	/** Oznaczenie połączenia jako wymagającego nowego tokenu (401 / wygasły / bez zakresu / zmiana klucza szyfrowania). */
	public function markReconnect(int $connectionId, string $reason): void
	{
		$this->repo->updateConnection($connectionId, ['status' => 'reconnect_required', 'last_error' => mb_substr(Redactor::redact($reason), 0, 500)]);
	}

	/**
	 * Połączenie organizacji (z kontrolą odszyfrowania i daty ważności tokenu).
	 *
	 * @return array<string, mixed>|null
	 */
	public function connection(int $organizationId): ?array
	{
		$c = $this->repo->orgConnection($organizationId);

		if ($c && $c['status'] === 'connected' && $this->box->decrypt($c['token_ciphertext']) === null) {
			$this->markReconnect((int) $c['id'], 'Nie można odszyfrować tokenu (zmiana klucza szyfrowania) — wklej token ponownie.');
			$c = $this->repo->orgConnection($organizationId);
		}

		$expires = $c && $c['token_expires_at'] ? strtotime($c['token_expires_at'] . ' UTC') : null;

		if ($c && $c['status'] === 'connected' && $expires !== null && $expires <= time()) {
			$this->markReconnect((int) $c['id'], 'Token OnOrbit wygasł — utwórz nowy i wklej go tutaj.');
			$c = $this->repo->orgConnection($organizationId);
		}

		return $c;
	}

	/**
	 * Folder handlowca dla członka organizacji (bez zapytań do OnOrbit — z zapamiętanych folderów i osób).
	 *
	 * @param array<string, mixed> $connection połączenie organizacji
	 * @return array{onorbit_user_id: ?int, onorbit_user_name: ?string, folder: ?array<string, mixed>, source: ?string}
	 */
	public function assignment(array $connection, int $organizationId, int $userId): array
	{
		$dir = (array) ($connection['folder'] ?? []);
		$map = self::memberMap($organizationId);
		$people = [];

		foreach ((array) ($dir['people'] ?? []) as $p) {
			$people[(int) $p['id']] = $p;
		}

		$ooId = null;
		$source = null;

		if (array_key_exists((string) $userId, $map)) {
			$ooId = (int) $map[(string) $userId] ?: null;
			$source = 'manual';
		} else {
			$email = (string) (get_userdata($userId)->user_email ?? '');

			foreach ($people as $p) {
				if ($email !== '' && hash_equals((string) ($p['email_hash'] ?? ''), self::emailHash($email))) {
					$ooId = (int) $p['id'];
					$source = 'email';
					break;
				}
			}
		}

		$folder = null;

		foreach ((array) ($dir['folders'] ?? []) as $f) {
			if ($ooId && (int) $f['owner_id'] === $ooId) {
				$folder = $f;
				break;
			}
		}

		return ['onorbit_user_id' => $ooId, 'onorbit_user_name' => $ooId ? ($people[$ooId]['name'] ?? null) : null, 'folder' => $folder, 'source' => $source];
	}

	/**
	 * Stan połączenia organizacji (bez tokenu) + przypisania handlowców.
	 *
	 * @return array<string, mixed>
	 */
	public function status(TenantContext $ctx): array
	{
		if (! $ctx->can('onorbit.connect')) {
			throw UbrException::forbidden();
		}

		$c = $this->connection($ctx->organizationId);
		$config = self::configuration();
		$expires = $c && $c['token_expires_at'] ? strtotime($c['token_expires_at'] . ' UTC') : null;
		$manage = $ctx->can('organization.update');
		$members = [];
		$people = [];

		if ($c) {
			$folderOf = [];

			foreach ((array) ($c['folder']['folders'] ?? []) as $f) {
				$folderOf[(int) $f['owner_id']] ??= (string) $f['name'];
			}

			foreach ((array) ($c['folder']['people'] ?? []) as $p) {
				if (isset($folderOf[(int) $p['id']])) {
					$people[] = ['id' => (int) $p['id'], 'name' => (string) $p['name'], 'folder' => $folderOf[(int) $p['id']]];
				}
			}

			foreach (app(MemberRepository::class)->list($ctx->organizationId) as $m) {
				if (! $manage && (int) $m['user_id'] !== $ctx->userId) {
					continue;
				}

				$a = $this->assignment($c, $ctx->organizationId, (int) $m['user_id']);
				$members[] = [
					'user_id' => (int) $m['user_id'],
					'name' => (string) ($m['display_name'] ?: ('#' . $m['user_id'])),
					'role' => (string) $m['role'],
					'onorbit_user_id' => $a['onorbit_user_id'],
					'onorbit_user_name' => $a['onorbit_user_name'],
					'folder' => $a['folder']['name'] ?? null,
					'source' => $a['source'],
				];
			}
		}

		return [
			'configuration' => $config,
			'state' => ! $config['configured'] && ! $c ? 'not_configured' : ($c ? $c['status'] : 'not_connected'),
			'connected' => $c && $c['status'] === 'connected',
			'can_manage' => $manage,
			'account' => $c ? ['name' => $c['onorbit_user_name'], 'user_id' => $c['onorbit_user_id'] !== null ? (int) $c['onorbit_user_id'] : null] : null,
			'connected_by' => $c ? app(PipelineService::class)->userBrief((int) $c['user_id']) : null,
			'token_prefix' => $manage ? ($c['token_prefix'] ?? null) : null,
			'token_expires_at' => $expires ? gmdate('c', $expires) : null,
			'token_expiring' => $expires !== null && $expires > time() && $expires - time() < self::EXPIRY_WARNING_DAYS * DAY_IN_SECONDS,
			'folders' => $c ? count((array) ($c['folder']['folders'] ?? [])) : 0,
			'members' => $members,
			'people' => $manage ? $people : [],
			'connected_at' => $c && $c['connected_at'] ? gmdate('c', strtotime($c['connected_at'] . ' UTC')) : null,
			'last_checked_at' => $c && $c['last_checked_at'] ? gmdate('c', strtotime($c['last_checked_at'] . ' UTC')) : null,
			'last_error' => $c['last_error'] ?? null,
			'required_scopes' => self::REQUIRED_SCOPES,
		];
	}

	/**
	 * Test połączenia i odświeżenie folderów / osób: GET /token, /sales/pipeline, /users (nic nie tworzy w OnOrbit).
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function test(TenantContext $ctx): array
	{
		$this->assertManage($ctx);
		$c = $this->repo->orgConnection($ctx->organizationId) ?? throw UbrException::invalid('OnOrbit nie jest połączony.');
		$token = $this->token($c) ?? throw UbrException::invalid('Połączenie wymaga nowego tokenu.');
		$found = $this->inspect($token, $ctx->organizationId);

		if ($found['error']) {
			if ($found['reconnect']) {
				$this->markReconnect((int) $c['id'], $found['error']);
			} else {
				$this->repo->updateConnection((int) $c['id'], ['last_error' => mb_substr($found['error'], 0, 500), 'last_checked_at' => Db::now()]);
			}

			return ['ok' => false, 'message' => $found['error']];
		}

		$this->repo->updateConnection((int) $c['id'], $found['fields'] + ['last_checked_at' => Db::now()]);

		return ['ok' => true, 'message' => sprintf('Połączenie działa (konto: %s, foldery handlowców: %d).', $found['fields']['onorbit_user_name'] ?? '—', count($found['fields']['folder']['folders']))];
	}

	public function disconnect(TenantContext $ctx): void
	{
		$this->assertManage($ctx);

		foreach ($this->repo->deleteOrgConnections($ctx->organizationId) as $id) {
			$this->repo->cancelQueuedJobs($id, 'Połączenie OnOrbit zostało rozłączone.');
		}
	}

	/**
	 * Ręczne przypisania handlowców (owner / admin). Wartość: id osoby OnOrbit z folderem, 0 = bez eksportu,
	 * null = automatycznie po e-mailu.
	 *
	 * @param array<string, mixed> $input members: list<{user_id, onorbit_user_id}>
	 * @return array<string, mixed> status()
	 */
	public function saveMembers(TenantContext $ctx, array $input): array
	{
		$this->assertManage($ctx);
		$c = $this->repo->orgConnection($ctx->organizationId) ?? throw UbrException::invalid('OnOrbit nie jest połączony.');
		$owners = array_map(fn ($f) => (int) $f['owner_id'], (array) ($c['folder']['folders'] ?? []));
		$memberIds = array_map(fn ($m) => (int) $m['user_id'], app(MemberRepository::class)->list($ctx->organizationId));
		$map = self::memberMap($ctx->organizationId);

		foreach ((array) ($input['members'] ?? []) as $row) {
			$userId = (int) ($row['user_id'] ?? 0);
			$value = $row['onorbit_user_id'] ?? null;

			if (! in_array($userId, $memberIds, true)) {
				throw UbrException::invalid('Osoba spoza organizacji.');
			}

			if ($value === null || $value === '') {
				unset($map[(string) $userId]);
				continue;
			}

			$value = (int) $value;

			if ($value !== 0 && ! in_array($value, $owners, true)) {
				throw UbrException::invalid('Wybrana osoba nie ma folderu w Sales Pipeline OnOrbit — kliknij „Testuj / odśwież” po dodaniu folderu.');
			}

			$map[(string) $userId] = $value;
		}

		$orgs = app(OrganizationRepository::class);
		$settings = (array) ($orgs->find($ctx->organizationId)['settings'] ?? []);
		$settings[self::SETTING_MEMBERS] = $map;
		$orgs->update($ctx->organizationId, ['settings' => $settings]);

		return $this->status($ctx);
	}

	/**
	 * Odczyt tokenu, folderów handlowców (Sales Pipeline) i osób workspace.
	 *
	 * @return array{error: ?string, reconnect: bool, fields: array<string, mixed>}
	 */
	public function inspect(string $token, ?int $organizationId = null): array
	{
		$me = $this->client->token($token, $organizationId);

		if ($me['error']) {
			return ['error' => $me['error']->getMessage(), 'reconnect' => $me['error']->needsReconnect(), 'fields' => []];
		}

		$data = (array) $me['data'];

		if (($data['state'] ?? 'active') !== 'active') {
			return ['error' => 'Token OnOrbit jest ' . (($data['state'] ?? '') === 'revoked' ? 'odwołany' : 'wygasły') . ' — utwórz nowy.', 'reconnect' => true, 'fields' => []];
		}

		$missing = array_values(array_diff(self::REQUIRED_SCOPES, array_map('strval', (array) ($data['scopes'] ?? []))));

		if ($missing) {
			return ['error' => 'Token OnOrbit nie ma zakresów: ' . implode(', ', $missing) . '. Utwórz nowy token z zakresami: ' . implode(', ', self::REQUIRED_SCOPES) . '.', 'reconnect' => true, 'fields' => []];
		}

		$fields = [
			'token_prefix' => mb_substr((string) ($data['prefix'] ?? ''), 0, 16) ?: null,
			'token_scopes' => array_values(array_map('strval', (array) ($data['scopes'] ?? []))),
			'token_expires_at' => ! empty($data['expires_at']) && strtotime((string) $data['expires_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $data['expires_at'])) : null,
			'onorbit_user_id' => (int) ($data['owner']['id'] ?? 0) ?: null,
			'onorbit_user_name' => mb_substr((string) ($data['owner']['name'] ?? ''), 0, 190) ?: null,
			'workspace_id' => (int) ($data['workspace_id'] ?? 0) ?: null,
			'last_error' => null,
		];

		$pipeline = $this->client->pipeline($token, $organizationId);

		if ($pipeline['error']) {
			$message = $pipeline['error']->kind === 'not_found' ? 'W OnOrbit nie ma Sales Pipeline albo właściciel tokenu go nie widzi.' : $pipeline['error']->getMessage();

			return ['error' => $message, 'reconnect' => $pipeline['error']->needsReconnect(), 'fields' => []];
		}

		$folders = [];

		foreach ((array) ($pipeline['data']['folders'] ?? []) as $f) {
			$lists = [];

			foreach ((array) ($f['lists'] ?? []) as $l) {
				if (empty($l['archived']) && is_string($l['kind'] ?? null) && (int) ($l['list_id'] ?? 0) > 0) {
					$lists[$l['kind']] = (int) $l['list_id'];
				}
			}

			// Folder bez aktywnej listy Leads nie przyjmie szansy — pomijamy.
			if (! empty($f['archived']) || (int) ($f['owner_id'] ?? 0) <= 0 || empty($lists['leads'])) {
				continue;
			}

			$folders[] = ['folder_id' => (int) ($f['folder_id'] ?? 0), 'name' => mb_substr((string) ($f['name'] ?? ''), 0, 190), 'owner_id' => (int) $f['owner_id'], 'lists' => $lists];
		}

		if ($folders === []) {
			return ['error' => 'Właściciel tokenu nie widzi żadnego folderu handlowca z listą Leads w Sales Pipeline OnOrbit — utwórz foldery (Sales Pipeline → Nowy handlowiec) albo użyj tokenu administratora OnOrbit.', 'reconnect' => false, 'fields' => []];
		}

		$people = [];
		$cursor = null;

		for ($page = 0; $page < self::PEOPLE_PAGES; $page++) {
			$r = $this->client->users($token, ['per_page' => 100] + ($cursor ? ['cursor' => $cursor] : []), $organizationId);

			if ($r['error']) {
				return ['error' => $r['error']->getMessage(), 'reconnect' => $r['error']->needsReconnect(), 'fields' => []];
			}

			foreach ((array) $r['data'] as $m) {
				$u = (array) ($m['user'] ?? []);

				if ((int) ($u['id'] ?? 0) > 0) {
					$people[] = ['id' => (int) $u['id'], 'name' => mb_substr((string) ($u['name'] ?? ''), 0, 190), 'email_hash' => ! empty($u['email']) ? self::emailHash((string) $u['email']) : null];
				}
			}

			$cursor = $r['meta']['next_cursor'] ?? null;

			if (! $cursor) {
				break;
			}
		}

		$fields['folder'] = ['space_id' => (int) ($pipeline['data']['space_id'] ?? 0), 'folders' => $folders, 'people' => $people];

		return ['error' => null, 'reconnect' => false, 'fields' => $fields];
	}

	/**
	 * @return array<string, int> user_id => id osoby w OnOrbit (0 = bez eksportu)
	 */
	public static function memberMap(int $organizationId): array
	{
		$map = app(OrganizationRepository::class)->find($organizationId)['settings'][self::SETTING_MEMBERS] ?? [];

		return is_array($map) ? array_map('intval', $map) : [];
	}

	private static function emailHash(string $email): string
	{
		return hash('sha256', mb_strtolower(trim($email)));
	}

	private function assertManage(TenantContext $ctx): void
	{
		if (! $ctx->can('organization.update')) {
			throw UbrException::forbidden();
		}
	}
}
