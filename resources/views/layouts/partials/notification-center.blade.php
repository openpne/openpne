{{-- OpenPNE 3's `#notificationCenter` (`_header.php`), secure pages only: one sprite of three
     icons — envelope, members, at-sign — each carrying the number waiting behind it.

     The sprite is one control, not three. OpenPNE 3 bound a single click to `.ncbutton` and opened
     this panel in place; the icons never navigated and the badges were never targets. Splitting it
     into three links reads right and behaves wrong, which for a surface whose only audience already
     knows the original is worse than an unfamiliar control — so the panel is what we restore, and
     `.ncbutton` goes back to being what it is in OpenPNE 3: the click hook (no stylesheet, here or
     there, ever matched it).

     Without JavaScript the trigger stays an ordinary link to the feed, so the control is never
     dead; the script cancels that and opens the panel instead. Rows arrive on first open, as
     OpenPNE 3's did, so a page whose panel is never opened pays nothing for it.

     Resolved from the member guard rather than the default one: the Classic shell also renders
     for a guest (a web-public profile) and for an error page, where there is nobody to count for. --}}
@php
    $ncViewer = request()->user('member');
    $ncCounts = $ncViewer instanceof \App\Models\Member
        ? app(\App\Features\Notifications\NotificationCenterCounts::class)->for($ncViewer)
        : null;
@endphp
@if ($ncCounts !== null)
    {{-- OpenPNE 3's rows were plain divs it made clickable with script; ours submit, so the row
         button has to stop looking like one (class selectors, so a site can outrank them). --}}
    @include('layouts.partials.notification-center-assets')
    @php($ncThemed = classic_theme() !== null)
    <{{ $ncThemed ? 'li' : 'div' }} id="notificationCenter">
        <a href="{{ route('notifications.index') }}" class="{{ $ncThemed ? 'ncbutton ncbuttonLink' : 'ncbuttonLink' }}" aria-label="{{ __('Notification Center') }}"
           aria-expanded="false" aria-controls="notificationCenterDetail"
           data-notification-center-url="{{ route('notifications.center') }}"
           data-notification-center-counts-url="{{ route('notifications.center.counts') }}">
            @if ($ncThemed)
                <i class="fa fa-envelope-o"></i>
                <i class="fa fa-users"></i>
                <b>@</b>
            @else
                <img class="ncbutton" src="{{ asset('images/NOTIFY_CENTER.png') }}" width="92" height="32" alt="">
            @endif
        </a>
        <div id="notificationCenterDetail"@if ($ncThemed) class="alert alert-block"@endif>
            <div id="notificationCenterDetailHeader">{{ __('Notification Center') }}</div>
            <div id="notificationCenterLoading"><img src="{{ asset('images/ajax-loader.gif') }}" alt=""></div>
            <div id="notificationCenterError">{{ __('There is no new notification.') }}</div>
            {{-- OpenPNE 4's own: the badges count past the panel's rows, and with script on the trigger opens
                 the panel instead of the feed, so this is the visible way to the rest and to mark-all-read. --}}
            <div class="notificationCenterFooter"><a href="{{ route('notifications.index') }}">{{ __('View all notifications') }}</a></div>
        </div>
        {{-- A badge is absent at zero, as OpenPNE 3's was. It counts past the panel's 20 rows, so it
             clamps at 99+ (as the Modern bell does) to stay within the two digits the skin sizes it for. --}}
        @foreach (\App\Features\Notifications\NotificationCenterCategory::cases() as $ncCategory)
            @php($ncCount = $ncCounts[$ncCategory->value] ?? 0)
            @if ($ncCount > 0)
                <span id="{{ $ncCategory->badgeId() }}">{{ $ncCount > 99 ? '99+' : $ncCount }}</span>
            @endif
        @endforeach
    </{{ $ncThemed ? 'li' : 'div' }}>
@endif
