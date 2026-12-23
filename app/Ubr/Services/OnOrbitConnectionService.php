<?php

namespace App\Ubr\Services;

use App\Ubr\Domain\Tenancy\TenantContext;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\OnOrbit\OnOrbitClient;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Security\SecretBox;
use App\Ubr\Support\Redactor;
use App\Ubr\Support\UbrException;

/**
 * Połączenie z OnOrbit per użytkownik (każdy handlowiec wkleja SWÓJ token API — token działa w imieniu właściciela,
 * a szansa trafia do folderu handlowca, którego `owner_id` = właściciel tokenu). Brak wspólnego tokenu.
 *
 * Konfiguracja (wp-config.php, nie w repozytorium i nie w bazie): `UBR_ONORBIT_URL` (adres instalacji OnOrbit).
 * Token: tworzy go użytkownik w OnOrbit („Tokeny API”) z zakresami REQUIRED_SCOPES. Zapis tylko zaszyfrowany (SecretBox);
 * token nigdy nie wraca w odpowiedziach, HTML, JS ani logach. Tokeny OnOrbit wygasają — stan pokazuje datę ważności.
 */
class OnOrbitConnectionService
{
	public const REQUIRED_SCOPES = ['tasks:read', 'tasks:write', 'lists:read', 'sales:read'];

	/** Ostrzeżenie o wygasającym tokenie (dni). */
	private const EXPIRY_WARNING_DAYS = 7;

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
	 * Połączenie tokenem: sprawdza token (GET /token), zakresy i folder handlowca (GET /sales/pipeline), zapisuje zaszyfrowany.
	 *
	 * @return array<string, mixed> stan połączenia (jak status())
	 */
	public function connect(TenantContext $ctx, string $token): array
	{
		$this->assert($ctx);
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
	 * Stan połączenia bieżącego użytkownika (bez tokenu).
	 *
	 * @return array<string, mixed>
	 */
	public function status(TenantContext $ctx): array
	{
		$this->assert($ctx);
		$c = $this->repo->connection($ctx->organizationId, $ctx->userId);
		$config = self::configuration();

		if ($c && $c['status'] === 'connected' && $this->box->decrypt($c['token_ciphertext']) === null) {
			$this->markReconnect((int) $c['id'], 'Nie można odszyfrować tokenu (zmiana klucza szyfrowania) — wklej token ponownie.');
			$c = $this->repo->connection($ctx->organizationId, $ctx->userId);
		}

		$expires = $c && $c['token_expires_at'] ? strtotime($c['token_expires_at'] . ' UTC') : null;

		if ($c && $c['status'] === 'connected' && $expires !== null && $expires <= time()) {
			$this->markReconnect((int) $c['id'], 'Token OnOrbit wygasł — utwórz nowy i wklej go tutaj.');
			$c = $this->repo->connection($ctx->organizationId, $ctx->userId);
		}

		return [
			'configuration' => $config,
			'state' => ! $config['configured'] && ! $c ? 'not_configured' : ($c ? $c['status'] : 'not_connected'),
			'connected' => $c && $c['status'] === 'connected',
			'account' => $c ? ['name' => $c['onorbit_user_name'], 'user_id' => $c['onorbit_user_id'] !== null ? (int) $c['onorbit_user_id'] : null] : null,
			'token_prefix' => $c['token_prefix'] ?? null,
			'token_expires_at' => $expires ? gmdate('c', $expires) : null,
			'token_expiring' => $expires !== null && $expires > time() && $expires - time() < self::EXPIRY_WARNING_DAYS * DAY_IN_SECONDS,
			'folder' => $c && $c['folder'] ? ['name' => $c['folder']['name'] ?? null, 'lists' => array_keys((array) ($c['folder']['lists'] ?? []))] : null,
			'connected_at' => $c && $c['connected_at'] ? gmdate('c', strtotime($c['connected_at'] . ' UTC')) : null,
			'last_checked_at' => $c && $c['last_checked_at'] ? gmdate('c', strtotime($c['last_checked_at'] . ' UTC')) : null,
			'last_error' => $c['last_error'] ?? null,
			'required_scopes' => self::REQUIRED_SCOPES,
		];
	}

	/**
	 * Test połączenia: GET /token + GET /sales/pipeline (nic nie tworzy w OnOrbit); odświeża folder handlowca.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public function test(TenantContext $ctx): array
	{
		$this->assert($ctx);
		$c = $this->repo->connection($ctx->organizationId, $ctx->userId) ?? throw UbrException::invalid('Konto OnOrbit nie jest połączone.');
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

		return ['ok' => true, 'message' => sprintf('Połączenie działa (konto: %s, folder: %s).', $found['fields']['onorbit_user_name'] ?? '—', $found['fields']['folder']['name'] ?? '—')];
	}

	public function disconnect(TenantContext $ctx): void
	{
		$this->assert($ctx);
		$c = $this->repo->connection($ctx->organizationId, $ctx->userId);

		if (! $c) {
			return;
		}

		$this->repo->cancelQueuedJobs((int) $c['id'], 'Połączenie OnOrbit zostało rozłączone.');
		$this->repo->deleteConnection($ctx->organizationId, $ctx->userId);
	}

	/**
	 * Odczyt tokenu i folderu handlowca. Folder = folder Sales Pipeline, którego owner_id to właściciel tokenu;
	 * musi mieć listę Leads (tam trafiają nowe szanse).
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

		$ownerId = (int) ($data['owner']['id'] ?? 0);
		$fields = [
			'token_prefix' => mb_substr((string) ($data['prefix'] ?? ''), 0, 16) ?: null,
			'token_scopes' => array_values(array_map('strval', (array) ($data['scopes'] ?? []))),
			'token_expires_at' => ! empty($data['expires_at']) && strtotime((string) $data['expires_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $data['expires_at'])) : null,
			'onorbit_user_id' => $ownerId ?: null,
			'onorbit_user_name' => mb_substr((string) ($data['owner']['name'] ?? ''), 0, 190) ?: null,
			'workspace_id' => (int) ($data['workspace_id'] ?? 0) ?: null,
			'last_error' => null,
		];

		$pipeline = $this->client->pipeline($token, $organizationId);

		if ($pipeline['error']) {
			$message = $pipeline['error']->kind === 'not_found' ? 'W OnOrbit nie ma Sales Pipeline albo właściciel tokenu go nie widzi.' : $pipeline['error']->getMessage();

			return ['error' => $message, 'reconnect' => $pipeline['error']->needsReconnect(), 'fields' => []];
		}

		$folder = null;

		foreach ((array) ($pipeline['data']['folders'] ?? []) as $f) {
			if ((int) ($f['owner_id'] ?? 0) === $ownerId && empty($f['archived'])) {
				$folder = $f;
				break;
			}
		}

		if (! $folder) {
			return ['error' => sprintf('Brak folderu handlowca dla %s w Sales Pipeline OnOrbit — poproś administratora OnOrbit o utworzenie folderu (Sales Pipeline → Nowy handlowiec).', $fields['onorbit_user_name'] ?? 'tego konta'), 'reconnect' => false, 'fields' => []];
		}

		$lists = [];

		foreach ((array) ($folder['lists'] ?? []) as $l) {
			if (empty($l['archived']) && is_string($l['kind'] ?? null) && (int) ($l['list_id'] ?? 0) > 0) {
				$lists[$l['kind']] = (int) $l['list_id'];
			}
		}

		if (empty($lists['leads'])) {
			return ['error' => 'Folder handlowca w OnOrbit nie ma aktywnej listy Leads.', 'reconnect' => false, 'fields' => []];
		}

		$fields['folder'] = [
			'folder_id' => (int) ($folder['folder_id'] ?? 0),
			'name' => mb_substr((string) ($folder['name'] ?? ''), 0, 190),
			'space_id' => (int) ($pipeline['data']['space_id'] ?? 0),
			'lists' => $lists,
		];

		return ['error' => null, 'reconnect' => false, 'fields' => $fields];
	}

	private function assert(TenantContext $ctx): void
	{
		if (! $ctx->can('onorbit.connect')) {
			throw UbrException::forbidden();
		}
	}
}
