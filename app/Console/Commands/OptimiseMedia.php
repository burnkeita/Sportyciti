<?php

namespace App\Console\Commands;

use App\Jobs\OptimiseImage;
use App\Models\Media;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('media:optimise {--all : Rebuild every image, not only those missing sizes}')]
#[Description('Create responsive sizes and the social sharing image for uploaded media')]
class OptimiseMedia extends Command
{
    /**
     * Processes images directly (not via the queue), so it also catches up uploads made
     * while no queue worker was running.
     */
    public function handle(): int
    {
        $query = Media::query()->where('mime_type', 'like', 'image/%');

        if (! $this->option('all')) {
            $query->where(fn ($q) => $q->whereNull('variants')->orWhere('variants', 'not like', '%"og"%'));
        }

        $processed = 0;
        $failed = 0;

        $query->orderBy('id')->each(function (Media $media) use (&$processed, &$failed): void {
            try {
                (new OptimiseImage($media->id))->handle();
                $processed++;
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("Media #{$media->id}: {$exception->getMessage()}");
            }
        });

        $this->info("Optimised {$processed} image(s)".($failed ? ", {$failed} failed" : '').'.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
