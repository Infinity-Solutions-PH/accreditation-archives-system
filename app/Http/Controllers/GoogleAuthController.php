<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Setting;
use App\Models\Accreditor;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Models\GoogleUserInfo;
use App\Models\AccreditationEvent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\RedirectResponse;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function redirect()
    {
        return Socialite::driver('google')->redirect();
    }

    public function callback()
    {
        $googleUser = Socialite::driver('google')->stateless()->user();

        $googleId = $googleUser->getId() ?? null;
        $email = $googleUser->getEmail() ?? null;
        $name = $googleUser->getName() ?? null;
        $picture = $googleUser->getAvatar() ?? null;
        $hd = $googleUser->user['hd'] ?? null;
        $locale = $googleUser->user['locale'] ?? null;

        if (!$googleId || !$email) {
            return response()->json([
                'error' => 'Google token missing required fields'
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Find existing google user info
        $googleInfo = GoogleUserInfo::where('google_id', $googleId)->first();
        $user = User::withTrashed()->where('email', $email)->first();
        $accreditor = Accreditor::withTrashed()->where('email', $email)->first();

        // Check for deleted users (generic message)
        if (($user && $user->trashed()) || ($accreditor && $accreditor->trashed())) {
            return redirect()->route('auth')->withErrors(['email' => 'Please contact the administrator.']);
        }

        // Check for inactive users
        if (($user && !$user->is_active) || ($accreditor && !$accreditor->is_active)) {
            return redirect()->route('auth')->withErrors(['email' => 'Your account is inactive. Please contact the administrator.']);
        }

        // Enforce domain check
        if (!$accreditor) {
            $strictDomains = (bool) Setting::get('auth_strict_domains', true);
            $whitelistedDomainsString = Setting::get('auth_whitelisted_domains', 'cvsu.edu.ph');
            $whitelistedDomains = array_map('trim', explode(',', $whitelistedDomainsString));

            $isDomainValid = false;
            foreach ($whitelistedDomains as $whitelistedDomain) {
                if (Str::endsWith($email, '@' . $whitelistedDomain)) {
                    $isDomainValid = true;
                    break;
                }
            }

            // Apply domain restriction to all users
            if ($strictDomains && !$isDomainValid) {
                return redirect('/auth')->withErrors(['email' => 'Only @cvsu.edu.ph accounts are allowed.']);
            }
        }

        if (!$user && !$accreditor) {
            session()->put('pending_google_user', [
                'name' => $name,
                'email' => $email,
                'google_id' => $googleId,
                'avatar' => $picture,
                'hd' => $hd,
                'locale' => $locale,
            ]);
            return redirect()->route('onboarding.college');
        }

        if (!$googleInfo) {
            if ($user) {
                $googleInfo = $user->googleInfo()->create([
                    'google_id' => $googleId,
                    'name' => $name,
                    'email' => $email,
                    'hd' => $hd,
                    'avatar' => $picture,
                    'locale' => $locale,
                ]);
            } elseif ($accreditor) {
                $googleInfo = $accreditor->googleInfo()->create([
                    'google_id' => $googleId,
                    'name' => $name,
                    'email' => $email,
                    'hd' => $hd,
                    'avatar' => $picture,
                    'locale' => $locale,
                ]);
            }
        }

        if ($user) {
            Auth::guard('web')->login($user);

            activity()
                ->useLog('authentication')
                ->event('login')
                ->performedOn($user)
                ->causedBy($user)
                ->withProperties([
                    'action' => 'Google Login',
                    'causer_name' => $user->name,
                    'causer_email' => $user->email,
                ])
                ->log("{$user->name} logged in via Google Auth");
            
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
        } elseif ($accreditor) {
            Auth::guard('accreditor')->login($accreditor);

            activity()
                ->useLog('authentication')
                ->event('login')
                ->performedOn($accreditor)
                ->causedBy($accreditor)
                ->withProperties([
                    'action' => 'Google Login',
                    'causer_name' => $accreditor->name,
                    'causer_email' => $accreditor->email,
                ])
                ->log("{$accreditor->name} (Accreditor) logged in via Google Auth");

            return redirect()->intended(route('accreditor.dashboard'));
        }

        return redirect()->intended('/file-archives?type=personal');
    }
 
    /**
     * Log the user out of the application.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
    
        $request->session()->invalidate();
    
        $request->session()->regenerateToken();
    
        return redirect('/');
    }
}
