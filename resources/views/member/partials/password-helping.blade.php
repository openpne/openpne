@foreach ($passwordHelpers['helping'] as $person)
    @if ($person['accepted'])
        <x-classic.parts id="member_config_password_helping_{{ $person['id'] }}" name="form" :title="__('If :name forgets their password', ['name' => $person['name']])">
            <div class="block">
                {{ __('Meet or call :name. On the login page they open :path, and read you the number they see.', ['name' => $person['name'], 'path' => $passwordHelpers['path']]) }}
                {{ __('If the number came in a message, it may not be from them.') }}
                {{ __('If it is refused, ask them whether the name they typed is the one shown here too.') }}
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
