{{-- Claimed once per page, and ahead of the themed navbar list, where a <style> or <script> cannot sit as an item. --}}
@once('classic-notification-center-style')
    <style>
        .ncbuttonLink { text-decoration: none; }
        .notificationCenterFooter { display: block; padding: 7px; border-top: 1px solid #E6E6E6; text-align: right; font-size: 12px; }
        .notificationCenterRowLink { padding: 0; border: 0; background: none; font: inherit; color: inherit; text-align: left; cursor: pointer; }
    </style>
@endonce
@once('classic-notification-center-script')
    <script src="{{ versioned_asset('js/classic-notification-center.js') }}" defer></script>
@endonce
