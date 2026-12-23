<?php
/**
 * Integracja OnOrbit: token organizacji, foldery handlowców wybierane w ustawieniach, eksport przez kolejkę, etapy → Pipeline.
 * OnOrbit WYŁĄCZNIE na mockach HTTP.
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
$ooTokNoLeads = 'oo_' . str_repeat('E', 48);
$GLOBALS['ubrt_oo'] = ['calls' => [], 'posts' => [], 'patches' => [], 'tasks' => [], 'fail_post' => 0, 'opps' => [], 'next_id' => 9001];

add_filter('ubr/onorbit/throttle', '__return_false');
$ooEmailF1 = get_userdata($uF1)->user_email;
$ooMock = function ($pre, $args, $url) use ($ooBase, $ooTokOk, $ooTokScope, $ooTokDead, $ooTokNoLeads, $ooEmailF1) {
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
		$scopes = $token === $ooTokScope ? ['tasks:read', 'lists:read', 'sales:read'] : ['tasks:read', 'tasks:write', 'lists:read', 'spaces:read', 'users:read', 'sales:read'];

		return $json(200, ['data' => ['id' => 5, 'workspace_id' => 3, 'prefix' => substr($token, 0, 8), 'scopes' => $scopes, 'state' => 'active', 'expires_at' => gmdate('c', time() + 3 * DAY_IN_SECONDS), 'owner' => ['id' => 1, 'name' => 'Admin OnOrbit', 'service_account' => false]]]);
	}

	// Katalog: przestrzenie, foldery (dwie strony), listy — listy rozpoznawane po nazwie.
	if ($method === 'GET' && $path === '/spaces') {
		return $json(200, ['data' => [['id' => 40, 'name' => 'Sales']], 'meta' => ['next_cursor' => null]]);
	}

	if ($method === 'GET' && $path === '/folders') {
		if ($token === $ooTokNoLeads) {
			return $json(200, ['data' => [['id' => 70, 'space_id' => 40, 'name' => 'Folder bez Leads', 'archived_at' => null], ['id' => 80, 'space_id' => 40, 'name' => 'Pusty', 'archived_at' => null]], 'meta' => ['next_cursor' => null]]);
		}

		return empty($q['cursor'])
			? $json(200, ['data' => [['id' => 50, 'space_id' => 40, 'name' => 'Folder F1', 'archived_at' => null], ['id' => 60, 'space_id' => 40, 'name' => 'Inny handlowiec', 'archived_at' => null]], 'meta' => ['next_cursor' => 'f2']])
			: $json(200, ['data' => [['id' => 70, 'space_id' => 40, 'name' => 'Folder bez Leads', 'archived_at' => null]], 'meta' => ['next_cursor' => null]]);
	}

	if ($method === 'GET' && $path === '/lists') {
		return $json(200, ['data' => [
			['id' => 501, 'space_id' => 40, 'folder_id' => 50, 'name' => 'Leads', 'archived_at' => null],
			['id' => 502, 'space_id' => 40, 'folder_id' => 50, 'name' => 'Cold mail', 'archived_at' => null],
			['id' => 601, 'space_id' => 40, 'folder_id' => 60, 'name' => ' LEADS ', 'archived_at' => null],
			['id' => 702, 'space_id' => 40, 'folder_id' => 70, 'name' => 'Cold Mail', 'archived_at' => null],
			['id' => 999, 'space_id' => 40, 'folder_id' => null, 'name' => 'Leads', 'archived_at' => null],
		], 'meta' => ['next_cursor' => null]]);
	}

	// Osoby workspace (dwie strony — kursor).
	if ($method === 'GET' && $path === '/users') {
		return empty($q['cursor'])
			? $json(200, ['data' => [['id' => 11, 'user_id' => 1, 'user' => ['id' => 1, 'name' => 'Admin OnOrbit', 'email' => 'admin@onorbit.test']], ['id' => 12, 'user_id' => 71, 'user' => ['id' => 71, 'name' => 'Handlowiec F1', 'email' => strtoupper($ooEmailF1)]]], 'meta' => ['next_cursor' => 'p2']])
			: $json(200, ['data' => [['id' => 13, 'user_id' => 99, 'user' => ['id' => 99, 'name' => 'Inny handlowiec', 'email' => 'inny@onorbit.test']], ['id' => 14, 'user_id' => 5, 'user' => ['id' => 5, 'name' => 'Bez folderu', 'email' => 'bez@onorbit.test']]], 'meta' => ['next_cursor' => null]]);
	}

	if ($method === 'GET' && preg_match('#^/lists/(50[12]|601)$#', $path, $m)) {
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

// Połączenie organizacji — tylko owner / admin.
UbrT::eq(403, ubrt_rest($uF1, 'POST', '/onorbit/connect', ['token' => $ooTokOk])['status'], 'OO-3. pracownik nie łączy OnOrbit (token organizacji wkleja owner / admin)');
UbrT::eq(422, ubrt_rest($uF, 'POST', '/onorbit/connect', ['token' => 'abc'])['status'], 'OO-3. token o złym formacie odrzucony bez zapytania do OnOrbit');
$r = ubrt_rest($uF, 'POST', '/onorbit/connect', ['token' => $ooTokScope]);
UbrT::ok($r['status'] === 422 && str_contains((string) ($r['data']['message'] ?? ''), 'tasks:write') && str_contains((string) ($r['data']['message'] ?? ''), 'users:read') && ! $ooRepo->orgConnection($orgF), 'OO-3. token bez wymaganych zakresów: komunikat z brakującymi zakresami, nic nie zapisano');
$r = ubrt_rest($uF, 'POST', '/onorbit/connect', ['token' => $ooTokNoLeads]);
$msg = (string) ($r['data']['message'] ?? '');
UbrT::ok($r['status'] === 422 && str_contains($msg, 'żaden nie ma listy o nazwie „Leads”: Sales › Folder bez Leads, Sales › Pusty') && ! $ooRepo->orgConnection($orgF), 'OO-3. żaden folder nie ma listy „Leads”: komunikat wymienia widoczne foldery, nic nie zapisano');
$r = ubrt_rest($uF, 'POST', '/onorbit/connect', ['token' => $ooTokOk]);
$conn = $ooRepo->orgConnection($orgF);
$ooMembers = array_column($r['data']['members'] ?? [], null, 'user_id');
UbrT::ok($r['status'] === 200 && $r['data']['connected'] === true && $r['data']['folders'] === 2 && $r['data']['token_expiring'] === true && ($r['data']['account']['name'] ?? '') === 'Admin OnOrbit', 'OO-4. połączenie organizacji: foldery z listą „Leads” (po nazwie, wszystkie strony), ostrzeżenie o wygasaniu tokenu');
UbrT::ok(array_column($r['data']['folder_options'], 'label', 'id') === [50 => 'Sales › Folder F1', 60 => 'Sales › Inny handlowiec'] && $r['data']['folder_options'][0]['cold_mail'] === true && $r['data']['folder_options'][1]['cold_mail'] === false, 'OO-4. do wyboru tylko foldery z listą „Leads” (lista poza folderem pominięta), informacja o liście Cold mail');
UbrT::ok(array_key_exists($uF1, $ooMembers) && $ooMembers[$uF1]['folder'] === null && ($ooMembers[$uF1]['onorbit_user_name'] ?? '') === 'Handlowiec F1' && $ooMembers[$uF2]['onorbit_user_name'] === null, 'OO-4. bez wyboru folderu brak eksportu; osoba w OnOrbit (pole Właściciel) dopasowana po e-mailu bez rozróżniania wielkości liter');
UbrT::ok(! str_contains(wp_json_encode($r['data']), $ooTokOk) && ! str_contains((string) $conn['token_ciphertext'], $ooTokOk) && app(OnOrbitConnectionService::class)->token($conn) === $ooTokOk, 'OO-4. token zaszyfrowany w bazie i nigdy nie wraca w odpowiedzi');
UbrT::ok(! str_contains(strtolower(wp_json_encode($conn['folder'])), strtolower($ooEmailF1)) && ! str_contains(wp_json_encode($r['data']), 'admin@onorbit.test'), 'OO-4. adresy e-mail z OnOrbit nie są zapisywane ani zwracane (tylko skrót)');
UbrT::ok(! str_contains(wp_json_encode($GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare("SELECT * FROM {$db->table(Tables::API_REQUESTS)} WHERE provider = 'onorbit' AND organization_id = %d", $orgF))), $ooTokOk), 'OO-4. dziennik zapytań bez tokenu');
UbrT::eq(403, ubrt_rest($uF1, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF1, 'folder_id' => 50]]])['status'], 'OO-4. pracownik nie wybiera folderów');
UbrT::eq(422, ubrt_rest($uF, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF1, 'folder_id' => 70]]])['status'], 'OO-4. folderu bez listy „Leads” nie da się wybrać');
$r = ubrt_rest($uF, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF1, 'folder_id' => 50]]]);
UbrT::eq('Sales › Folder F1', array_column($r['data']['members'] ?? [], 'folder', 'user_id')[$uF1] ?? '', 'OO-4. owner wybiera folder handlowca');
$st = ubrt_rest($uF1, 'GET', '/onorbit/status')['data'];
UbrT::ok($st['connected'] === true && $st['can_manage'] === false && count($st['members']) === 1 && $st['members'][0]['folder'] === 'Sales › Folder F1' && $st['folder_options'] === [] && $st['token_prefix'] === null, 'OO-4. pracownik widzi tylko swój folder (bez listy folderów i prefiksu tokenu)');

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
UbrT::ok(($post['body']['list_id'] ?? 0) === 501 && ($post['body']['status_id'] ?? 0) === 5011 && str_contains((string) ($post['body']['description'] ?? ''), 'Ugly but Rich'), 'OO-5. lista Leads folderu opiekuna (nie właściciela tokenu), status z etapem Cold, opis z sekcją Ugly but Rich');
$cv = (array) ($post['body']['custom_values'] ?? []);
UbrT::ok(($cv['f1'] ?? '') === 'Ubrtest F OnOrbit Jeden' && ($cv['f2'] ?? '') === 'c9' && ($cv['f3'] ?? null) === [71] && ! isset($cv['f4']), 'OO-5. pola: Firma, Źródło (opcja „Ugly but Rich”), Właściciel = handlowiec-opiekun; bez wartości szansy (nie zgadujemy)');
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

// Opiekun bez folderu → szansa nie trafia do cudzego folderu; wybrany folder (owner / admin) → jego folder.
$cO3 = $fMk('oo3', 'OnOrbit Trzy', 'https://oo-3.ubrtest.pl/');
ubrt_rest($uF2, 'POST', '/prospects', ['company_id' => $cO3]);
$pO3 = (int) app(PipelineRepository::class)->prospectForCompany($orgF, $cO3)['id'];
ubrt_rest($uF, 'POST', '/prospects/' . $pO3, ['owner_user_id' => $uF2]);
$r = ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO3]]);
UbrT::ok(($r['data']['skipped'][0]['reason'] ?? '') === 'no_folder' && ! $ooRepo->exportFor($orgF, $cO3), 'OO-8. opiekun bez folderu w OnOrbit: brak eksportu do folderu innej osoby');
ubrt_rest($uF, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF2, 'folder_id' => 60]]]);
ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO3]]);
$ooWork();
$post = end($GLOBALS['ubrt_oo']['posts']) ?: ['body' => []];
UbrT::ok(($ooRepo->exportFor($orgF, $cO3)['export_status'] ?? '') === 'success' && ($post['body']['list_id'] ?? 0) === 601 && ! isset($post['body']['custom_values']['f3']) && (int) $ooRepo->exportFor($orgF, $cO3)['user_id'] === $uF2, 'OO-8. eksport (zlecony przez innego pracownika) trafia do folderu opiekuna; bez osoby w OnOrbit pole Właściciel puste');
ubrt_rest($uF, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF1, 'folder_id' => null]]]);
$cO6 = $fMk('oo6', 'OnOrbit Szesc', 'https://oo-6.ubrtest.pl/');
ubrt_rest($uF1, 'POST', '/prospects', ['company_id' => $cO6]);
$pO6 = (int) app(PipelineRepository::class)->prospectForCompany($orgF, $cO6)['id'];
ubrt_rest($uF, 'POST', '/prospects/' . $pO6, ['owner_user_id' => $uF1]);
UbrT::eq('no_folder', ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO6]])['data']['skipped'][0]['reason'] ?? '', 'OO-8. usunięcie folderu handlowca wyłącza jego eksport');
ubrt_rest($uF, 'POST', '/onorbit/members', ['members' => [['user_id' => $uF1, 'folder_id' => 50]]]);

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
$t = ubrt_rest($uF, 'POST', '/onorbit/test');
UbrT::ok(($t['data']['ok'] ?? true) === false && $ooRepo->orgConnection($orgF)['status'] === 'reconnect_required', 'OO-15. 401 z OnOrbit → stan „wymaga nowego tokenu”');
UbrT::eq('no_connection', ubrt_rest($uF1, 'POST', '/onorbit/exports', ['company_ids' => [$cO6]])['data']['skipped'][0]['reason'] ?? '', 'OO-15. bez działającego tokenu organizacji eksport nie jest zlecany');
UbrT::eq(403, ubrt_rest($uF1, 'POST', '/onorbit/disconnect')['status'], 'OO-16. pracownik nie rozłącza OnOrbit');
$d = ubrt_rest($uF, 'POST', '/onorbit/disconnect');
UbrT::ok($d['status'] === 200 && $d['data']['state'] === 'not_connected' && ! $ooRepo->orgConnection($orgF) && $ooRepo->exportFor($orgF, $cO)['task_id'], 'OO-16. rozłączenie usuwa token; historia eksportów zostaje');

$settings = (array) (app(OrganizationRepository::class)->find($orgF)['settings'] ?? []);
unset($settings[OnOrbitStageSyncService::SETTINGS_KEY], $settings[OnOrbitExportService::SETTING_ON_CLAIM], $settings[OnOrbitConnectionService::SETTING_MEMBERS]);
app(OrganizationRepository::class)->update($orgF, ['settings' => $settings]);
delete_option(OnOrbitStageSyncService::STATE_OPTION . $orgF);
remove_filter('ubr/onorbit/base_url', $ooUrl);
remove_filter('pre_http_request', $ooMock, 2);
remove_filter('ubr/onorbit/throttle', '__return_false');
