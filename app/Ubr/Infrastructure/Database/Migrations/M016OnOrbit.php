<?php

namespace App\Ubr\Infrastructure\Database\Migrations;

use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\Database\Tables;

/**
 * OnOrbit (własne narzędzie zadań OhSoFresh, następca ClickUp) — tylko nowe tabele, bez zmian istniejących danych:
 *
 * - `ubr_onorbit_connections` — token API OnOrbit użytkownika w organizacji (zaszyfrowany SecretBox), właściciel tokenu
 *   w OnOrbit i jego folder handlowca w Sales Pipeline (role list: leads, cold_mail, …). UNIQUE org + użytkownik.
 * - `ubr_onorbit_exports` — szansa (zadanie) w Sales Pipeline dla firmy: JEDNA na firmę w organizacji (UNIQUE org + firma);
 *   `idempotency_key` = klucz POST /tasks (ponowienie po timeoucie nie tworzy duplikatu); `stage` = ostatni znany etap lejka.
 * - `ubr_onorbit_jobs` — kolejka i historia operacji (create / update), wykonywanych wyłącznie w tle.
 */
final class M016OnOrbit implements Migration
{
	public function version(): int
	{
		return 16;
	}

	public function description(): string
	{
		return 'OnOrbit: connections (API token), Sales Pipeline exports, job queue';
	}

	public function up(Db $db): void
	{
		$c = $db->wpdb()->get_charset_collate();
		$orgs = $db->table(Tables::ORGANIZATIONS);
		$companies = $db->table(Tables::COMPANIES);

		$db->execute("CREATE TABLE IF NOT EXISTS {$db->table(Tables::ONORBIT_CONNECTIONS)} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			organization_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'connected',
			token_ciphertext TEXT NULL,
			key_id VARCHAR(16) NULL,
			token_prefix VARCHAR(16) NULL,
			token_scopes LONGTEXT NULL,
			token_expires_at DATETIME NULL,
			onorbit_user_id BIGINT UNSIGNED NULL,
			onorbit_user_name VARCHAR(190) NULL,
			workspace_id BIGINT UNSIGNED NULL,
			folder LONGTEXT NULL,
			connected_at DATETIME NULL,
			last_checked_at DATETIME NULL,
			last_error VARCHAR(500) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY org_user (organization_id, user_id),
			CONSTRAINT {$db->table('ubr_fk_onorbit_conn_org')} FOREIGN KEY (organization_id) REFERENCES {$orgs} (id) ON DELETE CASCADE
		) ENGINE=InnoDB {$c}");

		$db->execute("CREATE TABLE IF NOT EXISTS {$db->table(Tables::ONORBIT_EXPORTS)} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			organization_id BIGINT UNSIGNED NOT NULL,
			company_id BIGINT UNSIGNED NOT NULL,
			prospect_id BIGINT UNSIGNED NULL,
			user_id BIGINT UNSIGNED NULL,
			connection_id BIGINT UNSIGNED NULL,
			workspace_id BIGINT UNSIGNED NULL,
			list_id BIGINT UNSIGNED NULL,
			task_id BIGINT UNSIGNED NULL,
			task_url VARCHAR(255) NULL,
			idempotency_key VARCHAR(64) NOT NULL,
			export_status VARCHAR(20) NOT NULL DEFAULT 'queued',
			managed_hash CHAR(64) NULL,
			stage VARCHAR(40) NULL,
			list_kind VARCHAR(40) NULL,
			remote_updated_at DATETIME NULL,
			exported_at DATETIME NULL,
			last_synced_at DATETIME NULL,
			last_error VARCHAR(500) NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			UNIQUE KEY org_company (organization_id, company_id),
			KEY org_task (organization_id, task_id),
			KEY org_status (organization_id, export_status),
			CONSTRAINT {$db->table('ubr_fk_onorbit_exports_company')} FOREIGN KEY (company_id) REFERENCES {$companies} (id) ON DELETE CASCADE,
			CONSTRAINT {$db->table('ubr_fk_onorbit_exports_org')} FOREIGN KEY (organization_id) REFERENCES {$orgs} (id) ON DELETE CASCADE
		) ENGINE=InnoDB {$c}");

		$db->execute("CREATE TABLE IF NOT EXISTS {$db->table(Tables::ONORBIT_JOBS)} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			organization_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NULL,
			connection_id BIGINT UNSIGNED NULL,
			export_id BIGINT UNSIGNED NULL,
			company_id BIGINT UNSIGNED NOT NULL,
			operation VARCHAR(20) NOT NULL,
			trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',
			batch_id VARCHAR(40) NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt_at DATETIME NOT NULL,
			locked_until DATETIME NULL,
			http_status SMALLINT UNSIGNED NULL,
			error_kind VARCHAR(30) NULL,
			error_message VARCHAR(500) NULL,
			started_at DATETIME NULL,
			finished_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY status_due (status, next_attempt_at),
			KEY org_created (organization_id, created_at),
			KEY org_company (organization_id, company_id),
			KEY batch (batch_id)
		) ENGINE=InnoDB {$c}");
	}
}
