<?php

namespace App\Services;

use App\Models\Copy;
use App\Models\Supplier;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;

class SupplierService
{
    public function __construct(
        private readonly CopyService $copyService
    ) {}

    public function getSuppliers() {
        return Supplier::orderBy('updated_at', 'desc')->useFilters()->dynamicPaginate();
    }

    public function createSupplier(array $data) {
        return Supplier::create($data);
    }
    public function getSupplierbyId($id) {
        return Supplier::withTrashed()->findOrFail($id);
    }

    public function updateSupplier(array $data, Supplier $supplier) {
        $supplier->update($data);
        return $supplier->fresh();
    }

    public function deleteSupplier(int $id): void
    {
        $supplier = Supplier::withTrashed()->find($id);

        if ($supplier->trashed()) {
            $supplier->restore();
        } else {
            $supplier->delete();
        }
    }

    public function importSupplier($data): void
    {
        Excel::import(new \App\Imports\SupplierImport, $data['file']);
    }

    public function getSupplierPerformanceRanking(
        string $type,
        int $year,
        ?int $month = null,
        ?int $rating = null
    ): array {
        $reports = collect();

        foreach (Copy::withTrashed()->get() as $copy) {
            $information = $this->parseInformation($copy->information);
            $supplierKey = $this->normalizeSupplierName(
                $information['supplier'] ?? ''
            );
            $auditDate = $this->parseAuditDate(
                $information['auditDate'] ?? null
            );

            if ($supplierKey === '' || $auditDate === null) {
                continue;
            }

            // Exclude incomplete assessments.
            $assessment = $this->copyService->getChecklistById(
                $copy->id,
                null,
                1
            );

            if (!$assessment) {
                continue;
            }

            $reports->push([
                'copy' => $copy,
                'supplier_key' => $supplierKey,
                'audit_date' => $auditDate,
                'reference_no' => $information['reference_no'] ?? null,
                'total_weighted_score' => (float) (
                    $assessment->total_weighted_score ?? 0
                ),
            ]);
        }

        $availableYears = $reports
            ->map(fn (array $report) => $report['audit_date']->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $periodReports = $reports->filter(function (array $report) use ($type, $year, $month) {
            $date = $report['audit_date'];

            if ($date->year !== $year) {
                return false;
            }

            return $type !== 'monthly' || $date->month === $month;
        });

        $suppliersByName = Supplier::query()
            ->get()
            ->keyBy(fn (Supplier $supplier) => $this->normalizeSupplierName(
                $supplier->name ?? ''
            ));

        $data = $periodReports
            ->groupBy('supplier_key')
            ->map(function ($supplierReports, string $supplierKey) use ($suppliersByName) {
                $supplier = $suppliersByName->get($supplierKey);

                if (!$supplier) {
                    return null;
                }

                $latestReport = $supplierReports
                    ->sortByDesc(fn (array $report) => $report['audit_date']->timestamp)
                    ->first();

                $averagePercentage = round(
                    $supplierReports->avg('total_weighted_score'),
                    2
                );

                return [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'overall_percentage' => $averagePercentage,
                    'overall_rating' => $this->ratingFromPercentage($averagePercentage),
                    'audits_in_period' => $supplierReports->count(),
                    'latest_report_id' => $latestReport['copy']->id,
                    'latest_reference_no' => $latestReport['reference_no'],
                    'latest_audit_date' => $latestReport['audit_date']->toDateString(),
                ];
            })
            ->filter()
            ->sortByDesc('overall_percentage')
            ->values();

        // Summary counts are calculated before applying the rating filter.
        $summary = [
            '5' => 0,
            '4' => 0,
            '3' => 0,
            '2' => 0,
            '1' => 0,
        ];

        foreach ($data as $supplier) {
            $summary[(string) $supplier['overall_rating']]++;
        }

        $filteredData = $rating === null
            ? $data
            : $data->filter(
                fn (array $supplier) => $supplier['overall_rating'] === $rating
            )->values();

        return [
            'period' => array_filter([
                'type' => $type,
                'year' => $year,
                'month' => $type === 'monthly' ? $month : null,
            ], fn ($value) => $value !== null),
            'data' => $filteredData->all(),
            'summary' => $summary,
            'total' => $filteredData->count(),
            'available_years' => $availableYears,
        ];
    }

    private function parseInformation(mixed $information): array
    {
        if (is_string($information)) {
            return json_decode($information, true) ?? [];
        }

        return is_array($information) ? $information : [];
    }

    private function parseAuditDate(mixed $auditDate): ?Carbon
    {
        if (empty($auditDate)) {
            return null;
        }

        try {
            return Carbon::parse($auditDate);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizeSupplierName(mixed $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    private function ratingFromPercentage(float $percentage): int
    {
        return match (true) {
            $percentage >= 91 => 5,
            $percentage >= 81 => 4,
            $percentage >= 71 => 3,
            $percentage >= 61 => 2,
            default => 1,
        };
    }
}
