@extends('layouts.classic')

{{-- A null subject (legacy data) must stay the inline form: @section('title', null) would open a
     block buffer with no @endsection. --}}
@section('title', $view->message->subject ?? '')

@section('sidemenu')
    <x-message.sidemenu :current="$view->box" :linkCurrent="true" />
@endsection

@section('content')
    @php($openRoute = $view->box->openRoute())
    <div class="dparts messageDetailBox" id="message_show">
        <div class="parts">
            <div class="partsHeading"><h3>{{ __('Message') }}</h3></div>

            @if ($view->previousId || $view->nextId)
                <div class="block prevNextLinkLine">
                    @if ($view->previousId)
                        <p class="prev"><a href="{{ route($openRoute, ['message' => $view->previousId]) }}">{{ __('Previous') }}</a></p>
                    @endif
                    @if ($view->nextId)
                        <p class="next"><a href="{{ route($openRoute, ['message' => $view->nextId]) }}">{{ __('Next') }}</a></p>
                    @endif
                </div>
            @endif

            <table>
                <tr>
                    {{-- The photo cell spans the three rows, and only when there is exactly one
                         counterpart: a multi-recipient message (or a withdrawn one) shows none. --}}
                    @if (count($view->counterparties) === 1)
                        @php($only = $view->counterparties[0])
                        <td class="photo" rowspan="3"><a href="{{ route('member.profile.show', $only) }}"><x-classic.image :file="$only->avatarFile()" :size="76" :alt="$only->name" /></a></td>
                    @endif
                    <th>{{ $view->viewerIsSender ? __('Recipient') : __('Sender') }}</th>
                    <td>
                        <ul>
                            @forelse ($view->counterparties as $member)
                                <li><a href="{{ route('member.profile.show', $member) }}">{{ $member->name }}</a><x-classic.ai-mark :is-ai="$member->isAiAccount()" /></li>
                            @empty
                                <li>{{ __('%Withdrawn_member%') }}</li>
                            @endforelse
                        </ul>
                    </td>
                </tr>
                <tr>
                    <th>{{ __('Created At') }}</th>
                    <td>{{ \App\Support\LocalizedDate::dateTime($view->message->created_at) }}</td>
                </tr>
                <tr>
                    <th>{{ __('Subject') }}</th>
                    <td>{{ $view->message->subject }}</td>
                </tr>
            </table>

            @if ($view->message->files->isNotEmpty())
                @php($attachments = \App\Files\PostAttachments::partition($view->message->files))
                <div class="block">
                    @if ($attachments['images']->isNotEmpty())
                        <ul class="photo">
                            @foreach ($attachments['images'] as $image)
                                @continue($image->file === null)
                                <li>
                                    <a href="{{ $image->file->url() }}" target="_blank" rel="noopener">
                                        <img src="{{ $image->file->thumbnailUrl(120, 120) }}" alt="{{ __('Image') }} {{ $image->number }}">
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @include('group-topic._files', ['images' => $view->message->files])
                </div>
            @endif

            {{-- A message written as chat may be nothing but pictures, and a legacy row may carry
                 only a subject; neither has a paragraph to draw. --}}
            @if ($view->message->pictureSticker?->file)
                <div class="block">
                    <p class="text"><x-classic.picture-sticker :message="$view->message" /></p>
                </div>
            @elseif (trim((string) $view->message->body) !== '')
                <div class="block">
                    <p class="text"><x-user-text :value="$view->message->body" /></p>
                    <x-youtube-players :videos="\App\LinkCard\BodyAttachments::videos($view->message->body)" />
                </div>
            @endif

            @php($id = $view->message->getKey())
            <div class="operation">
                <ul class="moreInfo button">
                    @if ($view->box === \App\Features\DirectMessage\DirectMessageBox::Receive)
                        {{-- Reply is shown on a received message whose sender still exists. --}}
                        @if ($view->message->sender !== null)
                            <li><a href="{{ route('message.reply', ['message' => $id]) }}" class="input_submit">{{ __('Reply') }}</a></li>
                        @endif
                        <li>
                            <form method="POST" action="{{ route('message.receive.trash', ['message' => $id]) }}">
                                @csrf
                                <button type="submit" class="input_submit">{{ __('Delete') }}</button>
                            </form>
                        </li>
                    @elseif ($view->box === \App\Features\DirectMessage\DirectMessageBox::Sent)
                        <li>
                            <form method="POST" action="{{ route('message.send.trash', ['message' => $id]) }}">
                                @csrf
                                <button type="submit" class="input_submit">{{ __('Delete') }}</button>
                            </form>
                        </li>
                    @elseif ($view->box === \App\Features\DirectMessage\DirectMessageBox::Trash)
                        <li>
                            <form method="POST" action="{{ route('message.trash.restore', ['message' => $id]) }}">
                                @csrf
                                <button type="submit" class="input_submit">{{ __('Restore') }}</button>
                            </form>
                        </li>
                        <li><a href="{{ route('message.trash.purge.confirm', ['message' => $id]) }}" class="input_submit">{{ __('Delete permanently') }}</a></li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
@endsection
