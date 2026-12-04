<?php

namespace Database\Seeders;

use App\Models\Platform;
use Illuminate\Database\Seeder;

class PlatformSeeder extends Seeder
{
    public function run(): void
    {
        $order = 0;

        foreach (config('connectors.platforms') as $slug => $cfg) {
            $implemented = ($cfg['connector'] ?? null) && class_exists($cfg['connector']);

            // firstOrCreate: re-seeding must never undo what an admin changed.
            Platform::firstOrCreate(['slug' => $slug], [
                'name' => $cfg['label'],
                'type' => $cfg['type'],
                'status' => $implemented ? ($cfg['seed_status'] ?? Platform::STATUS_ACTIVE) : Platform::STATUS_COMING_SOON,
                'sort_order' => ++$order,
                'entities' => $cfg['entities'],
                'mapping_defaults' => [
                    // Match keys decide what counts as a duplicate.
                    'match_keys' => ['products' => 'sku', 'orders' => 'reference', 'inventory' => 'sku', 'fulfilment' => 'order_reference'],
                ],
            ]);
        }
    }
}
