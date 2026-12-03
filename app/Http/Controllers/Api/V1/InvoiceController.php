<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\RecordPrintRequest;
use App\Http\Resources\InvoicePrintResource;
use App\Http\Resources\InvoiceResource;
use App\Models\Order;
use App\Services\InvoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The invoice and its print log (SRS §2.6, §2.7, §2.9).
 */
class InvoiceController extends Controller
{
    public function __construct(private readonly InvoiceService $invoices) {}

    /**
     * The invoice data; is_duplicate tells whether the next print is a copy.
     * Not cached: the captain and is_duplicate change at any moment.
     */
    public function show(Order $order): InvoiceResource
    {
        Gate::authorize(Permission::InvoicesPrint->value);

        $this->invoices->ensurePrintable($order);
        $order->load('captain');

        return new InvoiceResource($order, $this->invoices->wasPrinted($order));
    }

    public function store(RecordPrintRequest $request, Order $order): JsonResponse
    {
        $print = $this->invoices->recordPrint($order, $request->printType(), $request->user());

        return (new InvoicePrintResource($print))->response()->setStatusCode(201);
    }
}
