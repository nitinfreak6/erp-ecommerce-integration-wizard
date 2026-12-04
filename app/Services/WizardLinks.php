<?php

namespace App\Services;

use App\Mail\MagicLinkMail;
use App\Mail\ResumeSyncMail;
use App\Models\SyncSession;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Signed, expiring links that sign a visitor in. A link is only ever sent to
 * the email address on the account, so holding it proves control of that inbox.
 */
class WizardLinks
{
    public const MAGIC_MINUTES = 60;
    public const RESUME_DAYS = 7;

    public function magicUrl(User $user, ?SyncSession $session = null): string
    {
        return URL::temporarySignedRoute(
            'auth.magic',
            now()->addMinutes(self::MAGIC_MINUTES),
            array_filter(['user' => $user->id, 'session' => $session?->uuid]),
        );
    }

    public function resumeUrl(SyncSession $session): string
    {
        return URL::temporarySignedRoute(
            'wizard.resume',
            now()->addDays(self::RESUME_DAYS),
            ['session' => $session->uuid],
        );
    }

    public function sendMagicLink(User $user, ?SyncSession $session = null): void
    {
        Mail::to($user->email)->send(new MagicLinkMail($user->name, $this->magicUrl($user, $session)));
    }

    /** @param string $kind saved | reminder_1h | reminder_24h */
    public function sendResume(SyncSession $session, string $kind = 'saved'): void
    {
        $user = $session->user;
        if (! $user) {
            return; // an anonymous session has no email address to write to
        }

        Mail::to($user->email)->send(new ResumeSyncMail($user->name, $this->resumeUrl($session), $kind));
    }
}
