@php(['mayHaveHelpers' => $mayHaveHelpers, 'held' => $held, 'helpers' => $helpers, 'candidates' => $candidates] = $passwordHelpers)
@if ($mayHaveHelpers)
    <x-classic.parts id="member_config_password_helpers" name="form" :title="__('Who helps you')">
        <div class="block">{{ __('A %friend% who can let you set a new password if you forget it. Only choose someone you trust completely: helping you means they could also sign in as you.') }} {{ __('They see the name you sign in with.') }}</div>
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
                                <a href="{{ route('member.reauth.show', ['purpose' => 'password-helper-remove', 'subject' => $helper['id']]) }}">{{ __('Stop having :name help', ['name' => $helper['name']]) }}</a>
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
