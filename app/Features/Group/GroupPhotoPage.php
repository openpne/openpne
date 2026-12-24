<?php

declare(strict_types=1);

namespace App\Features\Group;

use Illuminate\Database\Eloquent\Model;

final readonly class GroupPhotoPage
{
    /** @param  list<array{source: GroupPhotoSource, post: Model}>  $posts  newest first, `images.file` loaded */
    public function __construct(public array $posts, public ?GroupPhotoCursor $older) {}
}
