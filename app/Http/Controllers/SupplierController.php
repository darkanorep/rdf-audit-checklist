<?php

namespace App\Http\Controllers;

use App\Http\Requests\SupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Services\SupplierService;
use Essa\APIToolKit\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class SupplierController extends Controller
{
    use ApiResponse;
    protected SupplierService $supplierService;
    public function __construct(SupplierService $supplierService) {
        $this->supplierService = $supplierService;
    }


    public function index() {
        $suppliers = $this->supplierService->getSuppliers();

        if ($suppliers->isEmpty()) {
            return $this->responseNotFound('No suppliers found.');
        }
        return $suppliers instanceof LengthAwarePaginator
            ? $suppliers->through(fn($item) => new SupplierResource($item))
            : $this->responseSuccess('Suppliers retrieved successfully.', SupplierResource::collection($suppliers));
    }

    public function store(SupplierRequest $request) {
        $validated = $request->validated();
        return $this->responseCreated('Supplier created successfully.', new SupplierResource($this->supplierService->createSupplier($validated)));
    }

    public function show($id) {
        $supplier = $this->findUserOrFail($id);
        if ($supplier instanceof JsonResponse) return $supplier;

        return $this->responseSuccess('Supplier retrieved successfully.', new SupplierResource($supplier));
    }

    public function update(SupplierRequest $request, $id) {
        $supplier = $this->findUserOrFail($id);
        if ($supplier instanceof JsonResponse) return $supplier;

        $validated = $request->validated();
        return $this->responseSuccess('Supplier updated successfully.', new SupplierResource($this->supplierService->updateSupplier($validated, $supplier)));
    }

    public function destroy($id) {
        $supplier = $this->findUserOrFail($id);
        if ($supplier instanceof JsonResponse) return $supplier;

        return $this->responseSuccess('Supplier status successfully changed.', $this->supplierService->deleteSupplier($id));
    }

    private function findUserOrFail($id) {
        $supplier = $this->supplierService->getSupplierbyId($id);
        return $supplier ?: $this->responseNotFound('Supplier not found.');
    }

    public function import(Request $request) {
        $this->supplierService->importSupplier($request);
    }

    public function performanceRanking(Request $request)
    {
        $filters = $request->validate([
            'period' => ['required', 'in:monthly,yearly'],
            'year' => ['required', 'integer', 'between:1000,9999'],
            'month' => [
                'required_if:period,monthly',
                'prohibited_unless:period,monthly',
                'nullable',
                'integer',
                'between:1,12',
            ],
            'rating' => ['nullable', 'integer', 'between:1,5'],
        ]);

        $payload = $this->supplierService->getSupplierPerformanceRanking(
            $filters['period'],
            (int) $filters['year'],
            isset($filters['month']) ? (int) $filters['month'] : null,
            isset($filters['rating']) ? (int) $filters['rating'] : null
        );

        return $this->responseSuccess(
            'Supplier performance ranking retrieved successfully.',
            $payload
        );
    }
}
