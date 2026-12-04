<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** The numbers an admin looks for first: who is new, who is hot, and who asked to talk. */
class LeadStats extends StatsOverviewWidget
{
    /** "New" means first seen within this many days. */
    public const NEW_DAYS = 7;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $new = Lead::where('created_at', '>=', now()->subDays(self::NEW_DAYS))->count();
        $total = Lead::count();
        $hot = Lead::where('temperature', 'hot')->count();
        $quotes = Lead::where('status', Lead::STATUS_QUOTE)->count();
        $calls = Lead::where('status', Lead::STATUS_CALL)->count();

        return [
            Stat::make('New leads', number_format($new))
                ->description('In the last '.self::NEW_DAYS.' days · '.number_format($total).' in total')
                ->icon('heroicon-o-user-plus')
                ->url(LeadResource::getUrl('index')),

            Stat::make('Hot leads', number_format($hot))
                ->description('Click to see them')
                ->icon('heroicon-o-fire')
                ->color('danger')
                ->url(LeadResource::getUrl('index', ['filters' => ['temperature' => ['value' => 'hot']]])),

            // One card for both requests; the line under it says how they split.
            Stat::make('Quote or call requests', number_format($quotes + $calls))
                ->description(number_format($quotes).' quote · '.number_format($calls).' call')
                ->icon('heroicon-o-phone-arrow-down-left')
                ->color('warning'),   // no link: the lead list filters one status at a time
        ];
    }
}
