<?php

namespace App\Http\Controllers;

use App\Models\VehiclePriceLog;
use App\Models\VehicleVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class VehicleVariantController extends Controller
{
    /**
     * Get list of all vehicle variants with their associated brand and model
     * Supports:
     * - Filtering by brand_id, model_id, status, search (variant, model, brand name)
     * - Pagination using page and per_page (returns previous_price for each variant)
     */
    public function index(Request $request)
    {
        try {
            $query = VehicleVariant::with(['brand', 'model']);

            // Optional search by variant name, model name, or brand name
            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%' . $search . '%')
                      ->orWhereHas('model', function ($mq) use ($search) {
                          $mq->where('name', 'like', '%' . $search . '%');
                      })
                      ->orWhereHas('brand', function ($bq) use ($search) {
                          $bq->where('name', 'like', '%' . $search . '%');
                      });
                });
            }

            // Optional filter by brand
            if ($request->filled('brand_id')) {
                $query->where('brand_id', $request->brand_id);
            }

            // Optional filter by model
            if ($request->filled('model_id')) {
                $query->where('model_id', $request->model_id);
            }

            // Optional filter by status
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            // Optional filter by price range (for ± ₹1,00,000 vehicle comparisons)
            if ($request->filled('min_price')) {
                $query->where('price', '>=', (float) $request->min_price);
            }
            if ($request->filled('max_price')) {
                $query->where('price', '<=', (float) $request->max_price);
            }
            if ($request->filled('min_price') || $request->filled('max_price')) {
                $query->orderBy('price', 'asc');
            }

            // Handle Pagination or Full List
            $isAll = $request->boolean('all') || $request->get('per_page') === 'all' || (int) $request->get('per_page') === -1 || $request->get('paginate') === 'false';

            if (!$isAll) {
                $perPage = (int) ($request->get('per_page') ?? $request->get('limit') ?? $request->get('pageSize') ?? 15);
                $perPage = $perPage > 0 ? $perPage : 15;
                $paginated = $query->latest()->paginate($perPage);

                return response()->json([
                    'status' => true,
                    'message' => 'Vehicle variants retrieved successfully',
                    'data' => $paginated->items(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                        'from' => $paginated->firstItem(),
                        'to' => $paginated->lastItem(),
                    ],
                ]);
            }

            $variants = $query->latest()->get();

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variants retrieved successfully',
                'data' => $variants,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => count($variants),
                    'total' => count($variants),
                    'from' => count($variants) > 0 ? 1 : null,
                    'to' => count($variants),
                ],
                'total' => $variants->count(),
            ]);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@index error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching vehicle variants.',
            ], 500);
        }
    }

    /**
     * Create a new vehicle variant
     * When created for the first time, previous_price is set to NULL.
     */
    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                'brand_id' => 'required|exists:brands,id',
                'model_id' => 'required|exists:vehicle_models,id',
                'price' => 'required|numeric|min:0',
                'status' => 'required|string|in:Active,Inactive,active,inactive',
            ]);

            $trimmedName = trim($request->name);
            $duplicate = VehicleVariant::where('model_id', $request->model_id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($trimmedName)])
                ->exists();
            if ($duplicate) {
                return response()->json([
                    'status' => false,
                    'message' => "Variant '{$trimmedName}' already exists for this model.",
                ], 422);
            }

            $variant = VehicleVariant::create([
                'name' => $trimmedName,
                'brand_id' => $request->brand_id,
                'model_id' => $request->model_id,
                'price' => $request->price,
                'previous_price' => null, // NULL when created for the first time
                'ex_showroom_price' => $request->price,
                'gujarat_rto' => (float) ($request->input('gujarat_rto', 0) ?? 0),
                'bh_rto' => (float) ($request->input('bh_rto', 0) ?? 0),
                'crtm' => (float) ($request->input('crtm', 0) ?? 0),
                'insurance' => (float) ($request->input('insurance', 0) ?? 0),
                'accessories' => (float) ($request->input('accessories', 0) ?? 0),
                'amc' => (float) ($request->input('amc', 0) ?? 0),
                'ms_rewards' => (float) ($request->input('ms_rewards', 0) ?? 0),
                'service_charge' => (float) ($request->input('service_charge', 0) ?? 0),
                'model_difference' => (float) ($request->input('model_difference', 0) ?? 0),
                'transportation' => (float) ($request->input('transportation', 0) ?? 0),
                'on_road_price' => (float) $request->price,
                'status' => ucfirst(strtolower($request->status)),
            ]);

            $variant->load(['brand', 'model']);

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variant created successfully!',
                'data' => $variant,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@store error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while creating vehicle variant.',
            ], 500);
        }
    }

    /**
     * Get a single vehicle variant
     */
    public function show($id)
    {
        try {
            $variant = VehicleVariant::with(['brand', 'model'])->find($id);

            if (!$variant) {
                return response()->json([
                    'status' => false,
                    'message' => 'Vehicle variant not found',
                ], 404);
            }

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variant details',
                'data' => $variant,
            ]);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@show error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while fetching vehicle variant details.',
            ], 500);
        }
    }

    /**
     * Update an existing vehicle variant
     * Whenever the Ex-Showroom price is updated, store the old price in previous_price.
     */
    public function update(Request $request, $id)
    {
        try {
            $variant = VehicleVariant::find($id);

            if (!$variant) {
                return response()->json([
                    'status' => false,
                    'message' => 'Vehicle variant not found',
                ], 404);
            }

            $request->validate([
                'name' => 'required|string|max:255',
                'brand_id' => 'required|exists:brands,id',
                'model_id' => 'required|exists:vehicle_models,id',
                'price' => 'required|numeric|min:0',
                'status' => 'required|string|in:Active,Inactive,active,inactive',
            ]);

            $trimmedName = trim($request->name);
            $duplicate = VehicleVariant::where('id', '!=', $variant->id)
                ->where('model_id', $request->model_id)
                ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($trimmedName)])
                ->exists();
            if ($duplicate) {
                return response()->json([
                    'status' => false,
                    'message' => "Variant '{$trimmedName}' already exists for this model.",
                ], 422);
            }

            $oldPrice = (float) ($variant->price > 0 ? $variant->price : $variant->ex_showroom_price);
            $newPrice = (float) $request->price;

            $chargeFields = [
                'gujarat_rto',
                'bh_rto',
                'crtm',
                'insurance',
                'accessories',
                'amc',
                'ms_rewards',
                'service_charge',
                'model_difference',
                'transportation',
            ];

            $updateData = [
                'name' => $trimmedName,
                'brand_id' => $request->brand_id,
                'model_id' => $request->model_id,
                'price' => $newPrice,
                'ex_showroom_price' => $newPrice,
                'status' => ucfirst(strtolower($request->status)),
            ];

            foreach ($chargeFields as $field) {
                if ($request->has($field) && $request->input($field) !== null && $request->input($field) !== '') {
                    $updateData[$field] = (float) $request->input($field);
                }
            }

            $onRoadTotal = $newPrice;
            foreach ($chargeFields as $field) {
                $onRoadTotal += (float) ($updateData[$field] ?? $variant->$field ?? 0);
            }
            $updateData['on_road_price'] = round($onRoadTotal, 2);

            // Update previous_price if price has changed
            if ($oldPrice > 0 && (float) $oldPrice !== (float) $newPrice) {
                $updateData['previous_price'] = $oldPrice;
            }

            $variant->update($updateData);

            $variant->load(['brand', 'model']);

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variant updated successfully!',
                'data' => $variant,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@update error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while updating vehicle variant.',
            ], 500);
        }
    }

    /**
     * POST /api/variants/bulk-update-prices
     * Bulk update Ex-Showroom prices for multiple variants.
     * Stores each variant's old Ex-Showroom price in previous_price before updating to revised_price,
     * and records audit entries in vehicle_price_logs.
     */
    public function bulkUpdatePrices(Request $request)
    {
        try {
            $request->validate([
                'variants' => 'required|array|min:1',
                'variants.*.id' => 'required|exists:vehicle_variants,id',
                'variants.*.revised_price' => 'nullable|numeric|min:0',
                'variants.*.csd_price' => 'nullable|numeric|min:0',
                'variants.*.gujarat_rto' => 'nullable|numeric|min:0',
                'variants.*.bh_rto' => 'nullable|numeric|min:0',
                'variants.*.crtm' => 'nullable|numeric|min:0',
                'variants.*.insurance' => 'nullable|numeric|min:0',
                'variants.*.accessories' => 'nullable|numeric|min:0',
                'variants.*.amc' => 'nullable|numeric|min:0',
                'variants.*.ms_rewards' => 'nullable|numeric|min:0',
                'variants.*.service_charge' => 'nullable|numeric|min:0',
                'variants.*.model_difference' => 'nullable|numeric|min:0',
                'variants.*.transportation' => 'nullable|numeric|min:0',
            ]);

            $user = $request->user('sanctum') ?? auth('sanctum')->user() ?? auth()->user();
            $updatedByName = $user ? ($user->name ?: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''))) : 'System Admin';
            if (empty(trim($updatedByName))) {
                $updatedByName = 'System Admin';
            }

            $updatedVariants = [];
            $chargeFields = [
                'gujarat_rto',
                'bh_rto',
                'crtm',
                'insurance',
                'accessories',
                'amc',
                'ms_rewards',
                'service_charge',
                'model_difference',
                'transportation',
            ];

            foreach ($request->variants as $item) {
                $variant = VehicleVariant::with(['brand', 'model'])->find($item['id']);
                if (!$variant) {
                    continue;
                }

                $oldExShowroom = (float) ($variant->price > 0 ? $variant->price : ($variant->ex_showroom_price > 0 ? $variant->ex_showroom_price : 0.00));
                $revisedExShowroom = isset($item['revised_price']) && $item['revised_price'] !== ''
                    ? (float) $item['revised_price']
                    : (isset($item['csd_price']) && $item['csd_price'] !== '' ? (float) $item['csd_price'] : $oldExShowroom);

                $previousOnRoad = (float) $variant->calculated_on_road_price;

                // 1. Store old CSD Price in previous_price only if CSD Price changed
                if ($oldExShowroom > 0 && $oldExShowroom !== $revisedExShowroom) {
                    $variant->previous_price = $oldExShowroom;
                }
                $variant->price = $revisedExShowroom;
                $variant->ex_showroom_price = $revisedExShowroom;

                // 2. Update all 10 breakdown charge fields (defaulting to existing value or 0)
                foreach ($chargeFields as $field) {
                    if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                        $variant->$field = (float) $item[$field];
                    } else {
                        $variant->$field = (float) ($variant->$field ?? 0.00);
                    }
                }

                $revisedOnRoad = round(
                    $revisedExShowroom
                    + (float) $variant->gujarat_rto
                    + (float) $variant->bh_rto
                    + (float) $variant->crtm
                    + (float) $variant->insurance
                    + (float) $variant->accessories
                    + (float) $variant->amc
                    + (float) $variant->ms_rewards
                    + (float) $variant->service_charge
                    + (float) $variant->model_difference
                    + (float) $variant->transportation,
                    2
                );
                $netDifference = round($revisedExShowroom - $oldExShowroom, 2);

                $variant->rto_road_tax = (float) $variant->gujarat_rto;
                $variant->on_road_price = $revisedOnRoad;
                $variant->save();

                // 3. Audit Log Entry in vehicle_price_logs table
                $modelVariantName = $variant->model ? "{$variant->name} ({$variant->model->name})" : $variant->name;
                $brandName = $variant->brand ? $variant->brand->name : ($variant->model?->brand_name ?? 'Maruti Suzuki');

                VehiclePriceLog::create([
                    'variant_id' => $variant->id,
                    'model_id' => $variant->model_id,
                    'brand_id' => $variant->brand_id,
                    'model_variant_name' => $modelVariantName,
                    'brand_name' => $brandName,
                    'previous_ex_showroom' => $oldExShowroom,
                    'revised_ex_showroom' => $revisedExShowroom,
                    'net_difference' => $netDifference,
                    'rto_road_tax' => (float) $variant->gujarat_rto,
                    'insurance' => (float) $variant->insurance,
                    'fastag_logistics' => (float) $variant->transportation,
                    'previous_on_road' => $previousOnRoad,
                    'revised_on_road' => $revisedOnRoad,
                    'updated_by_id' => $user?->id,
                    'updated_by_name' => $updatedByName,
                    'revision_date' => Carbon::now()->format('Y-m-d'),
                    'status' => 'Active',
                ]);

                $updatedVariants[] = [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'previous_price' => $variant->previous_price,
                    'price' => $variant->price,
                    'ex_showroom_price' => $variant->ex_showroom_price,
                    'gujarat_rto' => (float) $variant->gujarat_rto,
                    'bh_rto' => (float) $variant->bh_rto,
                    'crtm' => (float) $variant->crtm,
                    'insurance' => (float) $variant->insurance,
                    'accessories' => (float) $variant->accessories,
                    'amc' => (float) $variant->amc,
                    'ms_rewards' => (float) $variant->ms_rewards,
                    'service_charge' => (float) $variant->service_charge,
                    'model_difference' => (float) $variant->model_difference,
                    'transportation' => (float) $variant->transportation,
                    'on_road_price' => $variant->on_road_price,
                    'calculated_on_road_price' => $variant->calculated_on_road_price,
                ];
            }

            return response()->json([
                'status' => true,
                'message' => 'Vehicle price updated successfully!',
                'data' => $updatedVariants,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $this->firstValidationMessage($e),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@bulkUpdatePrices error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while bulk updating vehicle prices.',
            ], 500);
        }
    }

    /**
     * Delete a vehicle variant
     */
    public function destroy($id)
    {
        try {
            $variant = VehicleVariant::find($id);

            if (!$variant) {
                return response()->json([
                    'status' => false,
                    'message' => 'Vehicle variant not found',
                ], 404);
            }

            // Check if variant is in use in leads
            $leadsCount = \App\Models\Lead::where('variant_id', $id)->count();
            if ($leadsCount > 0) {
                return response()->json([
                    'status' => false,
                    'message' => "Cannot delete Variant '{$variant->name}' as it is currently associated with {$leadsCount} lead(s). Please reassign or remove the leads first.",
                ], 422);
            }

            $variant->delete();

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variant deleted successfully!',
            ]);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@destroy error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'status' => false,
                'message' => $e->getMessage() ?: 'An error occurred while deleting vehicle variant.',
            ], 500);
        }
    }

    /**
     * Get Vehicle Variant KPI statistics from database
     */
    public function stats(Request $request)
    {
        try {
            $totalVariants = VehicleVariant::count();
            $activeTrims = VehicleVariant::where('status', 'Active')->count();
            $mappedModels = VehicleVariant::distinct('model_id')->count('model_id');
            $inactiveTrims = VehicleVariant::where('status', 'Inactive')->count();

            return response()->json([
                'status' => true,
                'message' => 'Vehicle variant stats retrieved successfully',
                'data' => [
                    'total_variants' => $totalVariants,
                    'active_trims' => $activeTrims,
                    'mapped_models' => $mappedModels,
                    'inactive_trims' => $inactiveTrims,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('VehicleVariantController@stats error: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to fetch vehicle variant stats: ' . $e->getMessage(),
            ], 500);
        }
    }
}
