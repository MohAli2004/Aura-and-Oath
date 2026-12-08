<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CartService;
use App\Services\EmailReuseGuard;
use App\Services\NotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class LoginController extends Controller
{
    public function __construct(
        protected EmailReuseGuard $emails,
        protected NotificationService $notifications,
    ) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request, CartService $cartService): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = $this->emails->normalize($credentials['email']);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $attempt = $this->emails->record($email);
            $this->alertReuse($email, $attempt['count']);
            $message = match (true) {
                $attempt['locked'] => __('storefront.email_temporarily_locked'),
                $attempt['warn'] => __('storefront.email_many_attempts'),
                default => __('storefront.email_credentials_mismatch'),
            };

            return back()->withErrors(['email' => $message])->onlyInput('email');
        }

        $this->emails->clear($email);

        $user = Auth::user();
        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors(['email' => 'Your account is inactive.']);
        }

        $cartService->mergeGuestCartIntoUser($user);
        $user->forceFill(['last_login_at' => now()])->save();

        $request->session()->regenerate();

        if ($user->isAdmin()) {
            return redirect()->intended(route('admin.dashboard'));
        }

        return redirect()->intended(route('home'));
    }

    protected function alertReuse(string $email, int $attempts): void
    {
        $existing = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing && $attempts >= EmailReuseGuard::ALERT_AFTER && $this->emails->claim($email, 'owner_alerted')) {
            $this->notifications->alertEmailOwner($existing, $attempts);
        }

        if ($attempts >= EmailReuseGuard::ALERT_AFTER && $this->emails->claim($email, 'admin_alerted')) {
            $this->notifications->alertAdminsEmailReuse($email, $attempts, $existing);
        }
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
