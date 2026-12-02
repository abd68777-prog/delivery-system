<?php

namespace Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Every API endpoint must be in the Postman collection (docs/postman), and
 * the collection must not call endpoints that don't exist. Rebuild it with
 * `npm run postman:build` after editing docs/postman/build.mjs.
 */
class PostmanCollectionTest extends TestCase
{
    private const COLLECTION = 'docs/postman/delivery-system.postman_collection.json';

    private const SCENARIOS_FOLDER = 'سيناريوهات القبول';

    #[Test]
    public function every_api_route_is_in_the_collection(): void
    {
        $inCollection = collect($this->requests())
            ->reject(fn (array $r) => $r['scenario'])
            ->map(fn (array $r) => $r['method'].' '.$r['path'])
            ->all();

        $missing = [];

        foreach ($this->apiRoutes() as $route) {
            $methods = array_diff($route->methods(), ['HEAD']);
            $found = collect($methods)->contains(fn (string $m) => in_array($m.' '.$this->normalize('/'.$route->uri()), $inCollection, true));

            if (! $found) {
                $missing[] = implode('|', $methods).' /'.$route->uri();
            }
        }

        $this->assertSame([], $missing, 'Add these endpoints to docs/postman/build.mjs and rebuild: '.implode(', ', $missing));
    }

    #[Test]
    public function the_collection_only_calls_endpoints_that_exist(): void
    {
        $routes = [];
        foreach ($this->apiRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = $method.' '.$this->normalize('/'.$route->uri());
            }
        }

        $unknown = collect($this->requests())
            ->map(fn (array $r) => $r['method'].' '.$r['path'])
            ->reject(fn (string $r) => in_array($r, $routes, true))
            ->values()
            ->all();

        $this->assertSame([], $unknown, 'The collection calls endpoints that do not exist');
    }

    #[Test]
    public function request_names_match_the_openapi_summaries(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $summaries = [];

        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                if (is_array($operation) && isset($operation['summary'])) {
                    $summaries[strtoupper($method).' '.$this->normalize($path)] = $operation['summary'];
                }
            }
        }

        foreach ($this->requests() as $request) {
            if ($request['scenario']) {
                continue;
            }

            $key = $request['method'].' '.preg_replace('#^/api/v1#', '', $request['path']);

            if (isset($summaries[$key])) {
                $this->assertSame($summaries[$key], $request['name'], "Name of {$key} should be its openapi summary");
            }
        }
    }

    #[Test]
    public function the_environments_contain_no_secrets(): void
    {
        $secret = fn (string $key) => $key === 'clerk_secret_key'
            || str_ends_with($key, '_token') || $key === 'token'
            || str_ends_with($key, '_session_id') || str_ends_with($key, '_clerk_user_id');

        foreach (['local', 'production'] as $name) {
            $environment = json_decode((string) file_get_contents(base_path("docs/postman/{$name}.postman_environment.json")), true);

            foreach ($environment['values'] as $variable) {
                if ($secret($variable['key'])) {
                    $this->assertSame('', $variable['value'], "{$name}: {$variable['key']} must be empty");
                }
            }
        }

        $this->assertStringNotContainsString('sk_', (string) file_get_contents(base_path(self::COLLECTION)));
    }

    /**
     * Requests to our API (not to Clerk), with their folder.
     *
     * @return list<array{name: string, method: string, path: string, scenario: bool}>
     */
    private function requests(): array
    {
        $collection = json_decode((string) file_get_contents(base_path(self::COLLECTION)), true);
        $requests = [];

        $walk = function (array $items, bool $inScenarios) use (&$walk, &$requests): void {
            foreach ($items as $item) {
                if (isset($item['item'])) {
                    $walk($item['item'], $inScenarios || $item['name'] === self::SCENARIOS_FOLDER);

                    continue;
                }

                $raw = $item['request']['url']['raw'];

                if (! str_starts_with($raw, '{{base_url}}')) {
                    continue; // Clerk sign-in helpers
                }

                $requests[] = [
                    'name' => $item['name'],
                    'method' => $item['request']['method'],
                    'path' => $this->normalize(explode('?', substr($raw, strlen('{{base_url}}')))[0]),
                    'scenario' => $inScenarios,
                ];
            }
        };

        $walk($collection['item'], false);

        return $requests;
    }

    /**
     * @return list<RoutingRoute>
     */
    private function apiRoutes(): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'broadcasting/auth')
            ->values()
            ->all();
    }

    /**
     * "/users/{user}" and "/users/{{user_id}}" -> "/users/{}"
     */
    private function normalize(string $path): string
    {
        return (string) preg_replace('/\{\{?[^}]+\}?\}/', '{}', $path);
    }
}
