<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Services\ClosureService;
use App\Services\ExportService;
use App\Services\ReportService;
use App\Services\ShopClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ShopClock $clock,
        private readonly ClosureService $closures,
        private readonly ExportService $exports,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $shop = $user->shop;
        $today = $this->clock->today($shop);
        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $weekStart = CarbonImmutable::parse($today)->subDays(6)->toDateString();
        $scope = $user->isOwner() ? null : $user->id;
        [$withSales, $withTransfers] = $this->visibility($user);

        $out = ['date' => $today, 'currency' => $shop->currency, 'closure' => $this->closures->status($user, $today)];
        if ($withSales) {
            $t = $this->reports->summary($today, $today, $scope, true, false)['sales'];
            $y = $this->reports->summary($yesterday, $yesterday, $scope, true, false)['sales'];
            $out['sales'] = $t + ['yesterday_total' => $y['total'], 'variation_percent' => $this->reports->variationPercent($t['total'], $y['total'])];
            $out['top_products'] = $this->reports->salesByProduct($today, $today, $scope, 5);
            $out['sales_last_7_days'] = $this->reports->salesByDay($weekStart, $today, $scope);
        }
        if ($withTransfers) {
            $t = $this->reports->summary($today, $today, $scope, false, true)['transfers'];
            $y = $this->reports->summary($yesterday, $yesterday, $scope, false, true)['transfers'];
            $out['transfers'] = $t + ['yesterday_total' => $y['total'], 'variation_percent' => $this->reports->variationPercent($t['total'], $y['total'])];
        }

        return response()->json(['data' => $out]);
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->build($request)]);
    }

    public function export(Request $request): Response
    {
        $format = $request->validate(['format' => ['required', 'in:pdf,xlsx']])['format'];
        $report = $this->build($request);
        $name = 'bilan-'.$report['from'].'_'.$report['to'];
        $headers = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

        if ($format === 'pdf') {
            return response($this->exports->pdf($report, $request->user()->shop->name), 200, $headers + ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"']);
        }

        return response($this->exports->xlsx($report), 200, $headers + [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"',
        ]);
    }

    /** @return array<string, mixed> */
    private function build(Request $request): array
    {
        $v = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        if (CarbonImmutable::parse($v['from'])->diffInDays(CarbonImmutable::parse($v['to'])) > 366) {
            throw new DomainRuleException('La période ne peut pas dépasser 366 jours.', 'range_too_large');
        }
        $user = $request->user();
        $scope = $user->isOwner() ? null : $user->id;
        [$withSales, $withTransfers] = $this->visibility($user);
        if (! $withSales && ! $withTransfers) {
            throw DomainRuleException::forbidden();
        }

        $out = $this->reports->summary($v['from'], $v['to'], $scope, $withSales, $withTransfers);
        if ($withSales) {
            $out['sales_by_day'] = $this->reports->salesByDay($v['from'], $v['to'], $scope);
            $out['by_product'] = $this->reports->salesByProduct($v['from'], $v['to'], $scope);
            if ($user->isOwner()) {
                $out['by_employee'] = $this->reports->salesByEmployee($v['from'], $v['to']);
            }
        }
        if ($withTransfers) {
            $out['transfers_by_day'] = $this->reports->transfersByDay($v['from'], $v['to'], $scope);
        }

        return $out;
    }

    /** @return array{0: bool, 1: bool} */
    private function visibility(\App\Models\User $user): array
    {
        if ($user->isOwner()) {
            return [true, true];
        }

        return [
            $user->hasPermission(Permission::SalesView),
            $user->hasPermission(Permission::TransfersCreate) || $user->hasPermission(Permission::TransfersEdit),
        ];
    }
}
