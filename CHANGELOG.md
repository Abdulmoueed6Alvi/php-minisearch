# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [0.1.0] - 2026-12-19

### Added

- `MiniSearch` class ported from MiniSearch 7.2.0: indexing, removal, discard, replace and vacuum; exact, prefix,
  fuzzy, combined and wildcard queries; field, term and document boosting; filters; BM25+ ranking; auto-suggest.
- `toJson()` and `loadJson()` with MiniSearch's serialization format (versions 1 and 2), so indexes move between
  PHP and JavaScript.
- Tests that run the same scenarios in MiniSearch 7.2.0 with Node.js and compare indexes, scores and suggestions.

[0.1.0]: https://github.com/Abdulmoueed6Alvi/php-minisearch/releases/tag/v0.1.0
