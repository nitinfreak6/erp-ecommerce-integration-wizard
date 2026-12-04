<?php

namespace App\Http\Controllers;

use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\MatchesCategories;
use App\Connectors\Contracts\ProvidesCategoryGroups;
use App\Connectors\Contracts\SuppliesProductUpdates;
use App\Connectors\Contracts\UpdatesProducts;
use App\Http\Controllers\Concerns\AuthorizesWizardSession;
use App\Jobs\RunSyncJob;
use App\Models\Lead;
use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Services\ResultsTable;
use App\Services\FreeLimits;
use App\Mail\ResultsReportMail;
use App\Mail\SalesRequestMail;
use App\Services\LeadScorer;
use App\Services\ResultsReport;
use App\Services\WizardLinks;
use App\Services\WizardSettings;
use Illuminate\Support\Facades\Mail;
use App\Services\SyncEngine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Steps 6 (records and mapping), 7 (review, dry run, transfer) and 8 (results). */
class TransferController extends Controller
{
    use AuthorizesWizardSession;

    public function __construct(
        private readonly ConnectorManager $connectors,
        private readonly FreeLimits $limits,
        private readonly SyncEngine $engine,
        private readonly LeadScorer $scorer,
        private readonly ResultsReport $report,
        private readonly WizardSettings $settings,
    ) {}

    // ── Pages ────────────────────────────────────────────────────────────

    public function show(Request $request, SyncSession $session, int $step)
    {
        if ($step === 7) {
            return $this->results($session);
        }

        // Credentials are removed after a while for safety; if that happened, reconnect.
        if (blank($session->source_credentials) || blank($session->target_credentials)) {
            $session->update(['source_verified_at' => null, 'target_verified_at' => null, 'current_step' => 3]);

            return redirect()->route('wizard.step', [$session, 3])
                ->with('status', 'For your security we removed your connection details. Please connect again.');
        }

        return $step === 5 ? $this->selectPage($session) : $this->reviewPage($session);
    }

    private function selectPage(SyncSession $session)
    {
        $entities = $this->entitiesFor($session);
        $limits = $this->limits->for($session);
        $view = ['session' => $session, 'entities' => $entities, 'limits' => $limits, 'loadError' => null,
            'available' => [], 'previews' => [], 'fields' => [], 'options' => [], 'defaults' => [], 'mapping' => (array) $session->mapping, 'updateTerms' => null];

        try {
            [$source, $target] = $this->connectorsFor($session);

            foreach ($entities as $entity) {
                $view['available'][$entity] = $source->count($entity);
                $view['previews'][$entity] = array_slice($source->fetch($entity, 5), 0, 5);
            }

            $view['updateTerms'] = $this->canUpdate($source, $target, $entities) ? $target->updateTerms() : null;
            $view['fields'] = $target->mappingFields($entities);
            if ($view['fields'] !== []) {
                $lookups = $target->lookups();
                foreach ($view['fields'] as $f) {
                    $view['options'][$f['key']] = $lookups[$f['lookup']] ?? [];
                }
            }
        } catch (ConnectorException $e) {
            $view['loadError'] = $e->getMessage();

            return view('wizard.step6', $view);
        }

        // Pre-fill: what they chose before, else as many as the free limit allows, products first.
        // Only counts above zero are saved, so in an earlier choice a missing one means "none", not "never asked".
        // The numbers filled in never add up to more than the limit, which may be lower than it was last time.
        $left = $limits['cap'];
        $chosen = $session->selection['counts'] ?? null;
        foreach ($entities as $entity) {
            $wanted = $chosen === null ? $view['available'][$entity] : (int) ($chosen[$entity] ?? 0);
            $take = max(0, min($wanted, $view['available'][$entity], $left));
            $view['defaults'][$entity] = $take;
            $left -= $take;
        }
        foreach ($view['fields'] as $f) {
            // A single choice is not a choice: select it.
            if (! isset($view['mapping'][$f['key']]) && count($view['options'][$f['key']]) === 1) {
                $view['mapping'][$f['key']] = array_key_first($view['options'][$f['key']]);
            }
        }

        return view('wizard.step6', $view);
    }

    private function reviewPage(SyncSession $session)
    {
        $counts = $this->engine->counts($session);
        // Only records with something to say: problems, and records that go through with a heads-up (a bundle, say).
        $runs = $session->runs()->with(['records' => fn ($q) => $q
            ->where(fn ($w) => $w->where('status', 'failed')->orWhere(fn ($n) => $n->whereIn('status', ['would_create', 'would_update', 'deferred'])->whereNotNull('message'))
                // A line skipped for a reason the visitor must hear, such as stock held somewhere else. Only the name of
                // the mark is matched, as text: MySQL stores JSON with a space after the colon and MariaDB does not, and
                // they do not compare a true inside JSON the same way. Only warned lines have this key.
                ->orWhere('payload', 'like', '%"warn"%'))
            ->orderBy('id')])->orderBy('id')->get();
        $allLive = $runs->where('mode', SyncRun::MODE_LIVE);
        $liveRuns = $allLive->where('round', $allLive->max('round'));   // the latest transfer
        // A dry run only speaks for the choices it checked. After the choices change, its numbers are not shown.
        $dryDone = ($session->selection['dry_run_hash'] ?? null) === $this->engine->fingerprint($session)
            && $runs->where('mode', SyncRun::MODE_DRY_RUN)->isNotEmpty();

        // Straight to the results only when the choices on screen are the ones that were run. After "Move more
        // records" they are new, so the visitor gets this page again to check and run them.
        if (($session->selection['ran'] ?? false) && $liveRuns->isNotEmpty()
            && $liveRuns->every(fn ($r) => in_array($r->status, [SyncRun::STATUS_COMPLETED, SyncRun::STATUS_FAILED], true))
            && $session->current_step >= 7) {
            return redirect()->route('wizard.step', [$session, 7]);
        }

        return view('wizard.step7', [
            'session' => $session->load(['sourcePlatform', 'targetPlatform']),
            'counts' => $counts,
            'labels' => (array) ($session->selection['labels'] ?? []),
            'dryRuns' => $dryDone ? $runs->where('mode', SyncRun::MODE_DRY_RUN)->values() : collect(),
            'dryDone' => $dryDone,
            'running' => $liveRuns->contains(fn ($r) => in_array($r->status, [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING], true)),
            'liveRuns' => $liveRuns->values(),
            'limits' => $this->limits->for($session),
            'entityLabels' => WizardController::ENTITIES,
            'updating' => $this->engine->updatesExisting($session),
            'updateTerms' => $this->engine->updatesExisting($session) ? $this->updateTerms($session) : null,
        ]);
    }

    private function results(SyncSession $session)
    {
        $session->load(['sourcePlatform', 'targetPlatform', 'lead']);
        $all = $this->report->runs($session);

        abort_if($all->isEmpty(), 404);

        // The page is about the latest transfer. Earlier ones in this sync stay in the downloadable report.
        $runs = $all->where('round', $all->max('round'))->values();

        $tables = $runs->filter(fn ($run) => $run->records->isNotEmpty())
            ->map(fn ($run) => app(ResultsTable::class)->for($run, request()->query("{$run->entity}_q"), request()->query("{$run->entity}_page")))
            ->values();

        return view('wizard.step8', [
            'session' => $session,
            'runs' => $runs,
            'tables' => $tables,
            'earlierRounds' => $all->pluck('round')->unique()->count() - 1,
            'totals' => $this->report->totals($runs),
            'fixList' => $this->report->fixList($session, $runs),
            'entityLabels' => WizardController::ENTITIES,
            'bookingUrl' => $this->bookingUrl(),
            'requested' => [
                'quote' => $session->lead?->status === Lead::STATUS_QUOTE,
                'call' => $session->lead?->status === Lead::STATUS_CALL,
            ],
        ]);
    }

    /** The admin's booking link, only if it is a real web address. */
    private function bookingUrl(): ?string
    {
        $url = (string) $this->settings->get('lead_rules.routing.booking_url');

        return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    // ── Step 6: save the selection ───────────────────────────────────────

    public function saveSelection(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->guardStep($session, 5)) {
            return $redirect;
        }

        $entities = $this->entitiesFor($session);

        try {
            [$source, $target] = $this->connectorsFor($session);
            $fields = $target->mappingFields($entities);
            $lookups = $fields === [] ? [] : $target->lookups();
            $available = [];
            foreach ($entities as $entity) {
                $available[$entity] = $source->count($entity);
            }
        } catch (ConnectorException $e) {
            return back()->with('connect_error', $e->getMessage());
        }

        $rules = ['counts' => ['required', 'array']];
        foreach ($entities as $entity) {
            $rules["counts.$entity"] = ['nullable', 'integer', 'min:0', 'max:'.$available[$entity]];
        }
        foreach ($fields as $f) {
            $options = array_map('strval', array_keys($lookups[$f['lookup']] ?? []));
            $rules["mapping.{$f['key']}"] = [$f['required'] ? 'required' : 'nullable', 'string', Rule::in($options)];
        }
        $messages = collect($fields)->mapWithKeys(fn ($f) => ["mapping.{$f['key']}.required" => "Choose a value for \"{$f['label']}\"."])->all();
        $data = $request->validate($rules, $messages);

        $counts = [];
        foreach ($entities as $entity) {
            $n = (int) ($data['counts'][$entity] ?? 0);
            if ($n > 0) {
                $counts[$entity] = $n;
            }
        }
        if ($counts === []) {
            throw ValidationException::withMessages(['counts' => 'Choose at least one record to move.']);
        }

        $limits = $this->limits->for($session);
        $total = array_sum($counts);
        if ($total > $limits['cap']) {
            // Over the free limit: adjust, or ask us for more. The lead is scored either way.
            $this->scoreLead($session);

            return back()->withInput()->with('over_limit', ['total' => $total, 'cap' => $limits['cap']]);
        }

        $mapping = [];
        $labels = [];
        foreach ($fields as $f) {
            $value = $data['mapping'][$f['key']] ?? null;
            if (filled($value)) {
                $mapping[$f['key']] = $value;
                $labels[$f['label']] = $lookups[$f['lookup']][$value] ?? $value;
            }
        }

        // Category matches made earlier are kept, so the matching screen shows them again.
        if ($earlier = $session->mapping['categories'] ?? []) {
            $mapping['categories'] = $earlier;
        }

        // Only ever on when the visitor ticked it, products are being moved, and this pair can do it.
        $update = isset($counts['products']) && $request->boolean('update_existing') && $this->canUpdate($source, $target, $entities);

        $session->forceFill([
            'selection' => ['counts' => $counts, 'labels' => $labels, 'dry_run_hash' => null] + ($update ? ['update_existing' => true] : []),
            'mapping' => $mapping,
            'current_step' => max($session->current_step, 6),
            'last_activity_at' => now(),
        ])->save();

        $this->scoreLead($session);

        if (isset($counts['products']) && $source instanceof ProvidesCategoryGroups && $target instanceof MatchesCategories) {
            return redirect()->route('wizard.categories', $session);
        }

        return redirect()->route('wizard.step', [$session, 6]);
    }

    /** Over the free limit: "Contact us for more". */
    public function contactForMore(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->guardStep($session, 5)) {
            return $redirect;
        }

        if ($lead = $session->lead) {
            if ($lead->status !== Lead::STATUS_SUPPORT) {
                $lead->update(['status' => Lead::STATUS_OVER_LIMIT]);
            }
            $this->scorer->scoreAndRoute($lead->fresh());
        }

        return back()->with('status', 'Thanks. We will be in touch about moving more records. You can still run a free sync within the limit.');
    }

    // ── Step 7: dry run, then the real transfer ──────────────────────────

    public function dryRun(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->guardStep($session, 6)) {
            return $redirect;
        }

        set_time_limit(180);
        try {
            $this->engine->dryRun($session);
        } catch (ConnectorException $e) {
            return back()->with('connect_error', $e->getMessage());
        }

        return redirect()->route('wizard.step', [$session, 6]);
    }

    public function run(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        if ($redirect = $this->guardStep($session, 6)) {
            return $redirect;
        }

        try {
            $this->engine->queueLive($session);
        } catch (ConnectorException $e) {
            return back()->with('connect_error', $e->getMessage());
        }

        RunSyncJob::dispatch($session->id);

        return $this->startRightAway(redirect()->route('wizard.step', [$session, 6]));
    }

    /**
     * Runs the waiting transfer as soon as the visitor has their page, so it does not sit until the next scheduled
     * worker (as much as 15 minutes on shared hosting). It still goes through the queue, which gives a job to one
     * worker only, so the scheduled worker stays as a safe backup.
     */
    private function startRightAway(RedirectResponse $response): RedirectResponse
    {
        // PHP's own development server answers one request at a time, so there the worker keeps doing it.
        if (PHP_SAPI === 'cli-server' || config('queue.default') !== 'database' || ! config('wizard.start_transfers_on_click', true)) {
            return $response;
        }

        app()->terminating(function () {
            ignore_user_abort(true);   // closing the page must not stop the transfer
            set_time_limit(960);
            Artisan::call('queue:work', ['--once' => true, '--tries' => 1, '--sleep' => 0]);
        });

        // Tell the browser this answer is complete. Without it, some PHP setups keep the visitor waiting for the transfer.
        $response->setContent('');
        $response->headers->add(['Content-Length' => '0', 'Connection' => 'close']);

        return $response;
    }

    // ── Step 8: finish ───────────────────────────────────────────────────

    /** Done: the connection details are wiped as soon as the visitor says so. */
    public function finish(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        abort_if($session->current_step < 7, 404);

        $session->update(['status' => SyncSession::STATUS_COMPLETED]);
        $session->purgeCredentials();

        return redirect()->route('wizard.step', [$session, 7])
            ->with('status', 'All done. Your connection details have been removed from our system.');
    }

    // ── Step 8: the report and the next step ─────────────────────────────

    /** The full record list as a spreadsheet. */
    public function downloadReport(Request $request, SyncSession $session)
    {
        $this->authorizeSession($request, $session);
        abort_if($session->current_step < 7 || $this->report->runs($session)->isEmpty(), 404);

        return response($this->report->csv($session), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="sync-report-'.now()->format('Y-m-d').'.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function emailReport(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        abort_if($session->current_step < 7 || ! $session->user, 404);

        $session->load(['sourcePlatform', 'targetPlatform', 'user']);
        $runs = $this->report->runs($session);
        abort_if($runs->isEmpty(), 404);

        Mail::to($session->user->email)->send(new ResultsReportMail(
            $session, $this->report->totals($runs), $this->report->fixList($session, $runs),
            $this->report->csv($session), app(WizardLinks::class)->resumeUrl($session),
        ));

        return back()->with('status', 'We sent the report to '.$session->user->email.'.');
    }

    /** "Get a quote" and "Book a call": flag the lead, tell sales, and (for a call) go to the booking page. */
    public function contactSales(Request $request, SyncSession $session)
    {
        $this->authorizeSession($request, $session);
        abort_if($session->current_step < 7 || ! $session->lead, 404);
        $data = $request->validate(['type' => ['required', 'in:quote,call']]);

        $lead = $session->lead;
        $status = $data['type'] === 'call' ? Lead::STATUS_CALL : Lead::STATUS_QUOTE;
        $already = $lead->status === $status;

        // Never downgrade someone who has already converted or asked for support.
        if (! in_array($lead->status, [Lead::STATUS_CONVERTED, Lead::STATUS_SUPPORT], true)) {
            $lead->update(['status' => $status]);
        }
        $lead = $this->scorer->scoreAndRoute($lead->fresh());

        $to = $this->settings->get('lead_rules.routing.sales_email') ?: $this->settings->get('lead_rules.routing.hot_alert_email');
        if (! $already && filled($to)) {
            Mail::to($to)->send(new SalesRequestMail($lead, $session->load(['sourcePlatform', 'targetPlatform']), $data['type']));
        }

        if ($data['type'] === 'call' && ($url = $this->bookingUrl())) {
            return redirect()->away($url);
        }

        return back()->with('status', $data['type'] === 'call'
            ? 'Thanks. We will be in touch to arrange a call.'
            : 'Thanks. We will send you a quote soon.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** What this target changes and leaves. Building the connector makes no call to it. */
    private function updateTerms(SyncSession $session): ?array
    {
        [, $target] = $this->connectorsFor($session);

        return $target instanceof UpdatesProducts ? $target->updateTerms() : null;
    }

    private function canUpdate(Connector $source, Connector $target, array $entities): bool
    {
        return in_array('products', $entities, true) && $source instanceof SuppliesProductUpdates && $target instanceof UpdatesProducts;
    }

    /** Steps 6 and 7 need the earlier steps done and a session that is still open. */
    private function guardStep(SyncSession $session, int $step): ?RedirectResponse
    {
        if ($session->status !== SyncSession::STATUS_IN_PROGRESS || $session->current_step < $step
            || ! $session->user || ! $session->lead_id) {
            return redirect()->route('wizard.step', [$session, min($session->current_step, 7)]);
        }
        if (blank($session->source_credentials) || blank($session->target_credentials)) {
            return redirect()->route('wizard.step', [$session, $step]);
        }

        return null;
    }

    /** The visitor's chosen data, narrowed to what this direction can really do, in run order. */
    private function entitiesFor(SyncSession $session): array
    {
        $session->loadMissing(['sourcePlatform', 'targetPlatform']);
        $possible = $this->connectors->transferable($session->sourcePlatform->slug, $session->targetPlatform->slug, (array) $session->entities);

        return array_values(array_filter(SyncEngine::ORDER, fn ($e) => in_array($e, (array) $session->entities, true) && in_array($e, $possible, true)));
    }

    /** @return array{0:Connector,1:Connector} */
    private function connectorsFor(SyncSession $session): array
    {
        $session->loadMissing(['sourcePlatform', 'targetPlatform']);
        $entities = $this->entitiesFor($session);

        return [
            $this->connectors->make($session->sourcePlatform->slug, (array) $session->source_credentials, ['role' => 'source', 'entities' => $entities]),
            $this->connectors->make($session->targetPlatform->slug, (array) $session->target_credentials, ['role' => 'target', 'entities' => $entities]),
        ];
    }

    private function scoreLead(SyncSession $session): void
    {
        if ($lead = $session->lead) {
            $this->scorer->scoreAndRoute($lead);
        }
    }
}
