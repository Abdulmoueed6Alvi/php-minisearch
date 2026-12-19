<?php

declare(strict_types=1);

namespace MiniSearch;

/**
 * The query that matches every document: MiniSearch::wildcard(), like
 * MiniSearch.wildcard in JavaScript.
 */
final class Wildcard
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }
}
