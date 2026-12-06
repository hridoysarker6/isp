<?php

declare(strict_types=1);

namespace App\Domain\Auth\Http;

use App\Domain\Auth\Devices;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In front of the field app: the signed-in person must be a collector and must be on a phone the ISP approved.
 * Anything else is sent to the page where the phone is added, or refused.
 */
final class EnsureDeviceBound
{
    public function __construct(private readonly Devices $devices) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user !== null && $user->can('collector.use'), 403);

        $device = $this->devices->find((int) $user->getAuthIdentifier(), Devices::secretOf($request));
        if ($device === null || $device->status !== 'approved') {
            return redirect()->route('collector.device');
        }

        return $next($request);
    }
}
