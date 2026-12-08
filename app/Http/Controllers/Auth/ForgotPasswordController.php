<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\EmailReuseGuard;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class ForgotPasswordController extends Controller
{
    public function __construct(
        protected EmailReuseGuard $emails,
        protected NotificationService $notifications,
    ) {}

    public function create(): View
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        $email = $this->emails->normalize((string) $request->input('email'));
        $attempt = $this->emails->record($email);
        if (! $attempt['locked']) {
            Password::sendResetLink(['email' => $request->input('email')]);
        }

        if ($attempt['warn'] || $attempt['locked']) {
            $existing = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($existing && $this->emails->claim($email, 'owner_alerted')) {
                $this->notifications->alertEmailOwner($existing, $attempt['count']);
            }
            if ($this->emails->claim($email, 'admin_alerted')) {
                $this->notifications->alertAdminsEmailReuse($email, $attempt['count'], $existing ?? null);
            }
        }

        // Always answer the same way so the form cannot be used to discover
        // which email addresses have an account.
        return back()->with('status', 'If that email has an account, we just sent a reset link.');
    }
}
