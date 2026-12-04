<?php

namespace App\Console\Commands;

use App\Models\Generation;
use App\Services\GenerationSync;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Webhook delivery isn't guaranteed, so poll Pixelforge for any generation we
 * haven't heard about for a while. It goes through the same GenerationSync as
 * webhooks, so polling and a late webhook can't both bill it.
 */
class SyncGenerations extends Command
{
    protected $signature = 'generations:sync {--stale=60 : Seconds without news before polling}';

    protected $description = 'Poll Pixelforge for unfinished generations that webhooks have not updated';

    public function handle(PixelforgeClient $client, GenerationSync $sync): int
    {
        $stale = now()->subSeconds((int) $this->option('stale'));

        $generations = Generation::inFlight()
            ->whereNotNull('pixelforge_id')
            ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $stale))
            ->oldest('synced_at')
            ->limit(20)
            ->get();

        foreach ($generations as $generation) {
            try {
                $sync->apply($generation, $client->getGeneration($generation->pixelforge_id));
            } catch (Throwable $e) {
                $this->warn("Generation {$generation->id}: {$e->getMessage()}");
            }
        }

        $this->info("Synced {$generations->count()} generation(s).");

        return self::SUCCESS;
    }
}
