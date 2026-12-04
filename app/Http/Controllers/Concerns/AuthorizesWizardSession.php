<?php

namespace App\Http\Controllers\Concerns;

use App\Models\SyncSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Who may open a wizard session. Shared by every controller that serves one. */
trait AuthorizesWizardSession
{
    /** A session with an owner is only for that user; an anonymous one only for the browser that started it. */
    protected function canAccess(Request $request, SyncSession $session): bool
    {
        if ($session->user_id !== null) {
            return Auth::user()?->id === $session->user_id;
        }

        return in_array($session->uuid, $request->session()->get('wizard_sessions', []), true);
    }

    protected function authorizeSession(Request $request, SyncSession $session): void
    {
        abort_unless($this->canAccess($request, $session), 404);
    }

    protected function remember(Request $request, SyncSession $session): void
    {
        $ids = $request->session()->get('wizard_sessions', []);
        $ids[] = $session->uuid;
        $request->session()->put('wizard_sessions', array_slice(array_values(array_unique($ids)), -10));
    }
}
