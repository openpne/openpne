<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalLeave;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\WithSettingsOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-settings')]
#[Title('List the settings of the site')]
#[Description('For an AI account an administrator lets propose changes of the settings. The settings you may propose to change with propose-setting-change, each with its value now, what it takes and what the settings screen says of it. A long text is left out of the whole list: name its key to read it. The settings of security, AI, design, HTML and limits are not listed; an administrator changes those on their own screens, the colors, logos and home page at /admin/look of the site. An empty text means that the site shows nothing there, save for the title of the site: while it is empty, the name of the site stands in for it.')]
#[IsReadOnly]
#[AsMember]
#[WithSettingsOnly]
class ListSettingsTool extends McpTool
{
    /** Characters of a text given in the whole list. */
    private const LISTED = 200;

    public function leaves(): array
    {
        return [ProposalLeave::Settings];
    }

    public function limits(): array
    {
        return ['characters of a text in the whole list' => self::LISTED, 'characters of a text' => ProposableSetting::MAX_TEXT];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if (($refused = $this->refuseMissingLeave($this->member($request))) !== null) {
            return $refused;
        }
        $name = $request->validate(['key' => ['sometimes', 'nullable', 'string', 'max:64']])['key'] ?? null;
        $setting = $name === null ? null : ProposableSetting::withinReach($name);
        if ($name !== null && $setting === null) {
            return Response::error("No such setting, or not one an AI may read: {$name}.");
        }
        $most = $setting === null ? self::LISTED : ProposableSetting::MAX_TEXT;

        return Response::structured(['settings' => array_map(static function (ProposableSetting $setting) use ($most): array {
            $value = $setting->read($setting->current());

            return [
                'key' => $setting->key->value,
                'label' => $setting->label(),
                'help' => $setting->help(),
                'kind' => $setting->kind(),
                'value' => mb_strlen($value) > $most ? null : $value,
                'length' => $setting->isText() ? mb_strlen($value) : null,
                'choices' => $setting->options(),
            ];
        }, $setting === null ? ProposableSetting::all() : [$setting])]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['key' => $schema->string()->max(64)->description('One setting alone, with the whole of its text. Leave it out for all.')];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['settings' => $schema->array()->required()->items($schema->object([
            'key' => $schema->string()->required(),
            'label' => $schema->string()->required()->description('The settings screen and the name of the setting there.'),
            'help' => $schema->string()->nullable()->required()->description('What the screen says of it.'),
            'kind' => $schema->string()->required()->description('switch (on or off), number, choice (one of choices), checks (one or more of choices, with commas between) or text.'),
            'value' => $schema->string()->nullable()->required()->description('The value now. Null for a text too long to give here.'),
            'length' => $schema->integer()->nullable()->required()->description('Characters of a text of several lines.'),
            'choices' => $schema->array()->required()->items($schema->object([
                'value' => $schema->string()->required(),
                'label' => $schema->string()->required(),
                'description' => $schema->string(),
            ])),
        ]))];
    }
}
