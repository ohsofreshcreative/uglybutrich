<?php

namespace App\Ubr\Infrastructure\Repositories;

use App\Ubr\Infrastructure\Database\DatabaseException;
use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\Database\Tables;

/**
 * Dane integracji OnOrbit: połączenie organizacji (jeden token administratora; wiersz zapisany na osobę, która go
 * wkleiła), eksporty firm do Sales Pipeline (jeden na firmę w organizacji) i kolejka / historia operacji.
 * Zapytania zawsze zawężone do organizacji.
 */
class OnOrbitRepository
{
	private const JSON = ['token_scopes', 'folder'];

	public function __construct(private Db $db)
	{
	}

	private function t(string $table): string
	{
		return $this->db->table($table);
	}

	/* ------------------------------ połączenia ------------------------------ */

	/**
	 * @return array<string, mixed>|null
	 */
	public function connection(int $organizationId, int $userId): ?array
	{
		return $this->decode($this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_CONNECTIONS)} WHERE organization_id = %d AND user_id = %d", $organizationId, $userId));
	}

	/**
	 * Połączenie organizacji (najnowsze — connect usuwa poprzednie).
	 *
	 * @return array<string, mixed>|null
	 */
	public function orgConnection(int $organizationId): ?array
	{
		return $this->decode($this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_CONNECTIONS)} WHERE organization_id = %d ORDER BY id DESC LIMIT 1", $organizationId));
	}

	/**
	 * Połączenia organizacji gotowe do użycia (synchronizacja etapów czyta szanse tokenem organizacji).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function connectedFor(int $organizationId): array
	{
		return array_map(fn ($r) => $this->decode($r), $this->db->rows("SELECT * FROM {$this->t(Tables::ONORBIT_CONNECTIONS)} WHERE organization_id = %d AND status = 'connected' ORDER BY id ASC", $organizationId));
	}

	/**
	 * @return list<int>
	 */
	public function organizationsWithConnections(): array
	{
		return array_map('intval', $this->db->column("SELECT DISTINCT organization_id FROM {$this->t(Tables::ONORBIT_CONNECTIONS)} WHERE status = 'connected'"));
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function saveConnection(int $organizationId, int $userId, array $data): int
	{
		$existing = $this->connection($organizationId, $userId);
		$now = Db::now();
		$data = $this->encode($data);

		if ($existing) {
			$this->db->update(Tables::ONORBIT_CONNECTIONS, $data + ['updated_at' => $now], ['id' => (int) $existing['id']]);

			return (int) $existing['id'];
		}

		return $this->db->insert(Tables::ONORBIT_CONNECTIONS, $data + ['organization_id' => $organizationId, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function updateConnection(int $id, array $data): void
	{
		$this->db->update(Tables::ONORBIT_CONNECTIONS, $this->encode($data) + ['updated_at' => Db::now()], ['id' => $id]);
	}

	/**
	 * Usunięcie połączeń organizacji (rozłączenie albo nowy token innego administratora).
	 *
	 * @return list<int> identyfikatory usuniętych połączeń
	 */
	public function deleteOrgConnections(int $organizationId, ?int $exceptUserId = null): array
	{
		$t = $this->t(Tables::ONORBIT_CONNECTIONS);
		$ids = array_map('intval', $exceptUserId === null
			? $this->db->column("SELECT id FROM {$t} WHERE organization_id = %d", $organizationId)
			: $this->db->column("SELECT id FROM {$t} WHERE organization_id = %d AND user_id <> %d", $organizationId, $exceptUserId));

		foreach ($ids as $id) {
			$this->db->delete(Tables::ONORBIT_CONNECTIONS, ['id' => $id]);
		}

		return $ids;
	}

	/* ------------------------------ eksporty ------------------------------ */

	/**
	 * @return array<string, mixed>|null
	 */
	public function export(int $organizationId, int $exportId): ?array
	{
		return $this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_EXPORTS)} WHERE id = %d AND organization_id = %d", $exportId, $organizationId);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function exportFor(int $organizationId, int $companyId): ?array
	{
		return $this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_EXPORTS)} WHERE organization_id = %d AND company_id = %d", $organizationId, $companyId);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function exportByTask(int $organizationId, int $taskId): ?array
	{
		return $this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_EXPORTS)} WHERE organization_id = %d AND task_id = %d", $organizationId, $taskId);
	}

	/**
	 * Eksporty firmy we wszystkich organizacjach (odświeżenie zadań po zmianie danych firmy).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function exportsForCompanyAllOrgs(int $companyId): array
	{
		return $this->db->rows("SELECT * FROM {$this->t(Tables::ONORBIT_EXPORTS)} WHERE company_id = %d", $companyId);
	}

	/**
	 * Rezerwacja eksportu (UNIQUE org + firma = idempotencja przy równoległych kliknięciach).
	 *
	 * @param array<string, mixed> $data
	 * @return int|null null = już istnieje (wyścig) — nie tworzymy drugiego
	 */
	public function reserveExport(array $data): ?int
	{
		$now = Db::now();

		try {
			return $this->db->insert(Tables::ONORBIT_EXPORTS, $data + ['export_status' => 'queued', 'created_at' => $now, 'updated_at' => $now]);
		} catch (DatabaseException $e) {
			if ($e->duplicate) {
				return null;
			}

			throw $e;
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function updateExport(int $id, array $data): void
	{
		$this->db->update(Tables::ONORBIT_EXPORTS, $data + ['updated_at' => Db::now()], ['id' => $id]);
	}

	public function countNewSince(int $organizationId, string $sinceUtc): int
	{
		return (int) $this->db->value("SELECT COUNT(*) FROM {$this->t(Tables::ONORBIT_EXPORTS)} WHERE organization_id = %d AND created_at >= %s AND export_status IN ('queued','running','success')", $organizationId, $sinceUtc);
	}

	/* ------------------------------ kolejka / historia ------------------------------ */

	/**
	 * @param array<string, mixed> $data
	 */
	public function createJob(array $data): int
	{
		$now = Db::now();

		return $this->db->insert(Tables::ONORBIT_JOBS, $data + ['status' => 'queued', 'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function updateJob(int $id, array $data): void
	{
		$this->db->update(Tables::ONORBIT_JOBS, $data + ['updated_at' => Db::now()], ['id' => $id]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function job(int $id): ?array
	{
		return $this->db->row("SELECT * FROM {$this->t(Tables::ONORBIT_JOBS)} WHERE id = %d", $id);
	}

	public function hasActiveJob(int $organizationId, int $companyId, string $operation): bool
	{
		return (bool) $this->db->value("SELECT 1 FROM {$this->t(Tables::ONORBIT_JOBS)} WHERE organization_id = %d AND company_id = %d AND operation = %s AND status IN ('queued','running') LIMIT 1", $organizationId, $companyId, $operation);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function claim(int $lockSeconds): ?array
	{
		$now = Db::now();
		$t = $this->t(Tables::ONORBIT_JOBS);

		for ($i = 0; $i < 3; $i++) {
			$row = $this->db->row("SELECT id FROM {$t} WHERE next_attempt_at <= %s AND (status = 'queued' OR (status = 'running' AND locked_until < %s)) ORDER BY next_attempt_at ASC, id ASC LIMIT 1", $now, $now);

			if (! $row) {
				return null;
			}

			if ($this->db->execute("UPDATE {$t} SET status = 'running', locked_until = %s, attempts = attempts + 1, started_at = COALESCE(started_at, %s), updated_at = %s WHERE id = %d AND (status = 'queued' OR (status = 'running' AND locked_until < %s))", gmdate('Y-m-d H:i:s', time() + $lockSeconds), $now, $now, (int) $row['id'], $now) > 0) {
				return $this->job((int) $row['id']);
			}
		}

		return null;
	}

	/**
	 * Pozycje „running” z wygasłą blokadą i wyczerpanym limitem prób (worker zabity) → 'failed' (warunkowo, bez wyścigu).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function failExhausted(int $maxAttempts): array
	{
		$now = Db::now();
		$t = $this->t(Tables::ONORBIT_JOBS);
		$out = [];

		foreach ($this->db->rows("SELECT * FROM {$t} WHERE status = 'running' AND locked_until < %s AND attempts >= %d ORDER BY id ASC LIMIT 20", $now, $maxAttempts) as $row) {
			if ($this->db->execute("UPDATE {$t} SET status = 'failed', locked_until = NULL, updated_at = %s WHERE id = %d AND status = 'running' AND locked_until < %s", $now, (int) $row['id'], $now) > 0) {
				$out[] = $row;
			}
		}

		return $out;
	}

	public function countDue(): int
	{
		$now = Db::now();

		return (int) $this->db->value("SELECT COUNT(*) FROM {$this->t(Tables::ONORBIT_JOBS)} WHERE next_attempt_at <= %s AND (status = 'queued' OR (status = 'running' AND locked_until < %s))", $now, $now);
	}

	/** Anulowanie zadań w kolejce dla połączenia (rozłączenie). */
	public function cancelQueuedJobs(int $connectionId, string $message): int
	{
		return $this->db->execute("UPDATE {$this->t(Tables::ONORBIT_JOBS)} SET status = 'cancelled', error_message = %s, finished_at = %s, updated_at = %s WHERE connection_id = %d AND status = 'queued'", $message, Db::now(), Db::now(), $connectionId);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function jobsForCompany(int $organizationId, int $companyId, int $limit = 20): array
	{
		return $this->db->rows("SELECT * FROM {$this->t(Tables::ONORBIT_JOBS)} WHERE organization_id = %d AND company_id = %d ORDER BY id DESC LIMIT %d", $organizationId, $companyId, $limit);
	}

	/**
	 * @return array<string, int>
	 */
	public function batchCounts(int $organizationId, string $batchId): array
	{
		$out = [];

		foreach ($this->db->rows("SELECT status, COUNT(*) AS n FROM {$this->t(Tables::ONORBIT_JOBS)} WHERE organization_id = %d AND batch_id = %s GROUP BY status", $organizationId, $batchId) as $r) {
			$out[$r['status']] = (int) $r['n'];
		}

		return $out;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function recentJobs(int $organizationId, int $limit = 30): array
	{
		return $this->db->rows("SELECT j.*, c.name AS company_name FROM {$this->t(Tables::ONORBIT_JOBS)} j LEFT JOIN {$this->t(Tables::COMPANIES)} c ON c.id = j.company_id WHERE j.organization_id = %d ORDER BY j.id DESC LIMIT %d", $organizationId, $limit);
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function encode(array $data): array
	{
		foreach (self::JSON as $key) {
			if (array_key_exists($key, $data) && is_array($data[$key])) {
				$data[$key] = wp_json_encode($data[$key]);
			}
		}

		return $data;
	}

	/**
	 * @param array<string, mixed>|null $row
	 * @return array<string, mixed>|null
	 */
	private function decode(?array $row): ?array
	{
		if (! $row) {
			return null;
		}

		foreach (self::JSON as $key) {
			if (array_key_exists($key, $row)) {
				$row[$key] = $row[$key] !== null ? (json_decode((string) $row[$key], true) ?: []) : [];
			}
		}

		return $row;
	}
}
