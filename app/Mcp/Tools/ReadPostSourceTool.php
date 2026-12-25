<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Attributes\AsMember;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-post-source')]
#[Title('Read your own post as you wrote it')]
#[Description('The title and the body of a post of your own exactly as they are stored, markup included, which is what edit-post takes back. The other reading tools give the body with its formatting taken out.')]
#[IsReadOnly]
#[AsMember]
class ReadPostSourceTool extends OwnPostTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        [$kind, $id] = $this->named($request);
        $post = self::editable($this->member($request), $kind, $id);

        return $post === null ? $this->refused() : Response::structured(['post' => self::source($kind, $post)]);
    }
}
