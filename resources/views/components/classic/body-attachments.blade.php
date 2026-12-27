{{-- What BodyAttachments::for() gives to stand under a body. --}}
@props(['attached'])
<x-classic.link-card-box :card="$attached['linkCard']" :control="$attached['linkCardControl']" />
<x-youtube-players :videos="$attached['videos']" />
@foreach (array_filter([$attached['poll'], $attached['linkedPoll']]) as $poll)
    <x-classic.poll :poll="$poll" />
@endforeach
