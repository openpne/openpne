{{-- $name of icons.json, lucide's drawings as lucide-react prints them; $class, and $weight for one that is not 2. --}}
@php($drawings = once(fn (): array => json_decode((string) file_get_contents(resource_path('views/first-screen/icons.json')), true)))
<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="{{ $weight ?? 2 }}" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="{{ $class }}">{!! $drawings[$name] !!}</svg>
