<?php

declare(strict_types=1);

namespace MiniSearch\Tests;

use MiniSearch\MiniSearch;
use PHPUnit\Framework\TestCase;

/**
 * Compares this library with MiniSearch 7.2.0, the JavaScript library it ports,
 * by running tests/js/compat.mjs with Node.js. Skipped when Node.js or the npm
 * package are missing (install with: cd tests/js && npm install). Set
 * MINISEARCH_REQUIRE_JS=1 to make a missing setup an error, as CI does.
 */
final class JsCompatTest extends TestCase
{
    private const WORDS = 'search engine index query fuzzy prefix term document field score rank boost '
        . 'php javascript rust browser server static site docs guide tutorial api '
        . 'summer summit sum sun sunny zen zenith art artist archery motorcycle maintenance '
        . "café naïve résumé über straße 東京 اردو don't e-mail co-op 2024 v1.2 C++ #tag 0 20";

    private const OPTIONS = ['fields' => ['title', 'text'], 'storeFields' => ['title', 'rank']];

    private const QUERIES = [
        ['zen art', []],
        ['SEARCH engine', []],
        ['sum', ['prefix' => true]],
        ['sum', ['fuzzy' => 1]],
        ['sum', ['prefix' => true, 'fuzzy' => 1]],
        ['serch engin', ['fuzzy' => 0.2]],
        ['motorcycle archery', ['combineWith' => 'AND']],
        ['php', ['combineWith' => 'and_not']],
        ['php rust', ['combineWith' => 'and_not']],
        ['docs guide', ['fields' => ['title']]],
        ['docs guide', ['boost' => ['title' => 3]]],
        ['art', ['prefix' => true, 'weights' => ['prefix' => 0.9, 'fuzzy' => 0.1]]],
        ['index', ['bm25' => ['k' => 1.5, 'b' => 0.5, 'd' => 0.2]]],
        ['tutorial api', ['prefix' => 'last']],
        ['café über', []],
        ['東京', []],
        ["don't e-mail", []],
        ['2024 20', ['prefix' => true]],
        ['zen', ['boostDocumentField' => 'rank']],
        ['art', ['filterEq' => ['rank', 3]]],
        ['zenith artist', ['fuzzy' => 2, 'maxFuzzy' => 1]],
        [['combineWith' => 'and', 'queries' => ['php', ['queries' => ['rust', 'javascript'], 'prefix' => true]]], []],
        [['combineWith' => 'and_not', 'queries' => ['*WILDCARD*', 'php']], []],
        ['*WILDCARD*', []],
        ['*WILDCARD*', ['boostDocumentField' => 'rank']],
    ];

    private const SUGGESTIONS = [['zen ar', []], ['sea', []], ['serch eng', ['fuzzy' => 0.2]], ['php ja', ['combineWith' => 'or']]];

    protected function setUp(): void
    {
        $dir = __DIR__ . '/js';
        $haveNode = trim((string) shell_exec('command -v node 2>/dev/null')) !== '';
        if (!$haveNode || !is_dir("$dir/node_modules/minisearch")) {
            if (getenv('MINISEARCH_REQUIRE_JS')) {
                throw new \RuntimeException('Node.js and tests/js/node_modules/minisearch are required');
            }
            $this->markTestSkipped('Node.js or the minisearch npm package is not installed');
        }
    }

    /** @param array<string, mixed> $scenario */
    private static function runJs(array $scenario): array
    {
        $process = proc_open(['node', 'compat.mjs'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__ . '/js');
        fwrite($pipes[0], json_encode($scenario, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException("compat.mjs failed: $err");
        }
        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    }

    /** A reproducible corpus with some awkward text. */
    private static function makeDocuments(int $count, int $seed): array
    {
        mt_srand($seed);
        $words = explode(' ', self::WORDS);
        $pick = static fn (): string => $words[mt_rand(0, \count($words) - 1)];
        $docs = [];
        for ($i = 0; $i < $count; $i++) {
            $title = [];
            for ($n = mt_rand(1, 5); $n > 0; $n--) {
                $title[] = mb_convert_case($pick(), MB_CASE_TITLE, 'UTF-8');
            }
            $text = [];
            for ($n = mt_rand(0, 30); $n > 0; $n--) {
                $text[] = $pick();
            }
            $text = implode(' ', $text);
            if (mt_rand(0, 9) < 3) {
                $text .= ['.', '!', '...', ' — end', ', (note)'][mt_rand(0, 4)];
            }
            $doc = ['id' => $i % 3 ? "doc-$i" : $i, 'title' => implode(' ', $title), 'text' => $text, 'rank' => mt_rand(1, 5)];
            if (mt_rand(0, 99) < 15) {
                unset($doc['title']);
            }
            if (mt_rand(0, 9) < 1) {
                $doc['text'] = '';
            }
            $docs[] = $doc;
        }
        return $docs;
    }

    private static function phpQuery(mixed $query): mixed
    {
        if ($query === '*WILDCARD*') {
            return MiniSearch::wildcard();
        }
        if (\is_array($query)) {
            $query['queries'] = array_map(self::phpQuery(...), $query['queries']);
        }
        return $query;
    }

    /** @param array<string, mixed> $options */
    private static function phpOptions(array $options): array
    {
        if (($options['prefix'] ?? null) === 'last') {
            $options['prefix'] = static fn (string $term, int $i, array $terms): bool => $i === \count($terms) - 1;
        }
        if (isset($options['boostDocumentField'])) {
            $name = $options['boostDocumentField'];
            unset($options['boostDocumentField']);
            $options['boostDocument'] = static fn ($id, $term, ?array $stored) => $stored !== null ? $stored[$name] : 1;
        }
        if (isset($options['filterEq'])) {
            [$name, $value] = $options['filterEq'];
            unset($options['filterEq']);
            $options['filter'] = static fn (array $result): bool => ($result[$name] ?? null) === $value;
        }
        return $options;
    }

    private static function scenario(array $extra = []): array
    {
        return [
            'options' => self::OPTIONS,
            'queries' => array_map(static fn (array $q): array => ['query' => $q[0], 'options' => (object) $q[1]], self::QUERIES),
            'suggestions' => array_map(static fn (array $q): array => ['query' => $q[0], 'options' => (object) $q[1]], self::SUGGESTIONS),
        ] + $extra;
    }

    private static function phpResults(MiniSearch $ms): array
    {
        return array_map(static fn (array $q): array => $ms->search(self::phpQuery($q[0]), self::phpOptions($q[1])), self::QUERIES);
    }

    private static function phpSuggestions(MiniSearch $ms): array
    {
        return array_map(static fn (array $q): array => $ms->autoSuggest($q[0], self::phpOptions($q[1])), self::SUGGESTIONS);
    }

    private static function close(float|int $a, float|int $b): bool
    {
        return abs($a - $b) <= max(1e-12, 1e-9 * max(abs($a), abs($b)));
    }

    /** @param array<array-key, mixed> $match */
    private static function normalMatch(array $match): array
    {
        $out = [];
        foreach ($match as $term => $fields) {
            $out[(string) $term] = $fields;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    private static function sameUpToTies(array $a, array $b): bool
    {
        if (\count($a) !== \count($b)) {
            return false;
        }
        foreach ($a as $n => $result) {
            if (!self::close($result['score'], $b[$n]['score'])) {
                return false;
            }
        }
        $ids = static fn (array $list): array => array_map(static fn (array $r): string => json_encode($r['id']), $list);
        $x = $ids($a);
        $y = $ids($b);
        sort($x);
        sort($y);
        return $x === $y;
    }

    private function assertSameResults(array $phpLists, array $jsLists, bool $sameTermOrder = true): void
    {
        $this->assertSame(\count($phpLists), \count($jsLists));
        foreach ($phpLists as $n => $php) {
            $js = $jsLists[$n];
            $label = json_encode(self::QUERIES[$n], JSON_UNESCAPED_UNICODE);
            $this->assertTrue(
                array_column($php, 'id') === array_column($js, 'id') || self::sameUpToTies($php, $js),
                "result order for $label",
            );
            $jsById = [];
            foreach ($js as $result) {
                $jsById[json_encode($result['id'])] = $result;
            }
            foreach ($php as $result) {
                $other = $jsById[json_encode($result['id'])];
                $this->assertTrue(self::close($result['score'], $other['score']), "score of {$result['id']} for $label: {$result['score']} vs {$other['score']}");
                if ($sameTermOrder) {
                    $this->assertSame($other['terms'], $result['terms'], "terms for $label");
                } else {
                    $x = $other['terms'];
                    $y = $result['terms'];
                    sort($x);
                    sort($y);
                    $this->assertSame($x, $y, "terms for $label");
                }
                $this->assertSame($other['queryTerms'], $result['queryTerms'], "queryTerms for $label");
                $this->assertSame(self::normalMatch($other['match']), self::normalMatch($result['match']), "match for $label");
            }
        }
    }

    private function assertSameSuggestions(array $php, array $js): void
    {
        foreach ($php as $n => $a) {
            $b = $js[$n];
            $label = json_encode(self::SUGGESTIONS[$n]);
            $asResults = static fn (array $list): array => array_map(static fn (array $s): array => ['id' => $s['suggestion'], 'score' => $s['score']], $list);
            $this->assertTrue(
                array_column($a, 'suggestion') === array_column($b, 'suggestion') || self::sameUpToTies($asResults($a), $asResults($b)),
                "suggestions for $label",
            );
            $byPhrase = array_column($b, null, 'suggestion');
            foreach ($a as $s) {
                $this->assertTrue(self::close($s['score'], $byPhrase[$s['suggestion']]['score']), "suggestion score for $label");
            }
        }
    }

    /** The index as data, with terms sorted (a loaded tree lists them in another order) and floats rounded. */
    private static function normalizedIndex(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        usort($data['index'], static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
        $round = static function (mixed $value) use (&$round): mixed {
            if (\is_float($value) || \is_int($value)) {
                return round((float) $value, 9);
            }
            return \is_array($value) ? array_map($round, $value) : $value;
        };
        return $round($data);
    }

    public function testDefaultTokenizerAndLowercaseMatch(): void
    {
        $samples = [
            "Hello, world! It's a\u{a0}test—ok.\nnew [x] a\\b ^c \$5 +1 =2 <3 |4 ~5 `6",
            '«quoted» ‘single’ “double” ¿qué? ¡sí! 東京、大阪。 اردو، جملہ۔ ...',
            "tabs\tand\u{2003}em\u{2028}line\u{2029}para_underscore-hyphen@at#hash%pct&amp*star",
            '',
            '...',
        ];
        $lower = ['ÜBER', 'Straße', 'ÀÉÎÕÜ', 'ΑΒΓ', 'ДОБРО', 'Ǆ', 'ＡＢＣ'];
        $js = self::runJs(['options' => self::OPTIONS, 'tokenize' => $samples, 'lowercase' => $lower]);
        $this->assertSame($js['tokens'], array_map(static fn (string $s): array => MiniSearch::getDefault('tokenize')($s), $samples));
        $this->assertSame($js['lowercase'], array_map(static fn (string $s): string => MiniSearch::getDefault('processTerm')($s), $lower));
    }

    public function testSameDocumentsGiveTheSameIndexAndResults(): void
    {
        $docs = self::makeDocuments(200, 7);
        $php = new MiniSearch(self::OPTIONS);
        $php->addAll($docs);
        $js = self::runJs(self::scenario(['operations' => [['op' => 'addAll', 'documents' => $docs]]]));
        $this->assertSame($js['documentCount'], $php->documentCount());
        $this->assertSame($js['termCount'], $php->termCount());
        $this->assertSame(self::normalizedIndex($js['indexJson']), self::normalizedIndex($php->toJson()));
        $this->assertSameResults(self::phpResults($php), $js['results']);
        $this->assertSameSuggestions(self::phpSuggestions($php), $js['suggestions']);
    }

    public function testTheSameJsonByteForByte(): void
    {
        $docs = self::makeDocuments(60, 3);
        $php = new MiniSearch(self::OPTIONS);
        $php->addAll($docs);
        $js = self::runJs(['options' => self::OPTIONS, 'operations' => [['op' => 'addAll', 'documents' => $docs]]]);
        $this->assertSame($js['indexJson'], $php->toJson());
    }

    public function testIndexBuiltInPhpLoadsInJavaScript(): void
    {
        $docs = self::makeDocuments(150, 11);
        $built = new MiniSearch(self::OPTIONS);
        $built->addAll($docs);
        $saved = $built->toJson();
        $js = self::runJs(self::scenario(['indexJson' => $saved]));
        $php = MiniSearch::loadJson($saved, self::OPTIONS);
        $this->assertSame($built->documentCount(), $js['documentCount']);
        $this->assertSame($php->termCount(), $js['termCount']);
        $this->assertSameResults(self::phpResults($php), $js['results']);
        $this->assertSameSuggestions(self::phpSuggestions($php), $js['suggestions']);
        // Loading changes no score: compare with the index that was built directly.
        // A loaded tree lists prefix matches in another order, so terms are compared as sets.
        $this->assertSameResults(self::phpResults($built), $js['results'], false);
    }

    public function testIndexBuiltInJavaScriptLoadsInPhp(): void
    {
        $docs = self::makeDocuments(150, 23);
        $saved = self::runJs(['options' => self::OPTIONS, 'operations' => [['op' => 'addAll', 'documents' => $docs]]])['indexJson'];
        $js = self::runJs(self::scenario(['indexJson' => $saved]));
        $php = MiniSearch::loadJson($saved, self::OPTIONS);
        $this->assertSame($js['documentCount'], $php->documentCount());
        $this->assertSame($js['termCount'], $php->termCount());
        $this->assertSameResults(self::phpResults($php), $js['results']);
        $this->assertSameSuggestions(self::phpSuggestions($php), $js['suggestions']);
        $this->assertSame(self::normalizedIndex($saved), self::normalizedIndex($php->toJson()));
    }

    public function testRemoveDiscardReplaceAndVacuumMatch(): void
    {
        $docs = self::makeDocuments(120, 5);
        $replacement = ['text' => 'brand new zen text about summer archery'] + $docs[10];
        $operations = [
            ['op' => 'addAll', 'documents' => $docs],
            ['op' => 'remove', 'document' => $docs[0]],
            ['op' => 'remove', 'document' => $docs[1]],
            ['op' => 'discard', 'id' => $docs[2]['id']],
            ['op' => 'discard', 'id' => $docs[3]['id']],
            ['op' => 'replace', 'document' => $replacement],
        ];
        $php = new MiniSearch(self::OPTIONS + ['autoVacuum' => false]);
        $php->addAll($docs);
        $php->remove($docs[0]);
        $php->remove($docs[1]);
        $php->discard($docs[2]['id']);
        $php->discard($docs[3]['id']);
        $php->replace($replacement);

        $js = self::runJs(self::scenario(['operations' => $operations]));
        $this->assertSame($js['documentCount'], $php->documentCount());
        $this->assertSameResults(self::phpResults($php), $js['results']);

        $php->vacuum();
        $js = self::runJs(self::scenario(['operations' => [...$operations, ['op' => 'vacuum']]]));
        $this->assertSame($js['termCount'], $php->termCount());
        $this->assertSame(self::normalizedIndex($js['indexJson']), self::normalizedIndex($php->toJson()));
        $this->assertSameResults(self::phpResults($php), $js['results']);
    }

    public function testRandomQueriesMatch(): void
    {
        $docs = self::makeDocuments(250, 99);
        $php = new MiniSearch(self::OPTIONS);
        $php->addAll($docs);
        mt_srand(4242);
        $words = explode(' ', self::WORDS);
        $queries = [];
        for ($n = 0; $n < 120; $n++) {
            $terms = [];
            for ($k = mt_rand(1, 3); $k > 0; $k--) {
                $word = $words[mt_rand(0, \count($words) - 1)];
                if (mt_rand(0, 2) === 0 && mb_strlen($word) > 2) {
                    $word = mb_substr($word, 0, mt_rand(1, mb_strlen($word) - 1)); // a prefix or a typo source
                }
                if (mt_rand(0, 3) === 0 && mb_strlen($word) > 3) {
                    $word = mb_substr($word, 0, 1) . mb_substr($word, 2); // drop a letter
                }
                $terms[] = $word;
            }
            $options = [];
            if (mt_rand(0, 1)) {
                $options['prefix'] = true;
            }
            if (mt_rand(0, 1)) {
                $options['fuzzy'] = [0.2, 0.34, 1, 2][mt_rand(0, 3)];
            }
            if (mt_rand(0, 2) === 0) {
                $options['combineWith'] = ['and', 'and_not'][mt_rand(0, 1)];
            }
            $queries[] = [implode(' ', $terms), $options];
        }
        $js = self::runJs([
            'options' => self::OPTIONS,
            'operations' => [['op' => 'addAll', 'documents' => $docs]],
            'queries' => array_map(static fn (array $q): array => ['query' => $q[0], 'options' => (object) $q[1]], $queries),
        ]);
        foreach ($queries as $n => [$query, $options]) {
            $phpResults = $php->search($query, $options);
            $jsResults = $js['results'][$n];
            $label = json_encode([$query, $options], JSON_UNESCAPED_UNICODE);
            $this->assertTrue(
                array_column($phpResults, 'id') === array_column($jsResults, 'id') || self::sameUpToTies($phpResults, $jsResults),
                "results for $label",
            );
            foreach ($phpResults as $i => $result) {
                $this->assertTrue(self::close($result['score'], $jsResults[$i]['score']), "score for $label");
            }
        }
    }
}
