<?php
namespace App\Http\Controllers;
use App\Models\PointPack;
use App\Services\TokenService;
use Inertia\Inertia;
use Inertia\Response;
class LandingController extends Controller
{
    public function __construct(private readonly TokenService $tokens) {}
    public function index(): Response
    {
        return Inertia::render('Landing', [
            'packs' => PointPack::where('is_active', true)->orderBy('sort')->orderBy('id')->get()->map(fn (PointPack $p) => [
                'id'=>$p->id,'name'=>$p->name,'price_bdt'=>(float)$p->price_bdt,'credits'=>(int)$p->credits,
                'validity_type'=>$p->validity_type,'validity_days'=>$p->effectiveValidityDays(),'has_call_center'=>$p->hasFeature('call_center'),
                'feature_labels'=>$p->featureLabels(),
                'custom_features'=>$p->customFeatureLines(),
            ])->values()->all(),
            'onboardingFee' => $this->tokens->onboardingFee(),
            'pointsPerOrder' => $this->tokens->pointsPerOrder(),
            'platformPayment' => app(\App\Services\PaymentGatewayService::class)->enabledNumbers(null),
            'paymentInstructions' => $this->tokens->paymentInstructions(),
            // Platform-dynamic branding + landing copy (2026-12-19),
            // public-safe sections only - SMS/courier/call-pricing/AI
            // settings never leave the admin surface. Defaults are the
            // landing's current copy and the existing design ignores
            // this prop until the frontend round reads it; empty
            // features/how_it_works/faqs mean built-in content.
            'platformDynamic' => app(\App\Services\PlatformDynamicSettings::class)->publicView(),
        ]);
    }
}
