# MiniSearch for PHP

[![CI](https://github.com/Abdulmoueed6Alvi/php-minisearch/actions/workflows/ci.yml/badge.svg)](https://github.com/Abdulmoueed6Alvi/php-minisearch/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/abdulmoueed6alvi/minisearch.svg)](https://packagist.org/packages/abdulmoueed6alvi/minisearch)
[![license](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Tiny in-memory full-text search for PHP, with prefix search, fuzzy matching, field boosting, auto-suggest and
BM25+ ranking. A faithful port of [MiniSearch](https://github.com/lucaong/minisearch), and its indexes are
interchangeable with it: **build a search index in PHP, search it in the browser**.

```php
use MiniSearch\MiniSearch;

$search = new MiniSearch(['fields' => ['title', 'text'], 'storeFields' => ['title']]);
$search->addAll([
    ['id' => 1, 'title' => 'Moby Dick', 'text' => 'Call me Ishmael. Some years ago...'],
    ['id' => 2, 'title' => 'Zen and the Art of Motorcycle Maintenance', 'text' => 'I can see by my watch...'],
    ['id' => 3, 'title' => 'Neuromancer', 'text' => 'The sky above the port was the color of television...'],
    ['id' => 4, 'title' => 'Zen and the Art of Archery', 'text' => 'At first sight it must seem intolerably degrading...'],
]);

$search->search('zen art motorcycle');          // [['id' => 2, 'score' => 9.93, 'title' => 'Zen and the Art of Motorcycle...', ...], ['id' => 4, ...]]
$search->search('moto', ['prefix' => true]);    // search as you type
$search->search('ismael', ['fuzzy' => 0.2]);    // typos are fine: finds "Ishmael"
$search->autoSuggest('zen ar');                 // [['suggestion' => 'zen archery art', ...], ['suggestion' => 'zen art', ...]]

file_put_contents('search-index.json', $search->toJson());   // MiniSearch.loadJSON() reads this in the browser
```

## Why

MiniSearch is one of the most popular client-side search libraries in JavaScript. Static sites, documentation sites and
Jamstack apps use it to search in the browser with no server. But when the site is built with PHP (a Laravel,
Symfony or WordPress export, a Jigsaw or Sculpin site, a custom generator), there was no way to build the index at
build time: every visitor's browser had to download all the documents and index them again.

PHP has search servers (Elasticsearch, Meilisearch, Algolia clients), database full-text search and TNTSearch, but
nothing that writes an index MiniSearch can load. This package fills that gap:

- **Same index format.** `toJson()` writes exactly what MiniSearch's `JSON.stringify(index)` writes (the test suite
  checks it byte for byte), and `loadJson()` reads indexes saved in JavaScript.
- **Same results.** The tests run every query in MiniSearch 7.2.0 (Node.js) too and compare every score, matched
  term and field, including prefix, fuzzy, combined, wildcard and boosted queries, removals and vacuuming.
- **Also a good search engine on its own.** Small and fast enough for thousands of documents in a request, a CLI
  tool or a long-running worker. No dependencies other than `mbstring`.

## Install

```sh
composer require abdulmoueed6alvi/minisearch
```

PHP 8.1 or newer with the `mbstring` extension.

## Usage

### Indexing

```php
$search = new MiniSearch([
    'fields' => ['title', 'text'],            // fields to index (required)
    'storeFields' => ['title', 'category'],   // fields returned with each result
    'idField' => 'id',                        // default
]);
$search->add(['id' => 1, 'title' => '...', 'text' => '...', 'category' => 'fiction']);
$search->addAll($documents);
```

Documents can be arrays, `ArrayAccess` objects or plain objects with public properties. Fields that are missing or
`null` are skipped. Numbers, booleans and lists are turned into text the way JavaScript does, so `1984` is found by
the query `"1984"`. IDs can be strings or numbers, and as in JavaScript `1` and `"1"` are different IDs.

### Search options

Every option can be passed to `search()`, or set once with `new MiniSearch([..., 'searchOptions' => [...]])`.
The names are the same as in MiniSearch.

```php
$search->search('zen art');                                    // documents with "zen" OR "art", best first
$search->search('zen art', ['combineWith' => 'and']);          // both words
$search->search('zen', ['fields' => ['title']]);               // only in these fields
$search->search('zen', ['boost' => ['title' => 2]]);           // a title match counts twice
$search->search('moto', ['prefix' => true]);                   // "moto" matches "motorcycle"
$search->search('ismael', ['fuzzy' => 0.2]);                   // up to 20% of the word length in typos
$search->search('ismael', ['fuzzy' => 2]);                     // up to 2 edits
$search->search('zen', ['filter' => fn (array $r) => $r['category'] === 'fiction']);
$search->search('zen', ['boostDocument' => fn ($id, $term, ?array $stored) => $stored['category'] === 'fiction' ? 2 : 1]);
$search->search('zen art', ['prefix' => fn (string $term, int $i, array $terms) => $i === count($terms) - 1]);
```

| Option | Default | Meaning |
|---|---|---|
| `fields` | all | Fields to search in |
| `combineWith` | `'or'` | `'or'`, `'and'` or `'and_not'` |
| `prefix` | `false` | `true`, or `fn($term, $i, $terms)` |
| `fuzzy` | `false` | `true` (= 0.2), a fraction of the term length, a number of edits, or `fn($term, $i, $terms)` |
| `maxFuzzy` | `6` | Cap for a fractional `fuzzy` |
| `boost` | `[]` | Field weights, for example `['title' => 2]` |
| `boostTerm` | none | `fn($term, $i, $terms)` returning a weight for each query term |
| `boostDocument` | none | `fn($id, $term, $storedFields)` returning a weight; `0` drops the document |
| `weights` | `['prefix' => 0.375, 'fuzzy' => 0.45]` | How much prefix and fuzzy matches count compared to exact ones |
| `filter` | none | `fn($result)` returning `true` to keep a result |
| `tokenize`, `processTerm` | as indexing | Change how the query is split and normalized |
| `bm25` | `['k' => 1.2, 'b' => 0.7, 'd' => 0.5]` | BM25+ parameters |

Each result is an array with `id`, `score`, `terms` (the matched words in the documents), `queryTerms` (the query
words that matched), `match` (which fields each word was found in) and the stored fields.

### Combined queries and the wildcard

```php
$search->search([
    'combineWith' => 'and',
    'queries' => [
        ['combineWith' => 'or', 'queries' => ['zen', 'archery']],
        ['queries' => ['motorcycle'], 'prefix' => true],
    ],
]);

$search->search(MiniSearch::wildcard());                                                   // every document
$search->search(['combineWith' => 'and_not', 'queries' => [MiniSearch::wildcard(), 'zen']]); // all without "zen"
```

### Auto-suggest

```php
$search->autoSuggest('zen ar');
// [['suggestion' => 'zen archery art', 'terms' => ['zen', 'archery', 'art'], 'score' => 3.49],
//  ['suggestion' => 'zen art', 'terms' => ['zen', 'art'], 'score' => 2.37]]

$search->autoSuggest('neromancer', ['fuzzy' => 0.2]);   // [['suggestion' => 'neuromancer', ...]]
```

By default every word must match and the last one is a prefix. Change the defaults with `'autoSuggestOptions'`.

### Custom text processing

```php
$search = new MiniSearch([
    'fields' => ['title', 'text'],
    // Split text into words. $fieldName is null when tokenizing a query.
    'tokenize' => fn (string $text, ?string $fieldName) => preg_split('/[\s\-]+/u', $text),
    // Normalize each word: return a string, a list of strings, or null to drop it.
    'processTerm' => function (string $term, ?string $fieldName) {
        $term = mb_strtolower($term);
        return in_array($term, ['a', 'and', 'the'], true) ? null : $term;
    },
    // Read nested fields like "author.name".
    'extractField' => fn (array $doc, string $field) => array_reduce(
        explode('.', $field), fn ($value, $key) => is_array($value) ? ($value[$key] ?? null) : null, $doc,
    ),
]);
```

Callbacks may take fewer arguments than MiniSearch passes, and built-in functions work too
(`'processTerm' => 'strtolower'`). The defaults are available with `MiniSearch::getDefault('tokenize')` and so on.

When you load the index in the browser, give MiniSearch the same text processing, or queries will not find the
words the index holds.

### Removing and updating documents

```php
$search->remove($document);     // needs the document as it was indexed
$search->discard($id);          // by ID only; index entries are cleaned up lazily
$search->replace($newVersion);  // discard + add
$search->removeAll();           // empty the index
$search->vacuum();              // clean up after many discards (also runs automatically)
```

### Saving and loading

```php
$json = $search->toJson();      // or json_encode($search)
$search = MiniSearch::loadJson($json, ['fields' => ['title', 'text'], 'storeFields' => ['title']]);
```

Pass the same options that were used to build the index. In the browser:

```js
import MiniSearch from 'minisearch'

const json = await (await fetch('/search-index.json')).text()
const search = MiniSearch.loadJSON(json, { fields: ['title', 'text'], storeFields: ['title'] })
search.search('zen', { prefix: true, fuzzy: 0.2 })
```

[examples/build-index.php](examples/build-index.php) and [examples/search.html](examples/search.html) show a
complete static-site search.

## Differences from MiniSearch

- Options and results are PHP arrays; the wildcard is `MiniSearch::wildcard()`.
- `documentCount()`, `termCount()`, `dirtCount()`, `dirtFactor()` and `isVacuuming()` are methods.
- There are no async methods: `vacuum()` runs at once, and `addAllAsync()` and `loadJSONAsync()` are not needed.
- PHP turns array keys such as `"2024"` into integers. In a result's `match`, a term that looks like a number may be
  an integer key; `terms` and `queryTerms` are always strings.
- Lowercasing uses `mb_strtolower()`. It matches JavaScript's `toLowerCase()` for nearly all text; PHP before 8.3
  does not turn a final Greek sigma into `ς`.
- The default logger reports with `trigger_error()`. Pass `'logger' => fn ($level, $message, $code) => ...` to
  send warnings elsewhere.

## Development

```sh
composer install
cd tests/js && npm install && cd ../..   # MiniSearch 7.2.0, for the compatibility tests
vendor/bin/phpunit
```

The compatibility tests are skipped when Node.js or the npm package are missing.

## License

MIT. This is a port of [MiniSearch](https://github.com/lucaong/minisearch) by Luca Ongaro, also MIT licensed; both
notices are in [LICENSE](LICENSE).
