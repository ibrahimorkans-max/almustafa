<x-filament-panels::page>
    @php($g = $this->current())
    @php($t = $this->totals())
    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <x-filament::section class="lg:col-span-1">
            <label for="godown-pick" class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Godown') }}</label>
            <select id="godown-pick" wire:model.live="godown"
                class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                @foreach ($this->godownOptions() as $id => $label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select>
            @if ($g)
                <dl class="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                    <dt class="text-gray-500">{{ __('Type') }}</dt><dd>{{ __($this->typeName($g)) }}</dd>
                    <dt class="text-gray-500">{{ __('Responsible person') }}</dt><dd>{{ $g->responsible_person ?? '—' }}</dd>
                    <dt class="text-gray-500">{{ __('Contact') }}</dt><dd>{{ $g->contact_number ?? '—' }}</dd>
                    <dt class="text-gray-500">{{ __('Location') }}</dt><dd>{{ $g->address ?? '—' }}</dd>
                </dl>
            @endif
        </x-filament::section>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 lg:col-span-2">
            <x-filament::section>
                <div class="text-sm text-gray-500">{{ __('Products held') }}</div>
                <div class="mt-1 text-2xl font-semibold">{{ number_format($t['products']) }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500">{{ __('Total in stock') }}</div>
                <div class="mt-1 text-2xl font-semibold">{{ number_format((float) $t['kg']) }} kg</div>
                <div class="text-xs text-gray-500">{{ \App\Filament\Support\Units::kgToMaund($t['kg']) }} {{ __('maund') }}</div>
            </x-filament::section>
            <x-filament::section>
                <div class="text-sm text-gray-500">{{ __('Capacity used') }}</div>
                <div class="mt-1 text-2xl font-semibold">{{ $t['used_pct'] !== null ? $t['used_pct'].' %' : '—' }}</div>
                <div class="text-xs text-gray-500">{{ $t['capacity'] !== null ? number_format((float) $t['capacity']).' kg' : __('No capacity set') }}</div>
            </x-filament::section>
        </div>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
