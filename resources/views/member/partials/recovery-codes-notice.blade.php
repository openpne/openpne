<x-classic.parts id="member_config_recovery_codes_notice" name="box" :title="__('Recovery codes')">
    <div class="body">
        <p class="error">{{ $message }}</p>
        <p><a href="{{ route('member.config', ['category' => \App\Features\Member\MemberConfigCategory::RecoveryCodes->value]) }}">{{ $action }}</a></p>
    </div>
</x-classic.parts>
