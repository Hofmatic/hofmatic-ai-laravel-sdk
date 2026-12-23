<?php

declare(strict_types=1);

namespace Hofmatic\AI\Tools;

use InvalidArgumentException;

final class DocumentPassages
{
    /**
     * Select literal passages from already authorized page text.
     *
     * @param  array<int, string>  $pages  Text keyed by its one-based page number.
     * @param  list<string>  $terms
     * @return list<array{term: string, page: int, text: string}>
     */
    public static function select(array $pages, array $terms, int $perTerm = 1, int $width = 550): array
    {
        if ($perTerm < 1 || $perTerm > 5 || $width < 1 || $width > 2000 || count($terms) > 64) {
            throw new InvalidArgumentException('Use 1–5 passages per term, a width of 1–2000 characters, and at most 64 terms.');
        }

        $documents = [];
        foreach ($pages as $page => $text) {
            if (is_int($page) && $page > 0 && is_string($text)) {
                $documents[$page] = self::normalizePage($text);
            }
        }

        $result = [];
        $seen = [];
        foreach ($terms as $term) {
            $term = is_string($term) ? self::normalize($term) : '';
            $key = mb_strtolower($term, 'UTF-8');
            if ($term === '' || isset($seen[$key]) || mb_strlen($term, 'UTF-8') > $width) {
                continue;
            }
            $seen[$key] = true;
            foreach (self::find($documents, $term, $perTerm, $width) as [$page, $passage]) {
                $result[] = ['term' => $term, 'page' => $page, 'text' => $passage];
            }
        }

        return $result;
    }

    private static function find(array $documents, string $term, int $limit, int $width): array
    {
        $literal = preg_quote($term, '~');
        $word = '[\p{L}\p{M}\p{N}]';
        $pattern = "~((?<!{$word}){$literal}(?!{$word}))|{$literal}~iu";
        $matches = [];
        foreach ($documents as $page => [$text, $contents]) {
            preg_match_all($pattern, $text, $occurrences, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
            $line = 0;
            foreach ($occurrences as [[$match, $offset], [$exact]]) {
                while (isset($contents[$line]) && $contents[$line][1] <= $offset) {
                    $line++;
                }
                $inContents = isset($contents[$line]) && $contents[$line][0] <= $offset;
                $matches[] = [(int) $inContents, (int) ($exact === null), $page, $offset, $match];
            }
        }
        sort($matches);

        $result = [];
        $windows = [];
        foreach ($matches as [, , $page, $offset, $match]) {
            $text = $documents[$page][0];
            $position = mb_strlen(substr($text, 0, $offset), 'UTF-8');
            foreach ($windows[$page] ?? [] as [$from, $to]) {
                if ($position >= $from && $position < $to) {
                    continue 2;
                }
            }
            $length = mb_strlen($match, 'UTF-8');
            $start = max(0, min($position - intdiv($width - $length, 2), mb_strlen($text, 'UTF-8') - $width));
            $windows[$page][] = [$start, $start + $width];
            $result[] = [$page, trim(mb_substr($text, $start, $width, 'UTF-8'))];
            if (count($result) === $limit) {
                break;
            }
        }

        return $result;
    }

    private static function normalizePage(string $text): array
    {
        $normalized = '';
        $contents = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $value = self::normalize($line);
            if ($value === '') {
                continue;
            }
            if ($normalized !== '') {
                $normalized .= ' ';
            }
            $start = strlen($normalized);
            $normalized .= $value;
            if (preg_match('/(?:[.·]{2,}|…|\h{2,})\h*(?:\d+|[ivxlcdm]+)\h*$/iu', $line)) {
                $contents[] = [$start, strlen($normalized)];
            }
        }

        return [$normalized, $contents];
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
