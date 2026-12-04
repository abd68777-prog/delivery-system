<?php

namespace Tests;

use App\Models\ActivityLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Lang;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ValidatesOpenApiContract;

abstract class TestCase extends BaseTestCase
{
    use ValidatesOpenApiContract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireActivityFieldNames();
    }

    /**
     * The database check runs here, before setUp() starts the traits:
     * RefreshDatabase runs migrate:fresh in setUpTraits(), so a check in
     * setUp() would come after the real database is already wiped.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $this->refuseNonTestingDatabase($app);

        return $app;
    }

    /**
     * Every field kept in the activity log needs an Arabic name in
     * lang/ar/activity.php (sent as "label" in GET /activity-logs): fail the
     * test that logs a field without one.
     */
    private function requireActivityFieldNames(): void
    {
        ActivityLog::created(function (ActivityLog $log) {
            foreach (array_keys(($log->before ?? []) + ($log->after ?? [])) as $field) {
                Assert::assertTrue(
                    Lang::has("activity.fields.{$field}"),
                    "The activity log field \"{$field}\" has no name in lang/ar/activity.php.",
                );
            }
        });
    }

    /**
     * Every JSON request of a test is checked against docs/openapi.yaml.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @param  int  $options
     * @return TestResponse<Response>
     */
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $response = parent::json($method, $uri, $data, $headers, $options);

        $this->assertMatchesOpenApi($response);

        return $response;
    }

    /**
     * Tests refresh the database. Never let them run against a real one
     * (e.g. a cached config in bootstrap/cache, or container env vars that
     * override phpunit.xml).
     */
    private function refuseNonTestingDatabase(Application $app): void
    {
        $config = $app->make('config');
        $connection = $config->get('database.default');
        $database = (string) $config->get("database.connections.{$connection}.database");

        if ($connection === 'sqlite' && $database === ':memory:') {
            return;
        }

        if (str_ends_with($database, '_testing')) {
            return;
        }

        $fix = $app->configurationIsCached()
            ? 'The config is cached in bootstrap/cache/config.php, so phpunit.xml is ignored: run "php artisan config:clear" first.'
            : 'Set DB_DATABASE to a *_testing database (phpunit.xml).';

        throw new RuntimeException(
            "Refusing to run tests on database [{$database}]: its name must end with \"_testing\". {$fix}"
        );
    }
}
