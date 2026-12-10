<?php

namespace App\Modules\Analytics\Http\Controllers;

use App\Modules\Analytics\Services\ReportService;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Dashboard numbers: one store (reports.view; money detail needs finance.view), or the marketplace. */
class ReportsController
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly StoreAccess $access,
    ) {}

    public function store(Request $request, Store $store): JsonResponse
    {
        $membership = $this->access->authorize($request->user(), $store, StoreAbility::ViewReports);

        return ApiResponse::ok($this->reports->store(
            $store,
            $this->period($request),
            $membership['role']->can(StoreAbility::ViewFinance, $membership['permissions']),
        ));
    }

    public function marketplace(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->reports->marketplace($this->period($request)));
    }

    public function queues(): JsonResponse
    {
        return ApiResponse::ok($this->reports->queues());
    }

    private function period(Request $request): string
    {
        return $request->validate(['period' => ['nullable', Rule::in(array_keys(ReportService::PERIODS))]])['period'] ?? '30d';
    }
}
