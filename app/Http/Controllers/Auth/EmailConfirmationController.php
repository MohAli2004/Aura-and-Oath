<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\ConfirmEmailNotification;
use App\Services\EmailReuseGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmailConfirmationController extends Controller
{
    public function __construct(protected EmailReuseGuard $emails) {}

    public function confirm(Request $request, User $user): RedirectResponse
    {
        $hash = (string) $request->query('hash', '');
        if ($hash === '' || ! hash_equals(sha1((string) $user->email), $hash)) {
            abort(403);
        }

        if (! $user->emailIsConfirmed()) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $this->emails->clear($user->email);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('home')->with('success', __('storefront.email_confirmed'));
    }

    public function resend(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user || $user->emailIsConfirmed()) {
            return back();
        }

        if (! $this->emails->canSendConfirmation($user->email)) {
            return back()->with('success', __('storefront.email_confirm_wait'));
        }

        $user->notify(new ConfirmEmailNotification);

        return back()->with('success', __('storefront.email_confirm_resent'));
    }
}
