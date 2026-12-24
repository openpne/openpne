@extends('layouts.classic')

@php($title = $group ? __('Edit %community%') : __('Create a %community%'))

@section('title', $title)

@section('content')
    {{-- OpenPNE 3 editSuccess.php serves both create and edit from one formCommunity box. --}}
    <x-classic.parts id="formCommunity" name="form" :title="$title">
        @if ($errors->any())
            <ul class="errorList">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif

        <form method="POST" action="{{ route('group.save', $group ? ['id' => $group->getKey()] : []) }}" enctype="multipart/form-data">
            @csrf
            <x-classic.required-notice />
            <table>
                <tr>
                    <th><label for="community_name">{{ __('Name') }} <x-classic.required-mark /></label></th>
                    <td><input type="text" class="input_text" id="community_name" name="name" value="{{ old('name', $group?->name) }}" maxlength="64" required></td>
                </tr>
                <tr>
                    <th><label for="community_community_category_id">{{ __('Category') }}</label></th>
                    <td>
                        <select id="community_community_category_id" name="group_category_id">
                            <option value="">{{ __('No category') }}</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->getKey() }}" @selected((int) old('group_category_id', $group?->group_category_id) === $category->getKey())>{{ $category->name }}</option>
                            @endforeach
                        </select>
                    </td>
                </tr>
                {{-- OpenPNE 3's two opCommunityTopicPlugin settings (community_config.yml
                     public_flag / topic_authority), radios as its form drew them. The wording is
                     the enums' — the same captions the community home prints. --}}
                <tr>
                    <th><label>{{ __('Authority to Read %Topic%') }} <x-classic.required-mark /></label></th>
                    <td>
                        <ul class="radio_list">
                            @foreach ($topicReadChoices as $choice)
                                <li><input type="radio" name="topic_read_access" value="{{ $choice['slug'] }}" id="community_config_public_flag_{{ $choice['op3Value'] }}" class="input_radio" @checked(old('topic_read_access', $group?->topic_read_access->slug() ?? 'everyone') === $choice['slug'])> <label for="community_config_public_flag_{{ $choice['op3Value'] }}">{{ __($choice['label']) }}</label></li>
                            @endforeach
                        </ul>
                    </td>
                </tr>
                <tr>
                    <th><label>{{ __('Authority to Create %Topic%') }} <x-classic.required-mark /></label></th>
                    <td>
                        <ul class="radio_list">
                            @foreach ($topicPostChoices as $choice)
                                <li><input type="radio" name="topic_post_authority" value="{{ $choice['slug'] }}" id="community_config_topic_authority_{{ $choice['op3Value'] }}" class="input_radio" @checked(old('topic_post_authority', $group?->topic_post_authority->slug() ?? 'members') === $choice['slug'])> <label for="community_config_topic_authority_{{ $choice['op3Value'] }}">{{ __($choice['label']) }}</label></li>
                            @endforeach
                        </ul>
                    </td>
                </tr>
                <tr>
                    <th><label>{{ __('Join policy') }} <x-classic.required-mark /></label></th>
                    <td>
                        <ul class="radio_list">
                            @foreach ($policies as $policy)
                                <li><input type="radio" name="register_policy" value="{{ $policy['slug'] }}" id="community_config_register_policy_{{ $policy['op3Value'] }}" class="input_radio" @checked(old('register_policy', $group?->register_policy?->slug() ?? $policies[0]['slug']) === $policy['slug'])> <label for="community_config_register_policy_{{ $policy['op3Value'] }}">{{ __($policy['label']) }}</label></li>
                            @endforeach
                        </ul>
                    </td>
                </tr>
                <tr>
                    <th><label for="community_config_description">{{ __('Description') }}</label></th>
                    <td><textarea id="community_config_description" name="description" rows="4" cols="30">{{ old('description', $group?->description) }}</textarea></td>
                </tr>
                {{-- CommunityConfigForm offered the choice only while the join-notice mail was enabled site-wide. --}}
                @if (app(\App\Mail\Template\MailTemplateService::class)->isEnabled(\App\Mail\Template\MailTemplate::GroupJoinNotice))
                <tr>
                    <th><label>{{ __('Receive a notice mail when member joined') }}</label></th>
                    <td>
                        {{-- OpenPNE 3 CommunityConfigForm's two-option radio (Receive / Don't Receive) with
                             its help line, under its field name is_send_pc_joinCommunity_mail in the ids; a radio is always submitted, so an unchecked state survives a
                             validation round-trip on its own. --}}
                        <ul class="radio_list">
                            @foreach ([1 => __('Receive'), 0 => __("Don't Receive")] as $value => $label)
                                <li><input type="radio" name="is_join_notification_enabled" value="{{ $value }}" id="community_config_is_send_pc_joinCommunity_mail_{{ $value }}" class="input_radio" @checked((int) old('is_join_notification_enabled', (int) ($group?->is_join_notification_enabled ?? true)) === $value)> <label for="community_config_is_send_pc_joinCommunity_mail_{{ $value }}">{{ $label }}</label></li>
                            @endforeach
                        </ul>
                        <div class="help">{{ __('Send a notice mail to administrator when new member joined the %community%.') }}</div>
                    </td>
                </tr>
                @endif
                <tr>
                    <th><label for="community_file_file">{{ __('Image') }}</label></th>
                    <td>
                        {{-- sfWidgetFormInputFileEditable with_delete: the current photo, the file input, then the delete checkbox. --}}
                        @if ($group?->image)
                            <a href="{{ $group->image->url() }}" target="_blank" rel="noopener"><img src="{{ $group->image->thumbnailUrl(120, 120) }}" alt="{{ __('Image') }}"></a><br>
                        @endif
                        <input type="file" class="input_file" id="community_file_file" name="image" accept="{{ image_upload_accept() }}">
                        @include('partials.classic-image-shrink')
                        @include('partials.classic-upload-limit', ['kind' => 'image'])
                        @if ($group?->image)
                            <br>
                            <input type="checkbox" class="input_file" id="community_file_file_delete" name="remove_image" value="1"> <label for="community_file_file_delete">{{ __('Delete') }}</label>
                        @endif
                        @error('image')<p class="error">{{ $message }}</p>@enderror
                    </td>
                </tr>
            </table>

            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ $group ? __('Save') : __('Create') }}"></li>
                    @if ($group)
                        <li><a href="{{ route('group.show', $group) }}">{{ __('Cancel') }}</a></li>
                    @endif
                </ul>
            </div>
        </form>
    </x-classic.parts>

    @if ($canDelete)
        {{-- OpenPNE 3 editSuccess.php's buttonBox kind, shown to the administrator only (a sub-admin
             may edit but not delete). The kind puts its form inside the operation li. --}}
        <x-classic.parts id="deleteForm" name="buttonBox" :title="__('Delete this %community%')">
            <div class="block">{{ __('This deletes the %community%. Tell its members in advance when you do.') }}</div>
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <form method="GET" action="{{ route('group.delete.show', $group) }}">
                            <input type="submit" class="input_submit" value="{{ __('Delete') }}">
                        </form>
                    </li>
                </ul>
            </div>
        </x-classic.parts>
    @endif
@endsection
