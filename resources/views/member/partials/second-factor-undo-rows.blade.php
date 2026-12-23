<table>
    @foreach ($rows as $registration)
        <tr>
            <th>{{ $registration['label'] }}</th>
            <td>
                {{ __('Registered: :date', ['date' => $registration['at']]) }}<br>
                {{ __('Registered from: :device', ['device' => $registration['device']]) }}
            </td>
        </tr>
    @endforeach
</table>
