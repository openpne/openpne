{{-- A window of one row's replies, served as a fragment when the reader asks for the earlier or later
     comments. The rows the page would have drawn, and nothing around them. --}}
@foreach ($replies as $reply)
    @include('timeline._reply', ['reply' => $reply])
@endforeach
