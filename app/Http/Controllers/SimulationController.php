<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Simulation toolbar account switcher. The route is only registered
 * when SIMULATION_MODE=true (routes/web.php), and this controller
 * re-checks it, and only ever logs in a whitelisted seeded test
 * account from config/simulation.php. It can never reach a real
 * seller account, and it does not exist in production.
 */
class SimulationController extends Controller
{
    public function switch(Request $request): RedirectResponse
    {
        abort_unless(app()->environment(['local', 'simulation', 'testing']), 404);
        abort_unless((bool) config('simulation.enabled'), 404);
        abort_unless($request->user() !== null, 401, 'Sign in first.');

        $key = (string) $request->input('account', '');
        $account = config('simulation.accounts')[$key] ?? null;
        abort_if($account === null, 422, 'Unknown simulation account.');

        $user = User::where('email', $account['email'])->first();
        abort_if($user === null, 404, 'Simulation account not seeded yet. Run SimulationSeeder.');

        Auth::login($user);
        $request->session()->regenerate();

        return redirect($account['home']);
    }
}
