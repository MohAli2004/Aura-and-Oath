<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\ConfirmEmailNotification;
use App\Services\EmailReuseGuard;
use App\Services\NotificationService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class RegisterController extends Controller
{
    public function __construct(
        protected NotificationService $notifications,
        protected EmailReuseGuard $emails,
    ) {}

    public function create(): View
    {
        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        $email = $this->emails->normalize((string) $request->input('email'));
        $attempt = ['count' => 0, 'locked' => false, 'warn' => false];
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $attempt = $this->emails->record($email);
            if ($attempt['locked']) {
                $this->alertReuse($email, $attempt['count']);

                return back()
                    ->withInput($request->except('password', 'password_confirmation'))
                    ->withErrors(['email' => __('storefront.email_temporarily_locked')]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $email = $this->emails->normalize($data['email']);
        $existing = User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing) {
            $this->alertReuse($email, max(1, $attempt['count']), $existing);

            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->withErrors(['email' => __('storefront.email_reuse_alert')]);
        }

        $user = new User([
            'name' => $data['name'],
            'email' => $email,
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
        ]);
        $user->forceFill([
            'role' => UserRole::Customer,
            'is_active' => true,
        ])->save();

        event(new Registered($user));
        $this->notifications->notifyAdminsNewUser($user, 'email');
        if ($this->emails->canSendConfirmation($user->email)) {
            $user->notify(new ConfirmEmailNotification);
        }
        $this->emails->clear($user->email);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('home')->with('success', __('storefront.email_confirm_sent'));
    }

    protected function alertReuse(string $email, int $attempts, ?User $existing = null): void
    {
        $existing ??= User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existing && $this->emails->claim($email, 'owner_alerted')) {
            $this->notifications->alertEmailOwner($existing, $attempts);
            if (! $existing->trashed() && ! $existing->emailIsConfirmed() && $this->emails->canSendConfirmation($existing->email)) {
                $existing->notify(new ConfirmEmailNotification);
            }
        }

        if ($attempts >= EmailReuseGuard::ALERT_AFTER && $this->emails->claim($email, 'admin_alerted')) {
            $this->notifications->alertAdminsEmailReuse($email, $attempts, $existing);
        }
    }
}
