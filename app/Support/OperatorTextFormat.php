<?php

declare(strict_types=1);

namespace App\Support;

/** How a text of an administrator is written (App\Support\OperatorText). */
enum OperatorTextFormat: string
{
    case Markdown = 'markdown';

    case Html = 'html';
}
