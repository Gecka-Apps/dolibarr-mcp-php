<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Laravel\Mcp\Server\Testing\TestListResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->group('live')->in('Live');

// Decoded JSON text of a successful tool result.
TestResponse::macro('json', fn(): mixed => json_decode($this->response->toArray()['result']['content'][0]['text'] ?? 'null', true));

// Names of the listed tools, the definition of one of them, and the whole
// list as JSON text.
TestListResponse::macro('names', fn(): array => Arr::pluck($this->items, 'name'));
TestListResponse::macro('definition', fn(string $name): ?array => Arr::first($this->items, fn(array $tool): bool => $tool['name'] === $name));
TestListResponse::macro('text', fn(): string => json_encode($this->items, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
