<?php

namespace App\Http\Controllers;

use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Services\CallCenter\CallAdminService;
use App\Services\CallCenter\CallConfigService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Call Center ADMIN side (platform admin only via RouteRegistry).
 * Pages match call-center-admin.html prototype exactly; all data dynamic.
 */
class CallCenterAdminController extends Controller
{
    public function __construct(
        private readonly CallAdminService $admin,
        private readonly CallConfigService $config,
    ) {
        abort_unless((bool) (auth()->user()?->is_platform_admin), 403);
    }

    private function common(): array
    {
        return [
            'counts' => $this->admin->counts(),
            'settings' => $this->config->adminSettings(),
        ];
    }

    public function overview(): Response
    {
        return Inertia::render('Platform/CallCenter/Overview', $this->common() + $this->admin->overview());
    }

    public function approvals(): Response
    {
        return Inertia::render('Platform/CallCenter/Approvals', $this->common() + [
            'payments' => $this->admin->payments(),
        ]);
    }

    public function approve(Request $request, int $payment): RedirectResponse
    {
        $data = $request->validate([
            'extension' => ['nullable', 'string', 'regex:/^\d{3,6}$/'],
            'bonus_minutes' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ], [
            'extension.regex' => __('Enter a 3-6 digit extension'),
        ]);
        try {
            $this->admin->approve($payment, $data['extension'] ?? null, (int) ($data['bonus_minutes'] ?? 0), $request->user()->id);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    public function reject(Request $request, int $payment): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:300'],
        ], [
            'reason.required' => __('Please add a reason'),
        ]);
        try {
            $this->admin->reject($payment, $data['reason'], $request->user()->id);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    public function sellers(): Response
    {
        return Inertia::render('Platform/CallCenter/Sellers', $this->common() + [
            'sellers' => $this->admin->sellers(),
            'packages' => CallPackage::orderBy('sort')->orderBy('id')->get()
                ->map(fn (CallPackage $p) => [
                    'id' => $p->id, 'name' => $p->name,
                    'price' => $p->price_monthly !== null ? (float) $p->price_monthly : null,
                    'staffLimit' => $p->staff_limit,
                ])->all(),
        ]);
    }

    public function adjustMinutes(Request $request, int $business): RedirectResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'max:300'],
        ], [
            'minutes.not_in' => __('Enter a non-zero number'),
            'reason.required' => __('Add a reason'),
        ]);
        $this->admin->adjustMinutes($business, (int) $data['minutes'], $data['reason'], $request->user()->id);

        return back();
    }

    public function feeDue(Request $request, int $business): RedirectResponse
    {
        $this->admin->markFeeDue($business, $request->user()->id);

        return back();
    }

    public function feePaid(Request $request, int $business): RedirectResponse
    {
        $this->admin->markFeePaid($business, $request->user()->id);

        return back();
    }

    public function suspend(Request $request, int $business): RedirectResponse
    {
        $this->admin->suspend($business, $request->user()->id);

        return back();
    }

    public function activate(Request $request, int $business): RedirectResponse
    {
        $this->admin->activate($business, $request->user()->id);

        return back();
    }

    public function releaseNumber(Request $request, int $business): RedirectResponse
    {
        try {
            $this->admin->releaseNumber($business, $request->user()->id);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    public function changePackage(Request $request, int $business): RedirectResponse
    {
        $data = $request->validate(['package_id' => ['required', 'integer', 'exists:call_packages,id']]);
        $this->admin->changePackage($business, (int) $data['package_id'], $request->user()->id);

        return back();
    }

    public function numbers(): Response
    {
        $numbers = $this->admin->numbers();
        $assigned = collect($numbers)->where('status', CallNumber::ASSIGNED);
        $available = collect($numbers)->where('status', CallNumber::AVAILABLE);

        return Inertia::render('Platform/CallCenter/Numbers', $this->common() + [
            'numbers' => $numbers,
            'shared' => [
                'number' => $this->config->sharedNumber(),
                'users' => \App\Models\CallAccount::where('number_mode', 'shared')->count(),
            ],
            'income' => [
                'sales' => (float) $assigned->sum('sale'),
                'profit' => (float) $assigned->sum(fn ($n) => $n['sale'] - $n['cost']),
                'unsold' => (float) $available->sum('sale'),
            ],
        ]);
    }

    public function storeNumber(Request $request): RedirectResponse
    {
        $data = $this->validateNumber($request, null);
        $this->admin->saveNumber($data, null, $request->user()->id);

        return back();
    }

    public function updateNumber(Request $request, int $number): RedirectResponse
    {
        $data = $this->validateNumber($request, $number);
        $this->admin->saveNumber($data, $number, $request->user()->id);

        return back();
    }

    public function destroyNumber(Request $request, int $number): RedirectResponse
    {
        try {
            $this->admin->deleteNumber($number, $request->user()->id);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back();
    }

    private function validateNumber(Request $request, ?int $ignoreId): array
    {
        return $request->validate([
            'number' => ['required', 'string', 'regex:/^096\d{8}$/',
                Rule::unique('call_numbers', 'number')->ignore($ignoreId)],
            'provider' => ['required', 'string', 'max:80'],
            'host' => ['required', 'string', 'max:160'],
            'username' => ['required', 'string', 'max:120'],
            'password' => [$ignoreId ? 'nullable' : 'required', 'string', 'max:255'],
            'cost' => ['required', 'numeric', 'min:0'],
            'sale' => ['required', 'numeric', 'gt:0'],
        ], [
            'number.regex' => __('Enter an 11 digit number starting 096'),
            'number.unique' => __('Number already exists'),
            'provider.required' => __('Enter provider'),
            'host.required' => __('Enter host'),
            'username.required' => __('Enter username'),
            'password.required' => __('Enter password'),
            'cost.required' => __('Enter cost'),
            'sale.required' => __('Enter price'),
            'sale.gt' => __('Enter price'),
        ]);
    }

    public function pricing(): Response
    {
        return Inertia::render('Platform/CallCenter/Pricing', $this->common() + [
            'packages' => CallPackage::where('is_contact_only', false)->orderBy('sort')->orderBy('id')->get()
                ->map(fn (CallPackage $p) => [
                    'id' => $p->id, 'name' => $p->name,
                    'price' => $p->price_monthly !== null ? (float) $p->price_monthly : null,
                    'staffLimit' => $p->staff_limit,
                    'isActive' => (bool) $p->is_active,
                    'isContactOnly' => (bool) $p->is_contact_only,
                ])->all(),
            'packs' => CallMinutePack::orderBy('sort')->orderBy('amount')->get()
                ->map(fn (CallMinutePack $p) => [
                    'id' => $p->id, 'name' => $p->name, 'amount' => (float) $p->amount,
                    'isFeatured' => (bool) $p->is_featured, 'isActive' => (bool) $p->is_active,
                ])->all(),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'numFee' => ['required', 'numeric', 'min:0'],
            'install' => ['required', 'numeric', 'min:0'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'vat' => ['required', 'numeric', 'min:0', 'max:100'],
            'minRech' => ['required', 'integer', 'min:0'],
            'bkash' => ['nullable', 'string', 'max:20'],
            'nagad' => ['nullable', 'string', 'max:20'],
            'shared' => ['required', 'string', 'regex:/^096\d{8}$/'],
            'late' => ['required', 'integer', 'min:0', 'max:1440'],
        ], [
            'shared.regex' => __('Enter 11 digits starting with 096'),
        ]);
        $data['bkash'] = $data['bkash'] ?? '';
        $data['nagad'] = $data['nagad'] ?? '';
        $this->admin->updateSettings($data, $request->user()->id);

        return back();
    }

    public function updatePackage(Request $request, int $package): RedirectResponse
    {
        $data = $request->validate([
            'price' => ['nullable', 'numeric', 'min:0'],
            'staffLimit' => ['required', 'integer', 'min:1'],
            'isActive' => ['required', 'boolean'],
        ]);
        $data['price'] = $data['price'] ?? 0;
        $this->admin->updatePackage($package, $data, $request->user()->id);

        return back();
    }

    public function updatePack(Request $request, int $pack): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'isFeatured' => ['required', 'boolean'],
            'isActive' => ['required', 'boolean'],
        ]);
        $this->admin->updatePack($pack, $data, $request->user()->id);

        return back();
    }

    public function usage(Request $request): Response
    {
        $range = (int) $request->query('range', 7);
        $range = in_array($range, [1, 7, 30], true) ? $range : 7;

        return Inertia::render('Platform/CallCenter/Usage', $this->common() + $this->admin->usage($range));
    }

    public function leads(): Response
    {
        return Inertia::render('Platform/CallCenter/Leads', $this->common() + [
            'leads' => $this->admin->leads(),
        ]);
    }

    public function leadStatus(Request $request, int $lead): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['new', 'contacted', 'closed'])]]);
        $this->admin->leadStatus($lead, $data['status'], $request->user()->id);

        return back();
    }

    public function leadNote(Request $request, int $lead): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $this->admin->leadNote($lead, (string) ($data['note'] ?? ''));

        return back();
    }

    public function audit(): Response
    {
        return Inertia::render('Platform/CallCenter/Audit', $this->common() + [
            'entries' => $this->admin->audit(),
        ]);
    }
}
