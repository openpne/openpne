{{-- Loads image-shrink-classic.ts for the file inputs of the including view, wherever in its markup this sits:
     the script goes to the end of the body. Renders nothing while the site has the shrink off. --}}
@once
    @php($classicImageUpload = \App\Files\ImageUploadPolicy::shared())
    @if ($classicImageUpload['shrink'] !== null)
        @push('scripts')
            <script type="application/json" id="classic-image-shrink-policy">@json($classicImageUpload)</script>
            @vite('resources/js/image-shrink-classic.ts')
        @endpush
    @endif
@endonce
