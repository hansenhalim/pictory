<?php

namespace App\Jobs;

use App\Models\Paper;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\File;
use Illuminate\Support\Facades\File as Files;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Render a session's clip paper: the soft copy as a video. Every slot plays its behind-the-scenes
 * clip at once, cover-fitted into each of its placements under the frame. As each clip ends it
 * fades through white into its photo, and the finished paper holds still for a moment at the end.
 *
 * The clips differ in length, since the kiosk counts each slot down a little longer than the
 * one before, so the slots turn into their photos one after another.
 */
class RenderClipPaper implements ShouldQueue
{
    use Queueable;

    /**
     * How long each clip takes to fade through white into its photo. The fade starts once the
     * clip has played to its end, the moment of the photo, holding that last frame still under
     * it; overlapping the clip instead would skip its last motion and make the photo jump.
     */
    private const float FADE_SECONDS = 0.5;

    /** How long the paper holds still after the last slot has turned into its photo. */
    private const float HOLD_SECONDS = 1;

    private const int FRAME_RATE = 30;

    /**
     * The clip paper is scaled down to fit this on its longer side. It's watched on a phone, and
     * at 1920 a render took over 500 MB, too close to the queue worker's 600 MB memory limit.
     */
    private const int MAX_SIZE = 1440;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public int $timeout = 300;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Paper $paper) {}

    public function handle(): void
    {
        $paper = $this->paper->load('frame');

        // The frame may have been deleted or edited since the session was shot.
        if (! $paper->canRenderClipPaper()) {
            return;
        }

        $disk = Storage::disk(config('filament.default_filesystem_disk'));
        $directory = sys_get_temp_dir().'/pictory-clip-paper-'.Str::uuid();
        Files::ensureDirectoryExists($directory);

        try {
            $framePath = "{$directory}/frame.png";
            Files::put($framePath, $disk->get($paper->frame->file_path));

            $slots = collect($paper->photos)
                ->map(function (array $photo, int $index) use ($disk, $directory, $paper): array {
                    $clipPath = "{$directory}/clip-{$index}.mp4";
                    $photoPath = "{$directory}/photo-{$index}.jpg";
                    Files::put($clipPath, $disk->get($photo['clip_path']));
                    Files::put($photoPath, $disk->get($photo['file_path']));

                    return [
                        'clip' => $clipPath,
                        'photo' => $photoPath,
                        'clipSeconds' => $this->durationOf($clipPath),
                        'placements' => $paper->frame->slots[$index],
                    ];
                })
                ->all();

            $outputPath = "{$directory}/clip-paper.mp4";

            Process::timeout($this->timeout - 30)
                ->run($this->ffmpegCommand($framePath, $slots, $outputPath))
                ->throw();

            $previousPath = $paper->clip_path;
            $paper->update(['clip_path' => $disk->putFile('clip-papers', new File($outputPath))]);

            if ($previousPath) {
                $disk->delete($previousPath);
            }
        } finally {
            Files::deleteDirectory($directory);
        }
    }

    private function durationOf(string $path): float
    {
        return (float) Process::run([
            config('services.ffmpeg.ffprobe_binary'),
            '-v',
            'error',
            '-show_entries',
            'format=duration',
            '-of',
            'csv=p=0',
            $path,
        ])->throw()->output();
    }

    /**
     * Build one ffmpeg run that composes the whole clip paper. Inputs are a white background,
     * the frame, then each slot's clip and its photo.
     *
     * Everything is composed at the output size rather than the frame's own, and each still
     * image is decoded once and repeated in the filter graph: a frame is several thousand
     * pixels on a side, and frames at that size, decoded anew for every video frame, took more
     * memory than the server can spare.
     *
     * @param  list<array{clip: string, photo: string, clipSeconds: float, placements: list<array{x: int, y: int, width: int, height: int}>}>  $slots
     * @return list<string>
     */
    private function ffmpegCommand(string $framePath, array $slots, string $outputPath): array
    {
        [$frameWidth, $frameHeight] = getimagesize($framePath);
        $scale = min(1, self::MAX_SIZE / max($frameWidth, $frameHeight));
        $width = (int) floor($frameWidth * $scale / 2) * 2;
        $height = (int) floor($frameHeight * $scale / 2) * 2;
        $scaleX = $width / $frameWidth;
        $scaleY = $height / $frameHeight;

        $totalSeconds = max(array_column($slots, 'clipSeconds')) + self::FADE_SECONDS + self::HOLD_SECONDS;
        $seconds = $this->number($totalSeconds);
        $stillFrames = (int) ceil($totalSeconds * self::FRAME_RATE);

        $inputs = [
            ...$this->input('-f', 'lavfi', '-i', "color=white:s={$width}x{$height}:r=".self::FRAME_RATE.":d={$seconds}"),
            ...$this->input('-i', $framePath),
        ];
        $filters = ["[1:v]scale={$width}:{$height}[frame]"];
        $overlays = [];

        foreach ($slots as $index => $slot) {
            $clipInput = 2 + $index * 2;
            $photoInput = $clipInput + 1;
            $inputs = [...$inputs, ...$this->input('-i', $slot['clip']), ...$this->input('-i', $slot['photo'])];

            $placements = array_map(fn (array $placement): array => [
                'x' => (int) round($placement['x'] * $scaleX),
                'y' => (int) round($placement['y'] * $scaleY),
                'width' => $this->evenCeil($placement['width'] * $scaleX),
                'height' => $this->evenCeil($placement['height'] * $scaleY),
            ], $slot['placements']);

            // Every placement of a photo shares its shape, so the slot is composed at the size
            // of the first and scaled for any other.
            ['width' => $slotWidth, 'height' => $slotHeight] = $placements[0];
            $fit = $this->coverFilter($slotWidth, $slotHeight);
            $fadeOffset = $this->number($slot['clipSeconds']);

            $filters[] = "[{$clipInput}:v]{$fit},tpad=stop_mode=clone:stop_duration=".self::FADE_SECONDS."[clip{$index}]";
            // The photo is one decoded frame, repeated. setpts spaces the repeats a frame apart,
            // and fps declares the rate again, which xfade needs to match the clip's.
            $filters[] = "[{$photoInput}:v]{$fit},loop=loop={$stillFrames}:size=1,setpts=N/(".self::FRAME_RATE.'*TB),fps='.self::FRAME_RATE."[photo{$index}]";
            $filters[] = "[clip{$index}][photo{$index}]xfade=transition=fadewhite:duration=".self::FADE_SECONDS
                .":offset={$fadeOffset},trim=duration={$seconds}"
                .','.$this->splitFilter(count($placements), "slot{$index}_");

            foreach ($placements as $placementIndex => $placement) {
                $label = "slot{$index}_{$placementIndex}";

                if ($placement['width'] !== $slotWidth || $placement['height'] !== $slotHeight) {
                    $filters[] = "[{$label}]scale={$placement['width']}:{$placement['height']},setsar=1[{$label}s]";
                    $label .= 's';
                }

                $overlays[] = ['label' => $label, 'x' => $placement['x'], 'y' => $placement['y']];
            }
        }

        $previous = '0:v';

        foreach ($overlays as $index => $overlay) {
            $filters[] = "[{$previous}][{$overlay['label']}]overlay=x={$overlay['x']}:y={$overlay['y']}[layer{$index}]";
            $previous = "layer{$index}";
        }

        // The frame is a single image: once it ends, overlay keeps showing its last frame.
        $filters[] = "[{$previous}][frame]overlay=0:0:eof_action=repeat,format=yuv420p[out]";

        return [
            config('services.ffmpeg.binary'),
            '-v',
            'error',
            '-y',
            ...$inputs,
            // Filter and decode on one thread each: every extra thread holds frames of its own,
            // and memory matters more here than speed.
            '-filter_complex_threads',
            '1',
            '-filter_complex',
            implode(';', $filters),
            '-map',
            '[out]',
            '-t',
            $seconds,
            '-r',
            (string) self::FRAME_RATE,
            // Two threads and a fast preset keep the encode quick and its memory small on the
            // 2-CPU, 1.6 GB server, which also runs the site and the database.
            '-threads',
            '2',
            '-c:v',
            'libx264',
            '-preset',
            'veryfast',
            '-crf',
            '20',
            '-pix_fmt',
            'yuv420p',
            '-movflags',
            '+faststart',
            '-an',
            $outputPath,
        ];
    }

    /** Fill a box of this size without stretching, like CSS `object-fit: cover`, at a constant frame rate. */
    private function coverFilter(int $width, int $height): string
    {
        return 'fps='.self::FRAME_RATE
            .",scale={$width}:{$height}:force_original_aspect_ratio=increase,crop={$width}:{$height},setsar=1,format=yuv420p";
    }

    /** Copy the stream once per placement, labelled with the prefix and the placement's index. */
    private function splitFilter(int $count, string $prefix): string
    {
        $labels = implode('', array_map(fn (int $index): string => "[{$prefix}{$index}]", range(0, $count - 1)));

        return "split={$count}{$labels}";
    }

    /**
     * An input's arguments, decoded on a single thread.
     *
     * @return list<string>
     */
    private function input(string ...$arguments): array
    {
        return ['-threads', '1', ...$arguments];
    }

    /** Round a size up to an even number of pixels, as yuv420p needs. */
    private function evenCeil(float $value): int
    {
        return (int) ceil($value / 2) * 2;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.3F', $value), '0'), '.');
    }
}
