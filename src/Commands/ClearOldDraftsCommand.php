<?php

declare(strict_types=1);

namespace Grazulex\LaravelDraftable\Commands;

use Grazulex\LaravelDraftable\Models\Draft;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Clear old drafts command
 *
 * Removes drafts older than specified days, or beyond the latest versions
 * of each model, following SOLID principles.
 * Single Responsibility: Only handles draft cleanup
 */
class ClearOldDraftsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'draftable:clear-old
                           {--days= : Number of days to keep drafts (defaults to the cleanup.days_to_keep setting)}
                           {--versions= : Number of latest versions to keep for each model}
                           {--model= : Only clear the drafts of this model class (e.g., Post, App\\Models\\Post)}
                           {--dry-run : Show what would be deleted without actually deleting}
                           {--force : Delete without asking for confirmation}';

    /**
     * The console command description.
     */
    protected $description = 'Clear old drafts older than specified days or beyond the latest versions';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $daysOption = $this->option('days');
        $versionsOption = $this->option('versions');
        $modelOption = $this->option('model');
        $dryRun = $this->option('dry-run');

        $versions = null;

        if ($versionsOption !== null) {
            $versions = (int) $versionsOption;

            if ($versions <= 0) {
                $this->error('Versions must be a positive number');

                return self::FAILURE;
            }
        }

        // Without --versions, the age criterion always applies (config default).
        // With --versions, it only applies when --days is given explicitly.
        $days = null;

        if ($daysOption !== null || $versions === null) {
            $days = (int) ($daysOption ?? config('laravel-draftable.cleanup.days_to_keep', 90));

            if ($days <= 0) {
                $this->error('Days must be a positive number');

                return self::FAILURE;
            }
        }

        $modelClass = null;

        if (is_string($modelOption) && $modelOption !== '') {
            $modelClass = $this->resolveModelClass($modelOption);
        }

        $cutoffDate = $days !== null ? Carbon::now()->subDays($days) : null;

        $query = Draft::query();

        if ($modelClass !== null) {
            $query->where('draftable_type', $modelClass);
        }

        if ($cutoffDate instanceof Carbon) {
            $query->where('created_at', '<', $cutoffDate);
        }

        if ($versions !== null) {
            $this->whereBeyondLatestVersions($query, $versions);
        }

        if (config('laravel-draftable.cleanup.keep_published', true)) {
            $query->whereNull('published_at');
        }

        $criteria = $this->describeCriteria($days, $versions, $modelClass);

        $count = $query->count();

        if ($count === 0) {
            $this->info("No {$criteria} found.");

            return self::SUCCESS;
        }

        if ($dryRun) {
            $message = "Would delete {$count} {$criteria}";

            if ($cutoffDate instanceof Carbon) {
                $message .= " (created before {$cutoffDate->format('Y-m-d H:i:s')})";
            }

            $this->info($message);

            // Show some examples
            $examples = (clone $query)->limit(5)->get(['id', 'draftable_type', 'draftable_id', 'version', 'created_at']);

            if ($examples->isNotEmpty()) {
                $this->table(
                    ['ID', 'Model Type', 'Model ID', 'Version', 'Created At'],
                    $examples->map(fn ($draft): array => [
                        $draft->id,
                        class_basename($draft->draftable_type),
                        $draft->draftable_id,
                        $draft->version,
                        $draft->created_at->format('Y-m-d H:i:s'),
                    ])->toArray()
                );
            }

            return self::SUCCESS;
        }

        if ($this->option('force') || $this->confirm("Are you sure you want to delete {$count} {$criteria}?")) {
            $deleted = $versions !== null
                ? $this->deleteByIds($query)
                : $query->delete();

            $this->info("Successfully deleted {$deleted} old drafts.");
        } else {
            $this->info('Operation cancelled.');
        }

        return self::SUCCESS;
    }

    /**
     * Restrict the query to drafts that have at least $versions newer versions
     * for the same model record.
     *
     * @param  Builder<Draft>  $query
     */
    private function whereBeyondLatestVersions(Builder $query, int $versions): void
    {
        $table = (new Draft)->getTable();

        $newerVersions = Draft::query()
            ->from($table.' as newer')
            ->selectRaw('count(*)')
            ->whereColumn('newer.draftable_type', $table.'.draftable_type')
            ->whereColumn('newer.draftable_id', $table.'.draftable_id')
            ->whereColumn('newer.version', '>', $table.'.version')
            ->toBase();

        $query->whereRaw(
            '('.$newerVersions->toSql().') >= ?',
            [...$newerVersions->getBindings(), $versions]
        );
    }

    /**
     * Delete the matching drafts by primary key.
     *
     * Some databases (MySQL) refuse a DELETE whose subquery reads the same table,
     * so the identifiers are collected first and deleted in chunks.
     *
     * @param  Builder<Draft>  $query
     */
    private function deleteByIds(Builder $query): int
    {
        $deleted = 0;

        /** @var array<int, int> $ids */
        $ids = (clone $query)->pluck('id')->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += Draft::query()->whereIn('id', $chunk)->delete();
        }

        return $deleted;
    }

    /**
     * Describe the selected drafts for the output messages.
     */
    private function describeCriteria(?int $days, ?int $versions, ?string $modelClass): string
    {
        $description = 'drafts';

        if ($modelClass !== null) {
            $description .= ' of '.class_basename($modelClass);
        }

        if ($days !== null) {
            $description .= " older than {$days} days";
        }

        if ($versions !== null) {
            $description .= " beyond the {$versions} latest versions";
        }

        return $description;
    }

    /**
     * Resolve model class with common namespace patterns.
     *
     * Falls back to the given value, so drafts of a removed class can still be cleared.
     */
    private function resolveModelClass(string $modelClass): string
    {
        $patterns = [
            $modelClass,
            "App\\Models\\{$modelClass}",
            "App\\{$modelClass}",
            "Tests\\Support\\{$modelClass}",
        ];

        foreach ($patterns as $pattern) {
            if (class_exists($pattern)) {
                return $pattern;
            }
        }

        return $modelClass;
    }
}
