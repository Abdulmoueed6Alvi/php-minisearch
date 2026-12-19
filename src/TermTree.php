<?php

declare(strict_types=1);

namespace MiniSearch;

/**
 * A radix tree of index terms, used for prefix and fuzzy lookups.
 *
 * Values live in a plain array for fast exact lookups. The tree keeps only the
 * shape of the keys: each node is an array from an edge label to the child node,
 * and the empty string marks that a term ends at that node. Edges are compressed,
 * the same layout MiniSearch's SearchableMap uses, and children are visited in
 * the same order, so results come out in the same order as in JavaScript.
 *
 * Note: PHP turns array keys such as "2024" into integers, so every key read
 * back from an array is cast to string before use.
 *
 * @template V
 */
final class TermTree implements \Countable
{
    private const LEAF = '';

    /** @var array<string, V> */
    private array $values = [];

    /** @var array<string, mixed> */
    private array $root = [];

    public function count(): int
    {
        return \count($this->values);
    }

    public function has(string $term): bool
    {
        return \array_key_exists($term, $this->values);
    }

    /** @return V|null */
    public function get(string $term): mixed
    {
        return $this->values[$term] ?? null;
    }

    /** @param V $value */
    public function set(string $term, mixed $value): void
    {
        if (!\array_key_exists($term, $this->values)) {
            $this->insert($term);
        }
        $this->values[$term] = $value;
    }

    /**
     * The value for $term by reference, created as an empty array when missing,
     * so callers can change it in place without copying it.
     *
     * @return V
     */
    public function &fetchRef(string $term): mixed
    {
        if (!\array_key_exists($term, $this->values)) {
            $this->insert($term);
            $this->values[$term] = [];
        }
        return $this->values[$term];
    }

    public function delete(string $term): void
    {
        if (!\array_key_exists($term, $this->values)) {
            return;
        }
        unset($this->values[$term]);
        $this->remove($term);
    }

    /**
     * All terms with their values, in the order MiniSearch iterates its tree.
     *
     * @return list<array{0: string, 1: V}>
     */
    public function items(): array
    {
        $found = [];
        $this->collect($this->root, '', $found);
        return $found;
    }

    /**
     * All terms that start with $prefix, with their values.
     *
     * @return list<array{0: string, 1: V}>
     */
    public function prefixItems(string $prefix): array
    {
        $node = $this->root;
        $rest = $prefix;
        $walked = '';
        while ($rest !== '') {
            $key = self::childStartingWith($node, $rest);
            if ($key === null) {
                return [];
            }
            if (str_starts_with($rest, $key)) {
                $walked .= $key;
                $rest = substr($rest, \strlen($key));
            } elseif (str_starts_with($key, $rest)) {
                $walked .= $key;
                $rest = '';
            } else {
                return [];
            }
            $node = $node[$key];
        }
        $found = [];
        $this->collect($node, $walked, $found);
        return $found;
    }

    /**
     * Terms within $maxDistance Levenshtein edits of $query, in the order
     * MiniSearch finds them. Distances count code points.
     *
     * @return array<string, array{0: V, 1: int}> term => [value, distance]
     */
    public function fuzzyGet(string $query, int $maxDistance): array
    {
        $results = [];
        $chars = mb_str_split($query, 1, 'UTF-8');
        $this->fuzzy($this->root, '', range(0, \count($chars)), $chars, $maxDistance, $results);
        return $results;
    }

    // -- tree maintenance ------------------------------------------------------

    private function insert(string $term): void
    {
        $node = &$this->root;
        $rest = $term;
        while (true) {
            if ($rest === '') {
                $node[self::LEAF] = true;
                return;
            }
            $key = self::childStartingWith($node, $rest);
            if ($key === null) {
                $node[$rest] = [self::LEAF => true];
                return;
            }
            $shared = self::commonPrefixLength($key, $rest);
            if ($shared === \strlen($key)) {
                $node = &$node[$key];
                $rest = substr($rest, $shared);
                continue;
            }
            // Split the edge: "team" + insert "tea" -> "tea" -> {"": leaf, "m": ...}
            $child = $node[$key];
            unset($node[$key]);
            $node[substr($key, 0, $shared)] = [substr($key, $shared) => $child];
            $node = &$node[substr($key, 0, $shared)];
            $rest = substr($rest, $shared);
        }
    }

    private function remove(string $term): void
    {
        $parents = [];
        $keys = [];
        $node = &$this->root;
        $rest = $term;
        $depth = 0;
        while ($rest !== '') {
            $key = self::childStartingWith($node, $rest);
            if ($key === null || !str_starts_with($rest, $key)) {
                return;
            }
            $parents[$depth] = &$node;
            $keys[$depth] = $key;
            $depth++;
            $node = &$node[$key];
            $rest = substr($rest, \strlen($key));
        }
        unset($node[self::LEAF]);
        if ($depth === 0) {
            return;
        }
        $last = $depth - 1;
        if (\count($node) === 0) {
            unset($parents[$last][$keys[$last]]);
            if ($depth >= 2) {
                self::merge($parents[$last - 1], $keys[$last - 1]);
            }
        } else {
            self::merge($parents[$last], $keys[$last]);
        }
    }

    /**
     * Join $parent[$key] with its only child when it has nothing else.
     *
     * @param array<string, mixed> $parent
     */
    private static function merge(array &$parent, string $key): void
    {
        $node = $parent[$key];
        if (\array_key_exists(self::LEAF, $node) || \count($node) !== 1) {
            return;
        }
        $childKey = (string) array_key_first($node);
        $child = $node[$childKey];
        unset($parent[$key]);
        $parent[$key . $childKey] = $child;
    }

    // -- searches --------------------------------------------------------------

    /**
     * Depth first, newest key first: the order of MiniSearch's TreeIterator.
     *
     * @param array<string, mixed> $node
     * @param list<array{0: string, 1: V}> $found
     */
    private function collect(array $node, string $prefix, array &$found): void
    {
        foreach (array_reverse(array_keys($node)) as $key) {
            $key = (string) $key;
            if ($key === self::LEAF) {
                $found[] = [$prefix, $this->values[$prefix]];
            } else {
                $this->collect($node[$key], $prefix . $key, $found);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<int> $row edit distances between $prefix and each prefix of the query
     * @param list<string> $query
     * @param array<string, array{0: V, 1: int}> $results
     */
    private function fuzzy(array $node, string $prefix, array $row, array $query, int $maxDistance, array &$results): void
    {
        $width = \count($query) + 1;
        foreach ($node as $key => $child) {
            $key = (string) $key;
            if ($key === self::LEAF) {
                $distance = $row[$width - 1];
                if ($distance <= $maxDistance) {
                    $results[$prefix] = [$this->values[$prefix], $distance];
                }
                continue;
            }
            $current = $row;
            $pruned = false;
            foreach (mb_str_split($key, 1, 'UTF-8') as $char) {
                $previous = $current;
                $current = [$previous[0] + 1];
                $smallest = $current[0];
                for ($j = 1; $j < $width; $j++) {
                    $cost = $query[$j - 1] === $char ? 0 : 1;
                    $value = min($current[$j - 1] + 1, $previous[$j] + 1, $previous[$j - 1] + $cost);
                    $current[] = $value;
                    if ($value < $smallest) {
                        $smallest = $value;
                    }
                }
                if ($smallest > $maxDistance) {
                    $pruned = true;
                    break;
                }
            }
            if (!$pruned) {
                $this->fuzzy($child, $prefix . $key, $current, $query, $maxDistance, $results);
            }
        }
    }

    // -- helpers ---------------------------------------------------------------

    /** @param array<string, mixed> $node */
    private static function childStartingWith(array $node, string $text): ?string
    {
        $first = self::firstChar($text);
        foreach ($node as $key => $_) {
            $key = (string) $key;
            if ($key !== self::LEAF && str_starts_with($key, $first)) {
                return $key;
            }
        }
        return null;
    }

    private static function firstChar(string $text): string
    {
        $byte = \ord($text[0]);
        $length = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
        return substr($text, 0, $length);
    }

    /** Length in bytes of the common prefix, ending on a character boundary. */
    private static function commonPrefixLength(string $a, string $b): int
    {
        $n = min(\strlen($a), \strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        // Step back out of a partly shared multi-byte character.
        while ($i > 0 && $i < \strlen($a) && (\ord($a[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        return $i;
    }
}
