<?php

namespace Tests\Concerns;

use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * Every JSON response of the feature tests is checked against
 * docs/openapi.yaml: the frontend generates its types from the contract, so
 * a field the contract calls required must always be sent, with its type.
 *
 * - 2xx: the status must be documented for the operation, and the body must
 *   match its schema (required keys, types, enums, $ref / allOf / oneOf / items).
 * - 4xx / 5xx: the body must match the Error schema.
 *
 * Routes outside /api/v1 (/broadcasting/auth, /up) are not part of the contract.
 */
trait ValidatesOpenApiContract
{
    /** @var array<string, mixed>|null */
    private static ?array $openApi = null;

    /**
     * @param  TestResponse<Response>  $response
     */
    protected function assertMatchesOpenApi(TestResponse $response): void
    {
        $status = $response->getStatusCode();
        $contentType = (string) $response->headers->get('Content-Type');

        if ($status === 204 || ! str_contains($contentType, 'json')) {
            return;
        }

        $route = $response->baseRequest->route();
        $uri = $route instanceof Route ? $route->uri() : null;

        if ($uri !== null && ! str_starts_with($uri, 'api/v1/')) {
            return;
        }

        $body = $response->json();

        if ($status >= 400) {
            $this->assertSchema($body, ['$ref' => '#/components/schemas/Error'], "{$status} Error");

            return;
        }

        Assert::assertNotNull($uri, 'A successful JSON response without a route.');

        $method = strtolower($response->baseRequest->getMethod());
        $operation = $this->openApiOperation($method, substr((string) $uri, strlen('api/v1')));
        $label = strtoupper($method).' /'.substr((string) $uri, strlen('api/v1/'))." {$status}";

        $responses = $operation['responses'] ?? [];
        $documented = $responses[$status] ?? $responses[(string) $status] ?? null;

        Assert::assertNotNull($documented, "{$label}: this status is not documented in openapi.yaml.");

        $documented = $this->resolveRef($documented);
        $schema = $documented['content']['application/json']['schema'] ?? null;

        Assert::assertNotNull($schema, "{$label}: no JSON schema in openapi.yaml.");

        $this->assertSchema($body, $schema, $label);
    }

    /**
     * A value (e.g. a realtime payload) against a schema of
     * components/schemas, after a JSON round trip like on the wire.
     */
    protected function assertMatchesOpenApiSchema(mixed $value, string $schema): void
    {
        $this->assertSchema(
            json_decode((string) json_encode($value), true),
            ['$ref' => "#/components/schemas/{$schema}"],
            $schema,
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertSchema(mixed $value, array $schema, string $at): void
    {
        if (isset($schema['$ref'])) {
            $at .= ' <'.basename((string) $schema['$ref']).'>';
            $schema = $this->resolveRef($schema);
        }

        if (isset($schema['allOf'])) {
            $schema = $this->mergeAllOf($schema);
        }

        if (isset($schema['oneOf']) || isset($schema['anyOf'])) {
            $this->assertOneOf($value, $schema['oneOf'] ?? $schema['anyOf'], $at);

            return;
        }

        $types = (array) ($schema['type'] ?? []);

        if ($types !== []) {
            Assert::assertTrue(
                $this->matchesAnyType($value, $types),
                "{$at}: expected ".implode('|', $types).', got '.get_debug_type($value).' '.json_encode($value, JSON_UNESCAPED_UNICODE),
            );
        }

        if ($value === null) {
            return;
        }

        if (isset($schema['enum'])) {
            Assert::assertContains($value, $schema['enum'], "{$at}: not one of the enum values.");
        }

        if (is_array($value) && array_is_list($value) && in_array('array', $types, true)) {
            foreach ($value as $i => $item) {
                if (isset($schema['items'])) {
                    $this->assertSchema($item, $schema['items'], "{$at}[{$i}]");
                }
            }

            return;
        }

        if (is_array($value) && (isset($schema['properties']) || isset($schema['required']))) {
            foreach ($schema['required'] ?? [] as $key) {
                Assert::assertArrayHasKey($key, $value, "{$at}: the required field \"{$key}\" is missing.");
            }

            foreach ($schema['properties'] ?? [] as $key => $property) {
                if (array_key_exists($key, $value)) {
                    $this->assertSchema($value[$key], $property, "{$at}.{$key}");
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    private function assertOneOf(mixed $value, array $options, string $at): void
    {
        $failures = [];

        foreach ($options as $option) {
            try {
                $this->assertSchema($value, $option, $at);

                return;
            } catch (AssertionFailedError $e) {
                $failures[] = $e->getMessage();
            }
        }

        Assert::fail("{$at}: matches none of oneOf:\n  ".implode("\n  ", $failures));
    }

    /**
     * @param  list<string>  $types
     */
    private function matchesAnyType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'null' => $value === null,
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                // An empty PHP array is encoded as [], so it also stands for {}.
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                default => true,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function mergeAllOf(array $schema): array
    {
        $merged = array_diff_key($schema, ['allOf' => true]);

        foreach ($schema['allOf'] as $part) {
            $part = $this->resolveRef($part);

            if (isset($part['allOf'])) {
                $part = $this->mergeAllOf($part);
            }

            $merged['type'] ??= $part['type'] ?? null;
            $merged['properties'] = ($merged['properties'] ?? []) + ($part['properties'] ?? []);
            $merged['required'] = array_values(array_unique([...($merged['required'] ?? []), ...($part['required'] ?? [])]));
        }

        return array_filter($merged, fn ($v) => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function resolveRef(array $node): array
    {
        while (isset($node['$ref'])) {
            $target = self::openApiDocument();

            foreach (explode('/', substr((string) $node['$ref'], 2)) as $segment) {
                $target = $target[$segment] ?? Assert::fail("Unknown \$ref {$node['$ref']}.");
            }

            $node = $target;
        }

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function openApiOperation(string $method, string $path): array
    {
        $normalize = fn (string $p) => preg_replace('/\{[^}]+\}/', '{}', '/'.ltrim($p, '/'));
        $wanted = $normalize($path);

        foreach (self::openApiDocument()['paths'] as $contractPath => $item) {
            if ($normalize((string) $contractPath) === $wanted && isset($item[$method])) {
                return $item[$method];
            }
        }

        Assert::fail(strtoupper($method)." {$path}: not in openapi.yaml.");
    }

    /**
     * @return array<string, mixed>
     */
    private static function openApiDocument(): array
    {
        return self::$openApi ??= Yaml::parseFile(dirname(__DIR__, 2).'/docs/openapi.yaml');
    }
}
