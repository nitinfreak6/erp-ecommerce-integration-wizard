<?php

namespace App\Connectors\Contracts;

/**
 * A source whose product records say where they sit among its own categories, so the visitor can match those
 * to categories of the target:
 * 'category_match' => ['kind' => 'category'|'website', 'path' => [['key' => stable id, 'name' => ...], ...]]
 * The path runs from the main category down to the product's own.
 */
interface ProvidesCategoryGroups
{
}
