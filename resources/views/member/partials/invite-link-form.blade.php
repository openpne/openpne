{{-- Expects $days, $maxUses and $direct (whether the link registers without an address). Each id is written whole,
     as a site's custom CSS may name it. --}}
<form method="POST" action="{{ route('member.invite_link.store') }}">
    @csrf
    @if ($direct)
    <input type="hidden" name="without_email" value="1">
    @endif
    <table>
        <tr>
            <th><label for="{{ $direct ? 'direct_link_days' : 'invite_link_days' }}">{{ __('Link lasts') }}</label></th>
            <td>
                <select @if ($direct) id="direct_link_days" @else id="invite_link_days" @endif name="days">
                    @foreach ($days as $day)
                    <option value="{{ $day }}" @selected((string) old('days') === (string) $day)>{{ $day === 1 ? __('1 day') : __(':count days', ['count' => $day]) }}</option>
                    @endforeach
                </select>
                @error('days')<p class="error" role="alert">{{ $message }}</p>@enderror
            </td>
        </tr>
        <tr>
            <th><label for="{{ $direct ? 'direct_link_max_uses' : 'invite_link_max_uses' }}">{{ __('People who can use it') }}</label></th>
            <td>
                <select @if ($direct) id="direct_link_max_uses" @else id="invite_link_max_uses" @endif name="max_uses">
                    @foreach ($maxUses as $max)
                    <option value="{{ $max }}" @selected((string) old('max_uses') === (string) $max)>{{ $max === null ? __('No limit') : ($max === 1 ? __('1 person') : __(':count people', ['count' => $max])) }}</option>
                    @endforeach
                </select>
                @error('max_uses')<p class="error" role="alert">{{ $message }}</p>@enderror
            </td>
        </tr>
    </table>
    <div class="operation">
        <ul class="moreInfo button">
            <li><input type="submit" class="input_submit" value="{{ __('Make an invite link') }}"></li>
        </ul>
    </div>
</form>
