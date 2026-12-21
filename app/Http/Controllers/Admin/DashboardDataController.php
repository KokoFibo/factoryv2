<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DashboardAnalyticsService;
use App\Support\DashboardOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardDataController extends Controller
{
    public function monthlyEmployees(
        Request $request,
        DashboardOverviewService $overview,
    ): JsonResponse {
        return response()->json($overview->monthlyEmployees($request));
    }

    public function turnover(
        Request $request,
        DashboardAnalyticsService $analytics,
    ): JsonResponse {
        return response()->json($analytics->turnover($request));
    }

    public function halfDay(
        Request $request,
        DashboardAnalyticsService $analytics,
    ): JsonResponse {
        return response()->json($analytics->halfDay($request));
    }

    public function absenceRisk(Request $request, DashboardAnalyticsService $analytics): JsonResponse
    {
        if ($request->boolean('refresh')) {
            $analytics->forgetAbsenceRisk();
        }

        return response()->json($analytics->absenceRisk());
    }

    public function birthdayDistribution(DashboardAnalyticsService $analytics): JsonResponse
    {
        return response()->json($analytics->birthdayDistribution());
    }
}
