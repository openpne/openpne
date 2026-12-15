@props(['videos'])
{{-- A link until pressed, so it still leads to the video with no script or in a column too narrow for the player
     (docs/internals/link-cards.md, "YouTube videos"). --}}
@if ($videos !== [])
    @once
        <style>
            .youtubeVideo { margin: 0.8em 0; }
            .youtubeVideo > a { display: flex; flex-wrap: wrap; border: 1px solid #DDDDDD; border-radius: 4px; overflow: hidden; background: #FFFFFF; text-decoration: none; color: inherit; }
            .youtubeVideo > a:hover { background: #F7F7F7; }
            .youtubeVideoThumb { display: block; flex: 0 1 auto; min-width: 0; padding: 0.6em 0 0.6em 0.6em; }
            .youtubeVideoPicture { position: relative; display: flex; align-items: center; justify-content: center; width: 128px; max-width: 100%; aspect-ratio: 16 / 9; border-radius: 3px; overflow: hidden; background: #222222; }
            .youtubeVideoPicture img { position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; }
            .youtubeVideoMark { position: relative; display: inline-block; width: 36px; height: 36px; line-height: 36px; text-align: center; border-radius: 50%; background: rgba(0, 0, 0, 0.7); color: #FFFFFF; font-size: 16px; }
            .youtubeVideoText { display: block; flex: 1 1 160px; min-width: 0; padding: 0.6em 0.8em; }
            .youtubeVideoDomain,
            .youtubeVideoTitle,
            .youtubeVideoAction { display: block; overflow: hidden; overflow-wrap: anywhere; }
            .youtubeVideoDomain { font-size: 0.8em; color: #767676; margin: 0 0 0.3em; white-space: nowrap; text-overflow: ellipsis; }
            .youtubeVideoTitle { font-weight: bold; margin: 0 0 0.3em; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
            .youtubeVideoAction { font-size: 0.9em; }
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
