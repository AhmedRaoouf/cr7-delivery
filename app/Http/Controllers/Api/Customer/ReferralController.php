<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\Referrals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** doc 111 D-182 — GET /me/referral: «ادعي صاحبك واكسب». */
class ReferralController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success(Referrals::summary($request->user()));
    }
}
