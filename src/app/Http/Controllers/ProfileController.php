<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Phone\PhoneCountry;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
            'timezones' => \DateTimeZone::listIdentifiers(),
            'currencies' => \App\Services\CurrencyExchangeService::CURRENCIES,
            // The country of phone numbers without a country code belongs to the account:
            // its owner chooses it, team members only see what is in force
            'phoneCountrySetting' => [
                'editable' => $request->user()->isAdmin(),
                'chosen' => PhoneCountry::normalize($request->user()->settings[PhoneCountry::SETTING] ?? null),
                'fromTimezone' => PhoneCountry::fromTimezone($request->user()->getAdminUser()?->timezone),
                'options' => $request->user()->isAdmin() ? PhoneCountry::options() : [],
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();

        // Handle regular fields
        $user->fill($request->only(['name', 'email', 'timezone']));

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        // Handle settings (default_currency, time_format)
        $settings = $user->settings ?? [];

        if ($request->has('default_currency')) {
            $settings['default_currency'] = $request->input('default_currency');
        }

        if ($request->has('time_format')) {
            $settings['time_format'] = $request->input('time_format');
        }

        if ($request->has('default_phone_country') && $user->isAdmin()) {
            $country = PhoneCountry::normalize($request->input('default_phone_country'));

            if ($country === null) {
                // No choice: the country of the time zone applies again
                unset($settings[PhoneCountry::SETTING]);
            } else {
                $settings[PhoneCountry::SETTING] = $country;
            }
        }

        $user->settings = $settings;

        $user->save();

        return Redirect::route('profile.edit');
    }


    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
