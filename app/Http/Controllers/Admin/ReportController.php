<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\BuildAdminReport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ShowReportRequest;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    /**
     * Spend, cost, and profit per UTC day and user, reconciled with Pixelforge's
     * usage copy. Admins only (`can:view-admin-report` on the route).
     */
    public function index(ShowReportRequest $request, BuildAdminReport $report): Response
    {
        $startDate = $request->startDate();
        $endDate = $request->endDate();

        return Inertia::render('admin/report/Index', [
            'filters' => [
                'startDate' => $startDate->toDateString(),
                'endDate' => $endDate->toDateString(),
            ],
            ...$report->handle($startDate, $endDate),
        ]);
    }
}
