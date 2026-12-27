<?php

declare(strict_types=1);

namespace App\Features\Search\Ranked;

use IntlBreakIterator;
use Normalizer;

/** What a keyword is looked for as: its words, and for each the other spellings and words that count as it. */
final class SearchWords
{
    /** Words a question is made of, which say nothing of what is looked for; compared folded. */
    private const string STOP = 'どこ いつ だれ 誰 なに 何 なん どう どれ どの どんな いくら いくつ どうやって ですか ます です する した して いる ある いい よい とき こと もの ところ ため から まで より とか ない たい の に は を が で と も へ や か な れる られる できる される いう この その あの とは には では ても だっ だった なっ なる なった くれる くれ くれた もらえる もらう';

    private const string DROPPED = '/[ー・\s_\-,、。!?「」()]/u';

    /** @var array<string, string>|null */
    private static ?array $kana = null;

    /**
     * One spelling for hiragana and katakana, full and half width, case, small kana and long vowels.
     */
    public static function fold(string $text): string
    {
        if (self::$kana === null) {
            self::$kana = array_combine(mb_str_split('ぁぃぅぇぉっゃゅょゎゕゖ'), mb_str_split('あいうえおつやゆよわかけ'));
            for ($code = 0x30A1; $code < 0x30F7; $code++) {
                $hiragana = mb_chr($code - 0x60);
                self::$kana[mb_chr($code)] = self::$kana[$hiragana] ?? $hiragana;
            }
            foreach (mb_str_split("ー・_-,、。!?「」() \t\r") as $sign) {
                self::$kana[$sign] = '';
            }
        }

        return strtr(mb_strtolower((string) Normalizer::normalize($text, Normalizer::FORM_KC)), self::$kana);
    }

    /**
     * @param  list<string>  $terms
     * @param  int  $level  1 words alone, 2 other spellings by reading too, 3 other words too
     * @return list<array<string, float>> for each word, what counts as it and how much
     */
    public static function units(array $terms, int $level): array
    {
        $units = [];
        foreach (array_unique(array_merge(...array_map(self::pieces(...), $terms))) as $word) {
            $word = self::fold($word);
            if ($word === '') {
                continue;
            }
            $unit = [$word => 1.0];
            [$spellings, $others] = $level > 1 ? self::lookUp($word) : [[], []];
            foreach ($spellings as $other) {
                $unit[$other] ??= 0.9;
            }
            foreach ($level > 2 ? $others : [] as $other) {
                $unit[$other] ??= 0.6;
            }
            $units[] = $unit;
        }

        return $units;
    }

    /** @return list<string> */
    private static function pieces(string $term): array
    {
        if (mb_strlen($term) <= 8 && self::isHiragana(self::fold($term))) {
            return [$term];
        }

        $stop = array_flip(array_map(self::fold(...), explode(' ', self::STOP)));
        $breaks = IntlBreakIterator::createWordInstance('ja_JP');
        $breaks->setText($term);
        $words = [];
        foreach ($breaks->getPartsIterator() as $part) {
            $folded = self::fold($part);
            if (preg_match('/[\p{L}\p{N}]/u', $folded) && ! isset($stop[$folded]) && ! (mb_strlen($folded) === 1 && self::isHiragana($folded))) {
                $words[] = $part;
            }
        }

        return $words === [] ? [$term] : $words;
    }

    private static function isHiragana(string $folded): bool
    {
        return (bool) preg_match('/^\p{Hiragana}+$/u', $folded);
    }

    /**
     * The line of a word in a sorted file, by halving, so that no request holds the dictionary.
     *
     * @return array{list<string>, list<string>}
     */
    private static function lookUp(string $word): array
    {
        $file = fopen(config('openpne.search_words', resource_path('search/words.tsv')), 'rb');
        $low = 0;
        $high = fstat($file)['size'];
        while ($high - $low > 4096) {
            $middle = intdiv($low + $high, 2);
            fseek($file, $middle);
            fgets($file);
            $line = fgets($file);
            if ($line !== false && strcmp(strstr($line, "\t", true), $word) <= 0) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }
        fseek($file, $low);
        if ($low > 0) {
            fgets($file);
        }
        while (($line = fgets($file)) !== false) {
            [$key, $spellings, $others] = explode("\t", rtrim($line, "\n"));
            if (strcmp($key, $word) >= 0) {
                return $key === $word
                    ? [array_filter(explode('|', $spellings)), array_filter(explode('|', $others))]
                    : [[], []];
            }
        }

        return [[], []];
    }
}
