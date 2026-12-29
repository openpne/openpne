<?php

declare(strict_types=1);

namespace App\Support;

/** How the text of the home notice is written (App\Support\HomeNotice). */
enum HomeNoticeFormat: string
{
    case Markdown = 'markdown';

    case Html = 'html';
}
