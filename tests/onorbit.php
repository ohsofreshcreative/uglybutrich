<?php
/**
 * Integracja OnOrbit (Sales Pipeline): połączenie tokenem, eksport przez kolejkę, etapy → Pipeline. OnOrbit WYŁĄCZNIE na mockach HTTP.
 *
 * Dołączane z tests/run.php po clickup-status-sync.php (korzysta z $orgF, $uF, $uF1, $uF2, $fMk, $sF, $db, $created).
 */

use App\Ubr\Infrastructure\Database\Db;
use App\Ubr\Infrastructure\Database\Tables;
use App\Ubr\Infrastructure\Repositories\OnOrbitRepository;
use App\Ubr\Infrastructure\Repositories\OrganizationRepository;
use App\Ubr\Infrastructure\Repositories\PipelineRepository;
use App\Ubr\Services\OnOrbitConnectionService;
use App\Ubr\Services\OnOrbitExportService;
use App\Ubr\Services\OnOrbitRunner;
use App\Ubr\Services\OnOrbitStageSyncService;

if (! defined('ABSPATH')) {
	exit(1);
}

UbrT::group('OnOrbit: połączenie, eksport szans, etapy → Pipeline (mock)');

$ooBase = 'https://onorbit.ubrtest.example';
$ooTokOk = 'oo_' . str_repeat('A', 24) . str_repeat('b', 24);
$ooTokScope = 'oo_' . str_repeat('C', 48);
$ooTokDead = 'oo_' . str_repeat('D', 48);
$GLOBALS['ubrt_oo'] = ['calls' => [], 'posts' => [], 'patches' => [], 'tasks' => [], 'fail_post' => 0, 'opps' => [], 'next_id' => 9001];

add_filter('ubr/onorbit/throttle', '__return_false');
$ooMock = function ($pre, $args, $url) use ($ooBase, $ooTokOk, $ooTokScope, $ooTokDead) {
	if (! str_starts_with((string) $url, $ooBase . '/api/v1')) {
		return $pre;
	}

	$s = &$GLOBALS['ubrt_oo'];
	$method = strtoupper($args['method'] ?? 'GET');
	$path = (string) parse_url(substr($url, strlen($ooBase . '/api/v1')), PHP_URL_PATH);
	parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
	$token = substr((string) ($args['headers']['Authorization'] ?? ''), 7);
	$s['calls'][] = $method . ' ' . $path;
	$json = fn ($code, $data, $headers = []) => ['headers' => $headers, 'body' => wp_json_encode($data), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];

	if ($token === $ooTokDead) {
		return $json(401, ['message' => 'Unauthenticated.', 'code' => 'unauthenticated']);
	}

	if ($method === 'GET' && $path === '/token') {
		$scopes = $token === $ooTokScope ? ['tasks:read', 'lists:read'] : ['tasks:read', 'tasks:write', 'lists:read', 'sales:read'];

		return $json(200, ['data' => ['id' => 5, 'workspace_id' => 3, 'prefix' => substr($token, 0, 8), 'scopes' => $scopes, 'state' => 'active', 'expires_at' => gmdate('c', time() + 3 * DAY_IN_SECONDS), 'owner' => ['id' => 71, 'name' => 'Handlowiec F1', 'service_account' => false]]]);
	}

	if ($method === 'GET' && $path === '/sales/pipeline') {
		return $json(200, ['data' => ['pipeline_id' => 1, 'space_id' => 40, 'folders' => [
			['id' => 2, 'folder_id' => 60, 'name' => 'Inny handlowiec', 'owner_id' => 99, 'archived' => false, 'lists' => [['kind' => 'leads', 'list_id' => 601, 'archived' => false]]],
			['id' => 1, 'folder_id' => 50, 'name' => 'Folder F1', 'owner_id' => 71, 'archived' => false, 'lists' => [['kind' => 'leads', 'list_id' => 501, 'archived' => false], ['kind' => 'cold_mail', 'list_id' => 502, 'archived' => false]]],
		]]]);
	}

	if ($method === 'GET' && preg_match('#^/lists/(50[12])$#', $path, $m)) {
		return $json(200, ['data' => ['id' => (int) $m[1], 'statuses' => [['id' => (int) $m[1] * 10 + 1, 'name' => 'Cold', 'type' => 'open', 'is_closed' => false, 'sales_stage' => 'cold'], ['id' => (int) $m[1] * 10 + 2, 'name' => 'Contacting', 'type' => 'active', 'is_closed' => false, 'sales_stage' => 'contacting']], 'fields' => [
			['id' => 'f1', 'type' => 'text', 'options' => ['sales_key' => 'company'], 'restricted' => false],
			['id' => 'f2', 'type' => 'dropdown', 'options' => ['sales_key' => 'source', 'choices' => [['id' => 'c1', 'name' => 'Polecenie'], ['id' => 'c9', 'name' => 'Ugly but Rich']]], 'restricted' => false],
			['id' => 'f3', 'type' => 'people', 'options' => ['sales_key' => 'owner'], 'restricted' => false],
			['id' => 'f4', 'type' => 'money', 'options' => ['sales_key' => 'value'], 'restricted' => false],
			['id' => 'f5', 'type' => 'text', 'options' => ['sales_key' => 'contact'], 'restricted' => false],
		]]]);
	}

	if ($method === 'POST' && $path === '/tasks') {
		$body = json_decode((string) $args['body'], true);
		$s['posts'][] = ['body' => $body, 'key' => $args['headers']['Idempotency-Key'] ?? null];

		if ($s['fail_post'] > 0) {
			$s['fail_post']--;

			return $json(503, ['message' => 'Service Unavailable']);
		}

		$id = $s['next_id']++;
		$s['tasks'][$id] = ['id' => $id, 'workspace_id' => 3, 'list_id' => $body['list_id'], 'version' => 1, 'description' => $body['description'], 'custom_values' => $body['custom_values'] ?? [], 'updated_at' => gmdate('c')];

		return $json(201, ['data' => $s['tasks'][$id]]);
	}

	if (preg_match('#^/tasks/(\d+)$#', $path, $m) && isset($s['tasks'][(int) $m[1]])) {
		$task = &$s['tasks'][(int) $m[1]];

		if ($method === 'GET') {
			return $json(200, ['data' => $task]);
		}

		if ($method === 'PATCH') {
			$body = json_decode((string) $args['body'], true);
			$s['patches'][] = $body;

			if ((int) ($body['version'] ?? 0) !== $task['version']) {
				return $json(409, ['message' => 'Version conflict', 'code' => 'version_conflict']);
			}

			$task = array_merge($task, array_intersect_key($body, ['description' => 1]));
			$task['custom_values'] = ($body['custom_values'] ?? []) + $task['custom_values'];
			$task['version']++;

			return $json(200, ['data' => $task]);
		}
	}

	if ($method === 'GET' && $path === '/sales/opportunities') {
		return $json(200, ['data' => $s['opps'], 'meta' => ['next_cursor' => null]]);
	}

	return $json(404, ['message' => 'unmocked', 'code' => 'not_found']);
};
add_filter('pre_http_request', $ooMock, 2, 3);
$ooRepo = app(OnOrbitRepository::class);
$ooWork = function () {
	for ($i = 0; $i < 10; $i++) {
		if (app(OnOrbitRunner::class)->tick(false)['processed'] === 0) {
			break;
		}
	}
};

// Bez adresu OnOrbit integracja jest nieaktywna (ClickUp zostaje w interfejsie).
$st = ubrt_rest($uF1, 'GET', '/onorbit/status');
UbrT::ok($st['status'] === 200 && $st['data']['state'] === 'not_configured' && ! OnOrbitConnectionService::enabled(), 'OO-1. bez UBR_ONORBIT_URL: Not Configured, ClickUp pozostaje aktywny');
UbrT::eq(422, ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [1]])['status'], 'OO-1. eksport bez konfiguracji odrzucony');

$ooUrl = fn () => $ooBase;
add_filter('ubr/onorbit/base_url', $ooUrl);
UbrT::ok(OnOrbitConnectionService::enabled(), 'OO-2. adres OnOrbit skonfigurowany → integracja aktywna (zastępuje ClickUp)');

// Połączenie tokenem.
UbrT::eq(422, ubrt_rest($uF1, 'POST', '/onorbit/connect', ['token' => 'abc'])['status'], 'OO-3. token o złym formacie odrzucony bez zapytania do OnOrbit');
$r = ubrt_rest($uF1, 'POST', '/onorbit/connect', ['token' => $ooTokScope]);
UbrT::ok($r['status'] === 422 && str_contains((string) ($r['data']['message'] ?? ''), 'tasks:write') && ! $ooRepo->connection($orgF, $uF1), 'OO-3. token bez wymaganych zakresów: komunikat z brakującymi zakresami, nic nie zapisano');
$r = ubrt_rest($uF1, 'POST', '/onorbit/connect', ['token' => $ooTokOk]);
$conn = $ooRepo->connection($orgF, $uF1);
UbrT::ok($r['status'] === 200 && $r['data']['connected'] === true && ($r['data']['folder']['name'] ?? '') === 'Folder F1' && $r['data']['token_expiring'] === true, 'OO-4. połączenie: znaleziony folder handlowca (owner tokenu), ostrzeżenie o wygasaniu tokenu');
UbrT::ok(! str_contains(wp_json_encode($r['data']), $ooTokOk) && ! str_contains((string) $conn['token_ciphertext'], $ooTokOk) && app(OnOrbitConnectionService::class)->token($conn) === $ooTokOk, 'OO-4. token zaszyfrowany w bazie i nigdy nie wraca w odpowiedzi');
UbrT::ok(! str_contains(wp_json_encode($GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare("SELECT * FROM {$db->table(Tables::API_REQUESTS)} WHERE provider = 'onorbit' AND organization_id = %d", $orgF))), $ooTokOk), 'OO-4. dziennik zapytań bez tokenu');

// Eksport: szansa w folderze opiekuna, lista Leads, etap Cold, pola sprzedażowe.
$cO = $fMk('oo1', 'OnOrbit Jeden', 'https://oo-1.ubrtest.pl/');
ubrt_rest($uF1, 'POST', '/prospects', ['company_id' => $cO]);
$pO = (int) app(PipelineRepository::class)->prospectForCompany($orgF, $cO)['id'];
ubrt_rest($uF, 'POST', '/prospects/' . $pO, ['owner_user_id' => $uF1]);
$r = ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO]]);
$GLOBALS['ubrt_oo']['posts'] = [];
UbrT::ok($r['status'] === 200 && count($r['data']['queued']) === 1 && $GLOBALS['ubrt_oo']['posts'] === [], 'OO-5. eksport tylko zlecony (kolejka) — żądanie użytkownika nie woła OnOrbit');
$ooWork();
$exp = $ooRepo->exportFor($orgF, $cO);
$post = $GLOBALS['ubrt_oo']['posts'][0] ?? ['body' => [], 'key' => null];
UbrT::ok($exp['export_status'] === 'success' && (int) $exp['task_id'] === 9001 && $exp['task_url'] === $ooBase . '/w/3/l/501/t/9001' && $exp['stage'] === 'cold', 'OO-5. szansa utworzona, link do zadania OnOrbit zapisany');
UbrT::ok(($post['body']['list_id'] ?? 0) === 501 && ($post['body']['status_id'] ?? 0) === 5011 && str_contains((string) ($post['body']['description'] ?? ''), 'Ugly but Rich'), 'OO-5. lista Leads folderu handlowca, status z etapem Cold, opis z sekcją Ugly but Rich');
$cv = (array) ($post['body']['custom_values'] ?? []);
UbrT::ok(($cv['f1'] ?? '') === 'Ubrtest F OnOrbit Jeden' && ($cv['f2'] ?? '') === 'c9' && ($cv['f3'] ?? null) === [71] && ! isset($cv['f4']), 'OO-5. pola: Firma, Źródło (opcja „Ugly but Rich”), Właściciel; bez wartości szansy (nie zgadujemy)');
UbrT::ok($post['key'] === $exp['idempotency_key'] && $post['key'] !== '', 'OO-5. Idempotency-Key = klucz rekordu eksportu');
UbrT::ok((int) $db->value("SELECT COUNT(*) FROM {$db->table(Tables::PROSPECT_EVENTS)} WHERE prospect_id = %d AND type = 'onorbit_export'", $pO) === 1, 'OO-5. zdarzenie eksportu w historii prospektu');

$r = ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO]]);
$ooWork();
UbrT::ok(($r['data']['skipped'][0]['reason'] ?? '') === 'already_exported' && count($GLOBALS['ubrt_oo']['posts']) === 1, 'OO-6. ponowny eksport nie tworzy drugiej szansy (jedna na firmę)');

// Błąd 503 po POST: ponowienie z TYM SAMYM kluczem idempotencji.
$cO2 = $fMk('oo2', 'OnOrbit Dwa', 'https://oo-2.ubrtest.pl/');
ubrt_rest($uF1, 'POST', '/prospects', ['company_id' => $cO2]);
$GLOBALS['ubrt_oo']['fail_post'] = 1;
ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO2]]);
$ooWork();
$exp2 = $ooRepo->exportFor($orgF, $cO2);
UbrT::ok($exp2['export_status'] === 'queued' && (int) $db->value("SELECT COUNT(*) FROM {$db->table(Tables::ONORBIT_JOBS)} WHERE company_id = %d AND status = 'queued'", $cO2) === 1, 'OO-7. 503: zadanie wraca do kolejki z opóźnieniem');
$db->execute("UPDATE {$db->table(Tables::ONORBIT_JOBS)} SET next_attempt_at = %s WHERE company_id = %d", gmdate('Y-m-d H:i:s', time() - 5), $cO2);
$ooWork();
$keys = array_column(array_slice($GLOBALS['ubrt_oo']['posts'], -2), 'key');
UbrT::ok($ooRepo->exportFor($orgF, $cO2)['export_status'] === 'success' && count($keys) === 2 && $keys[0] === $keys[1], 'OO-7. ponowienie z tym samym Idempotency-Key (bez ryzyka duplikatu)');

// Opiekun bez połączenia → szansa nie trafia do cudzego folderu.
$cO3 = $fMk('oo3', 'OnOrbit Trzy', 'https://oo-3.ubrtest.pl/');
ubrt_rest($uF2, 'POST', '/prospects', ['company_id' => $cO3]);
$pO3 = (int) app(PipelineRepository::class)->prospectForCompany($orgF, $cO3)['id'];
ubrt_rest($uF, 'POST', '/prospects/' . $pO3, ['owner_user_id' => $uF2]);
$r = ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO3]]);
UbrT::ok(($r['data']['skipped'][0]['reason'] ?? '') === 'no_connection' && ! $ooRepo->exportFor($orgF, $cO3), 'OO-8. opiekun bez połączenia OnOrbit: brak eksportu do folderu innej osoby');

// Aktualizacja: blok opisu + tylko puste pola, z wersją zadania.
$GLOBALS['ubrt_oo']['tasks'][9001]['custom_values']['f1'] = 'Nazwa zmieniona ręcznie';
unset($GLOBALS['ubrt_oo']['tasks'][9001]['custom_values']['f2']);
ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO], 'mode' => 'update']);
$ooWork();
$patch = end($GLOBALS['ubrt_oo']['patches']) ?: [];
UbrT::ok(($patch['version'] ?? 0) === 1 && ! isset($patch['custom_values']['f1']) && ($patch['custom_values']['f2'] ?? '') === 'c9' && ! isset($patch['status_id']) && ! isset($patch['list_id']), 'OO-9. aktualizacja: wersja zadania, ręczne pola nienadpisane, puste uzupełnione, bez zmiany etapu / listy');
$GLOBALS['ubrt_oo']['tasks'][9001]['description'] = 'Opis handlowca bez sekcji';
$before = count($GLOBALS['ubrt_oo']['patches']);
ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO], 'mode' => 'update']);
$ooWork();
$last = $GLOBALS['ubrt_oo']['patches'][$before] ?? null;
UbrT::ok($last === null || ! isset($last['description']), 'OO-9. opis bez znaczników Ugly but Rich nie jest nadpisywany');

// Etapy OnOrbit → Pipeline.
UbrT::eq(403, ubrt_rest($uF1, 'POST', '/onorbit/stage-sync', ['enabled' => true])['status'], 'OO-10. pracownik nie zmienia synchronizacji etapów (owner / admin)');
$ss = ubrt_rest($uF, 'GET', '/onorbit/stage-sync');
$rules = array_column($ss['data']['rules'] ?? [], 'pipeline_status', 'trigger');
UbrT::ok($ss['data']['enabled'] === false && ($rules['cold_mail'] ?? '') === 'mailing' && ($rules['offer_sent'] ?? '') === 'proposal_sent', 'OO-10. domyślnie wyłączone; domyślne mapowanie: lista Cold Mail → Cold Mail, Offer Sent → Oferta wysłana');
$ss = ubrt_rest($uF, 'POST', '/onorbit/stage-sync', ['enabled' => true]);
UbrT::ok($ss['status'] === 200 && $ss['data']['enabled'] === true, 'OO-10. owner włącza synchronizację');
$stage = app(OnOrbitStageSyncService::class);
$stage->sync($orgF); // punkt startowy
$GLOBALS['ubrt_oo']['opps'] = [['id' => 9001, 'list_id' => 502, 'stage' => 'cold', 'updated_at' => gmdate('c')]];
$res = $stage->sync($orgF);
$prospect = fn () => app(PipelineRepository::class)->prospectForCompany($orgF, $cO);
UbrT::ok($res['applied'] === 1 && $prospect()['status'] === 'mailing' && $ooRepo->exportFor($orgF, $cO)['list_kind'] === 'cold_mail', 'OO-11. szansa na liście Cold Mail → status Cold Mail w Pipeline');
UbrT::ok((int) $db->value("SELECT COUNT(*) FROM {$db->table(Tables::PROSPECT_EVENTS)} WHERE prospect_id = %d AND type = 'onorbit_stage'", $pO) === 1, 'OO-11. zdarzenie etapu w historii prospektu');
ubrt_rest($uF1, 'POST', '/prospects/' . $pO, ['status' => 'contacted']);
$res = $stage->sync($orgF);
UbrT::ok($res['applied'] === 0 && $prospect()['status'] === 'contacted', 'OO-12. ten sam etap przy kolejnej edycji szansy nie nadpisuje ręcznej zmiany w aplikacji');
$GLOBALS['ubrt_oo']['opps'] = [['id' => 9001, 'list_id' => 501, 'stage' => 'offer_sent', 'updated_at' => gmdate('c')], ['id' => 77777, 'list_id' => 501, 'stage' => 'lost', 'updated_at' => gmdate('c')]];
$res = $stage->sync($orgF);
UbrT::ok($res['applied'] === 1 && $prospect()['status'] === 'proposal_sent', 'OO-13. Offer Sent → Oferta wysłana; szansa spoza Ugly but Rich pominięta');

// Przejęcie firmy: szansa w OnOrbit zamiast zadania ClickUp (ustawienie organizacji).
$cO4 = $fMk('oo4', 'OnOrbit Cztery', '');
$r = ubrt_rest($uF1, 'POST', '/companies/' . $cO4 . '/claim', ['search_id' => $sF]);
UbrT::ok(($r['data']['automation']['clickup']['integration'] ?? '') === 'onorbit' && ($r['data']['automation']['clickup']['status'] ?? '') === 'disabled', 'OO-14. po przejęciu: OnOrbit zamiast ClickUp, domyślnie wyłączone');
ubrt_rest($uF, 'POST', '/onorbit/claim-sync', ['enabled' => true]);
$cO5 = $fMk('oo5', 'OnOrbit Piec', '');
$r = ubrt_rest($uF1, 'POST', '/companies/' . $cO5 . '/claim', ['search_id' => $sF]);
$ooWork();
UbrT::ok(($r['data']['automation']['clickup']['status'] ?? '') === 'queued' && ($ooRepo->exportFor($orgF, $cO5)['export_status'] ?? '') === 'success', 'OO-14. włączone: szansa w folderze przejmującego tworzona w tle');

// Token unieważniony w OnOrbit → wymagane ponowne połączenie.
$ooRepo->updateConnection((int) $conn['id'], ['token_ciphertext' => app(\App\Ubr\Infrastructure\Security\SecretBox::class)->encrypt($ooTokDead)]);
$t = ubrt_rest($uF1, 'POST', '/onorbit/test');
UbrT::ok(($t['data']['ok'] ?? true) === false && $ooRepo->connection($orgF, $uF1)['status'] === 'reconnect_required', 'OO-15. 401 z OnOrbit → stan „wymaga nowego tokenu”');
$d = ubrt_rest($uF1, 'POST', '/onorbit/disconnect');
UbrT::ok($d['status'] === 200 && $d['data']['state'] === 'not_connected' && ! $ooRepo->connection($orgF, $uF1) && $ooRepo->exportFor($orgF, $cO)['task_id'], 'OO-16. rozłączenie usuwa token; historia eksportów zostaje');

$settings = (array) (app(OrganizationRepository::class)->find($orgF)['settings'] ?? []);
unset($settings[OnOrbitStageSyncService::SETTINGS_KEY], $settings[OnOrbitExportService::SETTING_ON_CLAIM]);
app(OrganizationRepository::class)->update($orgF, ['settings' => $settings]);
delete_option(OnOrbitStageSyncService::STATE_OPTION . $orgF);
remove_filter('ubr/onorbit/base_url', $ooUrl);
remove_filter('pre_http_request', $ooMock, 2);
remove_filter('ubr/onorbit/throttle', '__return_false');
