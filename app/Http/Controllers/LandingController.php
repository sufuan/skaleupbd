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
                'validity_type'=>$p->validity_type,'has_call_center'=>$p->hasFeature('call_center'),
                'feature_labels'=>$p->featureLabels(),
            ])->values()->all(),
            'onboardingFee' => $this->tokens->onboardingFee(),
            'pointsPerOrder' => $this->tokens->pointsPerOrder(),
        ]);
    }
}
