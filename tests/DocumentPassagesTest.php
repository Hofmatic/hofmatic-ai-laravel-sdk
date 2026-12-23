<?php

declare(strict_types=1);

use Hofmatic\AI\Tools\DocumentPassages;
use PHPUnit\Framework\TestCase;

final class DocumentPassagesTest extends TestCase
{
    public function test_prose_in_a_maintenance_manual_ranks_above_contents_and_compound_words(): void
    {
        $pages = [
            7 => "Open eerst de behuizing.\r\nVervang\t het filter na elke meting.",
            1 => "Inhoud\nFilter ........ 7\nVeiligheid  8",
            5 => 'De filterhouder blijft tijdens transport vastgezet.',
        ];

        self::assertSame([
            ['term' => 'filter', 'page' => 7, 'text' => 'Open eerst de behuizing. Vervang het filter na elke meting.'],
            ['term' => 'filter', 'page' => 5, 'text' => 'De filterhouder blijft tijdens transport vastgezet.'],
        ], DocumentPassages::select($pages, [' filter ', 'FILTER'], 2));
    }

    public function test_literal_unicode_passages_in_meeting_minutes_are_bounded_and_keep_their_page_numbers(): void
    {
        $intro = str_repeat('Vorige agendapunten zijn besproken. ', 15);
        $minutes = [
            12 => $intro."Évaluatie\u{00A0}van\nhet budget volgt maandag.".$intro.'Een tweede évaluatie volgt in juni.',
            3 => 'Besluit: de begrotingscommissie komt volgende week bijeen.',
        ];

        $results = DocumentPassages::select($minutes, ['évaluatie', 'begroting', 'afwezig'], 2, 45);

        self::assertSame([12, 12, 3], array_column($results, 'page'));
        self::assertSame(['évaluatie', 'évaluatie', 'begroting'], array_column($results, 'term'));
        self::assertStringContainsString('Évaluatie van het budget', $results[0]['text']);
        self::assertStringContainsString('Een tweede évaluatie', $results[1]['text']);
        foreach ($results as ['page' => $page, 'text' => $text]) {
            self::assertLessThanOrEqual(45, mb_strlen($text, 'UTF-8'));
            self::assertStringContainsString($text, preg_replace('/\s+/u', ' ', $minutes[$page]));
        }
    }

    public function test_missing_terms_and_unusable_pages_return_no_passages(): void
    {
        self::assertSame([], DocumentPassages::select([0 => 'Atlas', 5 => 'Orion'], ['Atlas']));
        self::assertSame([], DocumentPassages::select([2 => 'Orion'], ['Orion'], width: 3));
    }

    public function test_invalid_passage_limit_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DocumentPassages::select([1 => 'Atlas'], ['Atlas'], perTerm: 0);
    }

    public function test_excessive_width_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DocumentPassages::select([1 => 'Atlas'], ['Atlas'], width: PHP_INT_MAX);
    }
}
