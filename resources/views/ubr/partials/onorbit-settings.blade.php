{{-- Settings → Integrations → OnOrbit. Jeden token API dla organizacji (wkleja owner / admin) + przypisania handlowców do folderów; token szyfrowany po stronie serwera, nigdy nie wraca do przeglądarki. --}}
<section id="onorbit" class="ubr-card p-5 space-y-4 scroll-mt-24" x-data="ubrOnOrbit" x-show="canConnect">
	<div class="flex flex-wrap items-start gap-3">
		<div class="flex-1 min-w-[220px]">
			<h2 class="font-extrabold text-[16px]">OnOrbit</h2>
			<p class="text-[12px] text-ink-muted">Eksport firm jako szans do folderu opiekuna firmy w OnOrbit (lista „Leads”, etap Cold; firmy w Cold Mail — lista „Cold mail”). Jeden token dla całej organizacji — łączy właściciel lub administrator, handlowcy niczego nie konfigurują.</p>
		</div>
		<template x-if="status">
			<span :class="{ connected: 'ubr-badge-confirmed', reconnect_required: 'ubr-badge-danger', not_connected: 'ubr-badge-unavailable', not_configured: 'ubr-badge-unavailable' }[status.state] || 'ubr-badge-unavailable'"
				x-text="{ connected: 'Połączono', reconnect_required: 'Wymaga nowego tokenu', not_connected: 'Nie połączono', not_configured: 'Nie skonfigurowano' }[status.state] || status.state"></span>
		</template>
	</div>

	<template x-if="loading"><div class="ubr-skeleton h-16"></div></template>

	<template x-if="status && !status.configuration.configured">
		<div class="rounded-xl bg-canvas p-4 text-[13px] space-y-2">
			<p class="font-bold">Integracja nie jest jeszcze skonfigurowana na serwerze.</p>
			<p>Dodaj do <code>wp-config.php</code> adres OnOrbit: <code>define('UBR_ONORBIT_URL', 'https://…');</code> (w produkcji wymagany HTTPS).</p>
		</div>
	</template>

	<template x-if="status && status.configuration.configured">
		<div class="space-y-4">
			{{-- Połączenie organizacji --}}
			<div class="rounded-xl border border-line p-4 space-y-3">
				<template x-if="!status.connected">
					<div class="space-y-2 text-[13px]">
						<p x-show="status.state === 'reconnect_required'" class="text-danger" x-text="'Token OnOrbit przestał działać (' + (status.last_error || 'brak dostępu') + ').' + (status.can_manage ? ' Wklej nowy token.' : '')"></p>
						<p x-show="!status.can_manage" class="text-ink-muted">OnOrbit łączy właściciel lub administrator organizacji.</p>
						<template x-if="status.can_manage">
							<div class="space-y-2">
								<ol class="list-decimal pl-5 space-y-1 text-ink-soft text-[12px]">
									<li>W OnOrbit (konto administratora, które widzi wszystkie foldery): <strong>Ustawienia → Integracje i API → Nowy token</strong>.</li>
									<li>Zakresy: <strong x-text="status.required_scopes.join(', ')"></strong>.</li>
									<li>Wklej token poniżej — sprawdzimy zakresy i pobierzemy foldery z listą „Leads”. Potem wybierzesz folder dla każdego handlowca.</li>
								</ol>
								<form class="flex flex-wrap gap-2" @submit.prevent="connect()">
									<input type="password" class="ubr-input flex-1 min-w-[220px]" x-model="token" placeholder="oo_…" autocomplete="off" spellcheck="false" aria-label="Token API OnOrbit" required>
									<button class="ubr-btn-primary" :disabled="busy || !token.trim()">Połącz OnOrbit</button>
								</form>
							</div>
						</template>
					</div>
				</template>
				<template x-if="status.connected">
					<div class="space-y-2">
						<div class="text-[13px]">Konto OnOrbit: <strong x-text="status.account?.name || '—'"></strong> · połączył(a) <span x-text="status.connected_by?.name || '—'"></span> · <span x-text="$store.ubr.date(status.connected_at)"></span> · ostatni test <span x-text="$store.ubr.date(status.last_checked_at)"></span></div>
						<div class="text-[12px] text-ink-muted">Foldery z listą „Leads”: <strong class="text-ink" x-text="status.folders"></strong></div>
						<div class="text-[12px]" :class="status.token_expiring ? 'text-gold-deep font-semibold' : 'text-ink-muted'">
							Token<template x-if="status.token_prefix"><code class="ml-1" x-text="status.token_prefix + '…'"></code></template> ·
							<span x-text="status.token_expires_at ? 'wygasa ' + $store.ubr.date(status.token_expires_at) : 'bez daty wygaśnięcia'"></span>
						</div>
						<div class="flex flex-wrap gap-2" x-show="status.can_manage">
							<button type="button" class="ubr-btn-ghost ubr-btn-sm" @click="test()" :disabled="busy">Testuj / odśwież foldery</button>
							<button type="button" class="ubr-btn-ghost ubr-btn-sm" x-show="!confirmDisconnect" @click="confirmDisconnect = true">Rozłącz</button>
							<span class="inline-flex gap-1.5 items-center" x-show="confirmDisconnect">
								<span class="text-[12px] text-gold-deep">Eksport zatrzyma się dla całej organizacji, zaplanowane operacje zostaną anulowane.</span>
								<button type="button" class="ubr-btn-danger ubr-btn-sm" @click="disconnect()" :disabled="busy">Rozłącz</button>
								<button type="button" class="ubr-btn-ghost ubr-btn-sm" @click="confirmDisconnect = false">Nie</button>
							</span>
						</div>
						<template x-if="testResult"><p class="text-[12px] font-semibold" :class="testResult.ok ? 'text-money' : 'text-danger'" x-text="testResult.message"></p></template>
						<p class="text-[11px] text-ink-muted" x-show="status.can_manage">Nowy folder (z listą „Leads”) pojawi się do wyboru po „Testuj / odśwież foldery”. Rozłączenie usuwa token z Ugly but Rich; sam token unieważnisz w OnOrbit.</p>
					</div>
				</template>
			</div>

			{{-- Foldery handlowców (wybór owner / admin) --}}
			<template x-if="status.members.length">
				<div class="rounded-xl border border-line p-4 space-y-3" data-onorbit-members>
					<h3 class="font-extrabold text-[14px]" x-text="status.can_manage ? 'Handlowcy i ich foldery' : 'Twój folder w OnOrbit'"></h3>
					<p class="text-[12px] text-ink-muted" x-show="status.can_manage">Szansa trafia do folderu opiekuna firmy, na listę „Leads” (firma w Cold Mail — „Cold mail”, jeśli folder ją ma). Do wyboru są foldery z listą „Leads”; kilka osób może mieć ten sam folder. Pole „Właściciel” w OnOrbit uzupełniamy, gdy handlowiec ma tam ten sam adres e-mail.</p>
					<div class="space-y-2 text-[13px]">
						<template x-for="m in status.members" :key="m.user_id">
							<div class="grid gap-2 sm:grid-cols-[1fr_1fr_1fr] items-center">
								<span class="font-semibold" x-text="m.name"></span>
								<template x-if="status.can_manage">
									<select class="ubr-input" x-model="assign[m.user_id]" :aria-label="'Folder w OnOrbit dla: ' + m.name">
										<option value="">— bez folderu (bez eksportu) —</option>
										<template x-for="f in status.folder_options" :key="f.id"><option :value="String(f.id)" x-text="f.label + (f.cold_mail ? '' : ' (bez listy Cold mail)')" :selected="String(f.id) === assign[m.user_id]"></option></template>
									</select>
								</template>
								<span class="text-[12px]" :class="m.folder ? 'text-ink' : 'text-ink-muted'" x-text="(m.folder ? 'Zapisany folder: ' + m.folder : 'Brak zapisanego folderu') + ' · Właściciel w OnOrbit: ' + (m.onorbit_user_name || 'nie znaleziono po e-mailu')"></span>
							</div>
						</template>
					</div>
					<button type="button" class="ubr-btn-primary ubr-btn-sm" x-show="status.can_manage" @click="saveMembers()" :disabled="busy">Zapisz foldery</button>
				</div>
			</template>

			{{-- Szansa po „Przejmij firmę” (ustawienie organizacji, domyślnie wyłączone) --}}
			<template x-if="status.claim_sync">
				<div class="rounded-xl border border-line p-4 space-y-2" data-onorbit-claim-sync>
					<div class="flex flex-wrap items-center gap-2">
						<h3 class="font-extrabold text-[14px] flex-1">Szanse po przejęciu firmy</h3>
						<span :class="status.claim_sync.enabled ? 'ubr-badge-confirmed' : 'ubr-badge-unavailable'" x-text="status.claim_sync.enabled ? 'Włączone' : 'Wyłączone'"></span>
					</div>
					<p class="text-[12px] text-ink-muted">Po kliknięciu „Przejmij firmę” aplikacja tworzy w tle jedną szansę w folderze osoby przejmującej (wybranym powyżej) (lista Leads, etap Cold), a po znalezieniu decydenta uzupełnia opis i puste pola. Etapu ani listy w OnOrbit aplikacja nie zmienia.</p>
					<label class="flex items-start gap-2 text-[13px]" x-show="status.claim_sync.can_manage"><input type="checkbox" class="mt-0.5" :checked="status.claim_sync.enabled" @change="saveClaimSync({ enabled: $event.target.checked })" :disabled="busy"> <span>Twórz szansę w OnOrbit po przejęciu firmy (cała organizacja)</span></label>
					<p class="text-[12px] text-ink-muted" x-show="!status.claim_sync.can_manage">Ustawienie zmienia właściciel lub administrator organizacji.</p>
				</div>
			</template>

			{{-- Etap / lista szansy w OnOrbit → status w Pipeline (+ opcjonalnie szkic sekwencji); kierunek tylko OnOrbit → aplikacja --}}
			<template x-if="stageSync">
				<div class="rounded-xl border border-line p-4 space-y-3" data-onorbit-stage-sync>
					<div class="flex flex-wrap items-center gap-2">
						<h3 class="font-extrabold text-[14px] flex-1">Etapy z OnOrbit → Pipeline</h3>
						<span :class="stageSync.enabled ? 'ubr-badge-confirmed' : 'ubr-badge-unavailable'" x-text="stageSync.enabled ? 'Włączone' : 'Wyłączone'"></span>
					</div>
					<p class="text-[12px] text-ink-muted">Gdy szansa w OnOrbit zmieni etap albo trafi na listę Cold Mail, aplikacja w ciągu ok. 5 minut ustawi wybrany status w Pipeline i — jeśli wskażesz kampanię — przygotuje <strong>szkic</strong> sekwencji dla opiekuna (nic się nie wysyła bez zatwierdzenia). Działa dla szans utworzonych przez Ugly but Rich; odczyt tokenem organizacji.</p>
					<template x-if="stageSync.can_manage">
						<div class="space-y-3 text-[13px]">
							<div class="space-y-2">
								<template x-for="r in stageRules" :key="r.trigger">
									<div class="grid gap-2 sm:grid-cols-[1fr_1fr_1fr] items-center">
										<span class="font-semibold" x-text="r.label"></span>
										<select class="ubr-input" x-model="r.pipeline_status" :aria-label="'Status Pipeline dla: ' + r.label">
											<option value="">— bez zmiany statusu —</option>
											<template x-for="p in stageSync.pipeline_statuses" :key="p.key"><option :value="p.key" x-text="p.label" :selected="p.key === r.pipeline_status"></option></template>
										</select>
										<select class="ubr-input" x-model="r.campaign_id" :aria-label="'Szkic sekwencji dla: ' + r.label">
											<option value="">— bez szkicu sekwencji —</option>
											<template x-for="c in stageSync.campaigns" :key="c.id"><option :value="String(c.id)" x-text="'Szkic: ' + c.name" :selected="String(c.id) === r.campaign_id"></option></template>
										</select>
									</div>
								</template>
							</div>
							<div class="flex flex-wrap gap-2">
								<button type="button" class="ubr-btn-primary ubr-btn-sm" @click="saveStageSync()" :disabled="busy">Zapisz reguły</button>
								<button type="button" class="ubr-btn-ghost ubr-btn-sm" x-show="!stageSync.enabled" @click="saveStageSync({ enabled: true })" :disabled="busy || !stageSync.connections">Włącz synchronizację</button>
								<button type="button" class="ubr-btn-ghost ubr-btn-sm" x-show="stageSync.enabled" @click="saveStageSync({ enabled: false })" :disabled="busy">Wyłącz</button>
								<button type="button" class="ubr-btn-ghost ubr-btn-sm" x-show="stageSync.enabled" @click="runStageSync()" :disabled="busy">Sprawdź teraz</button>
							</div>
						</div>
					</template>
					<p class="text-[12px] text-ink-muted" x-show="!stageSync.can_manage">Ustawienie zmienia właściciel lub administrator organizacji.</p>
					<p class="text-[12px] text-ink-muted" x-show="stageSync.last_run_at" x-text="'Ostatnie sprawdzenie: ' + $store.ubr.date(stageSync.last_run_at) + ' · zmienione statusy: ' + stageSync.applied + ' · szkice sekwencji: ' + stageSync.drafts"></p>
					<p class="text-[12px] text-danger" x-show="stageSync.last_error" x-text="stageSync.last_error"></p>
				</div>
			</template>

			{{-- Ostatnie operacje --}}
			<template x-if="recent.length">
				<details class="rounded-xl border border-line p-4">
					<summary class="cursor-pointer font-extrabold text-[14px]">Ostatnie eksporty (<span x-text="recent.length"></span>)</summary>
					<ul class="mt-2 space-y-1.5 text-[12px]">
						<template x-for="j in recent" :key="j.id">
							<li>
								<span :class="$store.ubr.exportBadge(j.status)" x-text="j.status_label"></span>
								<span x-text="j.company.name + ' · ' + j.operation_label + ' · ' + $store.ubr.date(j.at) + (j.user ? ' · ' + j.user.name : '')"></span>
								<div class="text-ink-muted" x-show="j.error" x-text="j.error"></div>
							</li>
						</template>
					</ul>
				</details>
			</template>
		</div>
	</template>
</section>
