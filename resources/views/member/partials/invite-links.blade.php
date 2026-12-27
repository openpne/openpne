{{-- The viewer's own links that still work. Expects $links. --}}
@if ($links->isNotEmpty())
<table>
    @foreach ($links as $link)
    <tr>
        <td>
            <input type="text" class="input_text" size="60" value="{{ $link->url() }}" readonly aria-label="{{ __('Invite link') }}">
            @if ($link->without_email)
            <p><img src="{{ \App\Support\QrImage::dataUri($link->url()) }}" alt="{{ __('QR code of the invite link') }}" width="128" height="128"></p>
            <p>{{ __('Scan it with the phone or tablet of the person you invite.') }}</p>
            @endif
            <p>
                {{ __('Expires :time', ['time' => \App\Support\LocalizedDate::dateTime($link->expires_at)]) }} ·
                {{ $link->max_uses === null ? __('Registered: :uses', ['uses' => $link->uses]) : __('Registered: :uses of :max', ['uses' => $link->uses, 'max' => $link->max_uses]) }}
            </p>
            <form method="POST" action="{{ route('member.invite_link.destroy', ['inviteLink' => $link->id]) }}">
                @csrf
                <input type="submit" class="input_submit" value="{{ __('Stop') }}">
            </form>
        </td>
    </tr>
    @endforeach
</table>
@endif
