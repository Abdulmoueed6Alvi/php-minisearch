<?php

declare(strict_types=1);

namespace MiniSearch;

/**
 * In-memory full-text search with prefix search, fuzzy match, field boosting and
 * BM25+ ranking. A PHP port of the MiniSearch JavaScript library.
 *
 * Indexes saved with toJson() load in the browser with MiniSearch.loadJSON, and
 * indexes saved in JavaScript with JSON.stringify load here with loadJson().
 *
 * Options and results use the same names as MiniSearch (camelCase):
 *
 *     $search = new MiniSearch(['fields' => ['title', 'text'], 'storeFields' => ['title']]);
 *     $search->addAll($documents);
 *     $results = $search->search('zen art', ['prefix' => true, 'fuzzy' => 0.2]);
 */
final class MiniSearch implements \Countable, \JsonSerializable
{
    public const SERIALIZATION_VERSION = 2;

    public const OR = 'or';
    public const AND = 'and';
    public const AND_NOT = 'and_not';

    public const DEFAULT_BM25 = ['k' => 1.2, 'b' => 0.7, 'd' => 0.5];

    private const SEARCH_OPTION_NAMES = [
        'fields', 'filter', 'boost', 'boostTerm', 'weights', 'boostDocument', 'prefix', 'fuzzy',
        'maxFuzzy', 'combineWith', 'tokenize', 'processTerm', 'bm25',
    ];

    private const OPTION_NAMES = [
        'fields', 'idField', 'storeFields', 'extractField', 'stringifyField', 'tokenize', 'processTerm',
        'searchOptions', 'autoSuggestOptions', 'logger', 'autoVacuum',
    ];

    private const DEFAULT_SEARCH_OPTIONS = [
        'combineWith' => self::OR,
        'prefix' => false,
        'fuzzy' => false,
        'maxFuzzy' => 6,
        'boost' => [],
        'weights' => ['fuzzy' => 0.45, 'prefix' => 0.375],
        'bm25' => self::DEFAULT_BM25,
    ];

    private const DEFAULT_VACUUM_CONDITIONS = ['minDirtCount' => 20, 'minDirtFactor' => 0.1];

    /** @var list<string> */
    private array $fields;
    private string $idField;
    /** @var list<string> */
    private array $storeFields;
    /** @var \Closure(mixed, string): mixed */
    private \Closure $extractField;
    /** @var \Closure(mixed, string): string */
    private \Closure $stringifyField;
    /** @var \Closure(string, ?string): list<string> */
    private \Closure $tokenize;
    /** @var \Closure(string, ?string): mixed */
    private \Closure $processTerm;
    /** @var \Closure(string, string, ?string): void */
    private \Closure $logger;
    /** @var array{minDirtCount: int, minDirtFactor: float}|null */
    private ?array $autoVacuum;
    /** @var array<string, mixed> */
    private array $searchOptions;
    /** @var array<string, mixed> */
    private array $autoSuggestOptions;

    /** @var TermTree<array<int, array<int, int>>> term => fieldId => shortId => term frequency */
    private TermTree $index;
    private int $documentCount = 0;
    /** @var array<int, mixed> shortId => document ID */
    private array $documentIds = [];
    /** @var array<string, int> ID key => shortId */
    private array $idToShortId = [];
    /** @var array<string, int> */
    private array $fieldIds;
    /** @var array<int, list<int|null>> */
    private array $fieldLength = [];
    /** @var list<int|float|null> */
    private array $avgFieldLength = [];
    private int $nextId = 0;
    /** @var array<int, array<string, mixed>> */
    private array $storedFields = [];
    private int $dirtCount = 0;

    /**
     * @param array<string, mixed> $options
     *   - fields: (required) names of the document fields to index
     *   - idField: name of the unique ID field, default "id"
     *   - storeFields: fields copied into search results, default none
     *   - extractField: fn(document, fieldName) returning a field's value
     *   - stringifyField: fn(value, fieldName) turning a value into text
     *   - tokenize: fn(text, fieldName) splitting text into terms (fieldName is null for queries)
     *   - processTerm: fn(term, fieldName) normalizing a term: return a string, a list of
     *     strings, or a falsy value to drop the term. Default lowercases.
     *   - searchOptions: default options for search()
     *   - autoSuggestOptions: default options for autoSuggest()
     *   - logger: fn(level, message, code). Default: trigger_error() for warnings
     *   - autoVacuum: true (default), false, or ['minDirtCount' => .., 'minDirtFactor' => ..]
     */
    public function __construct(array $options)
    {
        if (!isset($options['fields'])) {
            throw new \InvalidArgumentException('MiniSearch: option "fields" must be provided');
        }
        if (!\is_array($options['fields'])) {
            throw new \InvalidArgumentException('MiniSearch: "fields" must be a list of field names');
        }
        $unknown = array_diff(array_keys($options), self::OPTION_NAMES);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('MiniSearch: unknown option(s): ' . implode(', ', $unknown));
        }
        $searchOptions = $options['searchOptions'] ?? [];
        $autoSuggestOptions = $options['autoSuggestOptions'] ?? [];
        self::checkSearchOptions($searchOptions, 'search');
        self::checkSearchOptions($autoSuggestOptions, 'auto suggest');

        $this->fields = array_values(array_map('strval', $options['fields']));
        $this->idField = (string) ($options['idField'] ?? 'id');
        $this->storeFields = array_values(array_map('strval', $options['storeFields'] ?? []));
        $this->extractField = self::adapt($options['extractField'] ?? [self::class, 'defaultExtractField'], 2);
        $this->stringifyField = self::adapt($options['stringifyField'] ?? [self::class, 'defaultStringifyField'], 2);
        $this->tokenize = self::adapt($options['tokenize'] ?? [self::class, 'defaultTokenize'], 2);
        $this->processTerm = self::adapt($options['processTerm'] ?? [self::class, 'defaultProcessTerm'], 2);
        $this->logger = self::adapt($options['logger'] ?? [self::class, 'defaultLogger'], 3);

        $autoVacuum = $options['autoVacuum'] ?? true;
        if ($autoVacuum === true) {
            $this->autoVacuum = self::DEFAULT_VACUUM_CONDITIONS;
        } elseif ($autoVacuum === false) {
            $this->autoVacuum = null;
        } else {
            $this->autoVacuum = array_intersect_key((array) $autoVacuum, self::DEFAULT_VACUUM_CONDITIONS)
                + self::DEFAULT_VACUUM_CONDITIONS;
        }
        $this->searchOptions = $searchOptions + self::DEFAULT_SEARCH_OPTIONS;
        $this->autoSuggestOptions = $autoSuggestOptions + [
            'combineWith' => self::AND,
            'prefix' => static fn (string $term, int $i, array $terms): bool => $i === \count($terms) - 1,
        ];

        $this->index = new TermTree();
        $this->fieldIds = array_flip($this->fields);
    }

    /** The query that matches every document. */
    public static function wildcard(): Wildcard
    {
        return Wildcard::instance();
    }

    // -- adding and removing -----------------------------------------------------

    /**
     * Add a document (an array or an object) to the index.
     *
     * @throws \InvalidArgumentException when the ID is missing or already in the index
     */
    public function add(mixed $document): void
    {
        $id = ($this->extractField)($document, $this->idField);
        if ($id === null) {
            throw new \InvalidArgumentException("MiniSearch: document does not have ID field \"{$this->idField}\"");
        }
        $key = self::idKey($id);
        if (isset($this->idToShortId[$key])) {
            throw new \InvalidArgumentException('MiniSearch: duplicate ID ' . self::describeId($id));
        }
        $shortId = $this->addDocumentId($key, $id);
        $this->saveStoredFields($shortId, $document);

        foreach ($this->fields as $field) {
            $value = ($this->extractField)($document, $field);
            if ($value === null) {
                continue;
            }
            $tokens = ($this->tokenize)(($this->stringifyField)($value, $field), $field);
            $fieldId = $this->fieldIds[$field];
            $this->addFieldLength($shortId, $fieldId, $this->documentCount - 1, self::uniqueCount($tokens));
            foreach ($tokens as $token) {
                $processed = ($this->processTerm)((string) $token, $field);
                if (\is_array($processed)) {
                    foreach ($processed as $term) {
                        $this->addTerm($fieldId, $shortId, (string) $term);
                    }
                } elseif ($processed !== null && $processed !== false && $processed !== '') {
                    $this->addTerm($fieldId, $shortId, (string) $processed);
                }
            }
        }
    }

    /** @param iterable<mixed> $documents */
    public function addAll(iterable $documents): void
    {
        foreach ($documents as $document) {
            $this->add($document);
        }
    }

    /**
     * Remove a document. It must have the same content it had when it was added;
     * use discard() when you only have the ID or the document has changed.
     *
     * @throws \OutOfBoundsException when the document is not in the index
     */
    public function remove(mixed $document): void
    {
        $id = ($this->extractField)($document, $this->idField);
        if ($id === null) {
            throw new \InvalidArgumentException("MiniSearch: document does not have ID field \"{$this->idField}\"");
        }
        $key = self::idKey($id);
        $shortId = $this->idToShortId[$key] ?? null;
        if ($shortId === null) {
            throw new \OutOfBoundsException(
                'MiniSearch: cannot remove document with ID ' . self::describeId($id) . ': it is not in the index'
            );
        }
        foreach ($this->fields as $field) {
            $value = ($this->extractField)($document, $field);
            if ($value === null) {
                continue;
            }
            $tokens = ($this->tokenize)(($this->stringifyField)($value, $field), $field);
            $fieldId = $this->fieldIds[$field];
            $this->removeFieldLength($fieldId, $this->documentCount, self::uniqueCount($tokens));
            foreach ($tokens as $token) {
                $processed = ($this->processTerm)((string) $token, $field);
                if (\is_array($processed)) {
                    foreach ($processed as $term) {
                        $this->removeTerm($fieldId, $shortId, (string) $term);
                    }
                } elseif ($processed !== null && $processed !== false && $processed !== '') {
                    $this->removeTerm($fieldId, $shortId, (string) $processed);
                }
            }
        }
        unset($this->storedFields[$shortId], $this->documentIds[$shortId], $this->idToShortId[$key]);
        unset($this->fieldLength[$shortId]);
        $this->documentCount--;
    }

    /**
     * Remove the given documents, or every document when called with no argument.
     *
     * @param iterable<mixed>|null $documents
     */
    public function removeAll(?iterable $documents = null): void
    {
        if (\func_num_args() > 0 && $documents === null) {
            throw new \InvalidArgumentException(
                'Expected documents to be present. Omit the argument to remove all documents.'
            );
        }
        if ($documents === null) {
            $this->index = new TermTree();
            $this->documentCount = 0;
            $this->documentIds = [];
            $this->idToShortId = [];
            $this->fieldLength = [];
            $this->avgFieldLength = [];
            $this->storedFields = [];
            $this->nextId = 0;
            return;
        }
        foreach ($documents as $document) {
            $this->remove($document);
        }
    }

    /**
     * Remove a document by ID, without needing its content. Index entries are
     * cleaned up lazily, or all at once by vacuum().
     *
     * @throws \OutOfBoundsException when the ID is not in the index
     */
    public function discard(mixed $id): void
    {
        $key = self::idKey($id);
        $shortId = $this->idToShortId[$key] ?? null;
        if ($shortId === null) {
            throw new \OutOfBoundsException(
                'MiniSearch: cannot discard document with ID ' . self::describeId($id) . ': it is not in the index'
            );
        }
        unset($this->idToShortId[$key], $this->documentIds[$shortId], $this->storedFields[$shortId]);
        foreach ($this->fieldLength[$shortId] ?? [] as $fieldId => $length) {
            if ($length !== null) {
                $this->removeFieldLength($fieldId, $this->documentCount, $length);
            }
        }
        unset($this->fieldLength[$shortId]);
        $this->documentCount--;
        $this->dirtCount++;
        $this->maybeAutoVacuum();
    }

    /** @param iterable<mixed> $ids */
    public function discardAll(iterable $ids): void
    {
        $saved = $this->autoVacuum;
        try {
            $this->autoVacuum = null;
            foreach ($ids as $id) {
                $this->discard($id);
            }
        } finally {
            $this->autoVacuum = $saved;
        }
        $this->maybeAutoVacuum();
    }

    /** Replace the document that has the same ID with this new version. */
    public function replace(mixed $document): void
    {
        $this->discard(($this->extractField)($document, $this->idField));
        $this->add($document);
    }

    // -- vacuuming ---------------------------------------------------------------

    /**
     * Remove references to discarded documents from the index. With no
     * conditions it always runs; with conditions it runs only when both are met.
     *
     * @param array{minDirtCount?: int, minDirtFactor?: float} $conditions
     */
    public function vacuum(array $conditions = []): void
    {
        if ($conditions === [] || $this->vacuumConditionsMet($conditions)) {
            $this->performVacuum();
        }
    }

    /** Always false: vacuuming in PHP runs synchronously. */
    public function isVacuuming(): bool
    {
        return false;
    }

    /** Number of discarded documents whose index entries are not cleaned up yet. */
    public function dirtCount(): int
    {
        return $this->dirtCount;
    }

    /** Share of the index taken by discarded documents, from 0 to 1. */
    public function dirtFactor(): float
    {
        return $this->dirtCount / (1 + $this->documentCount + $this->dirtCount);
    }

    private function maybeAutoVacuum(): void
    {
        if ($this->autoVacuum !== null && $this->vacuumConditionsMet($this->autoVacuum)) {
            $this->performVacuum();
        }
    }

    /** @param array<string, mixed> $conditions */
    private function vacuumConditionsMet(array $conditions): bool
    {
        $count = ($conditions['minDirtCount'] ?? 0) ?: self::DEFAULT_VACUUM_CONDITIONS['minDirtCount'];
        $factor = ($conditions['minDirtFactor'] ?? 0) ?: self::DEFAULT_VACUUM_CONDITIONS['minDirtFactor'];
        return $this->dirtCount >= $count && $this->dirtFactor() >= $factor;
    }

    private function performVacuum(): void
    {
        $initial = $this->dirtCount;
        foreach ($this->index->items() as [$term, $fieldsData]) {
            foreach ($fieldsData as $fieldId => $fieldIndex) {
                foreach ($fieldIndex as $shortId => $_) {
                    if (\array_key_exists($shortId, $this->documentIds)) {
                        continue;
                    }
                    if (\count($fieldsData[$fieldId] ?? []) <= 1) {
                        unset($fieldsData[$fieldId]);
                    } else {
                        unset($fieldsData[$fieldId][$shortId]);
                    }
                }
            }
            if ($fieldsData === []) {
                $this->index->delete($term);
            } else {
                $this->index->set($term, $fieldsData);
            }
        }
        $this->dirtCount -= $initial;
    }

    // -- inspecting --------------------------------------------------------------

    /** True if a document with this ID is in the index. */
    public function has(mixed $id): bool
    {
        return isset($this->idToShortId[self::idKey($id)]);
    }

    /**
     * The stored fields of a document, or null when it is not in the index.
     *
     * @return array<string, mixed>|null
     */
    public function getStoredFields(mixed $id): ?array
    {
        $shortId = $this->idToShortId[self::idKey($id)] ?? null;
        if ($shortId === null) {
            return null;
        }
        return $this->storedFields[$shortId] ?? null;
    }

    /** Number of documents in the index. */
    public function documentCount(): int
    {
        return $this->documentCount;
    }

    public function count(): int
    {
        return $this->documentCount;
    }

    /** Number of distinct terms in the index. */
    public function termCount(): int
    {
        return \count($this->index);
    }

    /** True if $term is in the index (after processing). */
    public function hasTerm(string $term): bool
    {
        return $this->index->has($term);
    }

    /** The default value of a constructor option, such as "tokenize". */
    public static function getDefault(string $optionName): mixed
    {
        return match ($optionName) {
            'idField' => 'id',
            'extractField' => self::defaultExtractField(...),
            'stringifyField' => self::defaultStringifyField(...),
            'tokenize' => self::defaultTokenize(...),
            'processTerm' => self::defaultProcessTerm(...),
            'storeFields' => [],
            'logger' => self::defaultLogger(...),
            'autoVacuum' => true,
            default => throw new \InvalidArgumentException("MiniSearch: unknown option \"{$optionName}\""),
        };
    }

    // -- searching ---------------------------------------------------------------

    /**
     * Search the index.
     *
     * $query is a string, MiniSearch::wildcard(), or an array
     * ['queries' => [...], 'combineWith' => 'and', ...] combining sub-queries.
     *
     * @param array<string, mixed> $options fields, filter, boost, boostTerm, weights, boostDocument,
     *   prefix, fuzzy, maxFuzzy, combineWith, tokenize, processTerm, bm25
     * @return list<array<string, mixed>> results with id, score, terms, queryTerms, match and the
     *   stored fields, best first
     */
    public function search(string|array|Wildcard $query, array $options = []): array
    {
        self::checkSearchOptions($options, 'search');
        $merged = $options + $this->searchOptions;
        $raw = $this->executeQuery($query, $options);
        $filter = $merged['filter'] ?? null;
        $results = [];
        foreach ($raw as $shortId => $value) {
            $quality = \count($value['terms']) ?: 1;
            $match = self::jsOrdered($value['match']);
            $result = [
                'id' => $this->documentIds[$shortId] ?? null,
                'score' => $value['score'] * $quality,
                'terms' => array_map('strval', array_keys($match)),
                'queryTerms' => $value['terms'],
                'match' => $match,
            ];
            $stored = $this->storedFields[$shortId] ?? null;
            if ($stored) {
                $result = array_replace($result, $stored);
            }
            if ($filter === null || $filter($result)) {
                $results[] = $result;
            }
        }
        if ($query instanceof Wildcard && ($merged['boostDocument'] ?? null) === null) {
            return $results;
        }
        usort($results, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return $results;
    }

    /**
     * Suggest complete queries for what the user has typed so far. By default
     * all terms must match and the last one is a prefix, so "zen ar" suggests
     * "zen art".
     *
     * @param array<string, mixed> $options the same options as search()
     * @return list<array{suggestion: string, terms: list<string>, score: float}>
     */
    public function autoSuggest(string $query, array $options = []): array
    {
        self::checkSearchOptions($options, 'auto suggest');
        $merged = $options + $this->autoSuggestOptions;
        $groups = [];
        foreach ($this->search($query, $merged) as $result) {
            $phrase = implode(' ', $result['terms']);
            $key = 'p' . $phrase;
            if (isset($groups[$key])) {
                $groups[$key]['score'] += $result['score'];
                $groups[$key]['count']++;
            } else {
                $groups[$key] = ['phrase' => $phrase, 'score' => $result['score'], 'terms' => $result['terms'], 'count' => 1];
            }
        }
        $suggestions = [];
        foreach ($groups as $group) {
            $suggestions[] = [
                'suggestion' => $group['phrase'],
                'terms' => $group['terms'],
                'score' => $group['score'] / $group['count'],
            ];
        }
        usort($suggestions, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return $suggestions;
    }

    /**
     * @param array<string, mixed> $searchOptions
     * @return array<int, array{score: float, terms: list<string>, match: array<string, list<string>>}>
     */
    private function executeQuery(string|array|Wildcard $query, array $searchOptions): array
    {
        if ($query instanceof Wildcard) {
            return $this->executeWildcardQuery($searchOptions);
        }
        if (\is_array($query)) {
            if (!\array_key_exists('queries', $query)) {
                throw new \InvalidArgumentException('MiniSearch: a combined query needs a "queries" list');
            }
            $queryOptions = $query;
            unset($queryOptions['queries']);
            self::checkSearchOptions($queryOptions, 'query');
            $options = $queryOptions + $searchOptions;
            $results = [];
            foreach ($query['queries'] as $subQuery) {
                $results[] = $this->executeQuery($subQuery, $options);
            }
            return self::combineResults($results, $options['combineWith'] ?? null);
        }

        $options = $searchOptions + $this->searchOptions
            + ['tokenize' => $this->tokenize, 'processTerm' => $this->processTerm];
        // As in MiniSearch, the field name is not known when tokenizing a query.
        $tokenize = self::adapt($options['tokenize'], 2);
        $processTerm = self::adapt($options['processTerm'], 2);
        $terms = [];
        foreach ($tokenize($query, null) as $token) {
            $processed = $processTerm((string) $token, null);
            if (\is_array($processed)) {
                foreach ($processed as $term) {
                    if ($term !== null && $term !== false && $term !== '') {
                        $terms[] = (string) $term;
                    }
                }
            } elseif ($processed !== null && $processed !== false && $processed !== '') {
                $terms[] = (string) $processed;
            }
        }
        $results = [];
        foreach ($terms as $i => $term) {
            $results[] = $this->executeQuerySpec(self::querySpec($options, $term, $i, $terms), $options);
        }
        return self::combineResults($results, $options['combineWith'] ?? null);
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string> $terms
     * @return array{term: string, fuzzy: mixed, prefix: bool, termBoost: float|int}
     */
    private static function querySpec(array $options, string $term, int $i, array $terms): array
    {
        $fuzzy = $options['fuzzy'] ?? false;
        $fuzzy = self::isFunction($fuzzy) ? $fuzzy($term, $i, $terms) : ($fuzzy ?: false);
        $prefix = $options['prefix'] ?? false;
        $prefix = self::isFunction($prefix) ? $prefix($term, $i, $terms) : $prefix === true;
        $boostTerm = $options['boostTerm'] ?? null;
        $termBoost = self::isFunction($boostTerm) ? $boostTerm($term, $i, $terms) : 1;
        return ['term' => $term, 'fuzzy' => $fuzzy, 'prefix' => (bool) $prefix, 'termBoost' => $termBoost];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $searchOptions
     * @return array<int, array{score: float, terms: list<string>, match: array<string, list<string>>}>
     */
    private function executeQuerySpec(array $spec, array $searchOptions): array
    {
        $options = $searchOptions + $this->searchOptions;
        $boost = $options['boost'] ?? [];
        $boosts = [];
        foreach ($options['fields'] ?? $this->fields as $field) {
            $boosts[(string) $field] = ($boost[$field] ?? 0) ?: 1;
        }
        $boostDocument = $options['boostDocument'] ?? null;
        $weights = ($options['weights'] ?? []) + self::DEFAULT_SEARCH_OPTIONS['weights'];
        $bm25 = ($options['bm25'] ?? []) + self::DEFAULT_BM25;
        $maxFuzzy = $options['maxFuzzy'] ?? 6;
        $term = $spec['term'];
        $termBoost = $spec['termBoost'];

        $results = [];
        $this->termResults($term, $term, 1, $termBoost, $boosts, $boostDocument, $bm25, $results);

        $prefixMatches = $spec['prefix'] ? $this->index->prefixItems($term) : [];
        $fuzzyMatches = null;
        if ($spec['fuzzy']) {
            $fuzzy = $spec['fuzzy'] === true ? 0.2 : $spec['fuzzy'];
            $maxDistance = $fuzzy < 1 ? min($maxFuzzy, (int) floor(self::jsLength($term) * $fuzzy + 0.5)) : $fuzzy;
            if ($maxDistance) {
                $fuzzyMatches = $this->index->fuzzyGet($term, (int) $maxDistance);
            }
        }

        if ($prefixMatches !== []) {
            $termLength = self::jsLength($term);
            foreach ($prefixMatches as [$matched]) {
                $matchedLength = self::jsLength($matched);
                $distance = $matchedLength - $termLength;
                if (!$distance) {
                    continue;
                }
                if ($fuzzyMatches !== null) {
                    unset($fuzzyMatches[$matched]);
                }
                $weight = $weights['prefix'] * $matchedLength / ($matchedLength + 0.3 * $distance);
                $this->termResults($term, $matched, $weight, $termBoost, $boosts, $boostDocument, $bm25, $results);
            }
        }

        if ($fuzzyMatches) {
            foreach ($fuzzyMatches as $matched => [, $distance]) {
                if (!$distance) {
                    continue;
                }
                $matched = (string) $matched;
                $matchedLength = self::jsLength($matched);
                $weight = $weights['fuzzy'] * $matchedLength / ($matchedLength + $distance);
                $this->termResults($term, $matched, $weight, $termBoost, $boosts, $boostDocument, $bm25, $results);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $searchOptions
     * @return array<int, array{score: float, terms: list<string>, match: array<string, list<string>>}>
     */
    private function executeWildcardQuery(array $searchOptions): array
    {
        $options = $searchOptions + $this->searchOptions;
        $boostDocument = $options['boostDocument'] ?? null;
        $results = [];
        foreach ($this->documentIds as $shortId => $id) {
            $score = $boostDocument !== null ? $boostDocument($id, '', $this->storedFields[$shortId] ?? null) : 1;
            $results[$shortId] = ['score' => $score, 'terms' => [], 'match' => []];
        }
        return $results;
    }

    /**
     * @param list<array<int, array<string, mixed>>> $results
     * @return array<int, array<string, mixed>>
     */
    private static function combineResults(array $results, ?string $combineWith): array
    {
        if ($results === []) {
            return [];
        }
        $operator = strtolower($combineWith ?? self::OR);
        if (!\in_array($operator, [self::OR, self::AND, self::AND_NOT], true)) {
            throw new \InvalidArgumentException("Invalid combination operator: {$combineWith}");
        }
        $combined = array_shift($results);
        foreach ($results as $other) {
            $combined = match ($operator) {
                self::OR => self::combineOr($combined, $other),
                self::AND => self::combineAnd($combined, $other),
                self::AND_NOT => array_diff_key($combined, $other),
            };
        }
        return $combined;
    }

    /**
     * @param array<int, array<string, mixed>> $a
     * @param array<int, array<string, mixed>> $b
     * @return array<int, array<string, mixed>>
     */
    private static function combineOr(array $a, array $b): array
    {
        foreach ($b as $shortId => $other) {
            if (!isset($a[$shortId])) {
                $a[$shortId] = $other;
                continue;
            }
            $a[$shortId]['score'] += $other['score'];
            $a[$shortId]['match'] = array_replace($a[$shortId]['match'], $other['match']);
            self::assignUniqueTerms($a[$shortId]['terms'], $other['terms']);
        }
        return $a;
    }

    /**
     * @param array<int, array<string, mixed>> $a
     * @param array<int, array<string, mixed>> $b
     * @return array<int, array<string, mixed>>
     */
    private static function combineAnd(array $a, array $b): array
    {
        $combined = [];
        foreach ($b as $shortId => $other) {
            if (!isset($a[$shortId])) {
                continue;
            }
            $existing = $a[$shortId];
            self::assignUniqueTerms($existing['terms'], $other['terms']);
            $combined[$shortId] = [
                'score' => $existing['score'] + $other['score'],
                'terms' => $existing['terms'],
                'match' => array_replace($existing['match'], $other['match']),
            ];
        }
        return $combined;
    }

    /**
     * @param list<string> $target
     * @param list<string> $source
     */
    private static function assignUniqueTerms(array &$target, array $source): void
    {
        foreach ($source as $term) {
            if (!\in_array($term, $target, true)) {
                $target[] = $term;
            }
        }
    }

    /**
     * Score $derivedTerm (an exact, prefix or fuzzy match of $sourceTerm) in every
     * searched field, adding to $results.
     *
     * @param array<string, int|float> $fieldBoosts
     * @param array{k: float, b: float, d: float} $bm25
     * @param array<int, array<string, mixed>> $results
     */
    private function termResults(
        string $sourceTerm,
        string $derivedTerm,
        float|int $termWeight,
        float|int $termBoost,
        array $fieldBoosts,
        mixed $boostDocument,
        array $bm25,
        array &$results,
    ): void {
        foreach ($fieldBoosts as $field => $fieldBoost) {
            $field = (string) $field;
            $fieldId = $this->fieldIds[$field] ?? null;
            if ($fieldId === null) {
                continue;
            }
            // Read the term's entry again for every field: removing stale documents
            // below may change it, as it does in MiniSearch.
            $termFreqs = $this->index->get($derivedTerm)[$fieldId] ?? null;
            if ($termFreqs === null) {
                continue;
            }
            $matchingFields = \count($termFreqs);
            $avgFieldLength = $this->avgFieldLength[$fieldId] ?? null;
            $stale = [];
            foreach ($termFreqs as $shortId => $termFreq) {
                if (!\array_key_exists($shortId, $this->documentIds)) {
                    // A discarded document: drop its entry (after the loop, to avoid copying).
                    $stale[] = $shortId;
                    $matchingFields--;
                    continue;
                }
                $docBoost = $boostDocument !== null
                    ? $boostDocument($this->documentIds[$shortId], $derivedTerm, $this->storedFields[$shortId] ?? null)
                    : 1;
                if (!$docBoost) {
                    continue;
                }
                $fieldLength = $this->fieldLength[$shortId][$fieldId] ?? 0;
                $raw = self::bm25Score($termFreq, $matchingFields, $this->documentCount, $fieldLength, $avgFieldLength, $bm25);
                $weighted = $termWeight * $termBoost * $fieldBoost * $docBoost * $raw;
                if (isset($results[$shortId])) {
                    $results[$shortId]['score'] += $weighted;
                    if (!\in_array($sourceTerm, $results[$shortId]['terms'], true)) {
                        $results[$shortId]['terms'][] = $sourceTerm;
                    }
                    $results[$shortId]['match'][$derivedTerm][] = $field;
                } else {
                    $results[$shortId] = ['score' => $weighted, 'terms' => [$sourceTerm], 'match' => [$derivedTerm => [$field]]];
                }
            }
            unset($termFreqs);
            foreach ($stale as $shortId) {
                $this->removeTerm($fieldId, $shortId, $derivedTerm);
            }
        }
    }

    /** @param array{k: float, b: float, d: float} $params */
    private static function bm25Score(
        int|float $termFreq,
        int $matchingCount,
        int $totalCount,
        int|float $fieldLength,
        int|float|null $avgFieldLength,
        array $params,
    ): float {
        ['k' => $k, 'b' => $b, 'd' => $d] = $params;
        $invDocFreq = log(1 + ($totalCount - $matchingCount + 0.5) / ($matchingCount + 0.5));
        // JavaScript divides by zero to Infinity; keep the same result instead of raising.
        $lengthRatio = $avgFieldLength ? $fieldLength / $avgFieldLength : INF;
        return $invDocFreq * ($d + $termFreq * ($k + 1) / ($termFreq + $k * (1 - $b + $b * $lengthRatio)));
    }

    // -- index internals ---------------------------------------------------------

    private function addTerm(int $fieldId, int $shortId, string $term): void
    {
        $data = &$this->index->fetchRef($term);
        $data[$fieldId][$shortId] = ($data[$fieldId][$shortId] ?? 0) + 1;
    }

    private function removeTerm(int $fieldId, int $shortId, string $term): void
    {
        if (!$this->index->has($term)) {
            $this->warnDocumentChanged($shortId, $fieldId, $term);
            return;
        }
        $data = &$this->index->fetchRef($term);
        if (!isset($data[$fieldId]) || !\array_key_exists($shortId, $data[$fieldId])) {
            $this->warnDocumentChanged($shortId, $fieldId, $term);
        } elseif ($data[$fieldId][$shortId] <= 1) {
            if (\count($data[$fieldId]) <= 1) {
                unset($data[$fieldId]);
            } else {
                unset($data[$fieldId][$shortId]);
            }
        } else {
            $data[$fieldId][$shortId]--;
        }
        $empty = $data === [];
        unset($data);
        if ($empty) {
            $this->index->delete($term);
        }
    }

    private function warnDocumentChanged(int $shortId, int $fieldId, string $term): void
    {
        $name = array_search($fieldId, $this->fieldIds, true);
        if ($name === false) {
            return;
        }
        $id = $this->documentIds[$shortId] ?? null;
        ($this->logger)(
            'warn',
            'MiniSearch: document with ID ' . self::describeId($id) . " has changed before removal: term \"{$term}\" "
                . "was not present in field \"{$name}\". Removing a document after it has changed can corrupt the index!",
            'version_conflict',
        );
    }

    private function addDocumentId(string $key, mixed $id): int
    {
        $shortId = $this->nextId;
        $this->idToShortId[$key] = $shortId;
        $this->documentIds[$shortId] = $id;
        $this->documentCount++;
        $this->nextId++;
        return $shortId;
    }

    private function addFieldLength(int $shortId, int $fieldId, int $count, int $length): void
    {
        self::setAt($this->fieldLength[$shortId], $fieldId, $length);
        $average = ($this->avgFieldLength[$fieldId] ?? 0) ?: 0;
        $total = $average * $count + $length;
        self::setAt($this->avgFieldLength, $fieldId, $total / ($count + 1));
    }

    private function removeFieldLength(int $fieldId, int $count, int $length): void
    {
        if ($count === 1) {
            self::setAt($this->avgFieldLength, $fieldId, 0);
            return;
        }
        $total = (($this->avgFieldLength[$fieldId] ?? 0) ?: 0) * $count - $length;
        self::setAt($this->avgFieldLength, $fieldId, $total / ($count - 1));
    }

    /**
     * Set $values[$index], filling any gap with null like a sparse JavaScript array.
     *
     * @param list<mixed>|null $values
     */
    private static function setAt(?array &$values, int $index, mixed $value): void
    {
        $values ??= [];
        for ($i = \count($values); $i < $index; $i++) {
            $values[$i] = null;
        }
        $values[$index] = $value;
    }

    private function saveStoredFields(int $shortId, mixed $document): void
    {
        if ($this->storeFields === []) {
            return;
        }
        $stored = $this->storedFields[$shortId] ?? [];
        foreach ($this->storeFields as $name) {
            $value = ($this->extractField)($document, $name);
            if ($value !== null) {
                $stored[$name] = $value;
            }
        }
        $this->storedFields[$shortId] = $stored;
    }

    // -- saving and loading ------------------------------------------------------

    /**
     * The index as data in the layout of MiniSearch's toJSON(). Maps keyed by
     * number are stdClass objects, so json_encode() writes them as JSON objects.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        // JSON.stringify writes integer keys in ascending order, so sort them too.
        $index = [];
        foreach ($this->index->items() as [$term, $fieldIndex]) {
            ksort($fieldIndex);
            $data = new \stdClass();
            foreach ($fieldIndex as $fieldId => $freqs) {
                ksort($freqs);
                $data->{(string) $fieldId} = (object) $freqs;
            }
            $index[] = [$term, $data];
        }
        $documentIds = $this->documentIds;
        ksort($documentIds);
        $fieldLengths = $this->fieldLength;
        ksort($fieldLengths);
        $fieldLength = new \stdClass();
        foreach ($fieldLengths as $shortId => $lengths) {
            $fieldLength->{(string) $shortId} = $lengths;
        }
        $stored = $this->storedFields;
        ksort($stored);
        $storedFields = new \stdClass();
        foreach ($stored as $shortId => $fields) {
            $storedFields->{(string) $shortId} = (object) self::jsOrdered($fields);
        }
        return [
            'documentCount' => $this->documentCount,
            'nextId' => $this->nextId,
            'documentIds' => (object) $documentIds,
            'fieldIds' => (object) $this->fieldIds,
            'fieldLength' => $fieldLength,
            'averageFieldLength' => $this->avgFieldLength,
            'storedFields' => $storedFields,
            'dirtCount' => $this->dirtCount,
            'index' => $index,
            'serializationVersion' => self::SERIALIZATION_VERSION,
        ];
    }

    /**
     * The index as a JSON string that MiniSearch's loadJSON() can read.
     * Stored fields and IDs must be JSON serializable.
     */
    public function toJson(int $flags = 0): string
    {
        return json_encode($this, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Load an index saved by toJson() or by MiniSearch's JSON.stringify(). Pass
     * the same options (fields, storeFields, tokenize and so on) that were used
     * to build it.
     *
     * @param array<string, mixed> $options
     */
    public static function loadJson(string $json, array $options): self
    {
        if (!isset($options['fields'])) {
            throw new \InvalidArgumentException(
                'MiniSearch: loadJson should be given the same options used when serializing the index'
            );
        }
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('MiniSearch: the JSON does not hold a serialized index');
        }
        return self::loadArray($data, $options);
    }

    /**
     * Load an index from decoded JSON (json_decode($json, true)).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     */
    public static function loadArray(array $data, array $options): self
    {
        if (!isset($options['fields'])) {
            throw new \InvalidArgumentException(
                'MiniSearch: loadJson should be given the same options used when serializing the index'
            );
        }
        $version = $data['serializationVersion'] ?? null;
        if ($version !== 1 && $version !== 2) {
            throw new \InvalidArgumentException(
                'MiniSearch: cannot deserialize an index created with an incompatible version'
            );
        }
        $ms = new self($options);
        $ms->documentCount = (int) $data['documentCount'];
        $ms->nextId = (int) $data['nextId'];
        $ms->fieldIds = array_map('intval', $data['fieldIds']);
        $ms->avgFieldLength = array_values($data['averageFieldLength']);
        $ms->dirtCount = (int) ($data['dirtCount'] ?? 0);
        $ms->documentIds = [];
        $ms->idToShortId = [];
        foreach ($data['documentIds'] as $shortId => $id) {
            $ms->documentIds[(int) $shortId] = $id;
            $ms->idToShortId[self::idKey($id)] = (int) $shortId;
        }
        $ms->fieldLength = [];
        foreach ($data['fieldLength'] as $shortId => $lengths) {
            $ms->fieldLength[(int) $shortId] = array_values($lengths);
        }
        $ms->storedFields = [];
        foreach ($data['storedFields'] as $shortId => $stored) {
            $ms->storedFields[(int) $shortId] = $stored;
        }
        $ms->index = new TermTree();
        foreach ($data['index'] as [$term, $fieldData]) {
            $entry = [];
            foreach ($fieldData as $fieldId => $freqs) {
                if ($version === 1) {
                    $freqs = $freqs['ds'];
                }
                foreach ($freqs as $shortId => $freq) {
                    $entry[(int) $fieldId][(int) $shortId] = $freq;
                }
            }
            $ms->index->set((string) $term, $entry);
        }
        return $ms;
    }

    // -- defaults that mirror MiniSearch -----------------------------------------

    /** Read a field from an array (doc[name]), an ArrayAccess or an object (doc->name). */
    public static function defaultExtractField(mixed $document, string $fieldName): mixed
    {
        if (\is_array($document) || $document instanceof \ArrayAccess) {
            return $document[$fieldName] ?? null;
        }
        if (\is_object($document)) {
            return $document->{$fieldName} ?? null;
        }
        return null;
    }

    /** Turn a field value into text the way JavaScript's toString() would. */
    public static function defaultStringifyField(mixed $value, ?string $fieldName = null): string
    {
        return self::jsString($value);
    }

    /**
     * Split on spaces, newlines and Unicode punctuation, like MiniSearch.
     *
     * @return list<string>
     */
    public static function defaultTokenize(string $text, ?string $fieldName = null): array
    {
        $tokens = preg_split('/[' . UnicodeData::SEPARATOR_CLASS . ']+/u', $text);
        if ($tokens === false) {
            throw new \InvalidArgumentException('MiniSearch: text is not valid UTF-8');
        }
        return $tokens;
    }

    /** Lowercase the term, like MiniSearch. */
    public static function defaultProcessTerm(string $term, ?string $fieldName = null): string
    {
        return mb_strtolower($term, 'UTF-8');
    }

    public static function defaultLogger(string $level, string $message, ?string $code = null): void
    {
        trigger_error($message, $level === 'warn' || $level === 'error' ? E_USER_WARNING : E_USER_NOTICE);
    }

    // -- small helpers -----------------------------------------------------------

    private static function jsString(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            $value === true => 'true',
            $value === false => 'false',
            $value === null => '',
            \is_int($value) => (string) $value,
            \is_float($value) => self::jsNumber($value),
            \is_array($value) && array_is_list($value) => implode(',', array_map(
                static fn (mixed $v): string => $v === null ? '' : self::jsString($v),
                $value,
            )),
            $value instanceof \Stringable => (string) $value,
            \is_array($value), \is_object($value) => '[object Object]',
            default => (string) $value,
        };
    }

    private static function jsNumber(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        if (floor($value) === $value && abs($value) < 1e21) {
            return number_format($value, 0, '.', '');
        }
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** Length in UTF-16 code units, as JavaScript's String.length counts. */
    private static function jsLength(string $text): int
    {
        return intdiv(\strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Reorder an array's keys the way JavaScript's Object.keys does: integer-like
     * keys first, ascending, then the rest in insertion order.
     *
     * @param array<array-key, mixed> $object
     * @return array<array-key, mixed>
     */
    private static function jsOrdered(array $object): array
    {
        $numeric = [];
        $other = [];
        foreach ($object as $key => $value) {
            $text = (string) $key;
            if (self::isArrayIndex($text)) {
                $numeric[$key] = $value;
            } else {
                $other[$key] = $value;
            }
        }
        if ($numeric === []) {
            return $object;
        }
        ksort($numeric, SORT_NUMERIC);
        return $numeric + $other;
    }

    private static function isArrayIndex(string $key): bool
    {
        return $key !== '' && ctype_digit($key) && ($key === '0' || $key[0] !== '0')
            && (\strlen($key) < 10 || (float) $key < 4294967295);
    }

    /** @param list<string> $tokens */
    private static function uniqueCount(array $tokens): int
    {
        $seen = [];
        foreach ($tokens as $token) {
            $seen['t' . $token] = true;
        }
        return \count($seen);
    }

    /** A key that keeps 1 and "1" apart, as a JavaScript Map does. */
    private static function idKey(mixed $id): string
    {
        return match (true) {
            \is_int($id) => 'n' . $id,
            \is_float($id) => floor($id) === $id && abs($id) < 2 ** 53 ? 'n' . (int) $id : 'n' . self::jsNumber($id),
            \is_string($id) => 's' . $id,
            \is_bool($id) => $id ? 'btrue' : 'bfalse',
            $id instanceof \Stringable => 'o' . $id::class . ':' . $id,
            default => throw new \InvalidArgumentException('MiniSearch: document IDs must be strings or numbers'),
        };
    }

    private static function describeId(mixed $id): string
    {
        return \is_scalar($id) || $id instanceof \Stringable ? self::jsString($id) : get_debug_type($id);
    }

    private static function isFunction(mixed $value): bool
    {
        return $value instanceof \Closure || (\is_object($value) && \is_callable($value))
            || (\is_array($value) && \is_callable($value));
    }

    /** @param array<string, mixed> $options */
    private static function checkSearchOptions(array $options, string $where): void
    {
        $unknown = array_diff(array_keys($options), self::SEARCH_OPTION_NAMES);
        if ($unknown !== []) {
            throw new \InvalidArgumentException("MiniSearch: unknown {$where} option(s): " . implode(', ', $unknown));
        }
    }

    /**
     * Call $fn with only as many arguments as it accepts. JavaScript, and PHP
     * functions written in PHP, ignore extra arguments, but PHP's built-in
     * functions (such as 'strtolower') refuse them.
     */
    private static function adapt(callable $fn, int $wanted): \Closure
    {
        $closure = \Closure::fromCallable($fn);
        $reflection = new \ReflectionFunction($closure);
        if ($reflection->isVariadic() || $reflection->getNumberOfParameters() >= $wanted) {
            return $closure;
        }
        $arity = $reflection->getNumberOfParameters();
        return static fn (mixed ...$args): mixed => $closure(...\array_slice($args, 0, $arity));
    }
}
