<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Inventory\DTOs\StockTransferData;
use Modules\Inventory\Http\Requests\ReceiveStockTransferRequest;
use Modules\Inventory\Http\Requests\StoreStockTransferRequest;
use Modules\Inventory\Http\Resources\StockTransferResource;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Services\StockTransferService;

/** Transfer of Goods (TOG). */
class StockTransferController extends Controller
{
    public function __construct(private readonly StockTransferService $service)
    {
        $this->middleware('permission:view_stock_transfers')->only(['index', 'show', 'nextTransferNo', 'availableRolls']);
        $this->middleware('permission:create_stock_transfers')->only(['store']);
        $this->middleware('permission:edit_stock_transfers')->only(['update', 'cancel']);
        $this->middleware('permission:delete_stock_transfers')->only(['destroy']);
        $this->middleware('permission:dispatch_stock_transfers')->only(['dispatchTransfer', 'dispatchAndReceive']);
        $this->middleware('permission:receive_stock_transfers')->only(['receive', 'dispatchAndReceive']);
    }

    public function nextTransferNo(): JsonResponse
    {
        return response()->json(['data' => $this->service->nextTransferNo()]);
    }

    public function availableRolls(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id'  => ['required', 'integer'],
            'store_id'    => ['required', 'integer'],
            'location_id' => ['required', 'integer'],
            'search'      => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->service->availableRolls(
            (int) $validated['product_id'],
            (int) $validated['store_id'],
            (int) $validated['location_id'],
            $validated['search'] ?? null,
        )]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters   = $request->only(['search', 'status', 'from_store_id', 'to_store_id', 'date_from', 'date_to', 'has_loss']);
        $paginator = $this->service->paginate(50, $filters);

        return response()->json([
            'data' => StockTransferResource::collection($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        $transfer = $this->service->create(StockTransferData::fromRequest($request));

        return response()->json(['data' => (new StockTransferResource($transfer))->toArray($request)], 201);
    }

    public function show(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return response()->json(['data' => (new StockTransferResource($this->service->find($stockTransfer->id)))->toArray($request)]);
    }

    public function update(StoreStockTransferRequest $request, StockTransfer $stockTransfer): JsonResponse
    {
        $transfer = $this->service->update($stockTransfer, StockTransferData::fromRequest($request));

        return response()->json(['data' => (new StockTransferResource($transfer))->toArray($request)]);
    }

    public function destroy(StockTransfer $stockTransfer): JsonResponse
    {
        $this->service->delete($stockTransfer);

        return response()->json(null, 204);
    }

    public function cancel(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return response()->json(['data' => (new StockTransferResource($this->service->cancel($stockTransfer)))->toArray($request)]);
    }

    /** Named dispatchTransfer so it never collides with a job-dispatch helper. */
    public function dispatchTransfer(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return response()->json(['data' => (new StockTransferResource($this->service->dispatch($stockTransfer)))->toArray($request)]);
    }

    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer): JsonResponse
    {
        $transfer = $this->service->receive(
            $stockTransfer,
            $request->receivedMap(),
            $request->validated('short_reason'),
        );

        return response()->json(['data' => (new StockTransferResource($transfer))->toArray($request)]);
    }

    public function dispatchAndReceive(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        return response()->json(['data' => (new StockTransferResource($this->service->dispatchAndReceive($stockTransfer)))->toArray($request)]);
    }
}
