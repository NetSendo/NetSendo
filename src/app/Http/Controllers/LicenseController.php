<?php

namespace App\Http\Controllers;

use App\Licensing\Feature;
use App\Models\Setting;
use App\Services\GoldPurchaseService;
use App\Services\LicenseVerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;

class LicenseController extends Controller
{
    /**
     * Show the license activation page.
     */
    public function index(GoldPurchaseService $goldPurchase)
    {
        $licenseKey = Setting::where('key', 'license_key')->first();
        $licensePlan = Setting::where('key', 'license_plan')->first();
        $licenseExpiresAt = Setting::where('key', 'license_expires_at')->first();
        $licenseEmail = Setting::where('key', 'license_email')->first();
        $licenseDomain = Setting::where('key', 'license_domain')->first();

        return Inertia::render('License/Activate', [
            'licenseActive' => $licenseKey !== null,
            'licensePlan' => $licensePlan?->value,
            'licenseKey' => $licenseKey?->value,
            'licenseExpiresAt' => $licenseExpiresAt?->value,
            'licenseEmail' => $licenseEmail?->value,
            'licenseDomain' => $licenseDomain?->value,
            'appVersion' => config('netsendo.version'),
            'plans' => $this->plans(),
            // GOLD is bought through the NetSendo store and activated here automatically
            'goldPurchaseAvailable' => $goldPurchase->available(),
            // A purchase started before GOLD came another way (a key entered here or sent to
            // this installation) is not waited for while that GOLD is on
            'goldPurchasePending' => $goldPurchase->hasPendingPurchase()
                && app(\App\Services\LicenseService::class)->getCurrentPlan() !== 'GOLD',
        ]);
    }

    /**
     * The plans as listed on the page. Brain tools are left out while they are switched off.
     */
    private function plans(): array
    {
        $plans = config('netsendo.plans');

        if (! config('netsendo.brain_tools.enabled')) {
            $plans['GOLD']['sections']['ai'] = array_values(array_diff(
                $plans['GOLD']['sections']['ai'],
                [Feature::BrainExternalTools->value],
            ));
        }

        return $plans;
    }

    /**
     * Start a GOLD purchase: returns the store's order page for this installation.
     */
    public function buyGold(Request $request, GoldPurchaseService $goldPurchase)
    {
        abort_unless($request->user()?->isAdmin(), 403);
        if (!$goldPurchase->available()) {
            return response()->json(['message' => 'GOLD purchase is not available.'], 404);
        }

        $email = Setting::where('key', 'license_email')->value('value') ?? $request->user()?->email ?? '';
        $url = $goldPurchase->checkoutUrl(
            $email,
            $request->getHost(),
            app()->getLocale(),
            route('license.index', ['purchase' => 'return'])
        );

        return response()->json(['url' => $url]);
    }

    /**
     * Check whether the started GOLD purchase is paid; activates GOLD when it is.
     */
    public function claimGold(Request $request, GoldPurchaseService $goldPurchase)
    {
        return response()->json($goldPurchase->claim($request->getHost()));
    }

    /**
     * Stop waiting for a started GOLD purchase (the order tab was closed without paying).
     * A purchase can be started again at any time.
     */
    public function cancelGold(Request $request, GoldPurchaseService $goldPurchase)
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $goldPurchase->clear();

        return response()->json(['status' => 'none']);
    }

    /**
     * Request SILVER license via webhook.
     */
    public function requestSilverLicense(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $domain = $request->getHost();
        $webhookUrl = config('netsendo.license_webhook_url');

        try {
            $response = Http::timeout(30)->post($webhookUrl, [
                'action' => 'request_license',
                'email' => $request->email,
                'domain' => $domain,
                'package' => 'SILVER',
                'version' => config('netsendo.version'),
            ]);

            if ($response->successful()) {
                $data = $response->json();

                // Check if license key is returned directly (support both formats)
                $licenseKey = $data['license_key'] ?? $data['licenseKey'] ?? null;

                if (!empty($licenseKey)) {
                    // Auto-activate the license
                    $this->saveLicense($licenseKey, 'SILVER', null);

                    return response()->json([
                        'success' => true,
                        'auto_activated' => true,
                        'message' => 'Licencja SILVER została automatycznie aktywowana!',
                    ]);
                }

                // License will be sent later (e.g., via email)
                return response()->json([
                    'success' => true,
                    'auto_activated' => false,
                    'message' => 'Prośba o licencję została wysłana! Sprawdź swoją skrzynkę email lub wpisz klucz poniżej.',
                ]);
            }

            \Illuminate\Support\Facades\Log::error('License request failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'url' => $webhookUrl
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Nie udało się wysłać prośby. Spróbuj ponownie później.',
            ], 422);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('License request exception', [
                'message' => $e->getMessage(),
                'url' => $webhookUrl
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Błąd połączenia z serwerem licencji. Spróbuj ponownie później.',
            ], 500);
        }
    }

    /**
     * Validate license key via webhook.
     */
    public function validateLicense(Request $request)
    {
        $request->validate([
            'license_key' => 'required|string|min:20',
        ]);

        $webhookUrl = config('netsendo.license_validate_webhook_url');
        $domain = $request->getHost();

        try {
            $response = Http::timeout(30)->post($webhookUrl, [
                'action' => 'validate_license',
                'license_key' => $request->license_key,
                'domain' => $domain,
                'version' => config('netsendo.version'),
            ]);

            if ($response->successful()) {
                $data = $response->json();

                return response()->json([
                    'valid' => $data['status'] === 'VALID_LIFETIME' || $data['status'] === 'VALID_GOLD',
                    'status' => $data['status'] ?? 'UNKNOWN',
                    'package' => $data['package'] ?? null,
                    'expires_at' => $data['expires_at'] ?? null,
                ]);
            }

            return response()->json([
                'valid' => false,
                'status' => 'INVALID',
                'message' => 'Nie udało się zweryfikować licencji.',
            ], 422);

        } catch (\Exception $e) {
            return response()->json([
                'valid' => false,
                'status' => 'ERROR',
                'message' => 'Błąd połączenia z serwerem licencji.',
            ], 500);
        }
    }

    /**
     * Activate license with provided key.
     * Now validates license with external webhook BEFORE activation.
     */
    public function activate(Request $request, LicenseVerificationService $verificationService)
    {
        $request->validate([
            'license_key' => 'required|string|min:10',
        ]);

        $key = trim($request->license_key);
        $parts = explode('-', $key);

        if (count($parts) < 2) {
            return back()->withErrors(['license_key' => 'Nieprawidłowy format klucza licencji.']);
        }

        // Decode plan from license key (first part is base64 encoded plan)
        $decodedPlan = @base64_decode($parts[0]);
        if (!$decodedPlan || !in_array(strtoupper($decodedPlan), ['SILVER', 'GOLD'])) {
            return back()->withErrors(['license_key' => 'Nieprawidłowy klucz licencji.']);
        }

        $domain = $request->getHost();

        // WERYFIKACJA LICENCJI PRZEZ WEBHOOK PRZED AKTYWACJĄ
        // Użytkownik nie może wpisać dowolnego klucza - musi być zwalidowany
        $verificationResult = $verificationService->verifyLicense($key, $domain);

        if (!$verificationResult['valid']) {
            return back()->withErrors([
                'license_key' => $verificationResult['message'] ?? 'Nieprawidłowy klucz licencji lub licencja nieaktywna.'
            ]);
        }

        // Używamy planu z odpowiedzi webhooka (bardziej wiarygodne)
        $plan = $verificationResult['plan'] ?? strtoupper($decodedPlan);
        $expiresAt = $verificationResult['expires_at'] ?? null;

        // Zapisz licencję i domenę - teraz wiemy że jest zwalidowana
        $verificationService->storeLicense($key, $plan, $expiresAt, $domain);

        return Redirect::route('dashboard')->with('success', 'Licencja ' . $plan . ' została aktywowana!');
    }

    /**
     * Save license to database.
     */
    private function saveLicense(string $key, string $plan, ?string $expiresAt): void
    {
        app(LicenseVerificationService::class)->storeLicense($key, $plan, $expiresAt);
    }

    /**
     * Get license status (API endpoint).
     */
    public function status()
    {
        $licenseKey = Setting::where('key', 'license_key')->first();
        $licensePlan = Setting::where('key', 'license_plan')->first();
        $licenseExpiresAt = Setting::where('key', 'license_expires_at')->first();

        $isActive = $licenseKey !== null;
        $isExpired = false;

        if ($licensePlan?->value === 'GOLD' && $licenseExpiresAt?->value) {
            $isExpired = now()->isAfter($licenseExpiresAt->value);
        }

        return response()->json([
            'active' => $isActive && !$isExpired,
            'plan' => $licensePlan?->value,
            // the plan the app works with: an expired GOLD or a missing key is SILVER
            'effective_plan' => app(\App\Services\LicenseService::class)->getCurrentPlan(),
            'expires_at' => $licenseExpiresAt?->value,
            'is_expired' => $isExpired,
        ]);
    }

    /**
     * Manual license status check (same as cron verification).
     * Returns license status from external webhook.
     */
    public function checkLicenseStatus(LicenseVerificationService $verificationService)
    {
        $result = $verificationService->checkLicenseStatus();

        // If license should be deactivated, do it
        if (isset($result['should_deactivate']) && $result['should_deactivate']) {
            // GOLD falls back to SILVER; other licences are removed
            $outcome = $verificationService->endLicense(request()->getHost());
            $result['deactivated'] = $outcome === 'deactivated';
            $result['downgraded'] = $outcome === 'downgraded';
        }

        return response()->json($result);
    }

    /**
     * Webhook endpoint for automatic license activation from external system.
     * Expects JSON array with license data:
     * [{"package": "SILVER", "licenseKey": "...", "domain": "...", "contact_email": "...", "is_active": true}]
     */
    public function webhookActivate(Request $request, LicenseVerificationService $verificationService)
    {
        $licenseData = $request->all();
        Log::info('Webhook activation received', ['package' => $licenseData['package'] ?? $licenseData['plan'] ?? null]);

        // Check for license key in camelCase (n8n) or snake_case
        $licenseKey = $licenseData['licenseKey'] ?? $licenseData['license_key'] ?? null;
        $plan = $licenseData['package'] ?? $licenseData['plan'] ?? 'SILVER';
        $expiresAt = $licenseData['expires_at'] ?? null;
        $contactEmail = $licenseData['contact_email'] ?? $licenseData['email'] ?? null;
        $domain = $licenseData['domain'] ?? null;

        if (!$licenseKey) {
            Log::warning('Webhook activation failed: No license key found', $licenseData);
            return response()->json(['success' => false, 'message' => 'No license key provided'], 400);
        }

        // The endpoint is public: a key is stored only if the licence server confirms it,
        // and the plan and expiry come from that answer, not from the request
        $verified = $verificationService->verifyLicense($licenseKey, $request->getHost());
        if (!($verified['valid'] ?? false)) {
            Log::warning('Webhook activation rejected: licence server did not confirm the key');
            return response()->json(['success' => false, 'message' => 'Invalid license'], 422);
        }
        $plan = strtoupper($verified['plan'] ?? $plan);
        $expiresAt = $verified['expires_at'] ?? null;

        // A key sent from outside never takes an active GOLD licence down to a lower plan:
        // anyone holding some valid SILVER key could otherwise post it here
        if ($plan !== 'GOLD' && app(\App\Services\LicenseService::class)->getCurrentPlan() === 'GOLD') {
            Log::warning('Webhook activation rejected: it would replace an active GOLD licence');
            return response()->json(['success' => false, 'message' => 'An active GOLD licence is not replaced by a lower plan'], 409);
        }

        try {
            $verificationService->storeLicense($licenseKey, $plan, $expiresAt, $request->getHost());

            // Optionally save contact email
            if ($contactEmail) {
                Setting::updateOrCreate(
                    ['key' => 'license_email'],
                    ['value' => $contactEmail]
                );
            }

            Log::info("License activated via webhook ($plan)");

            return response()->json([
                'success' => true,
                'message' => 'License activated',
                'package' => $plan
            ]);
        } catch (\Exception $e) {
            Log::error('Webhook activation exception', ['message' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Internal server error'], 500);
        }
    }
}
