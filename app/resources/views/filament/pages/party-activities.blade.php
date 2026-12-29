<x-filament-panels::page>
    @php
        $list = $this->activities();
        $sel = 'block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5';
        $showChanges = $this::showsChanges();
    @endphp

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-7">
        <label class="text-sm lg:col-span-2"><span class="text-gray-500">{{ __('Party') }}</span>
            <select wire:model.live="party" class="{{ $sel }}">
                <option value="">{{ __('Choose a party…') }}</option>
                @foreach ($this->parties() as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </select></label>
        <label class="text-sm"><span class="text-gray-500">{{ __('What') }}</span>
            <select wire:model.live="kind" class="{{ $sel }}"><option value="">{{ __('Everything') }}</option>
                @foreach (\App\Domain\Masters\PartyActivities::kinds() as $k => $l)<option value="{{ $k }}">{{ __($l) }}</option>@endforeach
            </select></label>
        <label class="text-sm"><span class="text-gray-500">{{ __('Period') }}</span>
            <select wire:model.live="period" class="{{ $sel }}"><option value="">{{ __('All dates') }}</option>
                @foreach (\App\Support\Periods::OPTIONS as $k => $l)<option value="{{ $k }}">{{ __($l) }}</option>@endforeach
            </select></label>
        <label class="text-sm"><span class="text-gray-500">{{ __('From') }}</span><input type="date" wire:model.live="from" class="{{ $sel }}"></label>
        <label class="text-sm"><span class="text-gray-500">{{ __('To') }}</span><input type="date" wire:model.live="to" class="{{ $sel }}"></label>
        <label class="text-sm"><span class="text-gray-500">{{ __('Search') }}</span>
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ __('Number, description…') }}" class="{{ $sel }}"></label>
    </div>

    @if ($list === null)
        <x-filament::section><p class="text-sm text-gray-500">{{ __('Choose a party to see everything done with it: deals, vehicles, bills, payments, changes and old records.') }}</p></x-filament::section>
    @else
        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-gray-200 text-xs text-gray-500 dark:border-white/10">
                        <th class="p-2 text-start">{{ __('When') }}</th><th class="p-2 text-start">{{ __('What') }}</th><th class="p-2 text-start">{{ __('Activity') }}</th>
                        <th class="p-2 text-start">{{ __('Number') }}</th><th class="p-2 text-end">{{ __('Amount') }}</th><th class="p-2 text-start">{{ __('Details') }}</th><th class="p-2 text-start">{{ __('Who') }}</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($list as $r)
                            @php
                                $url = $this->linkOf($r);
                            @endphp
                            <tr class="border-b border-gray-100 align-top dark:border-white/5" wire:key="act-{{ $r['kind'] }}-{{ $r['id'] }}">
                                <td class="whitespace-nowrap p-2" dir="ltr">{{ $r['at']->format('d M Y H:i') }}</td>
                                <td class="p-2">{{ __($r['label']) }}</td>
                                <td class="p-2"><x-filament::badge size="sm" color="gray">{{ __($r['action']) }}</x-filament::badge></td>
                                <td class="whitespace-nowrap p-2 font-mono text-xs">
                                    @if ($url)
                                        <a href="{{ $url }}" class="text-primary-600 hover:underline">{{ $r['ref'] ?? __('Open') }}</a>
                                    @else
                                        {{ $r['ref'] ?? '—' }}
                                    @endif
                                </td>
                                <td class="whitespace-nowrap p-2 text-end" dir="ltr">{{ $r['amount'] ?? '' }}</td>
                                <td class="p-2">{{ $r['info'] ?? '' }}
                                    @if ($showChanges && $r['changes'] !== [])
                                        <details class="text-xs text-gray-500"><summary class="cursor-pointer text-primary-600">{{ __('What was recorded') }}</summary>
                                            <ul class="mt-1 space-y-0.5">
                                                @foreach ($r['changes'] as [$field, $old, $new])
                                                    <li class="break-all"><b>{{ $field }}:</b> @if ($old !== null)<s>{{ $old }}</s> → @endif{{ $new ?? '—' }}</li>
                                                @endforeach
                                            </ul>
                                        </details>
                                    @endif
                                </td>
                                <td class="p-2">{{ $r['who'] ?? __('system') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="p-4 text-center text-gray-500">{{ __('Nothing found.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3"><x-filament::pagination :paginator="$list" /></div>
        </x-filament::section>
    @endif
    <x-filament-actions::modals />
</x-filament-panels::page>
