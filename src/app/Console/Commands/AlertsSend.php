<?php

namespace App\Console\Commands;

use App\Models\FetchRun;
use App\Models\User;
use App\Services\AlertService;
use App\Support\Game;
use App\Support\MarketHome;
use App\Support\MarketStats;
use App\Support\Utc;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Retail is due for a whole region after a fetch with new prices; Forever and Classic are due per
 * user, after a new scan of the home market. Only games the user has switched on count. Whatever is due for a user goes out as one email.
 */
class AlertsSend extends Command
{
    protected $signature = 'alerts:send {--force : Run even if these prices were already handled or are old}';

    protected $description = 'Email price alerts to opted-in users after new prices (a Blizzard fetch or their own scan)';

    public function handle(AlertService $alerts): int
    {
        $failed = false;

        foreach (array_keys(config('ledger.regions')) as $region) {
            // Only a refresh that brought new prices counts; 'unchanged' and 'failed' runs do not.
            $run = FetchRun::latestOk($region);
            $marker = "alerts:last-run:{$region}";
            $retail = $this->retailDue($region, $run, $marker);

            $sent = $users = 0;
            $regionFailed = false;

            User::real()->verified()->where('region', $region)->where('alerts_enabled', true)
                ->chunkById(100, function ($chunk) use ($alerts, $retail, &$sent, &$users, &$regionFailed) {
                    foreach ($chunk as $user) {
                        try {
                            [$games, $marks] = $this->scansDue($user);

                            if ($retail && in_array(Game::RETAIL, $user->enabledGames(), true)) {
                                $games = [Game::RETAIL => null] + $games;
                            }

                            if ($games === []) {
                                continue;
                            }

                            $users++;
                            $sent += $alerts->run($user, $games);

                            foreach ($marks as $key => $mark) {
                                // Older scans are never due, so the marker need not outlive them.
                                Cache::put($key, $mark, FetchRun::staleAfter() + Utc::DAY);
                            }
                        } catch (Throwable $e) {
                            // Its states were not saved, so the next run tries again.
                            report($e);
                            $regionFailed = true;
                        }
                    }
                });

            // A failure keeps the marker, so the whole region is looked at again; users already
            // handled have their states saved and will not be mailed twice.
            if ($retail && ! $regionFailed) {
                Cache::forever($marker, $run->id);
            }

            $failed = $failed || $regionFailed;

            if ($retail || $users > 0 || $regionFailed) {
                $this->info("{$region}: {$sent} alerts for {$users} users".($regionFailed ? ' (some failed, will retry)' : '').'.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function retailDue(string $region, ?FetchRun $run, string $marker): bool
    {
        if ($run === null) {
            $this->line("{$region}: no price refresh yet.");

            return false;
        }

        if ($this->option('force')) {
            return true;
        }

        if (Cache::get($marker) === $run->id) {
            $this->line("{$region}: no new prices since the last alert run.");

            return false;
        }

        if ($run->isStale()) {
            $this->warn("{$region}: the newest prices are stale, not alerting on them.");

            return false;
        }

        return true;
    }

    /**
     * The user's games whose home market has a scan not handled yet and not stale.
     *
     * @return array{array<string, ?int>, array<string, string>} AlertService::run()'s $games, and cache key => mark once done
     */
    private function scansDue(User $user): array
    {
        $games = $marks = [];
        $now = now()->getTimestamp();
        $force = $this->option('force');

        foreach ($user->enabledGames() as $game) {
            if (Game::market($game)->sharedCatalog()) {
                continue;
            }

            $home = MarketHome::for($user, $game);
            $hour = MarketStats::scans($user, $game, $home)->max('taken_at');

            // Reading the scan's own time walks the whole hour, so an hour that is stale to its end stops here.
            if ($hour === null || (! $force && FetchRun::staleAt(Utc::ts($hour) + Utc::HOUR, $now))) {
                continue;
            }

            $scannedAt = MarketStats::scannedAt($user, $game, $home, $hour);
            $key = "alerts:last-scan:{$user->id}:{$game}";
            $mark = $home->key().'@'.$scannedAt;

            if (! $force && (FetchRun::staleAt(Utc::ts($scannedAt), $now) || Cache::get($key) === $mark)) {
                continue;
            }

            $games[$game] = $force ? null : $now - FetchRun::staleAfter();
            $marks[$key] = $mark;
        }

        return [$games, $marks];
    }
}
