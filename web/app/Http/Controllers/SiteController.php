<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AppRelease;
use App\Models\Plan;
use App\Services\Accounts\SignUp;
use App\Services\Entitlements\Entitlements;
use App\Services\Entitlements\Trials;
use App\Support\SitePricing;
use App\Support\WebsiteV2;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The public landing page (since v1.5): what EchoLedger is, the apps, sign in. It shows nobody's data. */
final class SiteController
{
    public function home(Request $request): View
    {
        // Since v2.0 (ui_v2.website): the new design, with the same words.
        return view(WebsiteV2::on($request) ? 'site.v2.home' : 'site.home', ['hasBuilds' => AppRelease::query()->exists()]);
    }

    /**
     * `/pricing` (since v2.0; for every visitor since v2.1, echoledger.site.pricing): the plans on offer from Admin ›
     * Plans, cheapest first, in rupees or US dollars (SitePricing::currency) and by month or year. A currency picked on
     * the page is kept; the answer varies with what decides the currency, so no cache hands one visitor's to another.
     */
    public function pricing(Request $request, Entitlements $entitlements): Response
    {
        abort_unless(SitePricing::on($request), 404);

        $plans = $entitlements->offered();
        $currency = SitePricing::currency($request);
        $cards = SitePricing::cards($plans);
        $response = response()->view(WebsiteV2::on($request) ? 'site.v2.pricing' : 'site.pricing', [
            'cards' => $cards,
            'comparison' => SitePricing::comparison($plans),
            'currency' => $currency['currency'],
            'guessed' => $currency['guessed'],
            'period' => SitePricing::period($request),
            'saving' => SitePricing::bestYearSaving($cards),
            'freeDays' => Plan::free()->limit('retention_days'),
        ]);
        if ($currency['picked'] !== null) {
            $response->withCookie(cookie(SitePricing::COOKIE, $currency['picked'], 60 * 24 * 365, httpOnly: false));
        }
        $country = config('echoledger.country_header');
        $vary = ['Accept-Language', 'Cookie'];
        if (is_string($country) && $country !== '') {
            $vary[] = $country;
        }

        return $response->setVary($vary, replace: false);
    }

    /**
     * `/interview-coach` (since PR-H01): Live Assist, the interview and meeting coach: prepare, practise, get help live,
     * the honest-use note, and what each plan on offer gives (Admin › Plans).
     */
    public function interviewCoach(Entitlements $entitlements): View
    {
        return view('site.interview-coach', ['plans' => SitePricing::coach($entitlements->offered()), 'pricing' => SitePricing::on(request()),
            'trial' => app(Trials::class)->on() && Trials::plan() !== null]);
    }

    /** `/refund` (since v2.1): the refund policy, 14 days on the first payment. */
    public function refund(): View
    {
        return view('site.refund');
    }

    /** `/contact` (since v2.1): the company, its address, the support address and WhatsApp. */
    public function contact(): View
    {
        return view('site.contact');
    }

    /** `/about` (since v2.1): the company behind the product and its registrations. */
    public function about(): View
    {
        return view('site.about');
    }

    /** `/sign-up` (since v1.6): the console's sign-up page while sign-up is open, else its sign-in page. */
    public function signUp(SignUp $signUp): RedirectResponse
    {
        return redirect()->to($signUp->open() ? route('filament.app.auth.register') : route('filament.app.auth.login'));
    }
}
