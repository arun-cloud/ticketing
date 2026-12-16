<?php

namespace App\Console\Commands;

use App\Models\CourseCatalog;
use App\Services\ProgramCourseParser;
use App\Services\WordPressClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncCatalog extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'wp:sync-catalog';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync course catalog from WordPress programs and store parsed courses into course_catalog';

    public function __construct(
        private readonly WordPressClient $wordpressClient,
        private readonly ProgramCourseParser $parser,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Starting wp:sync-catalog...');

        try {
            Cache::forget('wp_programs:all');
        } catch (Throwable $e) {
            // Not fatal
        }

        $programs = [];
        try {
            $programs = $this->wordpressClient->getAllPrograms();
        } catch (Throwable $e) {
            $this->error('Failed to fetch programs from WordPress. ' . $e->getMessage());
            return self::FAILURE;
        }

        if ($programs === []) {
            $this->warn('No programs received from WordPress.');
            return self::SUCCESS;
        }

        $this->info('Programs received: ' . count($programs));

        $syncedCourses = 0;
        $skipped = 0;

        foreach ($programs as $program) {
            try {
                $slug = (string) ($program['slug'] ?? '');
                $contentHtml = (string) ($program['content']['rendered'] ?? '');
                $postId = $program['id'] ?? null;

                if ($slug === '' || trim($contentHtml) === '') {
                    $skipped++;
                    continue;
                }

                $rows = $this->parser->parse($contentHtml);

                if ($rows === []) {
                    $skipped++;
                    continue;
                }

                foreach ($rows as $row) {
                    try {
                        $code = (string) ($row['code'] ?? '');
                        if ($code === '') {
                            $skipped++;
                            continue;
                        }

                        CourseCatalog::updateOrCreate(
                            [
                                'wp_program_slug' => $slug,
                                'code' => $code,
                            ],
                            [
                                'title' => (string) ($row['title'] ?? ''),
                                'credit_hours' => $row['credit_hours'] ?? null,
                                'program_name' => (string) ($program['title']['rendered'] ?? ''),
                                'wp_post_id' => $postId !== null ? (int) $postId : null,
                                'year' => $row['year'] ?? null,
                                'semester' => $row['semester'] ?? null,
                            ]
                        );

                        $syncedCourses++;
                    } catch (Throwable $e) {
                        $this->line('Skipped row due to error: ' . $e->getMessage());
                        $skipped++;
                        continue;
                    }
                }
            } catch (Throwable $e) {
                $this->line('Skipped program due to error: ' . $e->getMessage());
                $skipped++;
                continue;
            }
        }

        $this->info('wp:sync-catalog completed.');
        $this->info('Synced courses: ' . $syncedCourses);
        $this->info('Skipped items: ' . $skipped);

        return self::SUCCESS;
    }
}
