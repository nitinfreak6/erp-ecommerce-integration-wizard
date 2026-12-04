<?php

namespace App\Services;

use App\Models\SyncRun;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * One table on the Results page: a run's records, a page at a time, narrowed by a search. Each table has its own
 * page and search in the address (products_page, products_q ...), so using one leaves the others as they were.
 */
class ResultsTable
{
    public const PER_PAGE = 50;

    /** A search box only earns its place once there is something to look through. */
    public const SEARCH_FROM = 11;

    /** @return array{run:SyncRun,entity:string,search:string,rows:LengthAwarePaginator,total:int,searchable:bool,hasQuantity:bool} */
    public function for(SyncRun $run, mixed $search, mixed $page): array
    {
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $page = is_numeric($page) ? max(1, (int) $page) : 1;
        $entity = $run->entity;

        $query = $run->records()->getQuery()->orderBy('id');
        if ($search !== '') {
            $this->match($query, $search);
        }

        $matches = (clone $query)->count();
        // A page past the end (an old link, or a narrower search) shows the last page instead of nothing.
        $page = min($page, max(1, (int) ceil($matches / self::PER_PAGE)));

        $rows = $query->paginate(self::PER_PAGE, ['*'], "{$entity}_page", $page)
            ->withQueryString()
            ->fragment("table-{$entity}");

        $total = $run->records->count();

        return [
            'run' => $run,
            'entity' => $entity,
            'search' => $search,
            'rows' => $rows,
            'total' => $total,
            'searchable' => $total >= self::SEARCH_FROM || $search !== '',
            'hasQuantity' => $run->records->contains(fn ($r) => isset($r->payload['quantity'])),
        ];
    }

    /** The name, the SKU or order number, or either id. Capitals do not matter, and % and _ are ordinary characters. */
    private function match(\Illuminate\Database\Eloquent\Builder $query, string $search): void
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
        $grammar = $query->getQuery()->getGrammar();

        $query->where(function ($where) use ($like, $grammar) {
            foreach (['payload->name', 'match_key', 'source_ref', 'target_ref'] as $column) {
                $where->orWhereRaw('lower('.$grammar->wrap($column).") like ? escape '!'", [$like]);
            }
        });
    }
}
