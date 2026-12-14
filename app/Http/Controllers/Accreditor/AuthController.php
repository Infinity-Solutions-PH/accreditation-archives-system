<?php

namespace App\Http\Controllers\Accreditor;

use Inertia\Inertia;
use App\Models\Accreditor;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct()
    {
        Inertia::setRootView('layouts/auth');
    }

    public function index()
    {
        return Inertia::render('Accreditor/Auth');
    }

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Accreditor::onlyTrashed()->where('email', $credentials['email'])->exists()) {
            return back()->withErrors([
                'email' => 'Please contact the administrator.',
            ]);
        }

        if (Auth::guard('accreditor')->attempt($credentials)) {
            $user = Auth::guard('accreditor')->user();

            if (!$user->is_active) {
                Auth::guard('accreditor')->logout();
                return back()->withErrors([
                    'email' => 'Your account is inactive. Please contact the administrator.',
                ]);
            }
            
            if ($user->expires_at && $user->expires_at->isPast()) {
                Auth::guard('accreditor')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return back()->withErrors([
                    'email' => 'Your account has expired.',
                ]);
            }

            $request->session()->regenerate();

            activity()
                ->useLog('authentication')
                ->event('login')
                ->performedOn($user)
                ->causedBy($user)
                ->withProperties([
                    'action' => 'Login',
                    'causer_name' => $user->name,
                    'causer_email' => $user->email,
                ])
                ->log("{$user->name} (Accreditor) logged in via credentials.");

            return redirect()->intended(route('accreditor.dashboard'));
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);
    }
}
