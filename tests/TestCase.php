<?php

namespace Tests;

use App\Models\ActivityLog;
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

        $this->refuseNonTestingDatabase();

        $this->requireActivityFieldNames();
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
     * (e.g. when the container's env vars override phpunit.xml).
     */
    private function refuseNonTestingDatabase(): void
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection === 'sqlite' && $database === ':memory:') {
            return;
        }

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests on database [{$database}]: its name must end with \"_testing\"."
            );
        }
    }
}
