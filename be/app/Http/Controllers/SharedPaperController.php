<?php

namespace App\Http\Controllers;

use App\Models\ShortCode;
use Illuminate\View\View;

class SharedPaperController extends Controller
{
    /**
     * Show the soft copy behind a printed QR code, or a waiting page while the kiosk is still uploading it.
     */
    public function show(string $code): View
    {
        $shortCode = ShortCode::query()
            ->with('paper')
            ->where('code', strtoupper($code))
            ->firstOrFail();

        $softCopyUrls = $shortCode->paper?->softCopyUrls("pictory-{$shortCode->code}", now()->addHour());

        return view('papers.shared', [
            'code' => $shortCode->code,
            'paperUrl' => $softCopyUrls['paperUrl'] ?? null,
            'clipUrl' => $softCopyUrls['clipUrl'] ?? null,
            'photoUrls' => $softCopyUrls['photoUrls'] ?? [],
            'feedbackUrl' => route('feedback.papers', $shortCode->code),
            'isRated' => $shortCode->paper?->feedback !== null,
            'noteUrl' => route('notes.papers', $shortCode->code),
            'note' => $shortCode->paper?->note,
        ]);
    }
}
