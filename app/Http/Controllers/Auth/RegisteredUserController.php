<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PointPack;
use App\Models\User;
use App\Services\PaymentClaimService;
use App\Services\PhoneNormalizer;
use App\Services\RegistrationVerificationService;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * The pack a visitor picked on the pricing page (/register?pack=N).
     * Only an existing, active pack counts — anything else is ignored.
     */
    private function chosenPack(mixed $id): ?PointPack
    {
        if (! $id || ! is_numeric($id)) {
            return null;
        }

        return PointPack::where('id', (int) $id)->where('is_active', true)->first();
    }

    /**
     * Display the registration view.
     */
    public function create(Request $request): Response
    {
        $pack = $this->chosenPack($request->query('pack'));
        $packData = fn (PointPack $p) => [
            'id' => $p->id, 'name' => $p->name, 'price_bdt' => (float) $p->price_bdt,
            'credits' => (int) $p->credits, 'validity_type' => $p->validity_type,
            'validity_days' => $p->effectiveValidityDays(),
            'feature_labels' => $p->featureLabels(),
            'custom_features' => $p->customFeatureLines(),
        ];
        $branding = app(\App\Services\PlatformDynamicSettings::class)->section('branding');

        return Inertia::render('Auth/Register', [
            'pack' => $pack ? $packData($pack) : null,
            // A pack is mandatory (owner rule): the form either shows
            // the pack picked on /pricing, or a picker over every
            // active pack. An empty list means registration is closed.
            'packs' => PointPack::where('is_active', true)->orderBy('price_bdt')->get()
                ->map($packData)->values(),
            'onboardingFee' => app(TokenService::class)->onboardingFee(),
            // Registration verification (Settings switch): the form
            // marks the mobile field required when a code will be sent
            // by SMS, and shows the "we will send a code" note.
            'verifyEnabled' => app(RegistrationVerificationService::class)->enabled(),
            'verifyChannel' => app(RegistrationVerificationService::class)->channel(),
            'maintenance' => (bool) ($branding['maintenance_mode'] ?? false),
            'registrationOpen' => (bool) ($branding['registration_open'] ?? true),
            'branding' => [
                'site_name' => (string) ($branding['site_name'] ?? 'Scalenow Bd'),
                'tagline' => (string) ($branding['tagline'] ?? ''),
                'logo_url' => (string) ($branding['logo_url'] ?? '') ?: '/images/scalenow-logo.png',
                'favicon_url' => (string) ($branding['favicon_url'] ?? ''),
            ],
            'paymentInstructions' => app(TokenService::class)->paymentInstructions(),
            'platformPayment' => app(\App\Services\PaymentGatewayService::class)->enabledNumbers(null),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        // The mobile is only strictly required when a verification
        // code will actually be sent by SMS — with the switch OFF, or
        // email-only, signup keeps working exactly as before.
        $verify = app(RegistrationVerificationService::class);
        $mobileRequired = $verify->enabled() && $verify->channel() !== 'email';

        $request->validate([
            'name' => 'required|string|max:255',
            'shop_name' => 'required|string|max:120',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            // Optional, but never silently dropped or stored as
            // garbage: a typed mobile must be a real BD number.
            'mobile' => [$mobileRequired ? 'required' : 'nullable', 'string', 'max:20',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (trim((string) $value) !== '' && ! PhoneNormalizer::isValidBdMobile((string) $value)) {
                        $fail(__('Enter a valid Bangladeshi mobile number (01XXXXXXXXX).'));
                    }
                }],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            // A pack is mandatory (owner rule): no pack, no signup —
            // and the pack must be a real, active one, never ignored.
            'pack_id' => ['required', 'integer', Rule::exists('point_packs', 'id')->where('is_active', true)],
            // Optional on legacy/API posts, required on the registration UI
            // when platform manual payment numbers are configured (Note 11).
            'payment_method' => ['nullable', 'string', Rule::in(['bKash', 'Nagad', 'Rocket', 'Bank', 'bkash', 'nagad', 'rocket', 'bank'])],
            'sender_number' => ['nullable', 'required_with:trx_id', 'string', 'max:30',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (trim((string) $value) !== '' && ! PhoneNormalizer::isValidBdMobile((string) $value)) {
                        $fail(__('Enter a valid Bangladeshi mobile number (01XXXXXXXXX).'));
                    }
                }],
            'trx_id' => ['nullable', 'required_with:sender_number', 'string', 'min:4', 'max:60'],
        ], [
            'pack_id.required' => __('Please choose a pack to continue.'),
            'pack_id.exists' => __('That pack is not available. Please choose another pack.'),
            'sender_number.required_with' => __('Enter the mobile number you paid from.'),
            'trx_id.required_with' => __('Enter your payment Transaction ID (TrxID).'),
            'trx_id.min' => __('Transaction ID must be at least 4 characters.'),
        ]);

        // Pre-validate payment submission before creating the user so a
        // duplicate TrxID never leaves an orphan account behind.
        $rawTrxId = trim((string) $request->input('trx_id', ''));
        $rawSender = trim((string) $request->input('sender_number', ''));
        $cleanTrxId = $rawTrxId !== '' ? preg_replace('/[^A-Z0-9]/', '', strtoupper($rawTrxId)) : '';
        $canonicalMethod = null;
        if ($cleanTrxId !== '' || $rawSender !== '') {
            if ($cleanTrxId === '' || strlen($cleanTrxId) < 4) {
                throw ValidationException::withMessages([
                    'trx_id' => __('Enter a valid Transaction ID (at least 4 letters or numbers).'),
                ]);
            }
            $methodMap = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'rocket' => 'Rocket', 'bank' => 'Bank'];
            $rawMethod = strtolower(trim((string) $request->input('payment_method', '')));
            $enabledMethods = app(\App\Services\PaymentGatewayService::class)->enabledNumbers(null);
            if ($rawMethod === '' && $enabledMethods !== []) {
                $rawMethod = strtolower((string) ($enabledMethods[0]['method'] ?? 'bkash'));
            }
            $canonicalMethod = $methodMap[$rawMethod] ?? 'bKash';
            if ($enabledMethods !== []) {
                $allowedKeys = array_map(fn ($m) => strtolower((string) ($m['method'] ?? '')), $enabledMethods);
                if (! in_array(strtolower($canonicalMethod), $allowedKeys, true)) {
                    throw ValidationException::withMessages([
                        'payment_method' => __('The selected payment method is not currently available.'),
                    ]);
                }
            }
            $trxTaken = \App\Models\SellerPaymentClaim::where('method', $canonicalMethod)
                ->where('trx_id', $cleanTrxId)
                ->exists()
                || (\Illuminate\Support\Facades\Schema::hasTable('call_payments')
                    && \App\Models\CallPayment::where('method', $canonicalMethod)
                        ->where('trx_id', $cleanTrxId)
                        ->exists());
            if ($trxTaken) {
                throw ValidationException::withMessages([
                    'trx_id' => __('This transaction ID has already been submitted.'),
                ]);
            }
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => 'admin',
        ]);

        // Every account owns a shop: create its Business and the default
        // per-business data, and link the user to it.
        app(\App\Services\BusinessProvisioner::class)->provision($user, $request->input('shop_name'));

        // The register form's mobile becomes the shop's contact number
        // (the same per-business profile mobile Settings saves and the
        // storefront wizard's phone step pre-fills from).
        $mobile = PhoneNormalizer::normalize($request->input('mobile'));
        if ($mobile !== '' && $user->business_id) {
            app(SettingsService::class)->set("business.{$user->business_id}.mobile", $mobile);
        }

        // M19 purchase flow: the chosen pack (validated above, always
        // present) becomes a pending payment claim, so Billing shows
        // exactly what to pay. When the seller already sent payment
        // details during registration (Note 11), submit them immediately
        // so the claim lands in pending_review and is locked read-only.
        $pack = $this->chosenPack($request->input('pack_id'));
        if ($pack && $user->business_id) {
            try {
                $claimService = app(PaymentClaimService::class);
                $claim = $claimService->createClaim((int) $user->business_id, $pack);
                if ($cleanTrxId !== '' && $rawSender !== '' && $canonicalMethod !== null) {
                    $claimService->submitPayment(
                        $claim,
                        $canonicalMethod,
                        PhoneNormalizer::normalize($rawSender),
                        $cleanTrxId,
                    );
                }
            } catch (\Throwable $e) {
                report($e); // a claim hiccup must never break registration
            }
        }

        // The new shop is pending approval — tell the platform admins.
        // Platform notice: business_id stays NULL on purpose, so only
        // platform admins ever see it (see AppNotification::visibleTo).
        if ($user->business_id) {
            try {
                \App\Models\AppNotification::create([
                    'kind' => 'seller',
                    'title' => 'New seller waiting for approval',
                    'body' => "{$user->name} ({$user->email}) just registered. Approve or reject the shop in Sellers.",
                    'link' => '/admin/sellers',
                ]);
            } catch (\Throwable $e) {
                report($e); // a notification hiccup must never break registration
            }
        }

        event(new Registered($user));

        Auth::login($user);

        // Registration verification (Settings switch, default OFF):
        // issue the code now; the gate keeps the seller on the code
        // page until they enter it. With the switch OFF nothing is
        // sent and signup lands on the dashboard as always.
        if ($verify->enabled()) {
            $sent = $verify->begin($user);

            return redirect(route('registration.verify', absolute: false))
                ->with($sent['sent'] ? 'success' : 'error', $sent['sent']
                    ? __('Your account was created. Enter the code we sent to finish.')
                    : __('Your account was created, but the code could not be sent. Please use the resend button.'));
        }

        return redirect(route('dashboard', absolute: false));
    }
}
