{{-- Full-width alert, deliberately unlike the member-stat cards so an operator reads it as being about
     their own account. Filament panel vars (--gray-*) do not auto-flip, so dark mode is handled with
     .dark overrides, as in components/image-lightbox.blade.php. --}}
<x-filament-widgets::widget>
    <div class="op-mfa-alert">
        <x-filament::icon icon="heroicon-o-shield-exclamation" class="op-mfa-alert__icon" />
        <div class="op-mfa-alert__body">
            @if ($this->hasPasskey())
                <div class="op-mfa-alert__title">
                    {{ __('Your mailbox alone can still open the admin panel') }}
                </div>
                <div class="op-mfa-alert__text">
                    {{ __('You have a passkey, but whoever reads your mailbox can still reset your password and sign in with a code sent there. Add a one-time code from an authenticator app in your member settings, so that your mailbox alone cannot open the admin panel.') }}
                </div>
            @else
                <div class="op-mfa-alert__title">
                    {{ __('Your account is not protected by two-factor authentication') }}
                </div>
                <div class="op-mfa-alert__text">
                    {{ __('This account opens the admin panel. Add a one-time code from an authenticator app in your member settings, so that a password reset through your mailbox alone cannot open it. Adding a passkey protects your login further.') }}
                </div>
            @endif
        </div>
        <x-filament::button tag="a" :href="$this->getSettingsUrl()" icon="heroicon-m-lock-closed" color="warning">
            {{ __('Set up two-factor authentication') }}
        </x-filament::button>
    </div>

    @once
        <style>
            .op-mfa-alert {
                display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;
                padding: 1rem 1.25rem; border-radius: 0.75rem;
                border: 1px solid var(--warning-300);
                /* Translucent amber reads as a warning tint over either the light or the dark page. */
                background: rgba(245, 158, 11, 0.12);
            }
            .op-mfa-alert__icon { width: 1.75rem; height: 1.75rem; flex-shrink: 0; color: var(--warning-600); }
            .op-mfa-alert__body { flex: 1 1 16rem; min-width: 0; }
            .op-mfa-alert__title { font-weight: 600; color: var(--gray-950); }
            /* --gray-600, not the muted --gray-500: over the amber tint that misses WCAG AA at 14px. */
            .op-mfa-alert__text { font-size: 0.875rem; color: var(--gray-600); }

            .dark .op-mfa-alert { border-color: var(--warning-500); }
            .dark .op-mfa-alert__icon { color: var(--warning-400); }
            .dark .op-mfa-alert__title { color: var(--gray-100); }
            .dark .op-mfa-alert__text { color: var(--gray-400); }
        </style>
    @endonce
</x-filament-widgets::widget>
