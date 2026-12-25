<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\Stickers\WordSticker;
use App\Mcp\Attributes\AsMember;
use App\Models\Group;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-stickers')]
#[Title('List the stickers')]
#[Description('What send-sticker can send: the pictures the site offers, by name, and the looks that short words can be drawn in. With group_id also the pictures of that group, which can be sent only in its talk and under its topics and events.')]
#[IsReadOnly]
#[AsMember]
class ListStickersTool extends McpTool
{
    protected const REFUSED = 'No such group — or it is not yours to read.';

    public function features(): array
    {
        return [Feature::Stickers];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);
        $id = $request->validate(['group_id' => ['sometimes', 'integer', 'min:1']])['group_id'] ?? null;

        // The gate of the picture files themselves (FilePolicy).
        $group = $id === null || ! Feature::Group->enabled() ? null : Group::find((int) $id);
        if ($id !== null && ($group === null || ! GroupTalkAccess::canView($group, $member))) {
            return $this->refused();
        }

        $offered = $this->inLanguageOf($member, fn (): ?array => WordSticker::offered($group));
        $named = static fn (array $picture): array => ['pictureId' => $picture['id'], 'name' => $picture['name']];

        return Response::structured([
            'pictures' => array_map($named, $offered['pictures']['site'] ?? []),
            'groupPictures' => array_map($named, $offered['pictures']['group'] ?? []),
            'looks' => $offered['looks'] ?? [],
            'suggestedWords' => $offered['words'] ?? [],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['group_id' => $schema->integer()->min(1)->description('A group whose own pictures to list as well.')];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        $pictures = fn (): Type => $schema->array()->items($schema->object([
            'pictureId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
        ]))->required();

        return [
            'pictures' => $pictures()->description('The site\'s, which can be sent anywhere.'),
            'groupPictures' => $pictures()->description('Those of the group asked about; empty without group_id.'),
            'looks' => $schema->array()->items($schema->string())->required()->description('How words can be drawn; empty where the site offers none.'),
            'suggestedWords' => $schema->array()->items($schema->string())->required()->description('The words the screen offers first. Others can be sent as well.'),
        ];
    }
}
