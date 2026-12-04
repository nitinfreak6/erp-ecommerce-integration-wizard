<?php

namespace App\Http\Controllers;

use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use App\Connectors\Contracts\MatchesCategories;
use App\Connectors\Contracts\ProvidesCategoryGroups;
use App\Http\Controllers\Concerns\AuthorizesWizardSession;
use App\Models\SyncSession;
use App\Services\SyncEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The last part of the Records step, when both sides group products in their own way: the visitor matches
 * each source group to one of the target's categories. Every match is optional.
 */
class CategoryMatchController extends Controller
{
    use AuthorizesWizardSession;

    private const EXAMPLES = 3;

    public function __construct(private readonly ConnectorManager $connectors, private readonly SyncEngine $engine) {}

    public function show(Request $request, SyncSession $session)
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->unlessReady($session)) {
            return $redirect;
        }

        $limit = $this->engine->counts($session)['products'] ?? 0;
        [$source, $target] = [$this->connector($session, 'source'), $this->connector($session, 'target')];
        if ($limit === 0 || ! $source instanceof ProvidesCategoryGroups || ! $target instanceof MatchesCategories) {
            return redirect()->route('wizard.step', [$session, 6]);
        }

        try {
            $groups = $this->groups($source->fetch('products', $limit, 0), $target, $this->engine->updatesExisting($session));
        } catch (ConnectorException $e) {
            return view('wizard.categories', ['session' => $session, 'groups' => [], 'chosen' => [], 'loadError' => $e->getMessage(), 'updating' => false]);
        }

        $session->forceFill(['selection' => ['category_groups' => $groups] + (array) $session->selection, 'last_activity_at' => now()])->save();

        // Nothing to match: no new product has a group.
        if ($groups === []) {
            return redirect()->route('wizard.step', [$session, 6]);
        }

        return view('wizard.categories', ['session' => $session, 'groups' => $groups, 'loadError' => null,
            'chosen' => (array) ($session->mapping['categories'] ?? []), 'updating' => $this->engine->updatesExisting($session)]);
    }

    public function save(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->unlessReady($session)) {
            return $redirect;
        }

        // The rows that were on the screen, by their number: each main category and its sub-categories.
        $keys = [];
        foreach ((array) ($session->selection['category_groups'] ?? []) as $group) {
            foreach ([$group, ...($group['subs'] ?? [])] as $line) {
                if (isset($line['row'], $line['key'])) {
                    $keys[$line['row']] = $line['key'];
                }
            }
        }
        $data = $request->validate(['categories' => ['nullable', 'array'], 'categories.*' => ['nullable', 'string', 'max:150']]);

        // The form sends ids by row number. Only the rows that were on the screen count.
        $picked = [];
        foreach (array_keys($keys) as $row) {
            if (filled($id = $data['categories'][$row] ?? null)) {
                $picked[$row] = (string) $id;
            }
        }

        $matches = [];
        if ($picked !== []) {
            $target = $this->connector($session, 'target');
            abort_unless($target instanceof MatchesCategories, 404);
            try {
                // The names come from the target itself, and an id it does not know is refused.
                $names = $target->categoryNames(array_values($picked));
            } catch (ConnectorException $e) {
                return back()->with('connect_error', $e->getMessage());
            }
            foreach ($picked as $row => $id) {
                if (! isset($names[$id])) {
                    throw ValidationException::withMessages(["categories.$row" => 'Pick a category from the list.']);
                }
                $matches[$keys[$row]] = ['id' => $id, 'name' => $names[$id]];
            }
        }

        $mapping = array_diff_key((array) $session->mapping, ['categories' => true]);
        if ($matches !== []) {
            $mapping['categories'] = $matches;
        }
        // Changed matches need a new dry run.
        $session->forceFill(['mapping' => $mapping, 'selection' => ['dry_run_hash' => null] + (array) $session->selection, 'last_activity_at' => now()])->save();

        return redirect()->route('wizard.step', [$session, 6]);
    }

    /** What a dropdown asks: the main categories when it opens, then a search while the visitor types. */
    public function search(Request $request, SyncSession $session): JsonResponse
    {
        $this->authorizeSession($request, $session);
        abort_if($this->unlessReady($session) !== null, 404);
        $words = trim((string) ($request->validate(['q' => ['nullable', 'string', 'min:2', 'max:80']])['q'] ?? ''));

        $target = $this->connector($session, 'target');
        abort_unless($target instanceof MatchesCategories, 404);

        try {
            return response()->json(['categories' => $words === '' ? $target->mainCategories() : $target->searchCategories($words)]);
        } catch (ConnectorException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * The main categories of the new products among those chosen, each with the sub-categories those products
     * sit in: ones that cannot be copied (no SKU) are not asked about, nor ones in the target already unless
     * those are to be updated. A main category counts everything under it. "above" names the row a sub-category follows when it has no choice
     * of its own.
     *
     * @param  list<array<string,mixed>>  $records
     * @return list<array{row:int,key:string,label:string,kind:string,count:int,examples:list<string>,subs:list<array{row:int,key:string,label:string,above:string,count:int}>}>
     */
    private function groups(array $records, MatchesCategories $target, bool $withExisting = false): array
    {
        $records = array_values(array_filter($records, fn ($r) => filled($r['sku'] ?? null) && filled($r['category_match'] ?? null)));
        if ($records === []) {
            return [];
        }
        $existing = $withExisting ? [] : array_flip(array_map('strtolower', $target->existingKeys('products', array_column($records, 'sku'))));

        $groups = [];
        foreach ($records as $r) {
            if (isset($existing[strtolower((string) $r['sku'])])) {
                continue;
            }
            $path = $r['category_match']['path'];
            $main = $path[0];
            $groups[$main['key']] ??= ['key' => $main['key'], 'label' => $main['name'], 'kind' => $r['category_match']['kind'], 'count' => 0, 'examples' => [], 'subs' => []];
            $groups[$main['key']]['count']++;
            if (count($groups[$main['key']]['examples']) < self::EXAMPLES) {
                $groups[$main['key']]['examples'][] = (string) $r['name'];
            }
            if (count($path) > 1) {
                $own = $path[count($path) - 1];
                $groups[$main['key']]['subs'][$own['key']] ??= ['key' => $own['key'], 'path' => $path, 'count' => 0];
                $groups[$main['key']]['subs'][$own['key']]['count']++;
            }
        }

        $row = 0;

        return array_values(array_map(function (array $group) use (&$row) {
            $group = ['row' => $row++] + $group;
            $subs = array_values($group['subs']);
            // Each sub-category right after the one it sits in.
            $below = fn (array $sub) => implode(' / ', array_column(array_slice($sub['path'], 1), 'name'));
            usort($subs, fn ($a, $b) => strnatcasecmp($below($a), $below($b)));
            $listed = array_column($subs, null, 'key');

            $group['subs'] = array_map(function (array $sub) use (&$row, $listed, $below, $group) {
                $above = $group['label'];
                foreach (array_slice($sub['path'], 1, -1) as $step) {
                    $above = isset($listed[$step['key']]) ? $step['name'] : $above;
                }

                return ['row' => $row++, 'key' => $sub['key'], 'label' => $below($sub), 'above' => $above, 'count' => $sub['count']];
            }, $subs);

            return $group;
        }, $groups));
    }

    private function unlessReady(SyncSession $session): ?RedirectResponse
    {
        if ($session->status !== SyncSession::STATUS_IN_PROGRESS || $session->current_step < 6 || ! $session->user || ! $session->lead_id) {
            return redirect()->route('wizard.step', [$session, min($session->current_step, 7)]);
        }
        if (blank($session->source_credentials) || blank($session->target_credentials)) {
            return redirect()->route('wizard.step', [$session, 5]);
        }

        return null;
    }

    private function connector(SyncSession $session, string $role): object
    {
        $platform = $role === 'source' ? $session->sourcePlatform : $session->targetPlatform;

        return $this->connectors->make($platform->slug, (array) $session->{$role.'_credentials'}, ['role' => $role, 'entities' => ['products']]);
    }
}
