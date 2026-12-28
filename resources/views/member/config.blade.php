@extends('layouts.classic')

@use('App\Features\GroupTalk\TalkNotifyLevel')
@use('App\Support\LookBackPosts')
@use('App\Support\SiteMail')
@use('App\Support\Surface')
@use('App\Features\Member\MemberConfigCategory')
@use('App\Support\LocalizedDate')
@use('Illuminate\Support\Carbon')

@section('title', __('Settings'))

{{-- Paginated by ?category=: the category nav fills the sidemenu, the active category's form
     the center, or a "pick one" landing when none is selected. Box ids follow OpenPNE 3's
     `{categoryName}Form` (a custom-CSS seam it derived from the category key); the categories
     OpenPNE added keep their own id, having no OpenPNE 3 id to restore. --}}
@section('sidemenu')
    <x-member.config-sidemenu :current="$category" :public-flag-available="$publicFlagAvailable" :ai-available="$aiAvailable" />
@endsection

@section('content')
    @if (($passwordHelpNotice['kind'] ?? null) === 'held')
        <x-classic.parts id="member_config_password_help_notice" name="box" :title="__('About your password')">
            <div class="body">@include('partials.password-help-notice', ['notice' => $passwordHelpNotice])</div>
        </x-classic.parts>
    @endif
    @switch($category)
        @case(MemberConfigCategory::Diary)
            {{-- Diary default audience (member_preferences[diary_default_visibility]). --}}
            <x-classic.parts id="diaryForm" name="form" :title="__('%Diary%')">
                <form method="POST" action="{{ route('member.config.diary') }}">
                    @csrf
                    <table>
                        <tr>
                            <th><label for="diary_default_visibility">{{ __('Default audience for new %diaries%') }}</label></th>
                            <td>
                                <select id="diary_default_visibility" name="diary_default_visibility">
                                    @foreach ($diaryOptions as $option)
                                        <option value="{{ $option->value }}" @selected(old('diary_default_visibility', $diaryDefault->value) == $option->value)>{{ __($option->label()) }}</option>
                                    @endforeach
                                </select>
                                @error('diary_default_visibility')<p class="error">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    </table>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::PublicFlag)
            {{-- OpenPNE 3 drew both fields in one MemberConfigPublicFlagForm box; they save on their own
                 POSTs here, but the box id stays for custom CSS that targets it. --}}
            <x-classic.parts id="publicFlagForm" name="form" :title="__('Privacy')">
            @if ($profileChoice)
                {{-- profile_page_public_flag, which OpenPNE 3 unset under the same admin gate. --}}
                <form method="POST" action="{{ route('member.config.profile_visibility') }}">
                    @csrf
                    <table>
                        <tr>
                            <th><label for="profile_visibility">{{ __('Who can see your profile page') }}</label></th>
                            <td>
                                <select id="profile_visibility" name="profile_visibility">
                                    @foreach ($profileOptions as $option)
                                        <option value="{{ $option->value }}" @selected(old('profile_visibility', $profileDefault->value) == $option->value)>{{ __($option->label()) }}</option>
                                    @endforeach
                                </select>
                                @error('profile_visibility')<p class="error">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    </table>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            @endif
            @if ($ageAvailable)
                <form method="POST" action="{{ route('member.config.age') }}">
                    @csrf
                    <table>
                        <tr>
                            <th><label for="age_visibility">{{ __('Who can see your age') }}</label></th>
                            <td>
                                <select id="age_visibility" name="age_visibility">
                                    @foreach ($ageOptions as $option)
                                        <option value="{{ $option->value }}" @selected(old('age_visibility', $ageDefault->value) == $option->value)>{{ __(\App\Features\Profile\AgeVisibility::label($option)) }}</option>
                                    @endforeach
                                </select>
                                @error('age_visibility')<p class="error">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    </table>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            @endif
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::Language)
            {{-- Language: reuses the shared locale switch endpoint (durable members.locale write). --}}
            <x-classic.parts id="languageForm" name="form" :title="__('Language')">
                <form method="POST" action="{{ route('locale.switch') }}">
                    @csrf
                    <table>
                        <tr>
                            <th><label for="locale">{{ __('Language') }}</label></th>
                            <td>
                                <select id="locale" name="locale">
                                    <option value="ja" @selected($locale === 'ja')>日本語</option>
                                    <option value="en" @selected($locale === 'en')>English</option>
                                </select>
                            </td>
                        </tr>
                    </table>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::General)
            {{-- Display surface (member_preferences[preferred_surface]); binary, preselected to the member's
                 current surface. Saving the current one is a no-op server-side, so it never pins. --}}
            <x-classic.parts id="generalForm" name="form" :title="__('Display')">
                <form method="POST" action="{{ route('member.config.surface') }}">
                    @csrf
                    <input type="hidden" name="shown_surface" value="{{ $currentSurface->value }}">
                    <p>{{ __(Surface::pickerNote()) }}</p>
                    @foreach ([Surface::Classic, Surface::Modern] as $option)
                        <p>
                            <label>
                                <input type="radio" name="preferred_surface" value="{{ $option->value }}" @checked($currentSurface === $option)>
                                {{ __($option->label()) }} — {{ __($option->description()) }}
                            </label>
                        </p>
                    @endforeach
                    @error('preferred_surface')<p class="error">{{ $message }}</p>@enderror
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            {{-- The review is a page of Modern alone, which holds what is written on Classic too. --}}
            @if ($lookBack !== null)
            <x-classic.parts id="lookBackForm" name="form" :title="__('Your posts in the year in review')">
                <form method="POST" action="{{ route('member.config.look_back') }}">
                    @csrf
                    <p>{{ __('At the end of the year, posts and talk of each month are gathered on one page. Only what every member can already see is used.') }}</p>
                    @foreach (LookBackPosts::cases() as $option)
                        <p><label><input type="radio" name="look_back" value="{{ $option->value }}" @checked($lookBack === $option)> {{ __($option->label()) }}</label></p>
                    @endforeach
                    @error('look_back')<p class="error">{{ $message }}</p>@enderror
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            @endif
            @break

        @case(MemberConfigCategory::Notification)
            {{-- The notification catalog opt-ins: every wired kind × the channels it offers as flat
                 checkboxes, one bulk save. A hidden 0 precedes each checkbox so an unchecked box
                 still submits an explicit false. --}}
            <x-classic.parts id="member_config_notification" name="form" :title="__('Notifications')">
                <form method="POST" action="{{ route('member.config.notifications') }}">
                    @csrf
                    <table>
                        @if ($pushReachesDevices)
                            <tr><td colspan="2">{{ __('Turning off In-app notifications for a kind also stops its push notifications to your devices.') }}</td></tr>
                        @endif
                        @foreach ($notificationGroups as $group)
                            <tr><th colspan="2">{{ $group['caption'] }}</th></tr>
                            @if ($group['key'] === 'group_talk')
                                <tr>
                                    <td colspan="2">{{ __('Applies to every %community% you belong to. The bell at the top of a %community%\'s talk is for that %community% alone.') }}</td>
                                </tr>
                            @endif
                            @foreach ($group['kinds'] as $kind)
                                <tr>
                                    <th>{{ $kind['caption'] }}</th>
                                    <td>
                                        @if (in_array('web', $kind['channels'], true))
                                            <label>
                                                <input type="hidden" name="settings[{{ $kind['kind'] }}][web]" value="0">
                                                <input type="checkbox" name="settings[{{ $kind['kind'] }}][web]" value="1" @checked($kind['web'])>
                                                {{ __('In-app notifications') }}
                                                @if ($kind['siteDefault']['web']) {{ __('(default)') }} @endif
                                            </label>
                                        @endif
                                        @if (in_array('mail', $kind['channels'], true))
                                            <label>
                                                <input type="hidden" name="settings[{{ $kind['kind'] }}][mail]" value="0">
                                                <input type="checkbox" name="settings[{{ $kind['kind'] }}][mail]" value="1" @checked($kind['mail'])>
                                                {{ __('Email notifications') }}
                                                @if ($kind['siteDefault']['mail']) {{ __('(default)') }} @endif
                                            </label>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            {{-- The rooms with a choice of their own, where the settings they are the exceptions to
                                 are. Changing it stays on the talk screen, which is where the control lives. --}}
                            @if ($group['key'] === 'group_talk' && count($talkNotifyExceptions) > 0)
                                <tr>
                                    <th>{{ __('%Communities% with their own setting') }}</th>
                                    <td>
                                        <ul>
                                            @foreach ($talkNotifyExceptions as $room)
                                                <li><a href="{{ route('group.talk.show', ['group' => $room['id']]) }}">{{ $room['name'] }}</a> ({{ __(TalkNotifyLevel::from($room['level'])->label()) }})</li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </table>
                    @error('settings')<p class="error">{{ $message }}</p>@enderror
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::Ai)
            {{-- The member's own AI accounts: what they have, and the one field it takes to add
                 another. Each row links to the account's page, which holds its groups and its
                 delete button. The create form is offered only while the site offers creation —
                 the list and the links stay whatever the setting says. --}}
            @if ($ai !== null)
                <x-classic.parts id="member_config_ai" name="box" :title="__('AI accounts')">
                    <div class="body">
                        <p>{{ __(':used of :limit used', ['used' => $ai['used'], 'limit' => $ai['limit']]) }}</p>
                        @if ($ai['ownerShownFrom'] !== null)
                            <p>{{ __('From :date, your name is shown as the owner on your AI accounts\' profiles.', ['date' => LocalizedDate::date(Carbon::parse($ai['ownerShownFrom']))]) }}</p>
                        @endif
                        @if (count($ai['accounts']) === 0)
                            <p>{{ __('You have no AI accounts.') }}</p>
                        @else
                            <ul>
                                @foreach ($ai['accounts'] as $account)
                                    <li>
                                        <a href="{{ route('member.config.ai.show', ['member' => $account['id']]) }}">{{ $account['name'] }}</a>
                                        — {{ $account['groupCount'] === 1 ? __('In 1 %community%') : __('In :count %communities%', ['count' => $account['groupCount']]) }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </x-classic.parts>
                @if ($ai['canCreate'])
                    <x-classic.parts id="member_config_ai_create" name="form" :title="__('Create an AI account')">
                        <form method="POST" action="{{ route('member.config.ai.store') }}">
                            @csrf
                            <table>
                                <tr>
                                    <th><label for="ai_name">{{ __('Name') }}</label></th>
                                    <td>
                                        <input type="text" id="ai_name" name="name" class="input_text" value="{{ old('name') }}">
                                        @error('name')<p class="error" role="alert">{{ $message }}</p>@enderror
                                    </td>
                                </tr>
                            </table>
                            <p>{{ __('It appears on this site as a member marked AI, and its profile will name you as the owner. Then connect the AI you use to it, and that AI reads and writes under this name.') }}</p>
                            <div class="operation">
                                <ul class="moreInfo button">
                                    <li><input type="submit" class="input_submit" value="{{ __('Create') }}"></li>
                                </ul>
                            </div>
                        </form>
                    </x-classic.parts>
                @elseif (! $ai['enabled'])
                    <x-classic.parts id="member_config_ai_disabled" name="box" :title="__('Create an AI account')">
                        <div class="body">{{ __('This site is not offering new AI accounts right now. The ones you already have keep working.') }}</div>
                    </x-classic.parts>
                @elseif ($ai['siteFull'])
                    <x-classic.parts id="member_config_ai_site_full" name="box" :title="__('Create an AI account')">
                        <div class="body">{{ __('This site has as many AI accounts as it can hold.') }}</div>
                    </x-classic.parts>
                @else
                    <x-classic.parts id="member_config_ai_limit" name="box" :title="__('Create an AI account')">
                        <div class="body">{{ __('You already have as many AI accounts as this site allows.') }}</div>
                    </x-classic.parts>
                @endif
            @endif
            @if ($connectAi !== null)
                <x-classic.parts id="member_config_connect_ai" name="form" :title="__('Connect your AI')">
                    <div class="body">
                        <p>{{ __('The AI you already use can read what you can see on this site, and post, reply and join events for you.') }}</p>
                        <p>{{ __('What it reads is sent to the service your AI runs on, including what other members wrote.') }}</p>
                        <ol>
                            <li>{{ __('Copy the text below and paste it to your AI. Some AI cannot connect, and it tells you so.') }}</li>
                            <li>{{ __('Follow what your AI says to set it up.') }}</li>
                            <li>{{ __('A page of this site opens. Choose there what the AI may do, and press “Connect”. You can let it only read.') }}</li>
                        </ol>
                    </div>
                    <table>
                        <tr>
                            <th><label for="connect_ai_brief">{{ __('For your AI') }}</label></th>
                            <td>
                                <textarea id="connect_ai_brief" class="input_textarea" rows="12" cols="50" readonly>{{ $connectAi['brief'] }}</textarea>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="connect_ai_address">{{ __('Address of the MCP server') }}</label></th>
                            <td>
                                <input type="text" id="connect_ai_address" class="input_text" value="{{ $connectAi['address'] }}" readonly>
                                <p>{{ __('Enter it where your AI asks for the address of an MCP server or a connector.') }}</p>
                            </td>
                        </tr>
                    </table>
                </x-classic.parts>
            @endif
            @if ($connections !== null && count($connections['items']) > 0)
                <x-classic.parts id="member_config_connections" name="form" :title="__('Connected apps')">
                    <div class="body">
                        <ul>
                            @foreach ($connections['items'] as $c)
                                <li>
                                    <form method="POST" action="{{ route('member.config.connections.destroy', ['client' => $c['client'], 'subject' => $c['subject']]) }}">
                                        @csrf
                                        {{ $c['host'] ?: $c['clientName'] }}「{{ $c['clientName'] }}」 — {{ $c['actor'] ? __('As :name', ['name' => $c['actor']['name']]) : __('As yourself') }}@if ($c['settingsOnly']) · {{ __('Site settings only') }}@endif @if ($c['readOnly']) · {{ __('Read-only') }}@endif @if ($c['withoutMessages']) · {{ __('Without direct messages') }}@endif @if ($c['older']) · {{ __('Connect again to use the newer tools') }}@endif
                                        <input type="submit" class="input_submit" value="{{ __('Disconnect') }}">
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </x-classic.parts>
            @endif
            @break

        @case(MemberConfigCategory::Passkey)
            @php($passkeyMessages = json_encode([
                'The passkey prompt was cancelled.' => __('The passkey prompt was cancelled.'),
                'This device already holds a passkey for your account.' => __('This device already holds a passkey for your account.'),
                'This browser does not support passkeys.' => __('This browser does not support passkeys.'),
                'Too many attempts. Please wait a moment and try again.' => __('Too many attempts. Please wait a moment and try again.'),
                'The passkey could not be used. Please try again.' => __('The passkey could not be used. Please try again.'),
            ]))
            @if ($passkeys['remakeRecoveryCodes'])
                @include('member.partials.recovery-codes-notice', ['message' => __('If you did not remove it yourself, create new recovery codes as well.'), 'action' => __('Create new recovery codes')])
            @endif
            <x-classic.parts id="member_config_passkeys" name="box" :title="__('Passkeys')">
                <div class="body">
                    @unless (\App\Auth\External\ExternalSignInOnly::inForce())
                        <p>{{ __('A passkey is a simple, safe way to sign in without your password.') }}</p>
                    @endunless
                    <ul>
                        <li>{{ __('Nothing to remember, nothing to type.') }}</li>
                        <li>{{ __('You sign in the way you unlock your device: fingerprint, face or PIN.') }}</li>
                        <li>{{ __('The check happens on your device, so your fingerprint and face never reach this site.') }}</li>
                    </ul>
                    <p>{{ $hasPassword ? __('Once you register a passkey, signing in with your password also asks you to confirm with a passkey.') : __('Once you register a passkey, signing in with an external account also asks you to confirm with a passkey.') }}</p>
                    <p class="error">{{ __('Do not register one on a device you share: anyone who can unlock it can sign in as you.') }}</p>
                    <h4>{{ __('Your passkeys') }}</h4>
                    @if (empty($passkeys['passkeys']))
                        <p>{{ __('No passkeys yet.') }}</p>
                    @else
                        <ul>
                            @foreach ($passkeys['passkeys'] as $passkey)
                                <li>
                                    <p>
                                        <strong>{{ $passkey['name'] ?? __('Passkey') }}</strong>
                                        @if ($passkey['synced'])— {{ __('Works on your other devices too') }}@elseif ($passkey['deviceBound'])— {{ __('Works on this device only') }}@endif
                                        <br>
                                        @if ($passkey['createdAt'])
                                            {{ __('Added :date', ['date' => LocalizedDate::dateTime(Carbon::parse($passkey['createdAt']))]) }} ·
                                        @endif
                                        {{ $passkey['lastUsedAt'] ? __('Last used :date', ['date' => LocalizedDate::dateTime(Carbon::parse($passkey['lastUsedAt']))]) : __('Never used') }}
                                    </p>
                                    @if ($passkeys['onlyWayIn'])
                                        <p>{{ __('This is your only way to sign in. Set a password first, or add another way.') }}</p>
                                    @else
                                        <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'passkey-remove']) }}">
                                            <input type="hidden" name="subject" value="{{ $passkey['id'] }}">
                                            <input type="submit" class="input_submit" value="{{ __('Remove') }}">
                                        </form>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($passkeys['deviceBoundOnly'])
                        <p>{{ __('Your passkeys live on one device each. Adding one from another device keeps you signed in if it is lost.') }}</p>
                    @endif
                </div>
            </x-classic.parts>
            <x-classic.parts id="member_config_passkeys_add" name="form" :title="__('Add a passkey')">
                @if ($passkeys['continuation'] !== null)
                    {{-- The identity check returned here with the registration it made; it lasts two minutes. --}}
                    <p>{{ __('You confirmed it is you. Continue to create the passkey.') }}</p>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li>
                                {{-- Hidden until the lane below confirms WebAuthn support. --}}
                                <button type="button" class="input_submit"
                                        data-passkey-continue
                                        data-options="{{ json_encode($passkeys['continuation']['options']) }}"
                                        data-grant="{{ $passkeys['continuation']['grant'] }}"
                                        data-submit-url="{{ route('member.config.passkeys.store') }}"
                                        data-restart-url="{{ route('member.reauth.show', ['purpose' => 'passkey-add']) }}"
                                        data-messages="{{ $passkeyMessages }}"
                                        hidden>{{ __('Continue adding the passkey') }}</button>
                                <a href="{{ route('member.reauth.show', ['purpose' => 'passkey-add']) }}" data-passkey-restart hidden>{{ __('Start again') }}</a>
                                <p class="error" role="alert" data-passkey-error hidden></p>
                            </li>
                        </ul>
                    </div>
                @else
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'passkey-add']) }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Add a passkey') }}"></li>
                            </ul>
                        </div>
                    </form>
                @endif
                <p data-passkey-unsupported hidden>{{ __('This browser does not support passkeys.') }}</p>
                <noscript><p>{{ __('Adding a passkey needs JavaScript.') }}</p></noscript>
            </x-classic.parts>
            {{-- Kept outside the form table so the production build's modulepreload <link> is not
                 foster-parented out of the table by the HTML parser. --}}
            @vite('resources/js/passkeys-classic.ts')
            @break

        @case(MemberConfigCategory::Password)
            <x-classic.parts id="passwordForm" name="form" :title="__('Password')">
                @unless ($hasPassword)
                    <p>{{ __('You sign in without a password now. With one, you can also sign in if you lose the other way.') }}</p>
                    @if ($codeWillEnd !== null)
                        <p>{{ __('When you set a password, any password reset code you have stops working, and anyone who helps with your password no longer does. You can prepare them again in the settings.') }}</p>
                    @endif
                    @if ($disconnects)
                        <p>{{ __('Only the external account you confirm with stays connected.') }}</p>
                    @endif
                @endunless
                @if ($hasPassword && $codeWillEnd !== null)
                    <p>{{ $codeWillEnd === 'mail' ? __('When you change your password, the password reset code you have stops working. If you forget the new password, your email address lets you set another.') : __('When you change your password, any password reset code you have stops working, and anyone who helps with your password no longer does. You can prepare them again in the settings.') }}</p>
                @endif
                @if ($hasPassword && $disconnects)
                    <p>{{ __('Your external accounts are disconnected when you change your password. Connect them again afterwards.') }}</p>
                @endif
                @if ($passwordGrant !== null)
                    <form method="POST" action="{{ route('member.config.password') }}">
                        @csrf
                        <input type="hidden" name="reauth_grant" value="{{ $passwordGrant }}">
                        {{-- Not sent: it tells a password manager which saved account the new password updates. Without readonly, an address the browser calls invalid would stop the form. --}}
                        <input type="{{ $email === null ? 'text' : 'email' }}" id="password_change_username" autocomplete="username" value="{{ $email ?? $loginId }}" readonly hidden>
                        <table>
                            <tr>
                                <th><label for="password">{{ __('New password') }}</label></th>
                                <td>
                                    <input type="password" id="password" name="password" autocomplete="new-password" autofocus>
                                    @error('password')<p class="error">{{ $message }}</p>@enderror
                                </td>
                            </tr>
                            <tr>
                                <th><label for="password_confirmation">{{ __('New password (confirm)') }}</label></th>
                                <td>
                                    <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password">
                                </td>
                            </tr>
                        </table>
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Save') }}"></li>
                            </ul>
                        </div>
                    </form>
                @else
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'password-change']) }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ $hasPassword ? __('Change your password') : __('Set a password') }}"></li>
                            </ul>
                        </div>
                    </form>
                @endif
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::Mfa)
            {{-- Authenticator app (TOTP): disabled → pending → enabled. The QR code is only in the answer to the identity check. --}}
            @if ($mfa['state'] === 'disabled')
                @if ($mfa['recoveryCodesWentWithIt'])
                    @include('member.partials.recovery-codes-notice', ['message' => __('Removing the authenticator app made your recovery codes unusable as well.'), 'action' => __('Create recovery codes')])
                @endif
                <x-classic.parts id="member_config_mfa" name="form" :title="__('Authenticator app')">
                    <p>{{ $hasPassword ? __('Once set up, signing in with your password also asks for a code from your authenticator app.') : __('Once set up, signing in with an external account also asks for a code from your authenticator app.') }}</p>
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'mfa-setup']) }}">
                        <input type="hidden" name="subject" value="{{ $mfa['version'] }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Set up the authenticator app') }}"></li>
                            </ul>
                        </div>
                    </form>
                </x-classic.parts>
            @elseif ($mfa['state'] === 'pending')
                <x-classic.parts id="member_config_mfa" name="form" :title="__('Authenticator app')">
                    <p>{{ $hasPassword ? __('Once set up, signing in with your password also asks for a code from your authenticator app.') : __('Once set up, signing in with an external account also asks for a code from your authenticator app.') }}</p>
                    <p>{{ __('The set-up was not finished. Start it again to show a new QR code.') }}</p>
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'mfa-setup']) }}">
                        <input type="hidden" name="subject" value="{{ $mfa['version'] }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Start the set-up again') }}"></li>
                            </ul>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('member.config.mfa.disable') }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $mfa['version'] }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Cancel set-up') }}"></li>
                            </ul>
                        </div>
                    </form>
                </x-classic.parts>
            @else
                <x-classic.parts id="member_config_mfa" name="box" :title="__('Authenticator app')">
                    <div class="body">
                        <p>{{ $hasPassword ? __('Once set up, signing in with your password also asks for a code from your authenticator app.') : __('Once set up, signing in with an external account also asks for a code from your authenticator app.') }}</p>
                        <p>{{ __('The authenticator app is set up.') }}</p>
                    </div>
                </x-classic.parts>
                <x-classic.parts id="member_config_mfa_disable" name="form" :title="__('Remove the authenticator app')">
                    <p>{{ ! $hasPassword ? __('Your recovery codes will stop working too.') : ($mfa['hasPasskey'] ? __('Signing in with your password will still ask for your passkey. Your recovery codes will stop working.') : __('Your password alone will sign you in again. Your recovery codes will stop working too.')) }}</p>
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'mfa-disable']) }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Remove the authenticator app') }}"></li>
                            </ul>
                        </div>
                    </form>
                </x-classic.parts>
            @endif
            @break

        @case(MemberConfigCategory::ExternalAccounts)
            <x-classic.parts id="member_config_external_accounts" name="form" :title="__('External accounts')">
                <div class="block">{{ __('You can sign in here with an account of another service once you connect it.') }}</div>
                @if ($externalAccounts['held'])
                    <div class="block">{{ __('Your password was set with the help of another member, so nothing can be connected or disconnected for now.') }}</div>
                @endif
                <table>
                    @foreach ($externalAccounts['rows'] as $row)
                        <tr>
                            <th>{{ $row['name'] }}</th>
                            <td>
                                @if ($row['account'] === null)
                                    {{ __('Not connected') }}
                                    @unless ($externalAccounts['held'])
                                        <a href="{{ route('member.reauth.show', ['purpose' => 'external-account-connect', 'subject' => $row['provider']]) }}">{{ __('Connect :name', ['name' => $row['name']]) }}</a>
                                    @endunless
                                @else
                                    {{ $row['account']['label'] ?? __('Connected') }}
                                    @unless ($externalAccounts['held'] || $row['account']['onlyWayIn'])
                                        <a href="{{ route('member.reauth.show', ['purpose' => 'external-account-disconnect', 'subject' => $row['account']['id']]) }}">{{ __('Disconnect :name', ['name' => $row['name']]) }}</a>
                                    @endunless
                                    <br>
                                    {{ __('Connected :date', ['date' => LocalizedDate::dateTime(Carbon::parse($row['account']['connectedAt']))]) }} ·
                                    {{ $row['account']['lastUsedAt'] ? __('Last used :date', ['date' => LocalizedDate::dateTime(Carbon::parse($row['account']['lastUsedAt']))]) : __('Never used') }}
                                    @if ($row['account']['onlyWayIn'])
                                        <br>{{ \App\Auth\WaysIn::whyKept() }}
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </table>
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::PasswordHelp)
            {{-- What waits for this member's answer comes before their own settings. --}}
            @php($helpingFirst = array_filter($passwordHelpers['helping'], fn (array $person): bool => ! $person['accepted']) !== [] && $passwordCode['shown'] === null)
            @includeWhen($helpingFirst, 'member.partials.password-helping')
            <x-classic.parts id="member_config_password_help" name="box" :title="$passwordCode['joined'] && $passwordCode['shown'] !== null ? __('Your account is ready.') : __('If you forget your password')">
                <div class="body">
                    @if ($passwordCode['shown'] !== null)
                        @include('partials.password-code', ['code' => $passwordCode['shown'], 'loginId' => $loginId])
                        <ul>
                            <li><a href="{{ route('home') }}">{{ __('I have written it down. Go to the home page') }}</a></li>
                        </ul>
                    @else
                        @if ($loginId !== null)
                            <p>{{ __('Login ID') }}: <strong>{{ $loginId }}</strong></p>
                        @endif
                        @if (! $passwordCode['offered'])
                            <p>{{ __('Your email address lets you set a new password.') }}</p>
                        @else
                        <p>{{ __('Password reset code') }}: {{ $passwordCode['expired'] ? ($passwordHelpers['held'] ? __('It no longer works.') : __('It no longer works. Make a new one.')) : ($passwordCode['madeAt'] === null ? __('Not made yet') : __('Made on :time', ['time' => LocalizedDate::dateTime($passwordCode['madeAt'])])) }}</p>
                        <p>{{ __('A code you keep on paper. With it you can set a new password by yourself.') }}</p>
                        @endif
                    @endif
                </div>
            </x-classic.parts>
            @if ($passwordCode['shown'] === null)
            @if ($passwordCode['offered'] && ! $passwordHelpers['held'])
            <x-classic.parts id="member_config_password_help_create" name="form" :title="$passwordCode['madeAt'] === null ? __('Make a code') : __('Make a new code')">
                @if ($passwordCode['madeAt'] !== null)
                    <p>{{ __('If you did not write it down, make a new one. The one you have now then stops working.') }}</p>
                @endif
                <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'password-code']) }}">
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ $passwordCode['madeAt'] === null ? __('Make a code') : __('Make a new code') }}"></li>
                        </ul>
                    </div>
                </form>
            </x-classic.parts>
            @endif
            @include('member.partials.password-helpers')
            @includeWhen(! $helpingFirst, 'member.partials.password-helping')
            @endif
            @break

        @case(MemberConfigCategory::RecoveryCodes)
            @if (! $recoveryCodes['hasTotp'] && ! $recoveryCodes['hasPasskey'])
                <x-classic.parts id="member_config_recovery_codes" name="box" :title="__('Recovery codes')">
                    <div class="body">
                        <p>{{ __('Recovery codes come with two-factor authentication. Set it up first.') }}</p>
                        <ul>
                            <li><a href="{{ route('member.config', ['category' => MemberConfigCategory::Passkey->value]) }}">{{ __('Passkeys') }}</a></li>
                            <li><a href="{{ route('member.config', ['category' => MemberConfigCategory::Mfa->value]) }}">{{ __('Authenticator app') }}</a></li>
                        </ul>
                    </div>
                </x-classic.parts>
            @else
                @php($first = $recoveryCodes['count'] === 0)
                <x-classic.parts id="member_config_recovery_codes" name="box" :title="__('Recovery codes')">
                    <div class="body">
                        @if ($recoveryCodes['codes'] !== null)
                            @vite('resources/js/shown-once-classic.ts')
                            <div data-shown-once>
                                <p class="error">{{ __('These codes are shown only this once.') }}</p>
                                @if ($recoveryCodes['hasTotp'] && $recoveryCodes['hasPasskey'])
                                    <p>{{ __('Save them somewhere safe now — each can be used once to sign in if you cannot use your two-factor authentication.') }}</p>
                                @elseif ($recoveryCodes['hasPasskey'])
                                    <p>{{ __('Save them somewhere safe now — each can be used once to sign in if you cannot use your passkey.') }}</p>
                                @else
                                    <p>{{ __('Save them somewhere safe now — each can be used once to sign in if you lose your authenticator.') }}</p>
                                @endif
                                <ul>
                                    @foreach ($recoveryCodes['codes'] as $code)
                                        <li><code>{{ $code }}</code></li>
                                    @endforeach
                                </ul>
                            </div>
                            @php($back = ['passkey' => [MemberConfigCategory::Passkey, __('Back to passkeys')], 'mfa' => [MemberConfigCategory::Mfa, __('Back to the authenticator app')]][$recoveryCodes['arrivedFrom'] ?? ''] ?? [MemberConfigCategory::RecoveryCodes, __('Done')])
                            <ul>
                                @if ($recoveryCodes['panelUrl'] !== null)
                                    <li><a href="{{ $recoveryCodes['panelUrl'] }}">{{ __('Open the admin panel') }}</a></li>
                                @endif
                                <li><a href="{{ route('member.config', ['category' => $back[0]->value]) }}">{{ $back[1] }}</a></li>
                            </ul>
                        @else
                            <p>{{ __('Usable codes') }}: {{ $first ? __('None') : ($recoveryCodes['count'] === 1 ? __('1 code left') : __(':count codes left', ['count' => $recoveryCodes['count']])) }}</p>
                            @if ($first)
                                <p class="error">{{ __('You have no usable recovery codes. Create some in case you can no longer use your two-factor authentication.') }}</p>
                            @endif
                            <p>{{ $hasPassword ? __('Use one with your password when you cannot use your two-factor authentication. Each code works once.') : __('Use one when you cannot use your two-factor authentication. Each code works once.') }}</p>
                            <p>{{ __('In case you lose a device, set up two-factor authentication on another device too, and keep your recovery codes somewhere safe.') }}</p>
                        @endif
                    </div>
                </x-classic.parts>
                @if ($recoveryCodes['codes'] === null)
                <x-classic.parts id="member_config_recovery_codes_create" name="form" :title="$first ? __('Create recovery codes') : __('Create new recovery codes')">
                    @unless ($first)
                        <p>{{ __('Creating new codes stops every current one from working.') }}</p>
                    @endunless
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'mfa-recovery-codes']) }}">
                        @if (($recoveryCodes['arrivedFrom'] ?? null) === 'mfa')
                            <input type="hidden" name="from" value="mfa">
                        @endif
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ $first ? __('Create codes') : __('Create new codes') }}"></li>
                            </ul>
                        </div>
                    </form>
                </x-classic.parts>
                @endif
            @endif
            @break

        @case(MemberConfigCategory::Devices)
            <x-classic.parts id="member_config_devices" name="form" :title="__('Logged-in devices')">
                <p>{{ $devices === null ? __('This site cannot show which devices are logged in, but you can log out all of them except this one.') : __('The browsers and apps logged in to your account.') }}</p>
                <p>{{ \App\Auth\External\ExternalSignInOnly::inForce() ? __('If you see one you do not recognize, log it out and secure the account you sign in with.') : __('If you see one you do not recognize, log it out and change your password.') }}</p>
                @if ($devices !== null)
                    <table>
                        @foreach ($devices as $device)
                            @php($deviceName = $device['name'] ?? __('Unknown device'))
                            <tr>
                                <th>{{ $deviceName }}</th>
                                <td>
                                    {{ $device['current'] ? __('This device') : __('Last used :date', ['date' => LocalizedDate::dateTime(Carbon::parse($device['lastActiveAt']))]) }}
                                    @if ($device['signedInAt'])<br>{{ __('Logged in :date', ['date' => LocalizedDate::dateTime(Carbon::parse($device['signedInAt']))]) }}@endif
                                    @if ($device['ip'])<br>{{ __('IP address :ip', ['ip' => $device['ip']]) }}@endif
                                    @unless ($device['current'])
                                        <form method="POST" action="{{ route('member.config.devices.destroy', ['device' => $device['key']]) }}">
                                            @csrf
                                            <input type="submit" class="input_submit" value="{{ __('Log out') }}" aria-label="{{ __('Log out :device', ['device' => $deviceName]) }}">
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </table>
                @endif
            </x-classic.parts>
            @if ($devices === null || in_array(false, array_column($devices, 'current'), true))
                <x-classic.parts id="member_config_devices_others" name="form" :title="__('Log out all other devices')">
                    <form method="POST" action="{{ route('member.config.devices.destroy_others') }}">
                        @csrf
                        <p>{{ __('Only this device stays logged in.') }}</p>
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Log out') }}"></li>
                            </ul>
                        </div>
                    </form>
                </x-classic.parts>
            @endif
            @break

        @case(MemberConfigCategory::Email)
            <x-classic.parts id="member_config_email" name="form" :title="__('Email address')">
                @if ($emailGrant !== null && SiteMail::enabled())
                    <form method="POST" action="{{ route('member.config.email') }}">
                        @csrf
                        <input type="hidden" name="reauth_grant" value="{{ $emailGrant }}">
                        <table>
                            <tr>
                                <th>{{ __('Current email address') }}</th>
                                <td>{{ $email ?? __('Not set up') }}</td>
                            </tr>
                            <tr>
                                <th><label for="new_email">{{ $email === null ? __('Email address') : __('New email address') }}</label></th>
                                <td>
                                    <input type="email" id="new_email" name="new_email" value="{{ old('new_email') }}" autocomplete="email" autofocus>
                                    @error('new_email')<p class="error">{{ $message }}</p>@enderror
                                </td>
                            </tr>
                        </table>
                        <p>{{ $email === null ? __('A confirmation link will be sent to this address. It is added once you open the link.') : __('A confirmation link will be sent to the new address. The change takes effect once you open it.') }}</p>
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Send a confirmation email') }}"></li>
                            </ul>
                        </div>
                    </form>
                @else
                    <table>
                        <tr>
                            <th>{{ __('Current email address') }}</th>
                            <td>{{ $email ?? __('Not set up') }}</td>
                        </tr>
                    </table>
                    @if (! SiteMail::enabled())
                    <p>{{ __('This site sends no mail, so an address cannot be added or changed here.') }}</p>
                    @else
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'email-change']) }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ $email === null ? __('Add an email address') : __('Change your email address') }}"></li>
                            </ul>
                        </div>
                    </form>
                    @endif
                @endif
            </x-classic.parts>
            @break

        @case(MemberConfigCategory::Withdrawal)
            <x-classic.parts id="member_config_withdrawal" name="form" :title="__('Account withdrawal')">
                <p>{{ __('Withdrawing permanently deletes your account and cannot be undone.') }}</p>
                <p>{{ __("Your %diaries% and your %activity% posts and replies are deleted too, and so is any %community% you are the only member of. What you wrote in other %communities%, your comments on other members' %diaries% and the messages you sent stay.") }}</p>
                @if ($ownsAiAccounts)
                    <p>{{ __('Your AI accounts are deleted with you, with their %diaries% and their %activity% posts and replies, and so is any %community% whose only members are you and them.') }}</p>
                @endif
                @if ($withdrawalStarted)
                    <p>{{ __('The withdrawal of this account has already started. If it does not finish, ask the site administrator.') }}</p>
                @elseif ($heldBecause !== null)
                    <p>{{ $heldBecause }}</p>
                @elseif (! $withdrawable)
                    <p>{{ __('This account cannot withdraw: it is an administrator or the site\'s first member.') }}</p>
                @elseif ($withdrawalGrant !== null)
                    <form method="POST" action="{{ route('member.config.withdrawal') }}">
                        @csrf
                        <input type="hidden" name="reauth_grant" value="{{ $withdrawalGrant }}">
                        <table>
                            <tr>
                                <th></th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="confirm" value="1">
                                        {{ __('Yes, delete my account.') }}
                                    </label>
                                    @error('confirm')<p class="error">{{ $message }}</p>@enderror
                                </td>
                            </tr>
                        </table>
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Withdraw from this site') }}"></li>
                            </ul>
                        </div>
                    </form>
                @else
                    <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'withdrawal']) }}">
                        <div class="operation">
                            <ul class="moreInfo button">
                                <li><input type="submit" class="input_submit" value="{{ __('Proceed to withdrawal') }}"></li>
                            </ul>
                        </div>
                    </form>
                @endif
            </x-classic.parts>
            @break

        @default
            {{-- The landing screen: no category selected, pick one from the nav. --}}
            <x-classic.parts id="configInformation" name="box" :title="__('Change Settings')">
                <div class="body">{{ __('Please select the item that wants to be set from the menu.') }}</div>
            </x-classic.parts>
    @endswitch
@endsection
