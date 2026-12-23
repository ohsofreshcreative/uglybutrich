<?php

namespace App\Ubr\Infrastructure\OnOrbit;

use App\Ubr\Infrastructure\Repositories\ApiRequestRepository;
use App\Ubr\Support\Redactor;

/**
 * Klient REST API v1 OnOrbit z tokenem osobistym (OnOrbit `docs/API.md` → „API z tokenem”, OpenAPI 1.5.0):
 *
 * - adres instalacji: `UBR_ONORBIT_URL` w wp-config.php (np. https://onorbit.example.pl), API pod `/api/v1`,
 * - `Authorization: Bearer oo_…` — token działa w imieniu swojego właściciela i tylko w swoim workspace; każdy token wygasa,
 * - `GET /token` (właściciel, zakresy, ważność — bez sekretu), `GET /sales/pipeline` (foldery handlowców z owner_id,
 *   role list, etapy lejka), `GET /lists/{id}` (statusy z sales_stage, pola z options.sales_key),
 * - `POST /tasks` z nagłówkiem `Idempotency-Key` (ten sam klucz → zapamiętana odpowiedź 24 h), `GET|PATCH /tasks/{id}`
 *   (PATCH wymaga `version`, 409 przy konflikcie), `GET /sales/opportunities?updated_since=` (zmiany szans),
 * - koperty: sukces `{data, meta?}`, błąd `{message, code, errors?}`; limity 120 / min / token, 429 + Retry-After.
 *
 * Token nigdy nie trafia do logów: dziennik zapisuje tylko ścieżkę bez identyfikatorów, status i zredagowany błąd.
 */
class OnOrbitClient
{
	/** Odstęp między zapytaniami jednego tokenu (≈ 100 / min, poniżej limitu 120 / min). */
	private const MIN_INTERVAL_MS = 600;

	public function __construct(private ApiRequestRepository $requests)
	{
	}

	/**
	 * Adres instalacji OnOrbit (bez końcowego „/”) albo null, gdy nie skonfigurowano lub adres jest niepoprawny.
	 * W produkcji tylko HTTPS — token nie może iść otwartym tekstem.
	 */
	public static function baseUrl(): ?string
	{
		// Filtr tylko dla testów (mock adresu) — konfiguracja wyłącznie przez stałą w wp-config.php.
		$url = rtrim(trim((string) apply_filters('ubr/onorbit/base_url', defined('UBR_ONORBIT_URL') ? (string) UBR_ONORBIT_URL : '')), '/');
		$scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));

		if ($url === '' || ! wp_parse_url($url, PHP_URL_HOST) || ! in_array($scheme, ['https', 'http'], true)) {
			return null;
		}

		if ($scheme === 'http' && wp_get_environment_type() === 'production') {
			return null;
		}

		return $url;
	}

	/**
	 * Link do zadania w aplikacji OnOrbit (wzór tras SPA: /w/{workspace}/l/{lista}/t/{zadanie}).
	 */
	public static function taskUrl(int $workspaceId, int $listId, int $taskId): ?string
	{
		$base = self::baseUrl();

		return $base && $workspaceId > 0 && $listId > 0 && $taskId > 0 ? "{$base}/w/{$workspaceId}/l/{$listId}/t/{$taskId}" : null;
	}

	/**
	 * @param array<string, mixed>|null $body
	 * @param array<string, scalar> $query
	 * @param array<string, string> $headers
	 * @return array{status: ?int, data: mixed, meta: array<string, mixed>, error: ?OnOrbitError, headers: array<string, string>}
	 */
	public function request(string $token, string $method, string $path, ?array $body = null, array $query = [], ?int $organizationId = null, array $headers = []): array
	{
		$base = self::baseUrl();

		if (! $base) {
			return ['status' => null, 'data' => null, 'meta' => [], 'headers' => [], 'error' => new OnOrbitError(OnOrbitError::CONFIG, 'Brak poprawnego adresu OnOrbit (UBR_ONORBIT_URL w wp-config.php; w produkcji wymagany HTTPS).')];
		}

		$this->throttle($token);
		$url = $base . '/api/v1' . $path . ($query ? '?' . http_build_query($query) : '');
		$args = [
			'method' => $method,
			'timeout' => 20,
			// Bez przekierowań: token nie może trafić pod inny adres.
			'redirection' => 0,
			'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'] + $headers,
		];

		if ($body !== null) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body'] = wp_json_encode($body);
		}

		$parsed = $this->parse(wp_remote_request($url, $args));
		$this->log($organizationId, (string) preg_replace('#/(tasks|lists)/\d+#', '/$1/{id}', $path), $method, $parsed, [$token]);

		return $parsed;
	}

	public function token(string $token, ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/token', null, [], $organizationId);
	}

	/**
	 * Członkowie workspace (paginacja kursorowa; e-mail służy wyłącznie do dopasowania handlowców, nie jest zapisywany).
	 *
	 * @param array<string, mixed> $query
	 */
	public function users(string $token, array $query = [], ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/users', null, $query, $organizationId);
	}

	/**
	 * Przestrzenie, foldery i listy (paginacja kursorowa) — wybór folderów handlowców w ustawieniach.
	 *
	 * @param string $what spaces | folders | lists
	 * @param array<string, mixed> $query
	 */
	public function directory(string $token, string $what, array $query = [], ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/' . (in_array($what, ['spaces', 'folders', 'lists'], true) ? $what : 'spaces'), null, $query, $organizationId);
	}

	public function getList(string $token, int $listId, ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/lists/' . $listId, null, [], $organizationId);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function createTask(string $token, array $payload, string $idempotencyKey, ?int $organizationId = null): array
	{
		return $this->request($token, 'POST', '/tasks', $payload, [], $organizationId, ['Idempotency-Key' => $idempotencyKey]);
	}

	public function getTask(string $token, int $taskId, ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/tasks/' . $taskId, null, [], $organizationId);
	}

	/**
	 * @param array<string, mixed> $payload musi zawierać `version`
	 */
	public function updateTask(string $token, int $taskId, array $payload, ?int $organizationId = null): array
	{
		return $this->request($token, 'PATCH', '/tasks/' . $taskId, $payload, [], $organizationId);
	}

	/**
	 * @param array<string, scalar> $query updated_since, list_id, archived, cursor, per_page
	 */
	public function opportunities(string $token, array $query = [], ?int $organizationId = null): array
	{
		return $this->request($token, 'GET', '/sales/opportunities', null, $query, $organizationId);
	}

	/**
	 * @param array<string, mixed>|\WP_Error $response
	 * @return array{status: ?int, data: mixed, meta: array<string, mixed>, error: ?OnOrbitError, headers: array<string, string>}
	 */
	private function parse($response): array
	{
		if (is_wp_error($response)) {
			return ['status' => null, 'data' => null, 'meta' => [], 'headers' => [], 'error' => new OnOrbitError(OnOrbitError::NETWORK, 'Brak połączenia z OnOrbit (sieć / timeout).')];
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$raw = wp_remote_retrieve_headers($response);
		$raw = is_object($raw) && method_exists($raw, 'getAll') ? $raw->getAll() : (array) $raw;
		$headers = [];

		foreach ($raw as $k => $v) {
			$headers[strtolower((string) $k)] = is_array($v) ? implode(', ', $v) : (string) $v;
		}

		$json = json_decode((string) wp_remote_retrieve_body($response), true);
		$json = is_array($json) ? $json : [];

		if ($status >= 200 && $status < 300) {
			return ['status' => $status, 'data' => $json['data'] ?? null, 'meta' => is_array($json['meta'] ?? null) ? $json['meta'] : [], 'headers' => $headers, 'error' => null];
		}

		$code = mb_substr((string) ($json['code'] ?? ''), 0, 60);
		$apiMsg = mb_substr(Redactor::redact((string) ($json['message'] ?? '')), 0, 160);
		$error = match (true) {
			$status === 401 => new OnOrbitError(OnOrbitError::AUTH, 'Token OnOrbit jest nieważny, wygasł albo został odwołany — wklej nowy token.', $status, $code),
			$status === 403 && $code === 'insufficient_scope' => new OnOrbitError(OnOrbitError::AUTH, 'Token OnOrbit nie ma zakresu ' . mb_substr((string) ($json['required_scope'] ?? ''), 0, 40) . ' — utwórz token z wymaganymi zakresami.', $status, $code),
			$status === 403 => new OnOrbitError(OnOrbitError::FORBIDDEN, 'Brak uprawnień w OnOrbit do tego zasobu' . ($apiMsg !== '' ? ': ' . $apiMsg : '') . '.', $status, $code),
			$status === 404 => new OnOrbitError(OnOrbitError::NOT_FOUND, 'Zasób OnOrbit nie istnieje albo jest niewidoczny dla właściciela tokenu.', $status, $code),
			$status === 409 => new OnOrbitError(OnOrbitError::CONFLICT, 'Konflikt w OnOrbit (' . ($code !== '' ? $code : '409') . ').', $status, $code),
			$status === 429 => new OnOrbitError(OnOrbitError::RATE_LIMITED, 'Limit zapytań OnOrbit — ponowienie później.', $status, $code, $this->retryAfter($headers)),
			$status >= 500 => new OnOrbitError(OnOrbitError::SERVER, 'Błąd serwera OnOrbit (' . $status . ').', $status, $code),
			$status >= 300 && $status < 400 => new OnOrbitError(OnOrbitError::CONFIG, 'OnOrbit odpowiedział przekierowaniem — sprawdź UBR_ONORBIT_URL (np. https zamiast http).', $status, $code),
			default => new OnOrbitError(OnOrbitError::INVALID, 'OnOrbit odrzucił żądanie (' . $status . ($apiMsg !== '' ? ': ' . $apiMsg : '') . ').', $status, $code),
		};

		return ['status' => $status, 'data' => null, 'meta' => [], 'headers' => $headers, 'error' => $error];
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function retryAfter(array $headers): int
	{
		return isset($headers['retry-after']) && ctype_digit(trim($headers['retry-after'])) ? max(5, min(3600, (int) $headers['retry-after'])) : 60;
	}

	private function throttle(string $token): void
	{
		$key = 'ubr_oo_last_' . substr(hash('sha256', $token), 0, 16);
		$last = (float) get_transient($key);
		$wait = $last + self::MIN_INTERVAL_MS / 1000 - microtime(true);

		if ($wait > 0 && $wait < 2 && apply_filters('ubr/onorbit/throttle', true)) {
			usleep((int) ($wait * 1e6));
		}

		set_transient($key, (string) microtime(true), 60);
	}

	/**
	 * @param array<string, mixed> $parsed
	 * @param list<string> $secrets
	 */
	private function log(?int $organizationId, string $endpoint, string $method, array $parsed, array $secrets): void
	{
		$this->requests->log([
			'organization_id' => $organizationId,
			'provider' => 'onorbit',
			'endpoint' => mb_substr($endpoint, 0, 190),
			'method' => $method,
			'http_status' => $parsed['status'],
			'duration_ms' => 0,
			'cached' => 0,
			'billable' => 0,
			'error' => $parsed['error'] ? Redactor::redact($parsed['error']->getMessage(), $secrets) : null,
		]);
	}
}
