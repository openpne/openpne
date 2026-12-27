@extends('layouts.classic')

@section('title', __('Connect :host', ['host' => $client['host']]))

@section('content')
    {{-- Same field names as the Modern screen (resources/js/pages/auth/oauth-authorize.tsx): both post
         the plain form App\Mcp\OAuth\ApproveController reads; with no script needed, the actor is one radio
         group and the identity check is its own page, which returns here with the grant. --}}
    <x-classic.parts id="oauthAuthorize" name="form" :title="__('Connect :host', ['host' => $client['host']])">
        @php($offersAi = $actors['aiAccounts'] !== [] || $actors['canCreate'])
        @php($selected = old('actor', $actors['aiAccounts'] !== [] ? 'ai:'.$actors['aiAccounts'][0]['id'] : ($actors['canCreate'] ? 'new' : 'self')))
        <p>{{ __('“:name” is asking to connect.', ['name' => $client['name']]) }}</p>
        @error('reauth')<p class="error" role="alert">{{ $message }}</p>@enderror
        @vite('resources/js/reauth-submit-once-classic.ts')

        @if ($grant === null)
            <p>{{ __('First confirm that it is you. On the next page you choose what the AI may do. Nothing is connected yet.') }}</p>
            <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'oauth-consent']) }}">
                <input type="hidden" name="subject" value="{{ $consentRequest }}">
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Continue') }}"></li>
                    </ul>
                </div>
            </form>
        @else
            <form method="POST" action="{{ route('passport.authorizations.approve') }}">
                @csrf
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <input type="hidden" name="request" value="{{ $consentRequest }}">
                <input type="hidden" name="reauth_grant" value="{{ $grant['id'] }}" data-reauth-once>
                <table>
                    @if ($offersAi)
                        <tr>
                            <th>{{ __('Who takes part?') }}</th>
                            <td>
                                <p>{{ __('As an AI account') }} — {{ __('A separate account marked as AI takes part. Posts appear under its name, and its profile will name you as the owner. It takes part only in the %communities% it is put in, and cannot join events or vote.') }}</p>
                                @foreach ($actors['aiAccounts'] as $account)
                                    <p><label><input type="radio" name="actor" value="ai:{{ $account['id'] }}" @checked($selected === 'ai:'.$account['id'])> {{ $account['name'] }}</label></p>
                                @endforeach
                                @if ($actors['canCreate'])
                                    <p><label><input type="radio" name="actor" value="new" @checked($selected === 'new')> {{ __('Create a new one') }}</label>
                                        <label for="oauth_new_name">{{ __('Name') }}</label>
                                        <input type="text" id="oauth_new_name" name="name" class="input_text" maxlength="255" value="{{ old('name') }}"></p>
                                    @error('name')<p class="error" role="alert">{{ $message }}</p>@enderror
                                @endif
                                <p><label><input type="radio" name="actor" value="self" @checked($selected === 'self')> {{ __('As yourself') }}</label> — {{ __('Under your name it reads, posts, comments, reacts, edits your posts, votes, joins events and changes your calendar and those of your %communities%. What the AI does counts as yours.') }}</p>
                                @error('actor')<p class="error" role="alert">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    @else
                        <tr>
                            <td colspan="2">
                                <input type="hidden" name="actor" value="self">
                                {{ __('Under your name it reads, posts, comments, reacts, edits your posts, votes, joins events and changes your calendar and those of your %communities%. What the AI does counts as yours.') }}
                            </td>
                        </tr>
                    @endif
                    <tr>
                        <th>{{ __('Permissions') }}</th>
                        <td><label><input type="checkbox" name="read_only" value="1" @checked(old('read_only'))> {{ __('Read-only: it can read but not post') }}</label>
                            @if ($offersAi && $offersSettingsOnly)
                                <br><label><input type="checkbox" name="settings_only" value="1" @checked(old('settings_only'))> {{ __('Site settings only: it reads the settings and proposes changes, and cannot read posts or members') }}</label> {{ __('(when connecting as an AI account)') }} {{ __('It can start once an administrator chooses “Let it propose changes of the settings” for this AI account in the member list.') }}
                                @error('settings_only')<p class="error" role="alert">{{ $message }}</p>@enderror
                            @endif
                            @if ($offersMessages)
                                <br><label><input type="checkbox" name="messages" value="1" @checked(old('messages'))> {{ __('Direct messages too: the AI also reads what others wrote to you') }}</label>@if ($offersAi) {{ __('(when connecting as yourself)') }}@endif
                            @endif
                        </td>
                    </tr>
                </table>
                <p>{{ __('What it reads is sent to the service your AI runs on, including what other members wrote.') }} {{ __('You can disconnect it in Settings at any time.') }}</p>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Connect') }}"></li>
                    </ul>
                </div>
            </form>
        @endif

        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}" data-reauth-once>
            <input type="hidden" name="request" value="{{ $consentRequest }}">
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Cancel') }}"></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>
@endsection
