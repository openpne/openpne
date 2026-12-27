<?php

declare(strict_types=1);

namespace App\LinkCard;

use Masterminds\HTML5\Elements;
use Masterminds\HTML5\Parser\EventHandler;
use Masterminds\HTML5\Parser\Scanner;
use Masterminds\HTML5\Parser\Tokenizer;

/**
 * The few elements a card is read from, wherever in the page they are. Taken from the tokens and no tree is
 * built: a tree takes time that grows with the square of the nesting, about a minute for a page of
 * 512 KB that is nothing but `<div>`, and the page is a stranger's.
 */
final class PageElements implements EventHandler
{
    private const READ = ['meta', 'base', 'link'];

    /** @var array<string, list<array<string, string>>> attributes by element, in document order */
    private array $attributes = ['meta' => [], 'base' => [], 'link' => []];

    private ?string $title = null;

    private bool $inTitle = false;

    private function __construct() {}

    public static function of(string $html): self
    {
        $elements = new self;
        (new Tokenizer(new Scanner($html), $elements))->parse();

        return $elements;
    }

    /** @return list<array<string, string>> */
    public function named(string $name): array
    {
        return $this->attributes[$name];
    }

    /** The first title's text, or null when the page has none. */
    public function title(): ?string
    {
        return $this->title;
    }

    public function startTag($name, $attributes = [], $selfClosing = false): int
    {
        $this->inTitle = false;

        if ($name === 'title' && $this->title === null) {
            $this->title = '';
            $this->inTitle = true;
        } elseif (in_array($name, self::READ, true)) {
            $this->attributes[$name][] = array_map(strval(...), $attributes);
        }

        // Tells the tokenizer to read what follows a script, a style or a title as text.
        return Elements::element($name);
    }

    public function endTag($name): void
    {
        $this->inTitle = false;
    }

    public function text($cdata): void
    {
        if ($this->inTitle) {
            $this->title .= $cdata;
        }
    }

    public function doctype($name, $idType = 0, $id = null, $quirks = false): void {}

    public function comment($cdata): void {}

    public function eof(): void {}

    public function parseError($msg, $line, $col): void {}

    public function cdata($data): void {}

    public function processingInstruction($name, $data = null): void {}
}
