<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Verifies the hosting environment against PRD §13.3 / §14.1.
 * Run locally and on Bluehost (via SSH) before deploying:  php artisan guild:env-check
 */
class EnvCheck extends Command
{
    protected $signature = 'guild:env-check';

    protected $description = 'Check PHP version, extensions, disabled functions, database and storage for Bluehost compatibility';

    private const REQUIRED_EXTENSIONS = [
        'curl', 'pdo', 'pdo_mysql', 'openssl', 'mbstring', 'xml', 'dom',
        'fileinfo', 'tokenizer', 'ctype', 'json', 'zip',
    ];

    private const RECOMMENDED_EXTENSIONS = ['intl', 'bcmath'];

    /** Functions whose absence changes how background work must be launched. */
    private const PROCESS_FUNCTIONS = ['proc_open', 'exec', 'shell_exec', 'popen'];

    private int $failures = 0;

    private int $warnings = 0;

    public function handle(): int
    {
        $this->info('Guild AI Lead Intelligence: environment check');
        $this->newLine();

        $this->checkPhp();
        $this->checkExtensions();
        $this->checkFunctions();
        $this->checkDatabase();
        $this->checkStorage();
        $this->checkConfig();

        $this->newLine();
        $summary = "{$this->failures} failure(s), {$this->warnings} warning(s)";
        $this->failures ? $this->error($summary) : $this->info($summary);

        return $this->failures ? self::FAILURE : self::SUCCESS;
    }

    private function checkPhp(): void
    {
        $this->line('<comment>PHP</comment>');
        $this->result(version_compare(PHP_VERSION, '8.2.0', '>='), 'PHP '.PHP_VERSION.' (>= 8.2 required)');

        $limit = (int) ini_get('max_execution_time');
        $this->line('  · max_execution_time = '.($limit ?: 'unlimited (CLI)').'; app ticks are capped at '
            .config('guild.processing.cron_tick_seconds').'s');
        $this->line('  · memory_limit = '.ini_get('memory_limit'));
    }

    private function checkExtensions(): void
    {
        $this->line('<comment>Extensions</comment>');
        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            $this->result(extension_loaded($ext), $ext);
        }
        foreach (self::RECOMMENDED_EXTENSIONS as $ext) {
            $this->result(extension_loaded($ext), $ext.' (recommended)', warnOnly: true);
        }
    }

    private function checkFunctions(): void
    {
        $this->line('<comment>Process functions</comment>');
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        foreach (self::PROCESS_FUNCTIONS as $fn) {
            $ok = function_exists($fn) && ! in_array($fn, $disabled, true);
            $this->result($ok, $fn.($ok ? ' available' : ' disabled: use one cron entry per command (PLAN D4)'), warnOnly: true);
        }
    }

    private function checkDatabase(): void
    {
        $this->line('<comment>Database</comment>');
        try {
            $pdo = DB::connection()->getPdo();
            $version = (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
            $isMaria = str_contains(strtolower($version), 'mariadb');
            $this->result(true, 'Connected: '.DB::connection()->getDriverName().' '.$version);

            if ($isMaria) {
                $this->result(false, 'MariaDB detected; production is MySQL 8 (row locking/SKIP LOCKED differ). Install MySQL 8 locally', warnOnly: true);
            } else {
                $this->result(version_compare($version, '8.0.0', '>='), 'MySQL >= 8.0');
            }

            $charset = DB::selectOne('SELECT @@character_set_database AS c')->c ?? '';
            $this->result($charset === 'utf8mb4', "Database charset {$charset} (utf8mb4 expected)", warnOnly: true);
        } catch (Throwable $e) {
            $this->result(false, 'Database connection failed: '.$e->getMessage());
        }
    }

    private function checkStorage(): void
    {
        $this->line('<comment>Storage</comment>');
        foreach ([storage_path(), storage_path('logs'), storage_path('framework/cache'), base_path('bootstrap/cache')] as $dir) {
            $this->result(is_dir($dir) && is_writable($dir), 'writable: '.$dir);
        }
        $this->result(is_file(public_path('build/manifest.json')), 'compiled frontend assets present (public/build)');
    }

    private function checkConfig(): void
    {
        $this->line('<comment>Configuration</comment>');
        $this->result(filled(config('app.key')), 'APP_KEY set');
        $this->result(config('queue.default') === 'database', 'QUEUE_CONNECTION=database');
        $this->result(in_array(config('cache.default'), ['database', 'file'], true), 'CACHE_STORE is database/file (no Redis)');

        if (app()->environment('production')) {
            $this->result(! config('app.debug'), 'APP_DEBUG=false in production');
            $this->result(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL uses https');
            $this->result((bool) config('session.secure'), 'SESSION_SECURE_COOKIE=true');
        }

        foreach ([
            'GEMINI_API_KEY' => 'guild.ai.gemini.api_key',
            'ANTHROPIC_API_KEY' => 'guild.ai.claude.api_key',
            'BREVO_API_KEY' => 'guild.brevo.api_key',
        ] as $name => $configKey) {
            $this->result(filled(config($configKey)), $name.' configured', warnOnly: true);
        }
    }

    private function result(bool $ok, string $message, bool $warnOnly = false): void
    {
        if ($ok) {
            $this->line("  <fg=green>✔</> {$message}");

            return;
        }

        if ($warnOnly) {
            $this->warnings++;
            $this->line("  <fg=yellow>!</> {$message}");
        } else {
            $this->failures++;
            $this->line("  <fg=red>✘</> {$message}");
        }
    }
}
