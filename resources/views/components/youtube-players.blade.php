@props(['videos'])
{{-- A link until pressed, so it still leads to the video with no script or in a column too narrow for the player
     (docs/internals/link-cards.md, "YouTube videos"). --}}
@if ($videos !== [])
    @once
        <style>
            .youtubeVideo { margin: 0.8em 0; container-type: inline-size; }
            .youtubeVideo > a { display: table; table-layout: fixed; width: 100%; border: 1px solid #DDDDDD; border-radius: 4px; overflow: hidden; background: #FFFFFF; text-decoration: none; color: inherit; }
            .youtubeVideo > a:hover { background: #F7F7F7; }
            .youtubeVideoThumb { display: table-cell; width: 128px; padding: 0.6em 0 0.6em 0.6em; vertical-align: top; }
            .youtubeVideoPicture { position: relative; display: block; width: 128px; height: 72px; border-radius: 3px; overflow: hidden; background: #222222; text-align: center; line-height: 72px; }
            .youtubeVideoPicture img { position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; }
            .youtubeVideoMark { position: relative; display: inline-block; width: 36px; height: 36px; line-height: 36px; vertical-align: middle; border-radius: 50%; background: rgba(0, 0, 0, 0.7); color: #FFFFFF; font-size: 16px; }
            .youtubeVideoText { display: table-cell; padding: 0.6em 0.8em; vertical-align: top; }
            .youtubeVideoDomain,
            .youtubeVideoTitle,
            .youtubeVideoAction { display: block; overflow: hidden; overflow-wrap: anywhere; }
            .youtubeVideoDomain { font-size: 0.8em; color: #767676; margin: 0 0 0.3em; white-space: nowrap; text-overflow: ellipsis; }
            .youtubeVideoTitle { font-weight: bold; margin: 0 0 0.3em; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
            .youtubeVideoAction { font-size: 0.9em; }
            @container (max-width: 300px) {
                .youtubeVideo > a, .youtubeVideoThumb, .youtubeVideoText { display: block; }
                .youtubeVideoThumb { width: auto; padding: 0.6em 0.6em 0; }
            }
            .youtubeVideoPlayer { position: relative; width: 100%; aspect-ratio: 16 / 9; min-height: 200px; background: #000000; border-radius: 4px; overflow: hidden; }
            .youtubeVideoPlayer iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0; }
        </style>
    @endonce
    @foreach ($videos as $video)
        @php($title = $video['title'] ?? $video['source'])
        <div class="youtubeVideo">
            <a href="{{ $video['url'] }}"{!! \App\Support\LinkTarget::of($video['url'])->attributes() !!}
                aria-label="{{ __('Open the YouTube video: :title', ['title' => $title]) }}"
                data-youtube-id="{{ $video['id'] }}" data-youtube-start="{{ $video['start'] }}" data-youtube-title="{{ $title }}">
                <span class="youtubeVideoThumb" aria-hidden="true"><span class="youtubeVideoPicture">
                    <img src="{{ \App\LinkCard\YoutubeVideo::thumbnailUrl($video['id']) }}" alt="" loading="lazy" referrerpolicy="no-referrer">
                    <span class="youtubeVideoMark">&#9654;</span>
                </span></span>
                <span class="youtubeVideoText">
                    <span class="youtubeVideoDomain">youtube.com</span>
                    <span class="youtubeVideoTitle">{{ $title }}</span>
                    <span class="youtubeVideoAction">&#9654; {{ __('Open video') }}</span>
                </span>
            </a>
        </div>
    @endforeach
@endif
