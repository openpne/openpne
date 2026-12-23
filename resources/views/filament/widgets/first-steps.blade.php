<x-filament-widgets::widget>
    @if ($this->steps() !== [])
        <x-filament::section icon="heroicon-o-clipboard-document-check" :heading="__('Still to do on this site')">
            <x-slot name="description">
                {{ __('Each line goes once it is done. Those that name .env are for whoever runs the server, where php artisan openpne:check tells more.') }}
            </x-slot>

            <ul class="op-first-steps">
                @foreach ($this->steps() as $step)
                    <li class="op-first-steps__item">
                        <span class="op-first-steps__text">{{ $step['text'] }}</span>
                        @if ($step['screen'] !== null)
                            <x-filament::button tag="a" size="sm" color="gray" :href="$step['screen']::getUrl()">
                                {{ $step['screen']::getNavigationLabel() }}
                            </x-filament::button>
                        @elseif (isset($step['action']))
                            {{ $this->getAction($step['action']) }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />

    @once
        <style>
            .op-first-steps__item {
                display: flex; align-items: center; gap: 0.5rem 1rem; flex-wrap: wrap;
                padding: 0.75rem 0; border-top: 1px solid var(--gray-200);
            }
            .op-first-steps__item:first-child { border-top: 0; padding-top: 0; }
            .op-first-steps__item:last-child { padding-bottom: 0; }
            .op-first-steps__text { flex: 1 1 16rem; min-width: 0; font-size: 0.875rem; color: var(--gray-950); overflow-wrap: anywhere; }

            .dark .op-first-steps__item { border-color: var(--gray-700); }
            .dark .op-first-steps__text { color: var(--gray-100); }
        </style>
    @endonce
</x-filament-widgets::widget>
