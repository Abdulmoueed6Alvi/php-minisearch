<?php

declare(strict_types=1);

namespace MiniSearch\Tests;

use MiniSearch\TermTree;
use PHPUnit\Framework\TestCase;

final class TermTreeTest extends TestCase
{
    private const WORDS = [
        'team', 'tea', 'teapot', 'ten', 'tent', 'test', 'tester', 'testing', 'toast', 'to', 'a', 'ab', 'abc',
        'abd', 'summer', 'summit', 'sum', 'zen', 'zenith', 'über', 'ubiquity', '2024', '20', '0', '東京', '東',
    ];

    private static function levenshtein(string $a, string $b): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $previous = range(0, \count($b));
        foreach ($a as $i => $ca) {
            $current = [$i + 1];
            foreach ($b as $j => $cb) {
                $current[] = min($current[$j] + 1, $previous[$j + 1] + 1, $previous[$j] + ($ca === $cb ? 0 : 1));
            }
            $previous = $current;
        }
        return $previous[\count($b)];
    }

    /** @param list<string> $words */
    private static function build(array $words): TermTree
    {
        $tree = new TermTree();
        foreach ($words as $i => $word) {
            $tree->set($word, $i);
        }
        return $tree;
    }

    /** @param list<array{0: string, 1: mixed}> $items */
    private static function terms(array $items): array
    {
        $terms = array_map(static fn (array $item): string => $item[0], $items);
        sort($terms, SORT_STRING);
        return $terms;
    }

    /** @param list<string> $words */
    private static function sorted(array $words): array
    {
        $words = array_values(array_map('strval', $words));
        sort($words, SORT_STRING);
        return $words;
    }

    public function testGetSetHasAndCount(): void
    {
        $tree = self::build(self::WORDS);
        $this->assertSame(\count(self::WORDS), \count($tree));
        $this->assertSame(1, $tree->get('tea'));
        $this->assertTrue($tree->has('teapot'));
        $this->assertFalse($tree->has('teap'));
        $this->assertNull($tree->get('nope'));
        $this->assertSame(21, $tree->get('2024'));
        $this->assertTrue($tree->has('0'));
    }

    public function testPrefixItemsMatchBruteForce(): void
    {
        $tree = self::build(self::WORDS);
        foreach (['', 't', 'te', 'tea', 'teap', 'tes', 'testi', 'zz', 'su', 'summ', 'ü', 'a', 'abc', '2', '20', '東'] as $prefix) {
            $expected = self::sorted(array_filter(self::WORDS, static fn (string $w): bool => str_starts_with($w, $prefix)));
            $this->assertSame($expected, self::terms($tree->prefixItems($prefix)), "prefix '$prefix'");
        }
    }

    public function testFuzzyMatchesBruteForce(): void
    {
        $tree = self::build(self::WORDS);
        foreach (['tea', 'tst', 'summar', 'zenit', 'uber', 'xyz', 'a', 'testng', '202', '東京'] as $query) {
            for ($distance = 0; $distance < 4; $distance++) {
                $expected = [];
                foreach (self::WORDS as $word) {
                    $d = self::levenshtein($query, $word);
                    if ($d <= $distance) {
                        $expected[$word] = $d;
                    }
                }
                ksort($expected, SORT_STRING);
                $got = [];
                foreach ($tree->fuzzyGet($query, $distance) as $term => [, $d]) {
                    $got[(string) $term] = $d;
                }
                ksort($got, SORT_STRING);
                $this->assertSame($expected, $got, "query '$query', distance $distance");
            }
        }
    }

    public function testDeleteKeepsTheTreeConsistent(): void
    {
        $tree = self::build(self::WORDS);
        $deleted = ['tea', 'team', 'a', 'testing', 'zenith', 'missing', '20', '東'];
        foreach ($deleted as $word) {
            $tree->delete($word);
        }
        $remaining = array_values(array_diff(self::WORDS, $deleted));
        $this->assertSame(self::sorted($remaining), self::terms($tree->items()));
        $this->assertSame(
            self::sorted(array_filter($remaining, static fn (string $w): bool => str_starts_with($w, 'te'))),
            self::terms($tree->prefixItems('te')),
        );
        $this->assertSame([], $tree->fuzzyGet('tea', 0));
        $tree->set('tea', 99);
        $this->assertSame(['tea' => [99, 0]], $tree->fuzzyGet('tea', 0));
    }

    public function testRandomOperationsAgainstAnArray(): void
    {
        mt_srand(1234);
        $alphabet = ['a', 'b', 'c', 'd', 'é'];
        $tree = new TermTree();
        $model = [];
        for ($step = 0; $step < 3000; $step++) {
            $word = '';
            for ($n = mt_rand(1, 6); $n > 0; $n--) {
                $word .= $alphabet[mt_rand(0, 4)];
            }
            if (mt_rand(0, 9) < 6) {
                $tree->set($word, $step);
                $model[$word] = $step;
            } else {
                $tree->delete($word);
                unset($model[$word]);
            }
            if ($step % 250 === 0) {
                $prefix = mb_substr($word, 0, mt_rand(0, mb_strlen($word)));
                $expected = array_filter($model, static fn (int $v, string $w): bool => str_starts_with($w, $prefix), ARRAY_FILTER_USE_BOTH);
                ksort($expected, SORT_STRING);
                $got = [];
                foreach ($tree->prefixItems($prefix) as [$term, $value]) {
                    $got[$term] = $value;
                }
                ksort($got, SORT_STRING);
                $this->assertSame($expected, $got);

                $expected = [];
                foreach (array_keys($model) as $w) {
                    $d = self::levenshtein($word, (string) $w);
                    if ($d <= 2) {
                        $expected[(string) $w] = $d;
                    }
                }
                ksort($expected, SORT_STRING);
                $got = [];
                foreach ($tree->fuzzyGet($word, 2) as $term => [, $d]) {
                    $got[(string) $term] = $d;
                }
                ksort($got, SORT_STRING);
                $this->assertSame($expected, $got);
            }
        }
        $all = [];
        foreach ($tree->items() as [$term, $value]) {
            $all[$term] = $value;
        }
        ksort($all, SORT_STRING);
        ksort($model, SORT_STRING);
        $this->assertSame($model, $all);
    }
}
