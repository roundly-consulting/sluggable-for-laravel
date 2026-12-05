<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Sluggable\Tests\Support\ContractFixtures;

/**
 * The wire contracts the Rust twin copies byte for byte (`./parity.sh --rust sluggable`). A drift
 * here is a contract change: regenerate with SLUGGABLE_WRITE_CONTRACT=1, then sync the twin.
 */
it('keeps every contract fixture in step with the code', function (string $name): void {
    if ($name === 'schema.sqlite.json' && DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema golden is the sqlite engine\'s; the real-engine legs check the columns below.');
    }

    $contents = ContractFixtures::all()[$name];
    $path = dirname(__DIR__).'/Fixtures/contract/'.$name;

    if (getenv('SLUGGABLE_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $contents);
    }

    expect(file_exists($path))->toBeTrue("Missing contract fixture {$name}: run with SLUGGABLE_WRITE_CONTRACT=1")
        ->and(file_get_contents($path))->toBe($contents);
})->with(['transliteration.json', 'slugify.json', 'slugger.json', 'indexes.json', 'schema.sqlite.json']);

it('covers the slug corpus in every fixture language', function (): void {
    $cases = ContractFixtures::slugify();

    expect(count($cases))->toBeGreaterThan(2500)
        ->and(array_unique(array_column($cases, 'language')))->toContain('en', 'de', 'zh', 'pt_BR', '');
});

it('pins the slug_history schema the twin migrates', function (): void {
    $schema = ContractFixtures::schema()['slug_history'];

    expect(array_column($schema['columns'], 'name'))
        ->toBe(['id', 'sluggable_type', 'sluggable_id', 'column', 'locale', 'slug', 'created_at', 'updated_at', 'deleted_at'])
        ->and(array_column($schema['indexes'], 'name'))->toContain('slug_history_lookup_index', 'slug_history_entry_unique');
});
