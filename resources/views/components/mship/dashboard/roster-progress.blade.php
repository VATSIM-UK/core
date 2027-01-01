@props(['minutes', 'quarterEnd', 'sessions'])

@php
	// The automated roster check requires strictly more than three hours.
	$target = 3 * 60 + 1;
	$progress = min($minutes, $target);
	$remaining = $target - $progress;
	$formatDuration = static fn(int $value) => sprintf('%dh %02dm', intdiv($value, 60), $value % 60);
	$duration = $formatDuration($minutes);
@endphp

<x-mship.dashboard.card title="UK controlling time" icon="fa fa-clock">
	<x-slot name="actions">
		Q{{ $quarterEnd->quarter }} {{ $quarterEnd->year }}
	</x-slot>

	<div class="px-5 py-4 space-y-3">
		<div class="flex flex-wrap items-center justify-between gap-2">
			<span class="text-xl font-semibold tabular-nums">{{ $duration }}</span>
			@if ($remaining === 0)
				<span class="font-semibold text-green-700">Target met</span>
			@elseif ($remaining < 60)
				<span class="font-medium">{{ $remaining }} {{ str('minute')->plural($remaining) }} remaining</span>
			@else
				<span class="font-medium">{{ $formatDuration($remaining) }} remaining</span>
			@endif
		</div>
		<div role="progressbar" aria-label="UK controlling time this quarter" aria-valuemin="0"
			aria-valuemax="{{ $target }}" aria-valuenow="{{ $progress }}" aria-valuetext="{{ $duration }}"
			class="h-2.5 overflow-hidden rounded-full bg-gray-200">
			<div @class([
				'h-full rounded-full',
				'bg-green-600' => $remaining === 0,
				'bg-brand' => $remaining > 0,
			]) style="width: {{ ($progress / $target) * 100 }}%"></div>
		</div>
		<p class="mb-0 text-sm text-gray-600">
			<a href="{{ route('site.policy.division') }}#23-permission-to-control"
				class="text-brand underline hover:text-sky-700">Division Policy 2.3.a(i)</a>
			sets a minimum of 3 hours on UK positions per calendar quarter to maintain roster membership.
			You need to control more than 3 hours by {{ $quarterEnd->toFormattedDateString() }}.
		</p>
	</div>

	<details class="group border-t border-gray-200">
		<summary
			class="cursor-pointer list-none px-5 py-3 font-semibold text-uknavy hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden">
			<span class="flex w-full items-center gap-3">
				<span>Qualifying sessions ({{ $sessions->count() }})</span>
				@svg('heroicon-m-chevron-down', 'ml-auto size-5 shrink-0 motion-safe:transition-transform group-open:rotate-180', ['aria-hidden' => 'true'])
			</span>
		</summary>
		@if ($sessions->isEmpty())
			<p class="px-5 pb-4 mb-0 text-sm text-gray-600">No qualifying sessions this quarter.</p>
		@else
			<div class="max-h-80 divide-y divide-gray-100 overflow-y-auto">
				@foreach ($sessions->groupBy('callsign') as $callsign => $positionSessions)
					<details class="group/position">
						<summary
							class="cursor-pointer list-none px-5 py-3 hover:bg-gray-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-brand [&::-webkit-details-marker]:hidden">
							<span class="flex w-full items-center gap-3">
								<span class="flex flex-col sm:flex-row sm:items-center sm:gap-4">
									<span class="font-semibold sm:w-40">{{ $callsign }}</span>
									<span class="text-sm text-gray-600">{{ $positionSessions->count() }}
										{{ str('session')->plural($positionSessions->count()) }}</span>
								</span>
								<span
									class="ml-auto shrink-0 font-medium tabular-nums">{{ $formatDuration($positionSessions->sum('minutes_online')) }}</span>
								@svg('heroicon-m-chevron-down', 'size-5 shrink-0 text-uknavy motion-safe:transition-transform group-open/position:rotate-180', ['aria-hidden' => 'true'])
							</span>
						</summary>
						<ul class="m-0 list-none bg-gray-50 py-1 pl-5 pr-13 text-sm text-gray-600">
							@foreach ($positionSessions as $session)
								@php
									$start = $session->connected_at?->utc();
									$end = $session->disconnected_at->utc();
								@endphp
								<li class="flex items-center justify-between gap-3 py-2">
									<span class="tabular-nums">
										@if ($start?->isSameDay($end))
											{{ $start->toPanelDate() }}
											<span class="whitespace-nowrap">{{ $start->toPanelTime() }}Z – {{ $end->toPanelTime() }}Z</span>
										@else
											<span class="inline-block">{{ $start ? $start->toPanelDateTime() . 'Z' : 'Start not recorded' }} –</span>
											<span class="inline-block">{{ $end->toPanelDateTime() }}Z</span>
										@endif
									</span>
									<span class="shrink-0 tabular-nums">{{ $formatDuration($session->minutes_online) }}</span>
								</li>
							@endforeach
						</ul>
					</details>
				@endforeach
			</div>
		@endif
	</details>
</x-mship.dashboard.card>
