{{-- OpenPNE 3's optional message row: the field keeps its form's name and id. A draft comes back
     only to the form for the same destination ($for). --}}
<tr>
    <th><label for="{{ $form }}_message">{{ __('Short note (optional)') }}</label></th>
    <td>
        <input type="hidden" name="{{ $form }}[for]" value="{{ $for }}">
        <textarea id="{{ $form }}_message" name="{{ $form }}[message]" rows="4" cols="30">{{ (string) old($form.'.for') === (string) $for ? old($form.'.message') : '' }}</textarea>
        @error($form.'.message')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
