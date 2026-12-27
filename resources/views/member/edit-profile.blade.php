@extends('layouts.classic')

@section('title', __('Edit Profile'))

@section('content')
    <x-classic.parts id="profileForm" name="form" :title="__('Edit Profile')">
        <form method="POST" action="{{ route('member.profile.update') }}">
            @csrf
            @if (\App\Features\Profile\AdministratorEdits::allowed())
                <p>{{ __('Administrators can change your %nickname% and profile items. You are told in your notifications when they do.') }}</p>
            @endif
            <x-classic.required-notice />
            <table>
                <tr>
                    <th><label for="member_name">{{ __('%nickname%') }} <x-classic.required-mark /></label></th>
                    <td>
                        <input type="text" class="input_text" id="member_name" name="name" value="{{ old('name', $member->name) }}" maxlength="255" autocomplete="nickname" required>
                        @error('name')<p class="error">{{ $message }}</p>@enderror
                    </td>
                </tr>

                @include('profile._fields')
            </table>

            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Update') }}"></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>
@endsection
