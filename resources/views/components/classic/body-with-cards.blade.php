{{-- A long body with its cards, each at its own line where a line is only a URL
     (docs/internals/link-cards.md, "Several cards in a long body"). `paragraph` puts text that brings no blocks in a p. --}}
@props(['record', 'paragraph' => false])
@php($viewer = auth()->user())
@php($attached = \App\LinkCard\BodyAttachments::for($record, $viewer instanceof \App\Models\Member ? $viewer : null))
@php($isMarkdown = $record->format === \App\Support\BodyFormat::Markdown)
@php($inParagraph = $paragraph && ! $isMarkdown)
@if ($attached['bodyParts'] === null)
    @if ($inParagraph)
        <p class="text"><x-user-text :value="$record->body" :format="$record->format" /></p>
    @else
        <x-user-text :value="$record->body" :format="$record->format" />
    @endif
@else
    @foreach ($attached['bodyParts'] as $part)
        {{-- The card links to what its line does, so the line is there only while the card is not. --}}
        @if ($part['linkCard'] === null && ($part['body'] !== '' || $part['bodyHtml'] !== null))
            {{-- The renderer's own output, cut (BodyParts). --}}
            @php($html = $part['bodyHtml'] ?? \App\Support\BodyRenderer::render($part['body'], \App\Support\BodyFormat::Plain)->toHtml())
            @if ($isMarkdown)
                <div class="markdownBody">{!! $html !!}</div>
            @elseif ($inParagraph)
                <p class="text">{!! $html !!}</p>
            @else
                <div class="bodyPart" style="border-top: none">{!! $html !!}</div>
            @endif
        @endif
        <x-classic.body-attachments :attached="$part + ['poll' => null]" />
    @endforeach
@endif
<x-classic.body-attachments :attached="$attached" />
