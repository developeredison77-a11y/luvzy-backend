<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Legal\AcceptHostTermsRequest;
use App\Services\Legal\HostTermsService;
use Illuminate\Http\JsonResponse;

final class HostTermsController extends Controller
{
    /** Records the signed-in host's acceptance of the current Host Terms & Conditions (idempotent). */
    public function accept(AcceptHostTermsRequest $request, HostTermsService $terms): JsonResponse
    {
        $user = $request->user();
        $terms->accept($user, $request, (string) $request->validated('version'));

        return response()->json(['host_terms' => $terms->status($user)]);
    }
}
