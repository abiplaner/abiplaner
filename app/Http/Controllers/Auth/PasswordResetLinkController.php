<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

/**
 * „Passwort vergessen?“
 *
 * Link per E-Mail, wenn Mailversand eingerichtet ist; sonst setzt der
 * Schuladmin das Passwort in der Benutzerverwaltung oder auf dem Server
 * `php artisan abiplaner:passwort`. Die Einzelplatz-App hat keine Anmeldung
 * (EinzelplatzAnmeldung).
 */
class PasswordResetLinkController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        try {
            $status = Password::sendResetLink($request->only('email'));
        } catch (\Throwable $e) {
            Log::warning('Passwort-Link nicht versendet: ' . $e->getMessage());

            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Die E-Mail konnte nicht versendet werden. Bitte wenden Sie sich an Ihren Schuladmin.',
            ]);
        }

        // Für unbekannte Adressen dieselbe Antwort wie für bekannte: Die Seite
        // verrät nicht, welche Konten es gibt.
        if (in_array($status, [Password::RESET_LINK_SENT, Password::INVALID_USER], true)) {
            return back()->with('status', __('passwords.sent'));
        }

        return back()->withInput($request->only('email'))->withErrors(['email' => __($status)]);
    }
}
