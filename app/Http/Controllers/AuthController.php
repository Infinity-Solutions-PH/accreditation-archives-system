<?php

namespace App\Http\Controllers;

use App\Models\User;
use Inertia\Inertia;
use App\Models\Setting;
use App\Models\Accreditor;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Models\AccreditationEvent;
use App\Http\Controllers\Accreditor\AuthController as AccreditorAuthController;

class AuthController extends Controller
{
    public function __construct()
    {
        Inertia::setRootView('layouts/auth');
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return Inertia::render('Auth/Index');
    }

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // Check if trying to authenticate as an accreditor
        if (Accreditor::withTrashed()->where('email', $credentials['email'])->exists()) {
            return (new AccreditorAuthController)->store($request);
        }

        if (User::onlyTrashed()->where('email', $credentials['email'])->exists()) {
            return back()->withErrors([
                'email' => 'Please contact the administrator.',
            ]);
        }

        $strictDomains = (bool) Setting::get('auth_strict_domains', true);
        if ($strictDomains) {
            $whitelistedDomainsString = Setting::get('auth_whitelisted_domains', 'cvsu.edu.ph');
            $whitelistedDomains = array_map('trim', explode(',', $whitelistedDomainsString));
            
            $isDomainValid = false;
            foreach ($whitelistedDomains as $whitelistedDomain) {
                if (Str::endsWith($credentials['email'], '@' . $whitelistedDomain)) {
                    $isDomainValid = true;
                    break;
                }
            }

            if (!$isDomainValid) {
                return back()->withErrors([
                    'email' => 'Only @cvsu.edu.ph accounts are allowed.',
                ]);
            }
        }

        if (auth()->attempt($credentials)) {
            $user = auth()->user();

            if (!$user->is_active) {
                auth()->logout();
                return back()->withErrors([
                    'email' => 'Your account is inactive. Please contact the administrator.',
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
                ->log("{$user->name} logged in via institutional credentials.");

            if ($user->role_status === 'pending') {
                return redirect()->route('onboarding.pending');
            } elseif ($user->role_status === 'rejected') {
                return redirect()->route('onboarding.rejected');
            }
            
            if ($user->hasRole('taskforce')) {
                return redirect()->route('file-archives', ['type' => 'personal']);
            }

            if ($user->hasRole('accreditor')) {
                $latestEvent = AccreditationEvent::where('status', 'active')->latest()->first();
                
                if (!$latestEvent) {
                    return redirect()->route('accreditor.no-active-event');
                }

                return redirect()->route('file-archives', [
                    'type' => 'event',
                    'event_id' => $latestEvent->id
                ]);
            }
            
            return redirect()->intended('/dashboard');
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);
    }
}