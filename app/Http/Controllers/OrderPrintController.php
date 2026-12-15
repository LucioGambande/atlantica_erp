<?php

namespace App\Http\Controllers;

use App\Services\OrderPrintService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrderPrintController extends Controller
{
    public function __construct(
        protected OrderPrintService $printService,
    ) {}

    public function show(Request $request, int $order): Response
    {
        $orderModel = $this->printService->findForPrint($order);
        $document = $this->printService->buildPrintData(
            $orderModel,
            $request->boolean('with_prices', true),
        );

        return Pdf::loadView('orders.pdf', [
            'document' => $document,
            'logoBase64' => $this->printService->logoBase64(),
        ])
            ->setPaper('a4')
            ->stream($this->printService->pdfFilename($orderModel));
    }

    public function consolidated(Request $request): Response
    {
        $orderIds = collect($request->query('orders', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($orderIds === []) {
            abort(422, 'No se seleccionaron pedidos para el consolidado.');
        }

        $orders = $this->printService->findManyForPrint($orderIds);

        if ($orders->isEmpty()) {
            abort(404, 'No se encontraron pedidos imprimibles para el consolidado.');
        }

        $document = $this->printService->buildConsolidatedPrintData(
            $orders,
            $request->boolean('with_prices', true),
        );

        return Pdf::loadView('orders.consolidated-pdf', [
            'document' => $document,
            'logoBase64' => $this->printService->logoBase64(),
        ])
            ->setPaper('a4')
            ->stream($this->printService->consolidatedPdfFilename());
    }
}
