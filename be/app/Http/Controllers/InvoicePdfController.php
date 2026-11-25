<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

class InvoicePdfController extends Controller
{
    /**
     * Download a quotation or invoice as the PDF sent to the client.
     */
    public function show(Invoice $invoice): Response
    {
        $invoice->load(['lines', 'payments']);

        /*
         * dompdf caches the metrics of the fonts it embeds here.
         */
        File::ensureDirectoryExists(storage_path('fonts'));

        return Pdf::loadView('invoices.pdf', [
            'invoice' => $invoice,
            'logo' => 'data:image/png;base64,'.base64_encode(File::get(resource_path('images/invoice-logo.png'))),
            'fontsPath' => resource_path('fonts'),
        ])
            ->setPaper('a4')
            ->download($invoice->pdfFileName());
    }
}
