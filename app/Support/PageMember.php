<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * The member a page was drawn for, which the page names in every request that changes something
 * (docs/internals/security.md, "A page drawn for another member").
 */
final class PageMember
{
    /** Sent by the Modern client and by the scripts of Classic. */
    public const HEADER = 'X-Page-Member';

    /** Printed by `@csrf` into every form a Blade page carries. */
    public const FIELD = '_page_member';

    /** Null for a guest, whose page names nobody. */
    public static function id(): ?int
    {
        $id = request()->user('member')?->getKey();

        return $id === null ? null : (int) $id;
    }

    public static function field(): HtmlString
    {
        $id = self::id();

        return new HtmlString($id === null ? '' : '<input type="hidden" name="'.self::FIELD.'" value="'.$id.'" autocomplete="off">');
    }
}
