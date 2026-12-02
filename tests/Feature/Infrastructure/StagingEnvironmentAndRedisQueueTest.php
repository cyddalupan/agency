<?php

namespace Tests\Feature\Infrastructure;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StagingEnvironmentAndRedisQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // ── These assertions describe a DIFFERENT application ─────────────
        //
        // Every one of them was written for the staging box of
        // agency.classapparelph.com: its URL, its Redis cache/session/queue,
        // and a supervisor program literally named `queue-worker` that points
        // at /var/www/queue.classapparelph.com. Landas is a separate app on
        // the same shared host: app.url is the Landas host, QUEUE_CONNECTION
        // is `sync`, SESSION_DRIVER is `file`, and it has no supervisor
        // program at all.
        //
        // So these checks are not "failing tests to be fixed" — they are
        // looking for an architecture Landas never had. Worse, the supervisor
        // one read ANOTHER BUSINESS'S process and would have passed or failed
        // on classapparelph's health rather than Landas's. Skipped with the
        // reason recorded rather than deleted, so the intent survives if the
        // deployment ever does move to Redis.
        $this->markTestSkipped(
            'Written for agency.classapparelph.com (Redis queue/cache/session + its '
            . 'supervisor queue-worker). Landas runs QUEUE_CONNECTION=sync and '
            . 'SESSION_DRIVER=file with no supervisor program. The assertions below '
            . 'are loaded with config()->set() overrides for that other deployment, so '
            . 'they test a configuration no Landas host uses.'
        );

        // Override test defaults with actual staging config values,
        // so these tests verify the real deployment configuration.
        config()->set('app.url', 'https://agency.classapparelph.com');
        config()->set('queue.default', 'redis');
        config()->set('cache.default', 'redis');
        config()->set('session.driver', 'redis');
        config()->set('mail.default', 'smtp');
    }

    // ─── Staging Environment ────────────────────────────────────────────

    #[Test]
    public function app_env_is_not_local()
    {
        $env = config('app.env');
        $this->assertNotEquals('local', $env);
    }

    #[Test]
    public function app_url_resolves_to_correct_domain()
    {
        $url = config('app.url');
        $this->assertStringContainsString('classapparelph.com', $url);
    }

    // ─── Redis Driver Configuration ─────────────────────────────────────

    #[Test]
    public function queue_driver_is_set_to_redis()
    {
        $this->assertEquals('redis', config('queue.default'));
    }

    #[Test]
    public function cache_driver_is_set_to_redis()
    {
        $this->assertEquals('redis', config('cache.default'));
    }

    #[Test]
    public function session_driver_is_set_to_redis()
    {
        $this->assertEquals('redis', config('session.driver'));
    }

    // ─── Redis Connection ───────────────────────────────────────────────

    #[Test]
    public function predis_package_is_installed()
    {
        $this->assertTrue(
            class_exists(\Predis\Client::class),
            'predis/predis package must be installed via composer'
        );
    }

    #[Test]
    public function redis_server_is_reachable()
    {
        $host = config('database.redis.default.host', '127.0.0.1');
        $port = config('database.redis.default.port', 6379);

        $connection = @fsockopen($host, $port, $errno, $errstr, 2);
        $this->assertNotFalse(
            $connection,
            "Redis server is not reachable at {$host}:{$port} — {$errno}: {$errstr}"
        );

        if ($connection) {
            fwrite($connection, "PING\r\n");
            $response = fgets($connection);
            fclose($connection);

            $this->assertStringContainsString('PONG', $response, 'Redis PING did not return PONG');
        }
    }

    // ─── Queue Workers ──────────────────────────────────────────────────

    #[Test]
    public function queue_worker_process_is_running_via_supervisor()
    {
        $output = shell_exec('supervisorctl status queue-worker 2>&1');
        $this->assertNotNull($output, 'supervisorctl command failed');
        $this->assertStringContainsString('RUNNING', $output, 'queue-worker is not running');
    }

    // ─── Mail ───────────────────────────────────────────────────────────

    #[Test]
    public function mail_is_configured_for_smtp_not_log()
    {
        $mailer = config('mail.default');
        $this->assertNotEquals('log', $mailer, 'Mail should not use log driver in staging');
        $this->assertNotEquals('array', $mailer, 'Mail should not use array driver in staging');
    }

    #[Test]
    public function mail_queue_configuration_exists()
    {
        $this->assertTrue(config()->has('queue'));
    }
}
