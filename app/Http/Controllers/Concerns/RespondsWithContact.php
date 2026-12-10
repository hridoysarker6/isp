<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\Outcome;
use App\Domain\Permissions\PermissionException;
use Closure;
use Illuminate\Http\JsonResponse;

/** The QR button asks with fetch(), so a refusal has to come back as JSON the button can act on. */
trait RespondsWithContact
{
    /** @param  Closure(): array<string, string>  $links */
    private function contactJson(Closure $links): JsonResponse
    {
        try {
            return response()->json($links());
        } catch (AccessDenied $e) {
            return response()->json(['step_up' => $e->decision->outcome === Outcome::NeedsStepUp], 403);
        } catch (PermissionException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
