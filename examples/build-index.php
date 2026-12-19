<?php

// Build a search index in PHP and save it as JSON for the browser.
//   php examples/build-index.php > examples/search-index.json
// Then open examples/search.html (it loads MiniSearch from a CDN and the JSON).

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use MiniSearch\MiniSearch;

$pages = [
    ['id' => '/install', 'title' => 'Installation', 'text' => 'Install the package with Composer and require the autoloader.'],
    ['id' => '/search', 'title' => 'Searching', 'text' => 'Use prefix search for search-as-you-type and fuzzy search for typos.'],
    ['id' => '/ranking', 'title' => 'Ranking', 'text' => 'Results are ranked with BM25+. Boost fields such as the title.'],
    ['id' => '/browser', 'title' => 'Search in the browser', 'text' => 'Load the saved index with MiniSearch.loadJSON and search without a server.'],
];

// The browser must use the same fields and storeFields when it loads the index.
$search = new MiniSearch(['fields' => ['title', 'text'], 'storeFields' => ['title']]);
$search->addAll($pages);

echo $search->toJson(), "\n";
