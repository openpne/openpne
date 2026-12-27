{{--
    The phone's frame as AppShell, TopNav and BottomNav draw it, there until React puts its own in its place. The class
    names are theirs: change both together. What answers only with the scripts is paler until then.

    $opensAt: 'foot' for a conversation, 'cut' for one whose upper rows are left out, 'top' for any other page.
    $props, $path; $name for the header, $find for its search, $bell for a talk's own notifications; the slot is the
    page, $foot what stands on the tabs.
--}}
@php($tabs = \App\Support\FirstScreenTabs::of($props, $path))
@php($unread = $props['unread']['notifications'] ?? 0)
<div data-first-screen class="fixed inset-0 flex flex-col bg-background [--modern-top-offset:calc(3rem+4px+env(safe-area-inset-top))] [--modern-bottom-offset:calc(3.625rem+1px+env(safe-area-inset-bottom))] lg:hidden">
    <header class="relative flex h-(--modern-top-offset) shrink-0 items-center gap-2 border-b border-transparent bg-background pr-safe-3 pl-safe-3 pt-safe-1">
        <div class="grid min-w-0 flex-1 grid-cols-[minmax(min-content,1fr)_minmax(0,auto)_minmax(min-content,1fr)] items-center gap-2">
            <div class="grid min-w-11 items-center justify-items-start *:[grid-area:1/1]">
                <a href="/" data-look="logo" aria-label="{{ __('Home') }}" class="flex min-h-12 shrink-0 items-center gap-2 justify-self-start">@include('first-screen.logo', ['logo' => $props['snsLogo'], 'name' => $props['name']])</a>
            </div>
            <span class="flex min-h-11 min-w-0 items-center justify-center gap-1 px-1 text-base font-semibold text-foreground">
                <span class="min-w-0 truncate">{{ $name }}</span>
                @include('first-screen.icon', ['name' => 'chevron-down', 'class' => 'size-4 shrink-0 opacity-50'])
            </span>
            <div class="flex min-w-11 justify-end">
                @isset($bell)
                <span aria-hidden="true" class="-ml-1 inline-flex size-12 shrink-0 items-center justify-center rounded-full text-muted-foreground opacity-50">@include('first-screen.icon', ['name' => $bell, 'class' => 'size-6'])</span>
                @endisset
                @isset($find)
                <a href="{{ $find['href'] }}" aria-label="{{ $find['label'] }}" class="-ml-1 inline-flex size-12 shrink-0 items-center justify-center rounded-full text-muted-foreground">@include('first-screen.icon', ['name' => 'search', 'class' => 'size-6'])</a>
                @endisset
                <span aria-hidden="true" class="-mr-1 inline-flex size-12 shrink-0 flex-col items-center justify-center gap-0.5 rounded-full text-muted-foreground opacity-50">
                    <span class="relative inline-flex">
                        @include('first-screen.icon', ['name' => 'menu', 'class' => 'size-6'])
                        @if ($unread > 0 && ! in_array('notifications', array_column($tabs, 'id'), true))<span class="absolute -top-1 -right-1 size-2 rounded-full bg-selected"></span>@endif
                    </span>
                    <span class="text-2xs leading-none">{{ __('Menu') }}</span>
                </span>
            </div>
        </div>
        <span aria-hidden="true" class="absolute inset-x-0 top-safe h-1 bg-(--site-color)" style="--site-color: {{ $props['snsLogo']['color'] }}"></span>
    </header>
    {{-- As tall as the page, or cut where the screen is shorter: a conversation at its top, as it opens at its foot. --}}
    <main class="flex min-h-0 flex-col overflow-hidden {{ ['foot' => 'justify-end', 'cut' => 'flex-1 justify-end', 'top' => 'flex-1'][$opensAt] }}">
        <div class="mx-auto w-full max-w-[45rem] shrink-0 {{ $opensAt === 'foot' ? '' : 'flex min-h-full flex-col' }}">
            {{ $slot }}
        </div>
    </main>
    {{ $foot ?? '' }}
    <nav aria-label="{{ __('Navigation') }}" class="mt-auto shrink-0 border-t border-border bg-background pr-safe pb-safe pl-safe">
        <ul class="flex h-[3.625rem] items-stretch">
            @foreach ($tabs as $tab)
            <li data-look="bar:{{ $tab['id'] }}" class="min-w-0 flex-1">
                <a href="{{ $tab['href'] }}"{!! $tab['link'] && ! str_starts_with($tab['href'], '/') ? \App\Support\LinkTarget::of($tab['href'])->attributes() : '' !!} @if ($tab['active']) aria-current="page" @endif class="flex size-full flex-col items-center justify-center gap-1 {{ $tab['active'] ? 'text-foreground' : 'text-muted-foreground' }}">
                    <span class="relative inline-flex">
                        @include('first-screen.icon', ['name' => $tab['icon'], 'weight' => $tab['active'] ? 2.25 : 2, 'class' => 'size-6'])
                        @if ($tab['id'] === 'notifications' && $unread > 0)<span aria-hidden="true" class="absolute -top-1 -right-1 size-2 rounded-full bg-selected"></span>@endif
                    </span>
                    <span class="max-w-full truncate text-2xs leading-none max-[359px]:tracking-tighter">{{ $tab['label'] }}</span>
                </a>
            </li>
            @endforeach
        </ul>
    </nav>
</div>
