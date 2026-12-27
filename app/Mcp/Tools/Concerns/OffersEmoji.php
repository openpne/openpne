<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\Reactions\ReactionVocabulary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** The emoji argument of a tool that adds a reaction: this site's own set, with the name of each word or picture. */
trait OffersEmoji
{
    protected function emojiSchema(JsonSchema $schema): Type
    {
        $names = [];
        foreach (ReactionVocabulary::offered() as $option) {
            if (isset($option['face'])) {
                $names[] = $option['emoji'].' is "'.$option['face']['name'].'"';
            }
        }
        $emoji = $schema->string()->required()
            ->description('One of the site\'s reactions.'.($names === [] ? '' : ' Of its own: '.implode(', ', $names).'.'));

        // An empty enum is no valid schema; the site then offers nothing, and the rule refuses whatever is sent.
        return ($all = ReactionVocabulary::all()) === [] ? $emoji : $emoji->enum($all);
    }
}
