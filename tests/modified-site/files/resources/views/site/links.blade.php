@extends('layouts.classic')

@section('title', 'Our links')

@section('content')
    <x-classic.parts id="site_links" name="box" title="Our links">
        <div class="block">
            <ul>
                @foreach ($links as $link)
                    <li><a href="{{ $link->url }}">{{ $link->title }}</a></li>
                @endforeach
            </ul>
        </div>
    </x-classic.parts>
@endsection
