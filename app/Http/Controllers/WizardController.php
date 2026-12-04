<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesWizardSession;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorManager;
use App\Models\Lead;
use App\Models\Platform;
use App\Models\SyncSession;
use App\Models\User;
use App\Mail\SupportRequestMail;
use App\Services\WizardLinks;
use App\Services\WizardSettings;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WizardController extends Controller
{
    use AuthorizesWizardSession;

    public const STEP_LABELS = [
        1 => 'Choose', 2 => 'About you', 3 => 'Source', 4 => 'Target',
        5 => 'Records', 6 => 'Review', 7 => 'Results',
    ];

    public const ENTITIES = [
        'products' => 'Products', 'inventory' => 'Inventory', 'orders' => 'Orders', 'fulfilment' => 'Shipments',
    ];

    public const CHANNELS = [
        'shopify' => 'Shopify', 'woocommerce' => 'WooCommerce', 'amazon' => 'Amazon', 'ebay' => 'eBay',
        'b2b' => 'B2B portal', 'retail' => 'Retail / POS', 'other' => 'Other',
    ];

    public const TIMELINES = [
        'now' => 'Right away', 'quarter' => 'This quarter', 'later' => 'Later this year', 'exploring' => 'Just exploring',
    ];

    public function __construct(
        private readonly WizardLinks $links,
        private readonly ConnectorManager $connectors,
    ) {}

    // ── Public pages ─────────────────────────────────────────────────────

    public function landing()
    {
        return view('wizard.landing', ['platforms' => Platform::visible()->get()]);
    }

    public function loginForm()
    {
        return view('wizard.login');
    }

    /** One click from the link in a follow-up email. The link is signed, so it cannot be used on someone else's lead. */
    public function unsubscribe(Lead $lead)
    {
        if ($lead->unsubscribed_at === null) {
            $lead->forceFill(['unsubscribed_at' => now()])->save();
        }

        return view('wizard.unsubscribed');
    }

    /** Always answers the same way, so it cannot be used to discover who has an account. */
    public function sendLoginLink(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);

        $user = User::where('email', Str::lower($data['email']))->first();
        if ($user && ! $user->isAdmin()) {
            $this->links->sendMagicLink($user);
        }

        return view('wizard.check-email', ['email' => $data['email'], 'generic' => true]);
    }

    // ── Step 1: choose source, target and data ───────────────────────────

    public function start(Request $request)
    {
        // ?campaign=code on a link remembers where the visitor came from (it can unlock a campaign limit).
        if (is_string($code = $request->query('campaign')) && preg_match('/^[A-Za-z0-9_-]{1,50}$/', $code)) {
            $request->session()->put('wizard_campaign', $code);
        }

        if (! $request->boolean('new')) {
            foreach (array_reverse($request->session()->get('wizard_sessions', [])) as $uuid) {
                $existing = SyncSession::where('uuid', $uuid)->first();
                if ($existing && $existing->status === SyncSession::STATUS_IN_PROGRESS && $this->canAccess($request, $existing)) {
                    return redirect()->route('wizard.show', $existing);
                }
            }
        }

        $platforms = Platform::visible()->get();

        return view('wizard.step1', [
            'erps' => $platforms->where('type', Platform::TYPE_ERP)->values(),
            'ecoms' => $platforms->where('type', Platform::TYPE_ECOM)->values(),
            'entities' => self::ENTITIES,
            'capabilities' => $this->capabilityMap($platforms),
        ]);
    }

    /**
     * For the choose screens: which data can move from each platform to each other one. A coming-soon
     * platform has no working connector, so its row comes from the platform settings and the visitor
     * ends up on the waitlist.
     *
     * @return array<int,array<int,list<string>>> source id => target id => entities
     */
    private function capabilityMap($platforms): array
    {
        $map = [];
        foreach ($platforms as $source) {
            foreach ($platforms as $target) {
                if ($source->type === $target->type) {
                    continue;
                }
                $offered = array_values(array_intersect($source->entities ?? [], $target->entities ?? []));
                if ($source->isActive() && $target->isActive()) {
                    $offered = $this->connectors->transferable($source->slug, $target->slug, $offered);
                }
                $map[$source->id][$target->id] = array_values($offered);
            }
        }

        return $map;
    }

    public function storeStart(Request $request)
    {
        $visible = Platform::visible()->get()->keyBy('id');

        $data = $request->validate([
            'source_platform_id' => ['required', 'integer', Rule::in($visible->keys()->all())],
            'target_platform_id' => ['required', 'integer', 'different:source_platform_id', Rule::in($visible->keys()->all())],
            'entities' => ['required', 'array', 'min:1'],
            'entities.*' => ['string', Rule::in(array_keys(self::ENTITIES))],
        ], [
            'source_platform_id.required' => 'Choose the system you are moving data from.',
            'target_platform_id.required' => 'Choose the system you are moving data to.',
            'target_platform_id.different' => 'Source and target must be different systems.',
            'entities.required' => 'Choose at least one type of data.',
        ]);

        $source = $visible[$data['source_platform_id']];
        $target = $visible[$data['target_platform_id']];

        if ($source->type === $target->type) {
            throw ValidationException::withMessages([
                'target_platform_id' => 'Choose one ERP and one e-commerce platform.',
            ]);
        }

        $offered = array_intersect($source->entities ?? [], $target->entities ?? []);
        if (array_diff($data['entities'], $offered) !== []) {
            throw ValidationException::withMessages([
                'entities' => 'That data type is not available for this combination.',
            ]);
        }

        // Inactive platform: no session is created. The visitor joins the waitlist and the flow ends.
        $inactive = collect([$source, $target])->reject(fn (Platform $p) => $p->isActive());
        if ($inactive->isNotEmpty()) {
            return view('wizard.waitlist', ['inactive' => $inactive]);
        }

        // Both platforms are on. What can really move in this direction is what the source can
        // read and the target can write, so refuse the rest and say what is available.
        $possible = $this->connectors->transferable($source->slug, $target->slug, $data['entities']);
        if ($unsupported = array_diff($data['entities'], $possible)) {
            $names = collect($unsupported)->map(fn ($e) => self::ENTITIES[$e])->join(', ', ' and ');
            $can = collect($possible)->map(fn ($e) => self::ENTITIES[$e])->join(', ', ' and ');
            throw ValidationException::withMessages([
                'entities' => "{$names} cannot be moved from {$source->name} to {$target->name} yet."
                    .($can !== '' ? " Available now: {$can}." : ''),
            ]);
        }

        $session = SyncSession::create([
            'user_id' => Auth::user()?->id,
            'lead_id' => Auth::user()?->leads()->latest()->value('id'),
            'source_platform_id' => $source->id,
            'target_platform_id' => $target->id,
            'entities' => array_values($data['entities']),
            'current_step' => 2,
            'last_activity_at' => now(),
        ]);
        $this->remember($request, $session);

        return redirect()->route('wizard.step', [$session, 2]);
    }

    public function storeWaitlist(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'platforms' => ['required', 'array', 'min:1'],
            'platforms.*' => ['integer', Rule::exists('platforms', 'id')->where('status', Platform::STATUS_COMING_SOON)],
        ]);

        $names = Platform::whereIn('id', $data['platforms'])->pluck('name')->all();
        $email = Str::lower($data['email']);

        // Never overwrite an existing lead's details from an anonymous form.
        $lead = Lead::firstOrNew(['email' => $email]);
        if (! $lead->exists) {
            $lead->name = $data['name'];
            $lead->status = Lead::STATUS_WAITLIST;
        }
        $lead->waitlist_platform = collect(explode(', ', (string) $lead->waitlist_platform))
            ->merge($names)->filter()->unique()->implode(', ');
        $lead->save();

        return view('wizard.waitlist-done', ['names' => $names]);
    }

    // ── Session pages ────────────────────────────────────────────────────

    public function show(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);

        return redirect()->route('wizard.step', [$session, min(max($session->current_step, 1), 7)]);
    }

    public function step(Request $request, SyncSession $session, int $step)
    {
        $this->authorizeSession($request, $session);

        if ($step > $session->current_step) {
            return redirect()->route('wizard.step', [$session, $session->current_step]);
        }

        $session->load(['sourcePlatform', 'targetPlatform', 'lead', 'user']);

        if ($session->status === SyncSession::STATUS_BLOCKED) {
            return view('wizard.help-requested', ['session' => $session]);
        }
        if ($session->status === SyncSession::STATUS_COMPLETED && $step !== 7) {
            return redirect()->route('wizard.step', [$session, 7]);
        }

        return match (true) {
            $step === 1 => view('wizard.summary', ['session' => $session, 'entities' => self::ENTITIES]),
            $step === 2 => view('wizard.step2', [
                'session' => $session, 'user' => Auth::user(), 'lead' => $session->lead,
                'channels' => self::CHANNELS, 'timelines' => self::TIMELINES,
            ]),
            $step === 3 || $step === 4 => $this->connectView($request, $session, $step),
            $step >= 5 && $step <= 7 => app(TransferController::class)->show($request, $session, $step),
            default => view('wizard.coming-next', ['session' => $session, 'step' => $step, 'labels' => self::STEP_LABELS]),
        };
    }

    // ── Step 2: about you and your business, on one screen ───────────────

    public function submitContact(Request $request, SyncSession $session)
    {
        $this->authorizeSession($request, $session);
        abort_if($session->current_step < 2, 404);

        // "Save and finish later" only needs who you are; the business answers can wait.
        $later = $request->input('action') === 'save_later';
        $need = $later ? 'nullable' : 'required';

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => [Auth::check() ? 'nullable' : 'required', 'email:rfc', 'max:190'],
            'company' => ['required', 'string', 'max:150'],
            'job_title' => ['required', 'string', 'max:100'],
            'sku_count' => [$need, 'integer', 'min:0', 'max:100000000'],
            'monthly_orders' => [$need, 'integer', 'min:0', 'max:100000000'],
            'channels' => [$need, 'array', $later ? 'max:20' : 'min:1'],
            'channels.*' => ['string', Rule::in(array_keys(self::CHANNELS))],
            'timeline' => [$need, Rule::in(array_keys(self::TIMELINES))],
        ], [
            'email.required' => 'Enter your work email.',
            'channels.min' => 'Choose at least one sales channel.',
            'channels.required' => 'Choose at least one sales channel.',
            'timeline.required' => 'Tell us when you want this running.',
        ]);

        $user = Auth::user();

        if ($user === null) {
            $email = Str::lower($data['email']);

            // An email that already has an account is never signed in from a form post:
            // the owner proves it with a link sent to their inbox.
            if ($existing = User::where('email', $email)->first()) {
                if (! $existing->isAdmin()) {
                    $this->links->sendMagicLink($existing, $session);
                }

                return view('wizard.check-email', ['email' => $email, 'generic' => false]);
            }

            $user = User::create([
                'name' => $data['name'], 'email' => $email,
                'company' => $data['company'], 'job_title' => $data['job_title'],
            ]);
            $user->forceFill(['web_session_token' => Str::random(40)])->save();

            Auth::login($user);
            $request->session()->regenerate();
            $request->session()->put('wizard_token', $user->web_session_token);
        } else {
            $user->update(['name' => $data['name'], 'company' => $data['company'], 'job_title' => $data['job_title']]);
        }

        $lead = Lead::where('user_id', $user->id)->first()
            ?? Lead::where('email', $user->email)->whereNull('user_id')->first()
            ?? new Lead();
        $lead->fill([
            'user_id' => $user->id, 'name' => $data['name'], 'email' => $user->email,
            'company' => $data['company'], 'job_title' => $data['job_title'],
        ]);
        $lead->status = $lead->exists && $lead->status !== Lead::STATUS_WAITLIST ? $lead->status : Lead::STATUS_NEW;
        if (blank($lead->campaign) && $request->session()->has('wizard_campaign')) {
            $lead->campaign = $request->session()->get('wizard_campaign');
        }
        $lead->save();

        $lead->update(array_filter([
            'sku_count' => $data['sku_count'] ?? null,
            'monthly_orders' => $data['monthly_orders'] ?? null,
            'channels' => isset($data['channels']) ? array_values($data['channels']) : null,
            'timeline' => $data['timeline'] ?? null,
        ], fn ($v) => $v !== null));

        $session->update(['user_id' => $user->id, 'lead_id' => $lead->id, 'last_activity_at' => now()]);

        if ($later) {
            $session->update(['saved_at' => now()]);
            $this->links->sendResume($session, 'saved');

            return view('wizard.saved', ['email' => $user->email]);
        }

        $session->update(['current_step' => max($session->current_step, 3), 'saved_at' => null]);

        return redirect()->route('wizard.step', [$session, 3]);
    }

    // ── Steps 3 and 4: connect the source and the target ─────────────────

    private function connectView(Request $request, SyncSession $session, int $step)
    {
        $role = $step === 3 ? 'source' : 'target';
        $platform = $role === 'source' ? $session->sourcePlatform : $session->targetPlatform;
        $verified = $session->{$role.'_verified_at'} !== null;

        try {
            $fields = $this->connectors->credentialFields($platform->slug);
        } catch (ConnectorException) {
            $fields = [];
        }

        // Fields in a group are alternatives (client ID + secret, or a token). Ask for one set, with a link to the other.
        $groups = array_values(array_unique(array_filter(array_column($fields, 'group'))));
        $mode = ($request->boolean('alt') && count($groups) > 1) ? $groups[1] : ($groups[0] ?? null);
        $asked = array_values(array_filter($fields, fn ($f) => empty($f['group']) || $f['group'] === $mode));

        return view('wizard.connect', [
            'session' => $session,
            'step' => $step,
            'role' => $role,
            'platform' => $platform,
            'fields' => $asked,
            'otherWay' => count($groups) > 1 ? ($mode === $groups[0] ? 'token' : 'app') : null,
            // The saved secret is never sent back to the browser: a connected step
            // shows a summary, and "use different details" shows an empty form.
            'connected' => $verified && ! $request->boolean('change'),
        ]);
    }

    public function connect(Request $request, SyncSession $session, int $step): RedirectResponse
    {
        $this->authorizeSession($request, $session);
        abort_unless(in_array($step, [3, 4], true), 404);

        $user = $session->user;
        if (! $user || ! $session->lead_id || $session->current_step < $step || $session->status !== SyncSession::STATUS_IN_PROGRESS) {
            return redirect()->route('wizard.step', [$session, min($session->current_step, 2)]);
        }

        $role = $step === 3 ? 'source' : 'target';
        $platform = $role === 'source' ? $session->sourcePlatform : $session->targetPlatform;

        try {
            $fields = $this->connectors->credentialFields($platform->slug);
        } catch (ConnectorException $e) {
            return back()->with('connect_error', $e->getMessage());
        }

        $rules = [];
        foreach ($fields as $field) {
            $rules[$field['key']] = [($field['required'] ?? true) ? 'required' : 'nullable', 'string', 'max:500'];
        }
        $data = $request->validate($rules, [], collect($fields)->pluck('label', 'key')->all());

        // Never flash secrets back into the form.
        $secretKeys = collect($fields)->where('type', 'password')->pluck('key')->all();
        $flash = collect($data)->except($secretKeys)->all();

        $result = $this->connectors
            ->make($platform->slug, $data, ['role' => $role, 'entities' => $session->entities])
            ->testConnection();

        if (! $result->ok) {
            return back()->withInput($flash)->with('connect_error', $result->message);
        }

        $session->forceFill([
            $role.'_credentials' => $data,
            $role.'_verified_at' => now(),
            'current_step' => max($session->current_step, $step + 1),
            'saved_at' => null,
            'last_activity_at' => now(),
        ])->save();

        return redirect()->route('wizard.step', [$session, $step + 1])
            ->with('status', $platform->name.' is connected.');
    }

    /** "Let an engineer help me": flag the lead for support and end the self-serve flow. */
    public function requestHelp(Request $request, SyncSession $session): RedirectResponse
    {
        $this->authorizeSession($request, $session);

        if (! $session->user_id || ! $session->lead_id || $session->current_step < 3) {
            return redirect()->route('wizard.step', [$session, min($session->current_step, 2)]);
        }

        $session->lead->update(['needs_support' => true, 'status' => Lead::STATUS_SUPPORT]);
        $session->update(['status' => SyncSession::STATUS_BLOCKED, 'last_activity_at' => now()]);

        if (filled($to = app(WizardSettings::class)->get('lead_rules.routing.support_email'))) {
            Mail::to($to)->send(new SupportRequestMail($session->load(['user', 'sourcePlatform', 'targetPlatform'])));
        }

        return redirect()->route('wizard.step', [$session, $session->current_step]);
    }

    // ── Signed-link sign in (magic link and resume) ──────────────────────

    public function magic(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isAdmin(), 403);
        $this->signIn($request, $user);

        $session = ($uuid = $request->query('session')) ? SyncSession::where('uuid', $uuid)->first() : null;

        if ($session && ($session->user_id === null || $session->user_id === $user->id)) {
            if ($session->user_id === null) {
                $session->update(['user_id' => $user->id, 'lead_id' => $user->leads()->latest()->value('id')]);
            }
            $this->remember($request, $session);

            return redirect()->route('wizard.show', $session);
        }

        return redirect()->route('wizard.start');
    }

    public function resume(Request $request, SyncSession $session): RedirectResponse
    {
        $user = $session->user;
        abort_if(! $user || $user->isAdmin(), 404);

        $this->signIn($request, $user);
        $this->remember($request, $session);

        return redirect()->route('wizard.show', $session);
    }

    /** Opening a link sent to the inbox proves ownership: verify, and end any other session on the account. */
    private function signIn(Request $request, User $user): void
    {
        $updates = [];
        if (! $user->email_verified_at) {
            $updates['email_verified_at'] = now();
            $updates['web_session_token'] = Str::random(40); // signs out whoever created the account
        } elseif (blank($user->web_session_token)) {
            $updates['web_session_token'] = Str::random(40);
        }
        if ($updates) {
            $user->forceFill($updates)->save();
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('wizard_token', $user->web_session_token);
    }
}
