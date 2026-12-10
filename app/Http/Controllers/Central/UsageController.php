<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central;

use App\Domain\Saas\UsageAlerts;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UsageController extends Controller
{
    public function index(Request $request, UsageAlerts $alerts): Response
    {
        abort_unless($request->user('platform')?->can('tenants.view') === true, 403);

        return Inertia::render('central/Usage', ['rows' => $alerts->attention(), 'warn_at' => UsageAlerts::WARN_AT]);
    }
}
