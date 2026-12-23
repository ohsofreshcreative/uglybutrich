<?php

namespace App\Ubr\Http\Controllers;

use App\Ubr\Services\OnOrbitConnectionService;
use App\Ubr\Services\OnOrbitExportService;
use App\Ubr\Services\OnOrbitStageSyncService;
use App\Ubr\Services\TenantResolver;
use WP_REST_Request;

/**
 * Integracja OnOrbit — REST. Połączenie jest zawsze połączeniem BIEŻĄCEGO użytkownika w aktywnej organizacji
 * (identyfikatory użytkownika / organizacji z żądania są ignorowane). Odpowiedzi nigdy nie zawierają tokenów.
 */
class OnOrbitController
{
	public function __construct(
		private TenantResolver $tenants,
		private OnOrbitConnectionService $connections,
		private OnOrbitExportService $exports,
		private OnOrbitStageSyncService $stages,
	) {
	}

	public function status(): array
	{
		$ctx = $this->tenants->require('onorbit.connect');

		return $this->connections->status($ctx) + ['claim_sync' => $this->exports->claimSyncStatus($ctx)];
	}

	/** Token API OnOrbit organizacji (owner / admin) — sprawdzenie (zakresy, foldery handlowców, osoby) i zapis zaszyfrowany. */
	public function connect(WP_REST_Request $request): array
	{
		$ctx = $this->tenants->require('organization.update');
		$this->connections->connect($ctx, (string) ($request->get_json_params()['token'] ?? ''));

		return $this->status();
	}

	public function test(): array
	{
		return $this->connections->test($this->tenants->require('organization.update'));
	}

	public function disconnect(): array
	{
		$this->connections->disconnect($this->tenants->require('organization.update'));

		return $this->status();
	}

	/** Przypisania handlowców → osoba i folder w OnOrbit (owner / admin). */
	public function saveMembers(WP_REST_Request $request): array
	{
		$ctx = $this->tenants->require('organization.update');
		$this->connections->saveMembers($ctx, (array) $request->get_json_params());

		return $this->status();
	}

	public function saveClaimSync(WP_REST_Request $request): array
	{
		return $this->exports->saveClaimSync($this->tenants->require('organization.update'), (array) $request->get_json_params());
	}

	public function stageSync(): array
	{
		return $this->stages->status($this->tenants->require('onorbit.connect'));
	}

	public function saveStageSync(WP_REST_Request $request): array
	{
		return $this->stages->save($this->tenants->require('organization.update'), (array) $request->get_json_params());
	}

	public function runStageSync(): array
	{
		return $this->stages->runSoon($this->tenants->require('organization.update'));
	}

	public function export(WP_REST_Request $request): array
	{
		$body = (array) $request->get_json_params();

		return $this->exports->request($this->tenants->require('onorbit.export'), (array) ($body['company_ids'] ?? []), (string) ($body['mode'] ?? 'create'));
	}

	public function recent(): array
	{
		return ['items' => $this->exports->recent($this->tenants->require('onorbit.export'))];
	}

	public function batch(WP_REST_Request $request): array
	{
		return $this->exports->batch($this->tenants->require('onorbit.export'), (string) $request['batch']);
	}

	public function company(WP_REST_Request $request): array
	{
		return $this->exports->forCompany($this->tenants->require('pipeline.view'), (int) $request['id']);
	}
}
