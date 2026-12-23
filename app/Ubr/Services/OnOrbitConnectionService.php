<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitClient;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitError;
use App\Ubr\Infrastructure\Repositories\MemberRepository;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Security\SecretBox;
use App\Ubr\Support\Redactor;
use App\Ubr\Support\UbrException;

/**
 * Połączenie z OnOrbit dla CAŁEJ organizacji: właściciel / administrator wkleja jeden token API (np. swój — administrator
 * OnOrbit widzi wszystkie foldery). Handlowcy niczego nie konfigurują.
 *
 * Folder handlowca wybiera owner / admin w ustawieniach (`onorbit_member_folders`: user_id → id folderu OnOrbit; kilka osób
 * może mieć ten sam folder). W folderze szansa trafia na listę o nazwie „Leads” (firma w Cold Mail — lista „Cold mail”,
 * jeśli jest); folderu bez listy „Leads” nie da się wybrać. Pole „Właściciel” szansy = osoba w OnOrbit z tym samym adresem
 * e-mail co handlowiec (porównanie skrótów — adresów z OnOrbit nie zapisujemy).
 *
 * Konfiguracja (wp-config.php, nie w repozytorium i nie w bazie): `UBR_ONORBIT_URL` (adres instalacji OnOrbit).
 * Token z zakresami REQUIRED_SCOPES, zapis tylko zaszyfrowany (SecretBox); nigdy w odpowiedziach, HTML, JS ani logach.
 * Foldery, listy i osoby z OnOrbit są zapamiętywane przy połączeniu i odświeżane przyciskiem „Testuj / odśwież foldery”.
 */
class OnOrbitConnectionService
{
	public const REQUIRED_SCOPES = ['tasks:read', 'tasks:write', 'lists:read', 'spaces:read', 'users:read', 'sales:read'];

	public const SETTING_MEMBERS = 'onorbit_member_folders';

	/** Nazwy list w folderze (porównanie bez wielkości liter) → rola listy. */
	private const LIST_NAMES = ['leads' => 'leads', 'cold mail' => 'cold_mail', 'cold_mail' => 'cold_mail', 'coldmail' => 'cold_mail'];

	/** Ostrzeżenie o wygasającym tokenie (dni). */
	private const EXPIRY_WARNING_DAYS = 7;

	/** Maks. stron (po 100) przy odczycie osób, przestrzeni, folderów i list. */
	private const MAX_PAGES = 20;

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
	 * Folder handlowca i osoba w OnOrbit dla członka organizacji (bez zapytań do OnOrbit — z zapamiętanego katalogu).
	 *
	 * @param array<string, mixed> $connection połączenie organizacji
	 * @return array{onorbit_user_id: ?int, onorbit_user_name: ?string, folder: ?array<string, mixed>}
	 */
	public function assignment(array $connection, int $organizationId, int $userId): array
	{
		$dir = (array) ($connection['folder'] ?? []);
		$folderId = self::memberMap($organizationId)[(string) $userId] ?? 0;
		$folder = null;

		foreach ((array) ($dir['folders'] ?? []) as $f) {
			if ($folderId > 0 && (int) $f['folder_id'] === $folderId) {
				$folder = $f;
				break;
			}
		}

		$email = (string) (get_userdata($userId)->user_email ?? '');
		$person = null;

		foreach ((array) ($dir['people'] ?? []) as $p) {
			if ($email !== '' && hash_equals((string) ($p['email_hash'] ?? ''), self::emailHash($email))) {
				$person = $p;
				break;
			}
		}

		return ['onorbit_user_id' => $person ? (int) $person['id'] : null, 'onorbit_user_name' => $person['name'] ?? null, 'folder' => $folder];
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

		if ($c) {
			foreach (app(MemberRepository::class)->list($ctx->organizationId) as $m) {
				if (! $manage && (int) $m['user_id'] !== $ctx->userId) {
					continue;
				}

				$a = $this->assignment($c, $ctx->organizationId, (int) $m['user_id']);
				$members[] = [
					'user_id' => (int) $m['user_id'],
					'name' => (string) ($m['display_name'] ?: ('#' . $m['user_id'])),
					'role' => (string) $m['role'],
					'folder_id' => $a['folder'] ? (int) $a['folder']['folder_id'] : null,
					'folder' => $a['folder'] ? self::folderLabel($a['folder']) : null,
					'onorbit_user_name' => $a['onorbit_user_name'],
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
			// Do wyboru (owner / admin): foldery z listą „Leads”.
			'folder_options' => $manage && $c ? array_map(fn ($f) => ['id' => (int) $f['folder_id'], 'label' => self::folderLabel($f), 'cold_mail' => ! empty($f['lists']['cold_mail'])], (array) ($c['folder']['folders'] ?? [])) : [],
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

		return ['ok' => true, 'message' => sprintf('Połączenie działa (konto: %s, foldery z listą „Leads”: %d).', $found['fields']['onorbit_user_name'] ?? '—', count($found['fields']['folder']['folders']))];
	}

	public function disconnect(TenantContext $ctx): void
	{
		$this->assertManage($ctx);

		foreach ($this->repo->deleteOrgConnections($ctx->organizationId) as $id) {
			$this->repo->cancelQueuedJobs($id, 'Połączenie OnOrbit zostało rozłączone.');
		}
	}

	/**
	 * Foldery handlowców (owner / admin). Wartość: id folderu z listą „Leads”; null / 0 = bez folderu (bez eksportu).
	 *
	 * @param array<string, mixed> $input members: list<{user_id, folder_id}>
	 * @return array<string, mixed> status()
	 */
	public function saveMembers(TenantContext $ctx, array $input): array
	{
		$this->assertManage($ctx);
		$c = $this->repo->orgConnection($ctx->organizationId) ?? throw UbrException::invalid('OnOrbit nie jest połączony.');
		$folderIds = array_map(fn ($f) => (int) $f['folder_id'], (array) ($c['folder']['folders'] ?? []));
		$memberIds = array_map(fn ($m) => (int) $m['user_id'], app(MemberRepository::class)->list($ctx->organizationId));
		$map = self::memberMap($ctx->organizationId);

		foreach ((array) ($input['members'] ?? []) as $row) {
			$userId = (int) ($row['user_id'] ?? 0);
			$folderId = (int) ($row['folder_id'] ?? 0);

			if (! in_array($userId, $memberIds, true)) {
				throw UbrException::invalid('Osoba spoza organizacji.');
			}

			if ($folderId <= 0) {
				unset($map[(string) $userId]);
				continue;
			}

			if (! in_array($folderId, $folderIds, true)) {
				throw UbrException::invalid('Wybrany folder nie ma listy „Leads” albo token go nie widzi — kliknij „Testuj / odśwież foldery”.');
			}

			$map[(string) $userId] = $folderId;
		}

		$orgs = app(OrganizationRepository::class);
		$settings = (array) ($orgs->find($ctx->organizationId)['settings'] ?? []);
		$settings[self::SETTING_MEMBERS] = $map;
		$orgs->update($ctx->organizationId, ['settings' => $settings]);

		return $this->status($ctx);
	}

	/**
	 * Odczyt tokenu i katalogu OnOrbit: foldery z listą „Leads” (+ „Cold mail”) i osoby workspace (skrót e-maila).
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

		$spaces = $this->collect($token, 'spaces', $organizationId);
		$folders = $spaces['error'] ? $spaces : $this->collect($token, 'folders', $organizationId);
		$lists = $folders['error'] ? $folders : $this->collect($token, 'lists', $organizationId);
		$users = $lists['error'] ? $lists : $this->collect($token, 'users', $organizationId);

		if ($users['error']) {
			return ['error' => $users['error']->getMessage(), 'reconnect' => $users['error']->needsReconnect(), 'fields' => []];
		}

		$spaceNames = array_column(array_map(fn ($sp) => ['id' => (int) ($sp['id'] ?? 0), 'name' => (string) ($sp['name'] ?? '')], $spaces['items']), 'name', 'id');
		$roles = [];

		foreach ($lists['items'] as $l) {
			$role = self::LIST_NAMES[mb_strtolower(trim((string) ($l['name'] ?? '')))] ?? null;

			// Pierwsza lista o danej nazwie w folderze (listy poza folderem i zarchiwizowane pomijamy).
			if ($role && (int) ($l['folder_id'] ?? 0) > 0 && empty($l['archived_at'])) {
				$roles[(int) $l['folder_id']][$role] ??= (int) $l['id'];
			}
		}

		$found = [];
		$without = [];

		foreach ($folders['items'] as $f) {
			$id = (int) ($f['id'] ?? 0);
			$entry = ['folder_id' => $id, 'name' => mb_substr((string) ($f['name'] ?? ''), 0, 190), 'space' => mb_substr((string) ($spaceNames[(int) ($f['space_id'] ?? 0)] ?? ''), 0, 190)];

			if ($id > 0 && empty($f['archived_at']) && ! empty($roles[$id]['leads'])) {
				$found[] = $entry + ['lists' => $roles[$id]];
			} elseif ($id > 0 && empty($f['archived_at'])) {
				$without[] = self::folderLabel($entry);
			}
		}

		if ($found === []) {
			$owner = $fields['onorbit_user_name'] ?? 'Właściciel tokenu';
			$message = $without === []
				? sprintf('%s nie widzi w OnOrbit żadnego folderu (workspace #%s). Foldery prywatne widzi tylko osoba z dostępem i administrator workspace — użyj tokenu administratora.', $owner, $fields['workspace_id'] ?? '?')
				: sprintf('%s widzi foldery (%d), ale żaden nie ma listy o nazwie „Leads”: %s. Szansa trafia na listę „Leads” wybranego folderu.', $owner, count($without), implode(', ', array_slice($without, 0, 8)) . (count($without) > 8 ? ', …' : ''));

			return ['error' => mb_substr($message, 0, 480), 'reconnect' => false, 'fields' => []];
		}

		$people = [];

		foreach ($users['items'] as $m) {
			$u = (array) ($m['user'] ?? []);

			if ((int) ($u['id'] ?? 0) > 0) {
				$people[] = ['id' => (int) $u['id'], 'name' => mb_substr((string) ($u['name'] ?? ''), 0, 190), 'email_hash' => ! empty($u['email']) ? self::emailHash((string) $u['email']) : null];
			}
		}

		$fields['folder'] = ['folders' => $found, 'people' => $people];

		return ['error' => null, 'reconnect' => false, 'fields' => $fields];
	}

	/**
	 * Wszystkie strony katalogu OnOrbit (przestrzenie / foldery / listy / osoby).
	 *
	 * @return array{items: list<array<string, mixed>>, error: ?OnOrbitError}
	 */
	private function collect(string $token, string $what, ?int $organizationId): array
	{
		$items = [];
		$cursor = null;

		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$query = ['per_page' => 100] + ($cursor ? ['cursor' => $cursor] : []);
			$r = $what === 'users' ? $this->client->users($token, $query, $organizationId) : $this->client->directory($token, $what, $query, $organizationId);

			if ($r['error']) {
				return ['items' => [], 'error' => $r['error']];
			}

			array_push($items, ...array_values(array_filter((array) $r['data'], 'is_array')));
			$cursor = $r['meta']['next_cursor'] ?? null;

			if (! $cursor) {
				break;
			}
		}

		return ['items' => $items, 'error' => null];
	}

	/**
	 * „Przestrzeń › Folder” do wyboru i komunikatów.
	 *
	 * @param array<string, mixed> $folder
	 */
	private static function folderLabel(array $folder): string
	{
		return trim(($folder['space'] ?? '') !== '' ? $folder['space'] . ' › ' . $folder['name'] : (string) ($folder['name'] ?? ''));
	}

	/**
	 * @return array<string, int> user_id => id folderu w OnOrbit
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
