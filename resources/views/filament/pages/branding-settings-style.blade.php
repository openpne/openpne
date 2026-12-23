{{-- Filament previews every picture on near-black, where a dark transparent logo cannot be seen. Each one
     stands on the ground its screen has instead; the dark one is Modern's --background (resources/css/app.css). --}}
<style>
    [data-preview-ground] { --preview-ground: #fff; --preview-ink: #44403c; }
    [data-preview-ground='dark'] { --preview-ground: oklch(0.17 0.004 83); --preview-ink: #e7e5e4; }
    [data-preview-ground] .filepond--item-panel,
    [data-preview-ground] .filepond--image-preview { background: var(--preview-ground); }
    [data-preview-ground] .filepond--image-preview-overlay-idle,
    [data-preview-ground] .filepond--image-preview-overlay-success { display: none; }
    [data-preview-ground] .filepond--file { color: var(--preview-ink); }
    [data-preview-ground] .filepond--file-info,
    [data-preview-ground] [data-filepond-item-state='processing-complete'] .filepond--file-status { visibility: hidden; }
</style>
