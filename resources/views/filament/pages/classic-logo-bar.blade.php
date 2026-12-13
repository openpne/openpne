{{-- One Classic header bar for the Theme page's logo preview, linked in the same order as layouts/classic.blade.php. --}}
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
@if ($theme === null)
<link rel="stylesheet" href="{{ versioned_asset('opSkinBasicPlugin/css/main.css') }}">
@endif
@include('layouts.partials.classic-logo-style', ['logoUrl' => $logoUrl, 'theme' => $theme])
@if ($customCssUrl !== null)
<link rel="stylesheet" href="{{ $customCssUrl }}">
@endif
@if ($theme !== null)
@foreach ($theme->stylesheetUrls() as $themeCssUrl)
<link rel="stylesheet" href="{{ $themeCssUrl }}">
@endforeach
@endif
<style>html,body{margin:0;overflow:hidden}</style>
</head>
<body>
<div id="Body"><div id="Container">
@if ($theme === null)
<div id="Header"><div id="HeaderContainer"><h1 id="logo"><a>{{ $snsName }}</a></h1></div></div>
@else
<div id="Header" class="navbar{{ $inverse ? ' navbar-inverse' : '' }}"><div id="HeaderContainer" class="navbar-inner"><div class="container"><a class="brand">@if ($logoUrl !== null)<img src="{{ $logoUrl }}" alt="" class="brand-logo">@endif{{ $snsName }}</a></div></div></div>
@endif
</div></div>
</body>
</html>
