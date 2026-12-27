<tr>
    <th><label for="password_help_password">{{ __('New password') }}</label></th>
    <td>
        <input type="password" class="input_text" id="password_help_password" name="password" autocomplete="new-password" required>
        @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
    </td>
</tr>
<tr>
    <th><label for="password_help_password_confirmation">{{ __('New password (confirm)') }}</label></th>
    <td><input type="password" class="input_text" id="password_help_password_confirmation" name="password_confirmation" autocomplete="new-password" required></td>
</tr>
