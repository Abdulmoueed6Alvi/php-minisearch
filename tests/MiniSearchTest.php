<?php

declare(strict_types=1);

namespace MiniSearch\Tests;

use MiniSearch\MiniSearch;
use PHPUnit\Framework\TestCase;

final class MiniSearchTest extends TestCase
{
    private const DOCUMENTS = [
        ['id' => 1, 'title' => 'Moby Dick', 'text' => 'Call me Ishmael. Some years ago, never mind how long precisely...', 'category' => 'fiction', 'year' => 1851],
        ['id' => 2, 'title' => 'Zen and the Art of Motorcycle Maintenance', 'text' => 'I can see by my watch, without taking my hand from the left grip of the cycle...', 'category' => 'fiction', 'year' => 1974],
        ['id' => 3, 'title' => 'Neuromancer', 'text' => 'The sky above the port was the color of television, tuned to a dead channel.', 'category' => 'fiction', 'year' => 1984],
        ['id' => 4, 'title' => 'Zen and the Art of Archery', 'text' => 'At first sight it must seem intolerably degrading for Zen...', 'category' => 'non-fiction', 'year' => 1948],
    ];

    private MiniSearch $ms;

    protected function setUp(): void
    {
        $this->ms = new MiniSearch(['fields' => ['title', 'text'], 'storeFields' => ['title', 'category']]);
        $this->ms->addAll(self::DOCUMENTS);
    }

    /** @param list<array<string, mixed>> $results */
    private static function ids(array $results): array
    {
        return array_map(static fn (array $r): mixed => $r['id'], $results);
    }

    /** @param list<array<string, mixed>> $results */
    private static function idSet(array $results): array
    {
        $ids = self::ids($results);
        sort($ids);
        return $ids;
    }

    // -- construction and adding ---------------------------------------------------

    public function testFieldsAreRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MiniSearch([]);
    }

    public function testUnknownOptionsAreAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ms->search('zen', ['prefx' => true]);
    }

    public function testUnknownConstructorOptionIsAnError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MiniSearch(['fields' => ['a'], 'searchOptions' => ['fuzzyness' => 1]]);
    }

    public function testAddCountsDocumentsAndTerms(): void
    {
        $this->assertSame(4, $this->ms->documentCount());
        $this->assertCount(4, $this->ms);
        $this->assertGreaterThan(0, $this->ms->termCount());
        $this->assertTrue($this->ms->has(2));
        $this->assertFalse($this->ms->has(99));
        $this->assertFalse($this->ms->has('2'), 'IDs 2 and "2" are different, as in JavaScript');
    }

    public function testMissingId(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MiniSearch(['fields' => ['text']]))->add(['text' => 'no id']);
    }

    public function testDuplicateId(): void
    {
        $index = new MiniSearch(['fields' => ['text']]);
        $index->add(['id' => 'a', 'text' => 'x']);
        $index->add(['id' => 1, 'text' => 'x']);
        $index->add(['id' => '1', 'text' => 'x']);
        $this->assertSame(3, $index->documentCount());
        $this->expectException(\InvalidArgumentException::class);
        $index->add(['id' => 'a', 'text' => 'y']);
    }

    public function testCustomIdFieldAndObjects(): void
    {
        $book = new class () {
            public string $isbn = '123';
            public string $title = 'Dune';
        };
        $index = new MiniSearch(['fields' => ['title'], 'idField' => 'isbn', 'storeFields' => ['title']]);
        $index->add($book);
        $index->add((object) ['isbn' => '456', 'title' => 'Dune Messiah']);
        $results = $index->search('dune');
        $this->assertSame('123', $results[0]['id']);
        $this->assertSame('Dune', $results[0]['title']);
        $this->assertSame(['123', '456'], self::idSet($results));
    }

    public function testMissingFieldsAreSkipped(): void
    {
        $index = new MiniSearch(['fields' => ['title', 'text']]);
        $index->add(['id' => 1, 'title' => 'only a title']);
        $index->add(['id' => 2, 'text' => 'only text', 'title' => null]);
        $this->assertSame([1, 2], self::idSet($index->search('only')));
    }

    public function testNonStringValuesAreIndexedLikeJavaScript(): void
    {
        $index = new MiniSearch(['fields' => ['year', 'tags', 'flag', 'rating']]);
        $index->add(['id' => 1, 'year' => 1984, 'tags' => ['sci', 'fi'], 'flag' => true, 'rating' => 4.0]);
        $this->assertSame([1], self::ids($index->search('1984')));
        $this->assertSame([1], self::ids($index->search('fi')));
        $this->assertSame([1], self::ids($index->search('true')));
        $this->assertSame([1], self::ids($index->search('4')));
    }

    // -- searching -----------------------------------------------------------------

    public function testSearchRanksBetterMatchesFirst(): void
    {
        $results = $this->ms->search('zen art motorcycle');
        $this->assertSame([2, 4], self::ids($results));
        $this->assertGreaterThan($results[1]['score'], $results[0]['score']);
        $this->assertSame(['zen', 'art', 'motorcycle'], $results[0]['terms']);
        $this->assertSame(['zen', 'art', 'motorcycle'], $results[0]['queryTerms']);
        $this->assertSame(['zen' => ['title'], 'art' => ['title'], 'motorcycle' => ['title']], $results[0]['match']);
        $this->assertSame('Zen and the Art of Motorcycle Maintenance', $results[0]['title']);
        $this->assertSame('fiction', $results[0]['category']);
        // The same score MiniSearch 7.2.0 gives in JavaScript.
        $this->assertEqualsWithDelta(9.926306505038868, $results[0]['score'], 1e-9);
    }

    public function testNoResults(): void
    {
        $this->assertSame([], $this->ms->search('xylophone'));
        $this->assertSame([], $this->ms->search(''));
    }

    public function testSearchInSomeFieldsOnly(): void
    {
        $this->assertSame([2, 4], self::idSet($this->ms->search('zen', ['fields' => ['title']])));
        $this->assertSame([], $this->ms->search('ishmael', ['fields' => ['title']]));
    }

    public function testFieldBoostChangesOrder(): void
    {
        $this->assertSame(4, $this->ms->search('zen', ['boost' => ['text' => 10]])[0]['id']);
        $this->assertSame([2, 4], self::idSet($this->ms->search('zen')));
    }

    public function testPrefixSearch(): void
    {
        $this->assertSame([], $this->ms->search('moto'));
        $results = $this->ms->search('moto', ['prefix' => true]);
        $this->assertSame([2], self::ids($results));
        $this->assertSame(['motorcycle'], $results[0]['terms']);
        $this->assertSame(['moto'], $results[0]['queryTerms']);
    }

    public function testPrefixAsAFunction(): void
    {
        $last = static fn (string $term, int $i, array $terms): bool => $i === \count($terms) - 1;
        $results = $this->ms->search('zen moto', ['prefix' => $last]);
        $this->assertSame([2, 4], self::idSet($results));
        $this->assertSame(2, $this->ms->search('ze moto', ['prefix' => $last])[0]['id']);
    }

    public function testFuzzySearch(): void
    {
        $this->assertSame([], $this->ms->search('ismael'));
        $this->assertSame([1], self::ids($this->ms->search('ismael', ['fuzzy' => 0.2])));
        $this->assertSame([1], self::ids($this->ms->search('ismael', ['fuzzy' => 1])));
        $this->assertSame([1], self::ids($this->ms->search('ismael', ['fuzzy' => true])));
        $this->assertSame([], $this->ms->search('ismal', ['fuzzy' => 1]));
        $this->assertSame([1], self::ids($this->ms->search('ismal', ['fuzzy' => 2])));
    }

    public function testMaxFuzzyCapsFractionalFuzziness(): void
    {
        $this->assertSame([3], self::ids($this->ms->search('neuromancxxx', ['fuzzy' => 0.5])));
        $this->assertSame([], $this->ms->search('neuromancxxx', ['fuzzy' => 0.5, 'maxFuzzy' => 1]));
    }

    public function testExactBeatsPrefixAndFuzzyAndWeights(): void
    {
        $index = new MiniSearch(['fields' => ['text']]);
        $index->addAll([['id' => 1, 'text' => 'sum'], ['id' => 2, 'text' => 'summer'], ['id' => 3, 'text' => 'sun']]);
        // Same order as MiniSearch 7.2: the short fuzzy match "sun" edges out "summer".
        $this->assertSame([1, 3, 2], self::ids($index->search('sum', ['prefix' => true, 'fuzzy' => 1])));

        $index = new MiniSearch(['fields' => ['text']]);
        $index->addAll([['id' => 1, 'text' => 'summer'], ['id' => 2, 'text' => 'sun']]);
        $this->assertSame([2, 1], self::ids($index->search('sum', ['prefix' => true, 'fuzzy' => 1])));
        $flipped = $index->search('sum', ['prefix' => true, 'fuzzy' => 1, 'weights' => ['prefix' => 0.9, 'fuzzy' => 0.1]]);
        $this->assertSame([1, 2], self::ids($flipped));
    }

    public function testCombineWith(): void
    {
        $this->assertSame([2, 4], self::idSet($this->ms->search('zen motorcycle')));
        $this->assertSame([2], self::ids($this->ms->search('zen motorcycle', ['combineWith' => 'AND'])));
        $this->assertSame([4], self::ids($this->ms->search('zen motorcycle', ['combineWith' => MiniSearch::AND_NOT])));
        $this->expectException(\InvalidArgumentException::class);
        $this->ms->search('zen', ['combineWith' => 'xor']);
    }

    public function testCombinedQueries(): void
    {
        $query = [
            'combineWith' => 'and',
            'queries' => [
                ['combineWith' => 'or', 'queries' => ['zen', 'neuromancer']],
                ['queries' => ['fiction'], 'fields' => ['text'], 'prefix' => true],
            ],
        ];
        $this->assertSame([], $this->ms->search($query));
        $query['queries'][1] = 'sky';
        $this->assertSame([3], self::ids($this->ms->search($query)));
        $this->expectException(\InvalidArgumentException::class);
        $this->ms->search(['combineWith' => 'and']);
    }

    public function testFilterBoostTermAndBoostDocument(): void
    {
        $results = $this->ms->search('zen art', ['filter' => static fn (array $r): bool => $r['category'] === 'non-fiction']);
        $this->assertSame([4], self::ids($results));

        $results = $this->ms->search('motorcycle archery', [
            'boostTerm' => static fn (string $term): int => $term === 'archery' ? 5 : 1,
        ]);
        $this->assertSame(4, $results[0]['id']);

        $years = array_column(self::DOCUMENTS, 'year', 'id');
        $results = $this->ms->search('zen', ['boostDocument' => static fn ($id): int => $years[$id] > 1960 ? 10 : 1]);
        $this->assertSame(2, $results[0]['id']);
        $results = $this->ms->search('zen', ['boostDocument' => static fn ($id): int => $id === 2 ? 0 : 1]);
        $this->assertSame([4], self::ids($results));
    }

    public function testBm25ParametersAreUsed(): void
    {
        $a = $this->ms->search('zen')[0]['score'];
        $b = $this->ms->search('zen', ['bm25' => ['k' => 2.0, 'b' => 0.5, 'd' => 0.1]])[0]['score'];
        $this->assertNotSame($a, $b);
    }

    public function testWildcard(): void
    {
        $results = $this->ms->search(MiniSearch::wildcard());
        $this->assertSame([1, 2, 3, 4], self::ids($results));
        foreach ($results as $result) {
            $this->assertSame(1, $result['score']);
        }
        $filtered = $this->ms->search(MiniSearch::wildcard(), ['filter' => static fn (array $r): bool => $r['category'] === 'non-fiction']);
        $this->assertSame([4], self::ids($filtered));
        $boosted = $this->ms->search(MiniSearch::wildcard(), ['boostDocument' => static fn ($id) => $id]);
        $this->assertSame([4, 3, 2, 1], self::ids($boosted));
        $query = ['combineWith' => 'and_not', 'queries' => [MiniSearch::wildcard(), 'zen']];
        $this->assertSame([1, 3], self::ids($this->ms->search($query)));
    }

    public function testDefaultSearchOptions(): void
    {
        $index = new MiniSearch(['fields' => ['text'], 'searchOptions' => ['prefix' => true, 'fuzzy' => 0.2, 'combineWith' => 'and']]);
        $index->addAll([['id' => 1, 'text' => 'motorcycle maintenance'], ['id' => 2, 'text' => 'maintenance']]);
        $this->assertSame([1], self::ids($index->search('moto maint')));
        $this->assertSame([1, 2], self::idSet($index->search('moto maint', ['combineWith' => 'or'])));
    }

    public function testSearchTokenizeAndProcessTermOptions(): void
    {
        $results = $this->ms->search('ZEN|ART', [
            'tokenize' => static fn (string $text): array => explode('|', $text),
            'processTerm' => 'strtolower', // a built-in function: extra arguments are not passed
        ]);
        $this->assertSame([2, 4], self::idSet($results));
    }

    // -- custom text processing -------------------------------------------------------

    public function testCustomTokenizerWithAndWithoutFieldName(): void
    {
        $index = new MiniSearch([
            'fields' => ['tags', 'text'],
            'tokenize' => static fn (string $text, ?string $field) => $field === 'tags' ? explode(',', $text) : preg_split('/\s+/', $text),
        ]);
        $index->add(['id' => 1, 'tags' => 'new york,paris', 'text' => 'a city']);
        $this->assertSame([1], self::ids($index->search('new york', ['tokenize' => static fn (string $t): array => [$t]])));

        $oneArg = new MiniSearch(['fields' => ['text'], 'tokenize' => static fn (string $text): array => explode('-', $text)]);
        $oneArg->add(['id' => 1, 'text' => 'short-term']);
        $this->assertSame([1], self::ids($oneArg->search('term')));
    }

    public function testProcessTermCanExpandOrDropTerms(): void
    {
        $stopWords = ['and' => true, 'the' => true, 'of' => true];
        $index = new MiniSearch([
            'fields' => ['text'],
            'processTerm' => static function (string $term) use ($stopWords): string|array|null {
                $term = mb_strtolower($term);
                if (isset($stopWords[$term])) {
                    return null;
                }
                return $term === 'lbs' ? ['lbs', 'pounds'] : $term;
            },
        ]);
        $index->addAll([['id' => 1, 'text' => 'The weight of 5 lbs'], ['id' => 2, 'text' => 'Pounds and the rest']]);
        $this->assertFalse($index->hasTerm('the'));
        $this->assertSame([1, 2], self::idSet($index->search('pounds')));
        $this->assertSame([], $index->search('the'));
    }

    public function testCustomExtractFieldForNestedValues(): void
    {
        $extract = static function (array $doc, string $name): mixed {
            $value = $doc;
            foreach (explode('.', $name) as $part) {
                $value = \is_array($value) ? ($value[$part] ?? null) : null;
            }
            return $value;
        };
        $index = new MiniSearch(['fields' => ['title', 'author.name'], 'extractField' => $extract, 'storeFields' => ['author.name']]);
        $index->add(['id' => 1, 'title' => 'Neuromancer', 'author' => ['name' => 'William Gibson']]);
        $result = $index->search('gibson')[0];
        $this->assertSame(1, $result['id']);
        $this->assertSame('William Gibson', $result['author.name']);
    }

    public function testCustomStringifyField(): void
    {
        $index = new MiniSearch(['fields' => ['tags'], 'stringifyField' => static fn (array $value): string => implode(' ', $value)]);
        $index->add(['id' => 1, 'tags' => ['red', 'green']]);
        $this->assertSame([1], self::ids($index->search('green')));
    }

    public function testUnicodeText(): void
    {
        $index = new MiniSearch(['fields' => ['text']]);
        $index->addAll([
            ['id' => 1, 'text' => 'Über café—naïve résumé'],
            ['id' => 2, 'text' => 'یہ اردو کا جملہ ہے۔'],
            ['id' => 3, 'text' => '東京タワー、大阪城'],
        ]);
        $this->assertSame([1], self::ids($index->search('über')));
        $this->assertSame([1], self::ids($index->search('RÉSUMÉ')));
        $this->assertSame([2], self::ids($index->search('اردو')));
        $this->assertSame([3], self::ids($index->search('大阪城')));
        $this->assertSame([1], self::ids($index->search('cafe', ['fuzzy' => 1])));
    }

    public function testNumericLookingTerms(): void
    {
        $index = new MiniSearch(['fields' => ['text']]);
        $index->addAll([['id' => 1, 'text' => 'release 2024 notes'], ['id' => 2, 'text' => 'version 0 and 20']]);
        $result = $index->search('2024 notes')[0];
        // Like JavaScript's Object.keys, integer-like terms come first.
        $this->assertSame(['2024', 'notes'], $result['terms']);
        $this->assertSame(['2024', 'notes'], $result['queryTerms']);
        $this->assertSame([1, 2], self::idSet($index->search('20', ['prefix' => true])));
        $this->assertSame([2], self::ids($index->search('0')));
        $this->assertSame([['suggestion' => '2024', 'terms' => ['2024']]], array_map(
            static fn (array $s): array => ['suggestion' => $s['suggestion'], 'terms' => $s['terms']],
            $index->autoSuggest('202'),
        ));
    }

    // -- auto suggest -------------------------------------------------------------------

    public function testAutoSuggest(): void
    {
        $suggestions = $this->ms->autoSuggest('zen ar');
        $this->assertSame(['zen archery art', 'zen art'], array_column($suggestions, 'suggestion'));
        $this->assertSame(['zen', 'archery', 'art'], $suggestions[0]['terms']);
        $this->assertGreaterThan($suggestions[1]['score'], $suggestions[0]['score']);
    }

    public function testAutoSuggestFuzzyAndDefaults(): void
    {
        $index = new MiniSearch(['fields' => ['title'], 'autoSuggestOptions' => ['fuzzy' => 0.2]]);
        $index->addAll(self::DOCUMENTS);
        $this->assertSame('neuromancer', $index->autoSuggest('neromancer')[0]['suggestion']);
        $this->assertSame([], $index->autoSuggest('neromancer', ['fuzzy' => false]));
    }

    // -- removing ---------------------------------------------------------------------

    public function testRemove(): void
    {
        $this->ms->remove(self::DOCUMENTS[1]);
        $this->assertSame(3, $this->ms->documentCount());
        $this->assertFalse($this->ms->has(2));
        $this->assertSame([4], self::ids($this->ms->search('zen')));
        $this->assertFalse($this->ms->hasTerm('motorcycle'));
        $this->expectException(\OutOfBoundsException::class);
        $this->ms->remove(self::DOCUMENTS[1]);
    }

    public function testRemoveChangedDocumentWarns(): void
    {
        $warnings = [];
        $index = new MiniSearch(['fields' => ['text'], 'logger' => static function (string $level, string $message, ?string $code) use (&$warnings): void {
            $warnings[] = [$level, $code];
        }]);
        $index->add(['id' => 1, 'text' => 'hello world']);
        $index->remove(['id' => 1, 'text' => 'hello there']);
        $this->assertSame([['warn', 'version_conflict']], $warnings);
    }

    public function testRemoveAll(): void
    {
        $this->ms->removeAll([self::DOCUMENTS[0], self::DOCUMENTS[2]]);
        $this->assertSame(2, $this->ms->documentCount());
        $this->ms->removeAll();
        $this->assertSame(0, $this->ms->documentCount());
        $this->assertSame(0, $this->ms->termCount());
        $this->assertSame([], $this->ms->search('zen'));
        $this->ms->add(self::DOCUMENTS[0]);
        $this->assertSame([1], self::ids($this->ms->search('ishmael')));
        $this->expectException(\InvalidArgumentException::class);
        $this->ms->removeAll(null);
    }

    public function testDiscardAndLazyCleanup(): void
    {
        $this->ms->discard(2);
        $this->assertSame(3, $this->ms->documentCount());
        $this->assertSame(1, $this->ms->dirtCount());
        $this->assertNull($this->ms->getStoredFields(2));
        $this->assertSame([4], self::ids($this->ms->search('zen')));
        $this->assertTrue($this->ms->hasTerm('motorcycle'));
        $this->ms->search('motorcycle');
        $this->assertFalse($this->ms->hasTerm('motorcycle'), 'the search removed the stale entry on the way');
        $this->expectException(\OutOfBoundsException::class);
        $this->ms->discard(2);
    }

    public function testDiscardThenAddSameIdAndReplace(): void
    {
        $this->ms->discard(2);
        $this->ms->add(['id' => 2, 'title' => 'A new book', 'text' => 'different words']);
        $this->assertSame([], $this->ms->search('motorcycle'));
        $this->assertSame([2], self::ids($this->ms->search('different')));

        $this->ms->replace(['id' => 3, 'title' => 'Count Zero', 'text' => "They set a slamhound on Turner's trail in New Delhi."]);
        $this->assertSame([], $this->ms->search('neuromancer'));
        $this->assertSame([3], self::ids($this->ms->search('slamhound')));
        $this->assertSame(['title' => 'Count Zero'], $this->ms->getStoredFields(3));
    }

    public function testVacuum(): void
    {
        $index = new MiniSearch(['fields' => ['text'], 'autoVacuum' => false]);
        $index->addAll(array_map(static fn (int $i): array => ['id' => $i, 'text' => "word$i shared"], range(0, 9)));
        $index->discardAll([0, 1, 2]);
        $this->assertSame(3, $index->dirtCount());
        $this->assertTrue($index->hasTerm('word0'));
        $index->vacuum();
        $this->assertSame(0, $index->dirtCount());
        $this->assertFalse($index->hasTerm('word0'));
        $this->assertCount(7, $index->search('shared'));

        $index->discard(3);
        $index->vacuum(['minDirtCount' => 5]);
        $this->assertSame(1, $index->dirtCount());
        $index->vacuum(['minDirtCount' => 1, 'minDirtFactor' => 0.01]);
        $this->assertSame(0, $index->dirtCount());
    }

    public function testAutoVacuum(): void
    {
        $index = new MiniSearch(['fields' => ['text'], 'autoVacuum' => ['minDirtCount' => 3, 'minDirtFactor' => 0.1]]);
        $index->addAll(array_map(static fn (int $i): array => ['id' => $i, 'text' => "word$i"], range(0, 9)));
        $index->discard(0);
        $index->discard(1);
        $this->assertSame(2, $index->dirtCount());
        $index->discard(2);
        $this->assertSame(0, $index->dirtCount());
        $this->assertFalse($index->isVacuuming());
    }

    public function testStoredFieldsAndDefaults(): void
    {
        $this->assertSame(['title' => 'Moby Dick', 'category' => 'fiction'], $this->ms->getStoredFields(1));
        $this->assertNull($this->ms->getStoredFields(42));
        $this->assertSame('id', MiniSearch::getDefault('idField'));
        $this->assertSame(['a', 'b'], MiniSearch::getDefault('tokenize')('a b'));
        $this->expectException(\InvalidArgumentException::class);
        MiniSearch::getDefault('nope');
    }

    // -- saving and loading ---------------------------------------------------------

    public function testJsonRoundTrip(): void
    {
        $options = ['fields' => ['title', 'text'], 'storeFields' => ['title', 'category']];
        $loaded = MiniSearch::loadJson($this->ms->toJson(), $options);
        $this->assertSame($this->ms->documentCount(), $loaded->documentCount());
        $this->assertSame($this->ms->termCount(), $loaded->termCount());
        foreach ([['zen art', []], ['moto', ['prefix' => true]], ['ismael', ['fuzzy' => 0.2]]] as [$query, $opts]) {
            $this->assertSame($this->ms->search($query, $opts), $loaded->search($query, $opts));
        }
        // A loaded tree lists its terms in another order (so does MiniSearch); the data is the same.
        $sortedIndex = static function (string $json): array {
            $data = json_decode($json, true);
            usort($data['index'], static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));
            return $data;
        };
        $this->assertSame($sortedIndex($this->ms->toJson()), $sortedIndex($loaded->toJson()));
        $loaded->add(['id' => 5, 'title' => 'New', 'text' => 'fresh']);
        $this->assertSame([5], self::ids($loaded->search('fresh')));
        $loaded->discard(1);
        $this->assertSame([], $loaded->search('ishmael'));
    }

    public function testJsonLayoutMatchesMiniSearch(): void
    {
        $data = json_decode($this->ms->toJson(), true);
        $this->assertSame(
            ['documentCount', 'nextId', 'documentIds', 'fieldIds', 'fieldLength', 'averageFieldLength', 'storedFields', 'dirtCount', 'index', 'serializationVersion'],
            array_keys($data),
        );
        $this->assertSame(2, $data['serializationVersion']);
        $this->assertSame(1, $data['documentIds']['0']);
        $this->assertSame(['title' => 0, 'text' => 1], $data['fieldIds']);
        // Maps keyed by number are JSON objects, as JSON.stringify writes them.
        $this->assertTrue(str_contains($this->ms->toJson(), '"documentIds":{"0":1,'));
        $empty = new MiniSearch(['fields' => ['text']]);
        $this->assertTrue(str_contains($empty->toJson(), '"documentIds":{},'));
        $this->assertSame($this->ms->toJson(), json_encode($this->ms, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function testLoadNeedsOptions(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MiniSearch::loadJson($this->ms->toJson(), []);
    }

    public function testLoadNeedsAKnownVersion(): void
    {
        $data = json_decode($this->ms->toJson(), true);
        $data['serializationVersion'] = 99;
        $this->expectException(\InvalidArgumentException::class);
        MiniSearch::loadArray($data, ['fields' => ['title', 'text']]);
    }

    public function testLoadSerializationVersion1(): void
    {
        $v1 = '{"documentCount":1,"nextId":1,"documentIds":{"0":"a"},"fieldIds":{"text":0},"fieldLength":{"0":[2]},'
            . '"averageFieldLength":[2],"storedFields":{},"index":[["hello",{"0":{"ds":{"0":1}}}],["world",{"0":{"ds":{"0":1}}}]],'
            . '"serializationVersion":1}';
        $loaded = MiniSearch::loadJson($v1, ['fields' => ['text']]);
        $this->assertSame(['a'], self::ids($loaded->search('world')));
    }

    public function testReadmeExample(): void
    {
        $search = new MiniSearch(['fields' => ['title', 'text'], 'storeFields' => ['title']]);
        $search->addAll(self::DOCUMENTS);
        $this->assertSame('Zen and the Art of Motorcycle Maintenance', $search->search('zen art motorcycle')[0]['title']);
        $this->assertSame([2], self::ids($search->search('moto', ['prefix' => true])));
        $this->assertSame([1], self::ids($search->search('ismael', ['fuzzy' => 0.2])));
        $this->assertSame('zen archery art', $search->autoSuggest('zen ar')[0]['suggestion']);
    }
}
