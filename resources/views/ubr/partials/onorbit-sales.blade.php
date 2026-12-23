{{-- Karta firmy → Sprzedaż: szansa w Sales Pipeline OnOrbit (zastępuje sekcję ClickUp). Dane: GET /companies/{id}/onorbit → $store.ubr.drawer.clickup (cu). --}}
<section class="rounded-xl border border-line p-4 space-y-3" data-onorbit-sales>
	<div class="flex items-center gap-2">
		<h3 class="font-extrabold text-[14px] flex-1">OnOrbit</h3>
		<span x-show="cu && cu.connection" class="ubr-badge-confirmed">Połączono</span>
		<span x-show="cu && !cu.connection" class="ubr-badge-unavailable">Brak połączenia</span>
	</div>
	<template x-if="!cu"><div class="ubr-skeleton h-10"></div></template>
	<template x-if="cu">
		<div class="space-y-3 text-[13px]">
			<template x-if="!cu.connection && !cu.owner_missing_connection">
				<p class="text-ink-muted">Połącz swoje konto w <a class="underline" :href="UBR.urls.settings + '#onorbit'">Ustawienia → Integracje → OnOrbit</a>.</p>
			</template>
			<template x-if="cu.owner_missing_connection">
				<p class="text-ink-muted">Szansa trafia do folderu opiekuna firmy, a opiekun nie połączył jeszcze konta OnOrbit.</p>
			</template>

			<template x-if="cu.connection">
				<div class="space-y-2">
					<div class="text-[12px] text-ink-muted">Folder handlowca: <strong class="text-ink" x-text="cu.connection.folder || '—'"></strong><span x-show="!cu.connection.mine && cu.connection.user" x-text="' (' + cu.connection.user?.name + ')'"></span></div>
					<template x-if="cu.current">
						<div class="rounded-lg bg-canvas px-3 py-2 space-y-1">
							<div class="flex flex-wrap items-center gap-2">
								<span :class="$store.ubr.exportBadge(cu.current.status)" x-text="cu.current.status === 'success' ? 'W OnOrbit' : cu.current.status_label"></span>
								<span x-show="cu.current.stage_label" class="ubr-badge-unavailable" x-text="'Etap: ' + cu.current.stage_label + (cu.current.list_kind === 'cold_mail' ? ' · Cold Mail' : '')"></span>
								<a x-show="cu.current.task_url" :href="$store.ubr.safeHref(cu.current.task_url)" target="_blank" rel="noopener" class="inline-flex items-center gap-1 font-semibold underline">Otwórz w OnOrbit @include('ubr.partials.icon', ['name' => 'external', 'class' => 'size-3'])</a>
							</div>
							<div class="text-[12px] text-ink-muted">Ostatni eksport: <span x-text="$store.ubr.date(cu.current.exported_at)"></span> · Ostatnia synchronizacja: <span x-text="$store.ubr.date(cu.current.last_synced_at)"></span></div>
							<div class="text-[12px] text-danger" x-show="cu.current.error" x-text="cu.current.error"></div>
						</div>
					</template>

					<div class="flex flex-wrap gap-1.5" x-show="cu.can_export && !p.archived_at">
						<template x-if="!cu.current || ['failed', 'cancelled'].includes(cu.current.status)">
							<button type="button" class="ubr-btn-primary ubr-btn-sm" @click="$store.ubr.exportClickup($store.ubr.drawer.company.id, 'create')">Eksportuj do OnOrbit</button>
						</template>
						<template x-if="cu.current && cu.current.status === 'success'">
							<button type="button" class="ubr-btn-ghost ubr-btn-sm" @click="$store.ubr.exportClickup($store.ubr.drawer.company.id, 'update')" title="Aktualizuje tylko sekcję Ugly but Rich w opisie i puste pola — bez etapu, listy i komentarzy">Aktualizuj szansę</button>
						</template>
						<template x-if="cu.current && ['queued', 'running'].includes(cu.current.status)">
							<span class="text-[12px] text-ink-muted">Eksport w toku…</span>
						</template>
					</div>
				</div>
			</template>

			<details x-show="cu.history.length">
				<summary class="cursor-pointer text-[12px] font-semibold text-ink-muted">Historia eksportu (<span x-text="cu.history.length"></span>)</summary>
				<ul class="mt-2 space-y-1.5">
					<template x-for="j in cu.history" :key="j.id">
						<li class="text-[12px]">
							<span :class="$store.ubr.exportBadge(j.status)" x-text="j.status_label"></span>
							<span x-text="j.operation_label + ' · ' + $store.ubr.date(j.at) + (j.user ? ' · ' + j.user.name : '') + (j.trigger === 'claim' ? ' · po przejęciu' : '')"></span>
							<div class="text-ink-muted" x-show="j.error" x-text="j.error"></div>
						</li>
					</template>
				</ul>
			</details>
		</div>
	</template>
</section>
