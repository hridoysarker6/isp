<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Payments\IncomingPayments;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The phone app posts every confirmation SMS here (docs/11 §৭.১). A device token, not a staff session. */
class SmsForwardController extends Controller
{
    public function __invoke(Request $request, IncomingPayments $incoming): JsonResponse
    {
        $token = (string) $request->header('X-Device-Token', '');
        $device = $token === '' ? null : $incoming->deviceFor($token);
        if ($device === null) {
            return response()->json(['error' => 'unknown_device'], 401);
        }
        $d = $request->validate(['sender' => ['required', 'string', 'max:30'], 'body' => ['required', 'string', 'max:1000'], 'time' => ['nullable', 'date']]);
        $result = $incoming->ingestSms($device, $d['sender'], $d['body'], isset($d['time']) ? CarbonImmutable::parse($d['time']) : null);

        return response()->json(['status' => $result['status']]);
    }
}
