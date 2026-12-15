@props(['videos'])
{{-- A link until pressed, so it still leads to the video with no script or in a column too narrow for the player
     (docs/internals/link-cards.md, "YouTube videos"). --}}
@if ($videos !== [])
    @once
        <style>
            .youtubeVideo { margin: 0.8em 0; container-type: inline-size; }
            .youtubeVideo > a { position: relative; display: block; width: 100%; aspect-ratio: 16 / 9; border-radius: 4px; overflow: hidden; background: #000000; color: #EEEEEE; text-decoration: none; }
            .youtubeVideoPicture { position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; }
            .youtubeVideoTitle { position: absolute; top: 0; left: 0; right: 0; padding: 0.8em 1em 2em; background: linear-gradient(180deg, rgba(0, 0, 0, 0.67), rgba(0, 0, 0, 0)); text-shadow: 0 0 2px rgba(0, 0, 0, 0.5); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .youtubeVideo > a:hover .youtubeVideoTitle { color: #FFFFFF; }
            .youtubeVideoMark { position: absolute; top: 50%; left: 50%; width: 68px; height: 48px; margin: -24px 0 0 -34px; filter: grayscale(100%); }
            .youtubeVideo > a:hover .youtubeVideoMark,
            .youtubeVideo > a:focus .youtubeVideoMark { filter: none; }
            /* A theme's inset focus outline would sit under the picture. */
            .youtubeVideo > a:focus { outline-offset: 2px; }
            .youtubeVideo > .youtubeVideoPlayer { position: relative; width: 100%; border: 0; aspect-ratio: 16 / 9; min-height: 200px; background: #000000; border-radius: 4px; overflow: hidden; }
            .youtubeVideoPlayer iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0; }
            @container (min-width: 200px) { .youtubeVideo > a { min-height: 200px; } }
        </style>
    @endonce
    @foreach ($videos as $video)
        @php($title = $video['title'] ?? $video['source'])
        <div class="youtubeVideo">
            <a href="{{ $video['url'] }}"{!! \App\Support\LinkTarget::of($video['url'])->attributes() !!}
                aria-label="{{ __('Open the YouTube video: :title', ['title' => $title]) }}"
                data-youtube-id="{{ $video['id'] }}" data-youtube-start="{{ $video['start'] }}" data-youtube-title="{{ $title }}">
                <img class="youtubeVideoPicture" src="{{ \App\LinkCard\YoutubeVideo::thumbnailUrl($video['id']) }}" alt="" loading="lazy" referrerpolicy="no-referrer">
                @if ($video['title'] !== null)
                    <span class="youtubeVideoTitle" aria-hidden="true">{{ $video['title'] }}</span>
                @endif
                <svg class="youtubeVideoMark" viewBox="0 0 68 48" aria-hidden="true"><path d="M66.52 7.74c-.78-2.93-2.49-5.41-5.42-6.19C55.79.13 34 0 34 0S12.21.13 6.9 1.55c-2.93.78-4.63 3.26-5.42 6.19C.06 13.05 0 24 0 24s.06 10.95 1.48 16.26c.78 2.93 2.49 5.41 5.42 6.19C12.21 47.87 34 48 34 48s21.79-.13 27.1-1.55c2.93-.78 4.64-3.26 5.42-6.19C67.94 34.95 68 24 68 24s-.06-10.95-1.48-16.26z" fill="red"/><path d="M45 24 27 14v20" fill="white"/></svg>
            </a>
        </div>
    @endforeach
@endif
