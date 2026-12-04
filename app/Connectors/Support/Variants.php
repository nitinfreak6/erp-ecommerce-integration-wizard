<?php

namespace App\Connectors\Support;

/**
 * Every connector reads one record per variant (one per SKU), because the SKU is what records are matched on.
 * A variant also says which product it belongs to, so a target that can create a product with options
 * (see GroupsVariants) can put the variants back together. Other targets create each variant as its own product.
 */
final class Variants
{
    /** The default heads-up: the variant is created on its own. */
    public const NOTE = 'Variant. It is created as its own product, not grouped with the other variants of the same product.';

    /** Used when the engine creates the variants of a product together. */
    public const NOTE_GROUPED = 'Variant. It is created together with the other variants of its product, as one product with options.';

    public const NOTE_PARTLY_THERE = 'Variant. Some variants of this product already exist there, so this one is created as its own product.';

    public const NOTE_ALONE = 'Variant. The other variants of this product are not part of this run, so it is created as its own product.';

    /**
     * @param  string  $ref  the product's id in the source, the same for all its variants
     * @param  int  $size  how many variants the product has in the source
     * @param  array<string,string>  $options  option name => this variant's value, e.g. ['Size' => 'M']
     * @return array{ref:string,title:string,size:int,options:array<string,string>}
     */
    public static function group(string $ref, string $title, int $size, array $options): array
    {
        return ['ref' => $ref, 'title' => $title, 'size' => $size, 'options' => $options];
    }

    /** A record is only groupable when it has a product, at least two variants and some options. */
    public static function groupOf(array $record): ?array
    {
        $g = $record['group'] ?? null;

        return is_array($g) && filled($g['ref'] ?? null) && (int) ($g['size'] ?? 0) >= 2 && ($g['options'] ?? []) !== [] ? $g : null;
    }
}
