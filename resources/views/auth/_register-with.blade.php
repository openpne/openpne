{{-- Registering with an account elsewhere: the one the person came back with, or the providers to choose one of. --}}
@if ($external['account'] !== null)
    <p>{{ $external['account']['label'] === null
        ? __('You will sign in with your :name account.', ['name' => $external['account']['name']])
        : __('You will sign in with your :name account (:account).', ['name' => $external['account']['name'], 'account' => $external['account']['label']]) }}
        <a href="{{ $external['account']['declineUrl'] }}">{{ \App\Auth\External\ExternalSignInOnly::inForce() ? __('Use another account') : __('Use a password instead') }}</a></p>
@elseif ($external['providers'] !== [])
    <div class="block externalRegister">
        @foreach ($external['providers'] as $provider)
            <p><a href="{{ $provider['url'] }}">{{ __('Register with :name', ['name' => $provider['name']]) }}</a></p>
        @endforeach
        @if ($or !== null)
            <p>{{ $or }}</p>
        @endif
    </div>
@endif
