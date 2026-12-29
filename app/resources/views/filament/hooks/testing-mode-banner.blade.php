{{-- Shown on every screen, and on the sign-in page, while testing mode stops the extra sign-in checks. --}}
@php $until = app(\App\Domain\Security\TestingMode::class)->until(); @endphp
@if ($until)
    <div class="mb-4 flex items-center gap-3 rounded-xl border border-danger-300 bg-danger-50 px-4 py-3 text-sm text-danger-700 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-400" role="alert">
        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5 shrink-0" />
        <span>
            <strong>{{ __('Testing mode is on: the extra sign-in checks are stopped.') }}</strong>
            {{ __('It ends by itself at :time.', ['time' => $until->timezone('Asia/Karachi')->format('d M Y H:i')]) }}
        </span>
    </div>
@endif
