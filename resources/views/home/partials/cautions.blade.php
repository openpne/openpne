{{-- A box of its own for the home cautions, on a home with no information box to hold them.
     OpenPNE 3 drew none there. --}}
@if ($cautions->isNotEmpty())
    <x-classic.parts name="informationBox">
        <div class="body">{{ $cautions }}</div>
    </x-classic.parts>
@endif
