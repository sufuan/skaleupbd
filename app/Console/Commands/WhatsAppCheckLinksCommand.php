<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Step 8: Validate every Meta setup URL stored in config/whatsapp.php.
 *
 * Without --live: verifies every configured URL is a valid HTTPS Meta/Facebook URL.
 * With --live: performs a lightweight HEAD/GET request and counts 2xx/3xx (including
 * Meta login redirects) as reachable.
 */
class WhatsAppCheckLinksCommand extends Command
{
    protected $signature = 'whatsapp:check-links {--live : Perform live HTTP reachability checks against Meta URLs}';

    protected $description = 'Verify configured Meta setup guide URLs in config/whatsapp.php';

    private const ALLOWED_HOSTS = [
        'business.facebook.com',
        'developers.facebook.com',
        'www.facebook.com',
        'facebook.com',
    ];

    public function handle(): int
    {
        $urls = (array) config('whatsapp.meta_urls', []);
        if ($urls === []) {
            $this->error('No meta_urls configured in config/whatsapp.php.');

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
                $this->error("[FAIL] {$key}: invalid or non-Meta URL ({$urlStr})");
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

        $this->info('All '.count($urls).' configured Meta URLs are valid.');

        return self::SUCCESS;
    }
}
