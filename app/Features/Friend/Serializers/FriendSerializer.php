<?php

namespace App\Features\Friend\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Member;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class FriendSerializer
{
    /** @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool} */
    public static function member(Member $member): array
    {
        return MemberRefSerializer::ref($member);
    }

    /**
     * @param  LengthAwarePaginator<int, Member>  $paginator  received requests, loaded with the pivot's note
     * @return array{data: list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, note: string|null}>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function receivedPaginator(LengthAwarePaginator $paginator): array
    {
        return self::page($paginator, fn (Member $m) => self::member($m) + ['note' => $m->pivot?->note]);
    }

    /**
     * @param  LengthAwarePaginator<int, Member>  $paginator
     * @return array{data: list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    public static function paginator(LengthAwarePaginator $paginator): array
    {
        return self::page($paginator, [self::class, 'member']);
    }

    /**
     * @param  LengthAwarePaginator<int, Member>  $paginator
     * @return array{data: list<array<string, mixed>>, meta: array{currentPage: int, lastPage: int, perPage: int, total: int}}
     */
    private static function page(LengthAwarePaginator $paginator, callable $row): array
    {
        return [
            'data' => array_map($row, $paginator->items()),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
