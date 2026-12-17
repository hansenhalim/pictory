<?php

namespace App\Http\Controllers;

use App\Models\Paper;
use App\Models\QrCard;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\View\View;

class SharedQrCardController extends Controller
{
    /**
     * Show the soft copies of every session assigned to a card, newest first, or a waiting page
     * until the first one arrives.
     */
    public function show(string $uuid): View
    {
        $card = QrCard::query()
            ->with(['papers' => fn (Builder $query) => $query->latest()->latest('id')])
            ->where('uuid', strtolower($uuid))
            ->firstOrFail();

        $expiresAt = now()->addHour();

        return view('qr-cards.shared', [
            'sessions' => $card->papers
                ->values()
                ->map(function (Paper $paper, int $index) use ($card, $expiresAt): array {
                    $downloadName = "pictory-{$card->label}-".($card->papers->count() - $index);

                    return [
                        'takenAt' => $paper->created_at,
                        'downloadName' => $downloadName,
                        ...$paper->softCopyUrls($downloadName, $expiresAt),
                        'feedbackUrl' => route('feedback.qr-cards', [$card->uuid, $paper->id]),
                        'isRated' => $paper->feedback !== null,
                        'noteUrl' => route('notes.qr-cards', [$card->uuid, $paper->id]),
                        'note' => $paper->note,
                    ];
                })
                ->all(),
        ]);
    }
}
