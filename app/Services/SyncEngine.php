<?php

namespace App\Services;

use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use App\Connectors\Contracts\AcceptsMedia;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\GroupsVariants;
use App\Connectors\Contracts\ProvidesMedia;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Connectors\Support\Variants;
use App\Models\Lead;
use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;
use Illuminate\Support\Facades\DB;

/**
 * Moves records for one sync session: a dry run first, then the real run.
 *
 * Both modes use the target's plan(), so what the dry run promised is what the
 * real run does. Records are only created, with one exception the visitor has to
 * ask for: existing products are brought in line with the source, where both
 * systems support it. Nothing is ever deleted.
 * Products go first, then stock, then orders, then shipments, because each refers to the one before.
 */
class SyncEngine
{
    public const ORDER = ['products', 'inventory', 'orders', 'fulfilment'];

    public function __construct(
        private readonly ConnectorManager $connectors,
        private readonly FreeLimits $limits,
    ) {}

    /** @return array<string,int> entity => how many records to move, in run order */
    public function counts(SyncSession $session): array
    {
        $chosen = (array) ($session->selection['counts'] ?? []);
        $out = [];
        foreach (self::ORDER as $entity) {
            if (in_array($entity, (array) $session->entities, true) && (int) ($chosen[$entity] ?? 0) > 0) {
                $out[$entity] = (int) $chosen[$entity];
            }
        }

        return $out;
    }

    /** The visitor ticked "also update products that already exist", for a choice that includes products. */
    public function updatesExisting(SyncSession $session): bool
    {
        return (bool) ($session->selection['update_existing'] ?? false) && isset($this->counts($session)['products']);
    }

    /** Identifies exactly what was chosen, so a real run is only allowed for what the dry run covered. */
    public function fingerprint(SyncSession $session): string
    {
        return sha1(json_encode(array_merge([
            $session->source_platform_id, $session->target_platform_id,
            $this->counts($session), $session->mapping ?? [],
        ], $this->updatesExisting($session) ? ['update_existing'] : [])));
    }

    public function dryRun(SyncSession $session): void
    {
        $this->guard($session);

        $session->runs()->where('mode', SyncRun::MODE_DRY_RUN)->delete();
        $runs = $this->createRuns($session, SyncRun::MODE_DRY_RUN, SyncRun::STATUS_QUEUED);
        $this->execute($session, $runs);

        $selection = (array) $session->selection;
        $selection['dry_run_hash'] = $this->fingerprint($session);
        $session->forceFill(['selection' => $selection, 'last_activity_at' => now()])->save();
    }

    /** Validates and records the real run as queued. A job then does the work. */
    public function queueLive(SyncSession $session): void
    {
        DB::transaction(function () use ($session) {
            $locked = SyncSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            $active = $locked->runs()->where('mode', SyncRun::MODE_LIVE)
                ->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING])->exists();
            if ($active) {
                throw new ConnectorException('A transfer is already running.');
            }
            if (($locked->selection['dry_run_hash'] ?? null) !== $this->fingerprint($locked)) {
                throw new ConnectorException('Run the dry run first. Your choices changed since the last one.');
            }

            $this->guard($locked);
            $round = (int) $locked->runs()->where('mode', SyncRun::MODE_LIVE)->max('round') + 1;
            $this->createRuns($locked, SyncRun::MODE_LIVE, SyncRun::STATUS_QUEUED, $round);

            // These choices have now been run. Saving new choices starts again without this mark.
            $locked->forceFill(['selection' => ['ran' => true] + (array) $locked->selection, 'last_activity_at' => now()])->save();
        });
    }

    /** Called by the queue job. */
    public function runQueued(SyncSession $session): void
    {
        $runs = $session->runs()->where('mode', SyncRun::MODE_LIVE)
            ->where('status', SyncRun::STATUS_QUEUED)->orderBy('id')->get();
        if ($runs->isEmpty()) {
            return;
        }

        $this->execute($session, $runs);

        $selection = (array) $session->selection;
        $selection['dry_run_hash'] = null; // one real run per dry run: no accidental repeats
        $session->forceFill([
            'selection' => $selection,
            'current_step' => max($session->current_step, 7),
            'last_activity_at' => now(),
        ])->save();

        $lead = $session->lead;
        if ($lead && $lead->status === Lead::STATUS_NEW) {
            $lead->update(['status' => Lead::STATUS_ENGAGED]);
        }
    }

    // ── Internals ────────────────────────────────────────────────────────

    private function guard(SyncSession $session): void
    {
        $counts = $this->counts($session);
        if ($counts === []) {
            throw new ConnectorException('Choose which records to move first.');
        }
        if (blank($session->source_credentials) || blank($session->target_credentials)) {
            throw new ConnectorException('Your connection details are no longer stored. Please connect both systems again.');
        }

        $cap = $this->limits->for($session)['cap'];
        if (array_sum($counts) > $cap) {
            throw new ConnectorException("That is more than the free limit of {$cap} records for this run.");
        }
    }

    /** @return \Illuminate\Support\Collection<int,SyncRun> */
    private function createRuns(SyncSession $session, string $mode, string $status, int $round = 1)
    {
        $runs = collect();
        foreach ($this->counts($session) as $entity => $n) {
            $runs->push(SyncRun::create([
                'sync_session_id' => $session->id, 'entity' => $entity, 'mode' => $mode, 'status' => $status, 'round' => $round,
            ]));
        }

        return $runs;
    }

    /** @param \Illuminate\Support\Collection<int,SyncRun> $runs */
    private function execute(SyncSession $session, $runs): void
    {
        $session->loadMissing(['sourcePlatform', 'targetPlatform']);
        $counts = $this->counts($session);
        $mapping = (array) $session->mapping;
        $context = ['entities' => $counts === [] ? (array) $session->entities : array_keys($counts)];

        try {
            $source = $this->connectors->make($session->sourcePlatform->slug, (array) $session->source_credentials, ['role' => 'source'] + $context);
            $target = $this->connectors->make($session->targetPlatform->slug, (array) $session->target_credentials, ['role' => 'target'] + $context);
        } catch (\Throwable $e) {
            $this->failAll($runs, $e);

            return;
        }

        if ($source instanceof ProvidesMedia && $target instanceof AcceptsMedia) {
            $target->useMediaFrom($source);
        }

        // Asked for by the visitor, and offered only for a pair that can do it.
        $update = $this->updatesExisting($session) && $source instanceof SuppliesProductUpdates && $target instanceof UpdatesProducts;

        // SKUs this transfer creates (or would create), so stock for them is not flagged as missing a product.
        $creating = [];
        foreach ($runs as $run) {
            $this->executeRun($run, $source, $target, $counts[$run->entity] ?? 0, $mapping, $creating, $update);
        }
    }

    /** @param array<string,true> $creating lower-case SKUs; filled by the products run, read by the inventory run */
    private function executeRun(SyncRun $run, Connector $source, Connector $target, int $limit, array $mapping, array &$creating, bool $update = false): void
    {
        $live = $run->mode === SyncRun::MODE_LIVE;
        $run->update(['status' => SyncRun::STATUS_RUNNING, 'started_at' => now()]);

        try {
            $records = $source->fetch($run->entity, $limit, 0);
            if ($run->entity === 'inventory') {
                $records = $this->sumStockBySku($records);
            }

            // Variants of one product stay together: a product cut off by the record limit waits for a bigger run.
            $deferred = [];
            if ($run->entity === 'products') {
                [$records, $deferred] = $this->keepProductsWhole($records, $limit);
            }

            $plan = $target->plan($run->entity, $records, $mapping);
            if ($update && $run->entity === 'products' && $target instanceof UpdatesProducts) {
                $plan = $target->planUpdates($records, $plan, $mapping);
            }

            // Variants that will be created together, as one product with options (when the target can do that).
            $groups = ['of' => [], 'members' => []];
            $notes = [];
            if ($run->entity === 'products' && $target instanceof GroupsVariants) {
                [$groups, $notes] = $this->planGroups($records, $plan, $target);
            }
            $groupResults = [];

            $created = $skipped = $failed = 0;
            foreach ($records as $r) {
                $ref = (string) $r['source_ref'];
                $decision = $plan[$ref] ?? ['action' => 'fail', 'reason' => 'This record could not be checked.'];
                if (($decision['missing_product'] ?? false) && isset($creating[strtolower((string) ($r['sku'] ?? ''))])) {
                    $decision = ['action' => 'create', 'reason' => $decision['note_if_created'] ?? null];
                }
                // An order is fine when every product it was missing is being created by this same transfer.
                $needed = (array) ($decision['missing_skus'] ?? []);
                if ($needed !== [] && array_filter($needed, fn ($sku) => ! isset($creating[strtolower((string) $sku)])) === []) {
                    $decision = ['action' => 'create', 'reason' => null];
                }
                if (($decision['missing_order'] ?? false) && isset($creating['order:'.strtolower((string) ($r['order_reference'] ?? ''))])) {
                    $decision = ['action' => 'create', 'reason' => null];
                }
                $targetRef = null;
                $message = $decision['reason'];

                if ($decision['action'] === 'skip') {
                    $status = SyncRunRecord::STATUS_SKIPPED_DUPLICATE;
                    $skipped++;
                } elseif ($decision['action'] === 'update' && $target instanceof UpdatesProducts) {
                    // Counted from the records themselves: a run has no column of its own for updates.
                    $message = $this->changesInWords($decision);
                    if (! $live) {
                        $status = SyncRunRecord::STATUS_WOULD_UPDATE;
                    } else {
                        try {
                            $targetRef = $target->update($decision);
                            $status = SyncRunRecord::STATUS_UPDATED;
                        } catch (ConnectorException $e) {
                            $status = SyncRunRecord::STATUS_FAILED;
                            $message = $e->getMessage();
                            $failed++;
                        } catch (\Throwable $e) {
                            report($e);
                            $status = SyncRunRecord::STATUS_FAILED;
                            $message = 'Something unexpected went wrong with this record.';
                            $failed++;
                        }
                    }
                } elseif ($decision['action'] === 'fail') {
                    $status = SyncRunRecord::STATUS_FAILED;
                    $failed++;
                } elseif (! $live) {
                    $status = SyncRunRecord::STATUS_WOULD_CREATE;
                    $created++;
                } elseif (isset($groups['of'][$ref])) {
                    // Created with the rest of its product: one call for all of them, the first time any of them comes up.
                    $key = $groups['of'][$ref];
                    $groupResults[$key] ??= $this->createGroup($target, $groups['members'][$key], $mapping);
                    $outcome = $groupResults[$key][$ref] ?? new ConnectorException('This variant was not created.');
                    if ($outcome instanceof ConnectorException) {
                        $status = SyncRunRecord::STATUS_FAILED;
                        $message = $outcome->getMessage();
                        $failed++;
                    } else {
                        $targetRef = (string) $outcome;
                        $status = SyncRunRecord::STATUS_CREATED;
                        $created++;
                    }
                } else {
                    try {
                        $targetRef = $target->create($run->entity, $r, $mapping);
                        $status = SyncRunRecord::STATUS_CREATED;
                        $created++;
                    } catch (ConnectorException $e) {
                        $status = SyncRunRecord::STATUS_FAILED;
                        $message = $e->getMessage();
                        $failed++;
                    } catch (\Throwable $e) {
                        report($e);
                        $status = SyncRunRecord::STATUS_FAILED;
                        $message = 'Something unexpected went wrong with this record.';
                        $failed++;
                    }
                }

                // A record that goes through can still carry a heads-up, such as "this is a bundle, created as one product".
                $note = $notes[$ref] ?? ($r['note'] ?? null);
                if ($message === null && in_array($status, [SyncRunRecord::STATUS_WOULD_CREATE, SyncRunRecord::STATUS_CREATED], true) && filled($note)) {
                    $message = mb_substr((string) $note, 0, 500);
                }

                // What the target adds: what will happen on a dry run (publishing), what did happen on a real one.
                $added = match (true) {
                    $status === SyncRunRecord::STATUS_WOULD_CREATE => $decision['add_note'] ?? null,
                    $status === SyncRunRecord::STATUS_CREATED && $target instanceof AcceptsMedia => $target->takeNote($ref),
                    default => null,
                };
                if (filled($added)) {
                    $message = mb_substr(trim($message.' '.$added), 0, 500);
                }

                if ($run->entity === 'products' && in_array($status, [SyncRunRecord::STATUS_WOULD_CREATE, SyncRunRecord::STATUS_CREATED], true) && filled($r['sku'] ?? null)) {
                    $creating[strtolower($r['sku'])] = true;
                }

                if ($run->entity === 'orders' && in_array($status, [SyncRunRecord::STATUS_WOULD_CREATE, SyncRunRecord::STATUS_CREATED], true) && filled($r['reference'] ?? null)) {
                    $creating['order:'.strtolower($r['reference'])] = true;
                }

                $run->records()->create([
                    'source_ref' => $ref,
                    'match_key' => $r['sku'] ?? $r['reference'] ?? $r['order_reference'] ?? null,
                    'target_ref' => $targetRef,
                    'status' => $status,
                    'message' => $message,
                    'payload' => ['name' => $r['name'] ?? (isset($r['reference']) ? 'Order '.$r['reference'] : (isset($r['order_reference']) ? 'Shipment for order '.$r['order_reference'] : null)), 'quantity' => $r['quantity'] ?? null]
                        + (($decision['warn'] ?? false) ? ['warn' => true] : [])
                        + (in_array($status, [SyncRunRecord::STATUS_WOULD_UPDATE, SyncRunRecord::STATUS_UPDATED], true)
                            ? ['changes' => $decision['changes'], 'note' => $decision['reason']] : []),
                ]);
            }

            foreach ($deferred as $r) {
                $run->records()->create([
                    'source_ref' => (string) $r['source_ref'],
                    'match_key' => $r['sku'] ?? null,
                    'status' => SyncRunRecord::STATUS_DEFERRED,
                    'message' => self::DEFERRED,
                    'payload' => ['name' => $r['name'] ?? null, 'quantity' => null],
                ]);
            }

            $run->update([
                'status' => SyncRun::STATUS_COMPLETED, 'finished_at' => now(),
                'total' => count($records), 'created' => $created, 'skipped' => $skipped, 'failed' => $failed,
            ]);
        } catch (\Throwable $e) {
            $this->failRun($run, $e);
        }
    }

    public const DEFERRED = 'Left for a bigger run, so the variants of this product stay together. Raise the number of products to include it.';

    /** "Price: 250.00 → 300.00. Vendor: …", with anything the visitor should also know. */
    private function changesInWords(array $decision): string
    {
        // A value that ends in a full stop (a description, say) does not get a second one.
        $parts = array_map(fn ($c) => rtrim("{$c['label']}: {$c['from']} → {$c['to']}", '.').'.', $decision['changes']);

        return mb_substr(trim(implode(' ', $parts).' '.$decision['reason']), 0, 1000);
    }

    /**
     * The variants of a product are only moved together. When the record limit cuts a product in half, its
     * variants are left out of this run (a bigger run picks them up). When the product is bigger than the
     * whole limit, or the source did not return all of its variants, they go in on their own instead.
     *
     * @param  list<array<string,mixed>>  $records
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>} the records to move, the ones left out
     */
    private function keepProductsWhole(array $records, int $limit): array
    {
        $present = [];
        foreach ($records as $r) {
            if ($g = Variants::groupOf($r)) {
                $present[$g['ref']] = ($present[$g['ref']] ?? 0) + 1;
            }
        }

        $cutOff = count($records) >= $limit;   // a short page means nothing was cut
        $kept = $deferred = [];
        foreach ($records as $r) {
            $g = Variants::groupOf($r);
            if ($g && $present[$g['ref']] < $g['size']) {
                if ($cutOff && $g['size'] <= $limit) {
                    $deferred[] = $r;

                    continue;
                }
                unset($r['group']);   // it can never be moved whole: it goes in on its own
                $r['note'] = Variants::NOTE_ALONE;
            }
            $kept[] = $r;
        }

        return [$kept, $deferred];
    }

    /**
     * Decide which new variants are created together. Only a product whose variants are all new qualifies:
     * if some already exist in the target, the rest are created on their own (create-only never edits a product).
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @return array{0:array{of:array<string,string>,members:array<string,list<array<string,mixed>>>},1:array<string,string>} groups, and a note per variant
     */
    private function planGroups(array $records, array $plan, GroupsVariants $target): array
    {
        $byProduct = [];
        foreach ($records as $r) {
            if ($g = Variants::groupOf($r)) {
                $byProduct[$g['ref']][] = $r;
            }
        }

        $of = $members = $notes = [];
        foreach ($byProduct as $key => $variants) {
            $actions = array_map(fn ($v) => $plan[(string) $v['source_ref']]['action'] ?? 'fail', $variants);
            $new = array_values(array_filter($variants, fn ($v) => ($plan[(string) $v['source_ref']]['action'] ?? 'fail') === 'create'));
            $alreadyThere = in_array('skip', $actions, true) || in_array('update', $actions, true);

            if ($alreadyThere && $new !== []) {
                foreach ($new as $v) {
                    $notes[(string) $v['source_ref']] = Variants::NOTE_PARTLY_THERE;
                }

                continue;
            }
            if (count($new) < 2) {
                continue;
            }
            if (($why = $target->groupingProblem($new)) !== null) {
                foreach ($new as $v) {
                    $notes[(string) $v['source_ref']] = 'Variant. It is created as its own product: '.$why;
                }

                continue;
            }

            foreach ($new as $v) {
                $of[(string) $v['source_ref']] = (string) $key;
                $notes[(string) $v['source_ref']] = Variants::NOTE_GROUPED;
            }
            $members[(string) $key] = $new;
        }

        return [['of' => $of, 'members' => $members], $notes];
    }

    /** @return array<string,string|ConnectorException> source_ref => new id, or the error for that variant */
    private function createGroup(GroupsVariants $target, array $variants, array $mapping): array
    {
        try {
            return $target->createGroup($variants, $mapping);
        } catch (ConnectorException $e) {
            $error = $e;
        } catch (\Throwable $e) {
            report($e);
            $error = new ConnectorException('Something unexpected went wrong with this product.');
        }

        $out = [];
        foreach ($variants as $v) {
            $out[(string) $v['source_ref']] = $error;
        }

        return $out;
    }

    /** Odoo keeps one stock line per location and lot; the target wants one number per SKU. */
    private function sumStockBySku(array $records): array
    {
        $out = [];
        foreach ($records as $r) {
            $key = filled($r['sku'] ?? null) ? 'sku:'.strtolower($r['sku']) : 'ref:'.$r['source_ref'];
            if (isset($out[$key])) {
                $out[$key]['quantity'] = (float) $out[$key]['quantity'] + (float) ($r['quantity'] ?? 0);
            } else {
                $out[$key] = $r;
            }
        }

        return array_values($out);
    }

    private function failAll($runs, \Throwable $e): void
    {
        foreach ($runs as $run) {
            $this->failRun($run, $e);
        }
    }

    private function failRun(SyncRun $run, \Throwable $e): void
    {
        if (! $e instanceof ConnectorException) {
            report($e);
        }

        $run->update([
            'status' => SyncRun::STATUS_FAILED,
            'finished_at' => now(),
            'error' => $e instanceof ConnectorException ? $e->getMessage() : 'Something went wrong while running this step.',
        ]);
    }
}
