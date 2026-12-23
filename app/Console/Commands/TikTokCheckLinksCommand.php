<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Step 5: Validate every official TikTok setup URL stored in config/tiktok.php.
 */
class TikTokCheckLinksCommand extends Command
{
    protected $signature = 'tiktok:check-links {--live : Perform live HTTP reachability checks against TikTok URLs}';

    protected $description = 'Verify configured official TikTok setup guide URLs in config/tiktok.php';

    private const ALLOWED_HOSTS = [
        'business.tiktok.com',
        'www.tiktok.com',
        'tiktok.com',
    ];

    public function handle(): int
    {
        $urls = (array) config('tiktok.official_urls', []);
        if ($urls === []) {
            $this->error('No official_urls configured in config/tiktok.php.');

            return self::FAILURE;
        }

        $live = (bool) $this->option('live');
        $failures = 0;

        foreach ($urls as $key => $url) {
            $urlStr = trim((string) $url);
            $parts = parse_url($urlStr);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = strtolower((string) ($parts['host'] ?? ''));

            if ($scheme !== 'https' || ! in_array($host, self::ALLOWED_HOSTS, true)) {
                $this->error("[FAIL] {$key}: invalid or non-TikTok URL ({$urlStr})");
                $failures++;

                continue;
            }

            if (! $live) {
                $this->line("[OK] {$key}: {$urlStr}");

                continue;
            }

            try {
                $res = Http::timeout(8)->withoutRedirecting()->head($urlStr);
                $code = $res->status();
                if ($code >= 200 && $code < 400) {
                    $this->line("[OK {$code}] {$key}: {$urlStr}");
                } else {
                    $this->warn("[WARN {$code}] {$key}: {$urlStr}");
                }
            } catch (\Throwable $e) {
                $this->error("[FAIL] {$key}: {$e->getMessage()}");
                $failures++;
            }
        }

        if ($failures > 0) {
            $this->error("{$failures} link(s) failed validation.");

            return self::FAILURE;
        }

        $this->info('All '.count($urls).' configured TikTok URLs are valid.');

        return self::SUCCESS;
    }
}
