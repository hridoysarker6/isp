<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/** The public front page of the platform (base domain, no login). */
class HomeController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Home', ['baseDomain' => (string) config('tenancy.base_domain'), 'trialDays' => (int) config('saas.trial_days')]);
    }
}
