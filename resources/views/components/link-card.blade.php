@props(['record'])
{{-- The reader is resolved here rather than passed in by nine templates: a view is the one layer
     that may ask who is looking, and a card of one of this site's own pages is built against them. --}}
@php($viewer = auth()->user())
<x-classic.body-attachments :attached="\App\LinkCard\BodyAttachments::for($record, $viewer instanceof \App\Models\Member ? $viewer : null)" />
