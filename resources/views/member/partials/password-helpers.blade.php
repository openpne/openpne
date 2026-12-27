@php(['mayHaveHelpers' => $mayHaveHelpers, 'held' => $held, 'helpers' => $helpers, 'candidates' => $candidates, 'helping' => $helping] = $passwordHelpers)
@if ($mayHaveHelpers)
    <x-classic.parts id="member_config_password_helpers" name="form" :title="__('Who helps you')">
        <div class="block">{{ __('A %friend% who can let you set a new password if you forget it. Only choose someone you trust completely: helping you means they could also sign in as you.') }}</div>
        @if ($helpers === [])
            <div class="block">{{ __('Nobody') }}</div>
        @else
            <table>
                @foreach ($helpers as $helper)
                    <tr>
                        <th>{{ $helper['name'] }}</th>
                        <td>
                            {{ $helper['accepted'] ? __('Agreed to help') : __('Has not agreed yet') }}
                            @unless ($held)
                                <a href="{{ route('member.reauth.show', ['purpose' => 'password-helper-remove', 'subject' => $helper['id']]) }}">{{ __('Remove :name', ['name' => $helper['name']]) }}</a>
                            @endunless
                        </td>
                    </tr>
                @endforeach
            </table>
        @endif
        @if (! $held && $candidates !== [])
            <form method="GET" action="{{ route('member.reauth.show', ['purpose' => 'password-helper-add']) }}">
                <table>
                    <tr>
                        <th><label for="password_helper">{{ __('Ask a %friend%') }}</label></th>
                        <td>
                            <select id="password_helper" name="subject" required>
                                <option value="">{{ __('Choose') }}</option>
                                @foreach ($candidates as $candidate)
                                    <option value="{{ $candidate['id'] }}">{{ $candidate['name'] }}</option>
                                @endforeach
                            </select>
                        </td>
                    </tr>
                </table>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Ask') }}"></li>
                    </ul>
                </div>
            </form>
        @elseif (! $held && $helpers === [])
            <div class="block">{{ __('You can ask someone once they are your %friend%.') }}</div>
        @endif
    </x-classic.parts>
@endif
@foreach ($helping as $person)
    @if ($person['accepted'])
        <x-classic.parts id="member_config_password_helping_{{ $person['id'] }}" name="form" :title="__('If :name forgets their password', ['name' => $person['name']])">
            <div class="block">
                {{ __('Meet or call :name. They press "Forgot your password?" on the login page, and read you the number they see under "If someone helps you".', ['name' => $person['name']]) }}
                {{ __('If the number came in a message, it may not be from them.') }}
            </div>
            <form method="GET" action="{{ route('member.config.password-help.give.check') }}">
                <input type="hidden" name="member" value="{{ $person['id'] }}">
                <table>
                    <tr>
                        <th>{{ __('Signs in as') }}</th>
                        <td>{{ $person['loginName'] }}</td>
                    </tr>
                    <tr>
                        <th><label for="password_help_digits_{{ $person['id'] }}">{{ __('The number on their screen') }}</label></th>
                        <td><input type="text" class="input_text" id="password_help_digits_{{ $person['id'] }}" name="digits" inputmode="numeric" autocomplete="off" required></td>
                    </tr>
                </table>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('This is :name', ['name' => $person['name']]) }}"></li>
                    </ul>
                </div>
            </form>
            <form method="POST" action="{{ route('member.config.password-help.helping.leave', ['member' => $person['id']]) }}">
                @csrf
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Stop helping') }}"></li>
                    </ul>
                </div>
            </form>
        </x-classic.parts>
    @else
        <x-classic.parts id="member_config_password_helping_{{ $person['id'] }}" name="form" :title="__(':name asks you to help if they forget their password', ['name' => $person['name']])">
            <div class="block">{{ __('When they forget their password, they show or read you a number, and you enter it here.') }}</div>
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <form method="POST" action="{{ route('member.config.password-help.helping.accept', ['member' => $person['id']]) }}">
                            @csrf
                            <input type="submit" class="input_submit" value="{{ __('Agree to help') }}">
                        </form>
                    </li>
                    <li>
                        <form method="POST" action="{{ route('member.config.password-help.helping.leave', ['member' => $person['id']]) }}">
                            @csrf
                            <input type="submit" class="input_submit" value="{{ __('Decline to help') }}">
                        </form>
                    </li>
                </ul>
            </div>
        </x-classic.parts>
    @endif
@endforeach
