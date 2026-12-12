{{-- OpenPNE 3's optional message row: the field keeps its form's name and id. --}}
<tr>
    <th><label for="{{ $form }}_message">{{ __('Short note (optional)') }}</label></th>
    <td>
        <textarea id="{{ $form }}_message" name="{{ $form }}[message]" rows="4" cols="30">{{ old($form.'.message') }}</textarea>
        @error($form.'.message')<p class="error">{{ $message }}</p>@enderror
    </td>
</tr>
