@php($e = $event ?? null)
<tr>
    <th><label for="community_event_name">{{ __('Title') }} <x-classic.required-mark /></label></th>
    <td>
        <input type="text" class="input_text" id="community_event_name" name="name" value="{{ old('name', $e?->name) }}" required>
        @error('name')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
<tr>
    <th><label for="community_event_body">{{ __('Body') }} <x-classic.required-mark /></label></th>
    <td>
        <textarea id="community_event_body" name="body" rows="4" cols="30" required>{{ old('body', $e?->body) }}</textarea>
        @error('body')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
@include('compose._format-toggle', ['format' => $e?->format])
<tr>
    <th><label for="community_event_open_date">{{ __('Open date') }} <x-classic.required-mark /></label></th>
    <td>
        {{-- A native date input, kept on purpose; OpenPNE 3 drew a year input with month / day selects. --}}
        <input type="date" class="input_text" id="community_event_open_date" name="open_date" value="{{ old('open_date', $e?->open_date?->format('Y-m-d')) }}" required>
        <label for="community_event_open_time">{{ __('Start time') }}</label>
        <input type="time" class="input_text" id="community_event_open_time" name="open_time" value="{{ old('open_time', $e?->open_time) }}">
        @error('open_date')<p class="error">{{ $message }}</p>@enderror
        @error('open_time')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
<tr>
    <th><label for="community_event_open_date_comment">{{ __('Open date comment') }}</label></th>
    <td>
        <input type="text" class="input_text" id="community_event_open_date_comment" name="open_date_comment" value="{{ old('open_date_comment', $e?->open_date_comment) }}">
        @error('open_date_comment')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
<tr>
    <th><label for="community_event_area">{{ __('Area') }} <x-classic.required-mark /></label></th>
    <td>
        <input type="text" class="input_text" id="community_event_area" name="area" value="{{ old('area', $e?->area) }}" required>
        @error('area')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
<tr>
    <th><label for="community_event_application_deadline">{{ __('Application deadline') }}</label></th>
    <td>
        <input type="date" class="input_text" id="community_event_application_deadline" name="application_deadline" value="{{ old('application_deadline', $e?->application_deadline?->format('Y-m-d')) }}">
        @error('application_deadline')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
{{-- With slots, which only Modern's form writes, the event has no capacity of its own. --}}
@if ($e === null || $e->slots->isEmpty())
<tr>
    <th><label for="community_event_capacity">{{ __('Capacity') }}</label></th>
    <td>
        <input type="number" class="input_text" id="community_event_capacity" name="capacity" value="{{ old('capacity', $e?->capacity) }}" min="0">
        @error('capacity')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
@endif
{{-- OpenPNE 3 had no waiting list. --}}
<tr>
    <th>{{ __('Waiting list') }}</th>
    <td>
        <input type="hidden" name="accepts_waiting" value="0">
        <label><input type="checkbox" class="input_checkbox" name="accepts_waiting" value="1" @checked(old('accepts_waiting', $e->accepts_waiting ?? true))> {{ __('Let members wait for a place when it is full') }}</label>
        @error('accepts_waiting')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
