<?php

namespace App\Models;

use Database\Factories\PaperFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * @property string|null $thumbnail_path The paper scaled down for admin tables, once `RenderPaperThumbnail` has made it.
 * @property string|null $clip_path The clip paper: the paper as a video, its slots playing their behind-the-scenes clips.
 * @property non-empty-list<array{file_path: string, clip_path: string|null}> $photos The photos taken in the session, one per slot in slot order, each with the behind-the-scenes clip recorded during the countdown before it, if the kiosk made one.
 * @property string|null $feedback A guest's rating of the photobooth for staff, asked after they download the soft copy, as `FEEDBACK_TEMPLATE` fills it.
 * @property string|null $note A guest's message to the moment's hosts, e.g. a wedding wish for the couple, signed as `NOTE_TEMPLATE` fills it and shown on the moment's pages.
 */
#[Fillable(['ref', 'frame_id', 'file_path', 'clip_path', 'photos'])]
class Paper extends Model
{
    /** @use HasFactory<PaperFactory> */
    use HasFactory;

    /**
     * How feedback is stored: read by staff only, so the rating, comment and time share one text.
     */
    public const string FEEDBACK_TEMPLATE = "Rating: {rating}/5\nComment: {comment}\nCreated at: {createdAt}";

    /**
     * How a note is stored and shown: the message, then who sent it.
     */
    public const string NOTE_TEMPLATE = "{note}\n\n— {sender}";

    /**
     * Get the frame the session was shot with, unless it was deleted since.
     *
     * @return BelongsTo<Frame, $this>
     */
    public function frame(): BelongsTo
    {
        return $this->belongsTo(Frame::class);
    }

    /**
     * Get the card the operator assigned this session to, if any.
     *
     * @return BelongsTo<QrCard, $this>
     */
    public function qrCard(): BelongsTo
    {
        return $this->belongsTo(QrCard::class);
    }

    /**
     * Get the moment the admin added this paper to, if any.
     *
     * @return BelongsTo<Moment, $this>
     */
    public function moment(): BelongsTo
    {
        return $this->belongsTo(Moment::class);
    }

    /**
     * Get the short code printed on this paper, if it had one.
     *
     * @return HasOne<ShortCode, $this>
     */
    public function shortCode(): HasOne
    {
        return $this->hasOne(ShortCode::class);
    }

    protected static function booted(): void
    {
        static::deleted(function (self $paper): void {
            // The database has already let go of the paper; the moment may need a new cover.
            $paper->moment?->syncCover();

            Storage::disk(config('filament.default_filesystem_disk'))->delete($paper->filePaths());
        });
    }

    /**
     * Get the path of every file stored for this paper: the paper, its thumbnail and clip paper,
     * and each photo with its clip.
     *
     * @return list<string>
     */
    public function filePaths(): array
    {
        return collect([$this->file_path, $this->thumbnail_path, $this->clip_path])
            ->merge(collect($this->photos)->flatMap(fn (array $photo): array => [$photo['file_path'], $photo['clip_path']]))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Get the path of the paper's thumbnail, or of the paper itself until its thumbnail is rendered.
     */
    public function thumbnailOrFilePath(): string
    {
        return $this->thumbnail_path ?? $this->file_path;
    }

    /**
     * Get short-lived links to the soft copy: the paper, its clip paper and its photos. Each one
     * downloads under the given name with its extension, e.g. "pictory-K7Q2X9.png", and the photos
     * with a counter, e.g. "pictory-K7Q2X9-2.jpg".
     *
     * The name travels in the link itself, because a bucket such as R2 is another origin and
     * browsers ignore the `download` attribute on links to other origins. The local disk ignores
     * it, but serves from this origin, where the `download` attribute works.
     *
     * @return array{paperUrl: string, clipUrl: string|null, photoUrls: list<string>}
     */
    public function softCopyUrls(string $downloadName, DateTimeInterface $expiresAt): array
    {
        $disk = Storage::disk(config('filament.default_filesystem_disk'));
        $url = fn (string $path, string $fileName): string => $disk->temporaryUrl($path, $expiresAt, [
            'ResponseContentDisposition' => self::attachment($fileName),
        ]);

        return [
            'paperUrl' => $url($this->file_path, "{$downloadName}.png"),
            'clipUrl' => $this->clip_path ? $url($this->clip_path, "{$downloadName}.mp4") : null,
            'photoUrls' => collect($this->photos)
                ->values()
                ->map(fn (array $photo, int $index): string => $url($photo['file_path'], "{$downloadName}-".($index + 1).'.jpg'))
                ->all(),
        ];
    }

    /**
     * A Content-Disposition that downloads under the given name. Names can come from a card's
     * label, so path separators are replaced and the plain-ASCII fallback drops the rest.
     */
    private static function attachment(string $fileName): string
    {
        $fileName = str_replace(['/', '\\'], '-', $fileName);
        $fallback = str_replace(['%', '"'], '', Str::ascii($fileName));

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName, $fallback);
    }

    /**
     * Whether a clip paper can be rendered: rendering is turned on, the frame still exists, and
     * every one of its slots has a photo with a clip.
     */
    public function canRenderClipPaper(): bool
    {
        return config('services.ffmpeg.render_clip_papers')
            && $this->frame !== null
            && count($this->photos) === count($this->frame->slots)
            && collect($this->photos)->every(fn (array $photo): bool => $photo['clip_path'] !== null);
    }

    /**
     * Record a guest's feedback, unless the paper has been rated already.
     *
     * Everyone who scans a paper's QR code is asked, but only the first answer counts, so two
     * guests submitting at once cannot overwrite each other.
     *
     * @return bool Whether this feedback was recorded.
     */
    public function rate(int $rating, ?string $comment): bool
    {
        return $this->fillOnce('feedback', strtr(self::FEEDBACK_TEMPLATE, [
            '{rating}' => $rating,
            '{comment}' => $comment ?? '—',
            '{createdAt}' => now()->toIso8601String(),
        ]));
    }

    /**
     * Record a guest's note, unless the paper has one already.
     *
     * A paper is often a group photo whose QR code several guests scan, so the first note written
     * stands for the group and is never overwritten.
     *
     * @return bool Whether this note was recorded.
     */
    public function leaveNote(string $note, string $sender): bool
    {
        return $this->fillOnce('note', strtr(self::NOTE_TEMPLATE, [
            '{note}' => $note,
            '{sender}' => $sender,
        ]));
    }

    /**
     * Set the column in one query that only matches while it is still empty, so of two guests
     * submitting at once, only the first is recorded.
     */
    private function fillOnce(string $column, string $value): bool
    {
        $isRecorded = self::query()
            ->whereKey($this->getKey())
            ->whereNull($column)
            ->update([$column => $value]) === 1;

        if ($isRecorded) {
            $this->forceFill([$column => $value])->syncOriginal();
        } else {
            $this->refresh();
        }

        return $isRecorded;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photos' => 'array',
        ];
    }
}
