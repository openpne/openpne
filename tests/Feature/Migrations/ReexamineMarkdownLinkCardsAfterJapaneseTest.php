<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;

class ReexamineMarkdownLinkCardsAfterJapaneseTest extends ReexamineMarkdownLinkCardsTest
{
    protected function migration(): Migration
    {
        return require database_path('migrations/2026_12_21_000001_reexamine_markdown_link_cards_after_urls_after_japanese_text.php');
    }
}
