<?php

namespace App\Connectors\Support;

/**
 * Stock is copied as a first count, and a source's number is the whole of what it holds. So a product that
 * already has stock anywhere in the target is left alone: counting it into another location too would
 * count it twice.
 */
final class StockElsewhere
{
    private const NAMED = 3;

    /**
     * The dry-run decision for such a stock line. 'warn' makes the wizard point it out, because the visitor
     * chose a location that is empty and may expect the stock to arrive there.
     *
     * @param  array<string,int|float>  $held  location name => stock there; only places that hold some
     * @return array{action:string,reason:string,warn:bool}
     */
    public static function skip(array $held): array
    {
        arsort($held);
        $named = [];
        foreach (array_slice($held, 0, self::NAMED, true) as $place => $quantity) {
            $named[] = $place.': '.self::number((float) $quantity);
        }
        $more = count($held) - count($named);

        return [
            'action' => 'skip',
            'reason' => 'Stock not copied: this product already has stock at another location ('.implode(', ', $named)
                .($more > 0 ? " and {$more} more" : '').'). Adding it here too would count it twice.',
            'warn' => true,
        ];
    }

    private static function number(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
    }
}
