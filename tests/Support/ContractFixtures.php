<?php

declare(strict_types=1);

namespace RoundlyConsulting\Sluggable\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use RoundlyConsulting\Sluggable\DataTransferObjects\SlugFormat;
use RoundlyConsulting\Sluggable\DataTransferObjects\SlugIndexSpec;
use RoundlyConsulting\Sluggable\Enums\SlugStorage;
use RoundlyConsulting\Sluggable\Exceptions\SluggableException;
use RoundlyConsulting\Sluggable\Schema\Drivers\MysqlSlugIndexes;
use RoundlyConsulting\Sluggable\Schema\Drivers\PostgresSlugIndexes;
use RoundlyConsulting\Sluggable\Schema\Drivers\SlugIndexDriver;
use RoundlyConsulting\Sluggable\Schema\Drivers\SqliteSlugIndexes;
use RoundlyConsulting\Sluggable\Support\IndexNames;
use RoundlyConsulting\Sluggable\Support\Slugger;
use RoundlyConsulting\Sluggable\Support\Truncator;
use voku\helper\ASCII;

/**
 * The wire contracts the Rust twin (sluggable-for-rust-laravel) must reproduce byte for byte,
 * generated from this package's own code. `tests/Unit/ContractFixturesTest.php` pins every file
 * in `tests/Fixtures/contract/`; set `SLUGGABLE_WRITE_CONTRACT=1` to regenerate them after an
 * intended change (then run `./parity.sh --rust --sync sluggable`).
 */
final class ContractFixtures
{
    /** Languages the slug corpus runs under: voku maps, region tags, and unknown ones. */
    private const LANGUAGES = ['en', 'de', 'sk', 'cs', 'ru', 'uk', 'el', 'zh', 'ja', 'pt_BR', 'de-DE', 'de_at', 'sr__lat', ''];

    /** @var array<string, string>|null */
    private static ?array $generated = null;

    /** @return array<string, string> file name => contents */
    public static function all(): array
    {
        return self::$generated ??= [
            'transliteration.json' => self::encode(self::transliteration(), pretty: false),
            'slugify.json' => self::encode(self::slugify()),
            'slugger.json' => self::encode(self::slugger()),
            'indexes.json' => self::encode(self::indexes()),
            'schema.sqlite.json' => self::encode(self::schema()),
        ];
    }

    /**
     * The voku/portable-ascii data `Str::ascii()` runs on: the replacement map every language
     * shares, each language's own entries (which win), and the effective transliteration of every
     * code point in voku's Unidecode banks (used for languages without a map), already stripped
     * to printable ASCII. Banks are arrays of 256 strings, `''` where nothing survives.
     *
     * @return array<string, mixed>
     */
    public static function transliteration(): array
    {
        $ascii = new ReflectionClass(ASCII::class);
        $all = $ascii->getMethod('getAsciiAllReplacementMap')->invoke(null, false, false);
        $languageMap = $ascii->getMethod('getAsciiLanguageReplacementMap');

        /** @var array<string, array<string, string>> $byLanguage */
        $byLanguage = include dirname((string) $ascii->getFileName()).'/data/ascii_by_languages.php';

        $languages = [];

        foreach (array_keys($byLanguage) as $language) {
            $languages[(string) $language] = self::pairs($languageMap->invoke(null, (string) $language, false, false));
        }

        $banks = [];

        foreach (glob(dirname((string) $ascii->getFileName()).'/data/x*.php') ?: [] as $file) {
            $bank = (int) hexdec(substr(basename($file, '.php'), 1));
            $row = [];

            for ($position = 0; $position < 256; $position++) {
                $codePoint = $bank * 256 + $position;
                $row[] = $codePoint < 0x80 || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)
                    ? ''
                    : ASCII::to_ascii((string) mb_chr($codePoint, 'UTF-8'), 'zz');
            }

            $banks[(string) $bank] = $row;
        }

        ksort($banks, SORT_NUMERIC);

        return [
            'all' => self::pairs(is_array($all) ? $all : []),
            'languages' => $languages,
            'banks' => $banks,
        ];
    }

    /**
     * `Slugger::slugify()` over the corpus, with every format option spelled out per case.
     *
     * @return list<array<string, mixed>>
     */
    public static function slugify(): array
    {
        $cases = [];

        foreach (self::LANGUAGES as $language) {
            foreach (self::corpus() as $input) {
                $cases[] = self::slugCase($input, [], $language);
            }
        }

        foreach (['de', 'zh'] as $language) {
            foreach (self::longCorpus() as $input) {
                $cases[] = self::slugCase($input, [], $language);
            }
        }

        $variants = [
            ['separator' => '_'],
            ['separator' => '.'],
            ['separator' => '~'],
            ['separator' => '-.'],
            ['separator' => '__'],
            ['unicode' => true],
            ['unicode' => true, 'lowercase' => false],
            ['unicode' => true, 'separator' => '_'],
            ['lowercase' => false],
            ['maxLength' => 20],
            ['maxLength' => 8, 'maxWords' => 2],
            ['maxWords' => 3],
            ['dictionary' => []],
            ['dictionary' => ['&' => 'and', '+' => 'plus', '@' => 'at']],
            ['maxSourceLength' => 64],
        ];

        foreach ($variants as $variant) {
            foreach (self::corpus() as $input) {
                $cases[] = self::slugCase($input, $variant, 'en');
            }
        }

        foreach ([[], ['maxLength' => 20], ['maxWords' => 3], ['maxSourceLength' => 64], ['unicode' => true], ['separator' => '-.']] as $variant) {
            foreach (self::longCorpus() as $input) {
                $cases[] = self::slugCase($input, $variant, 'en');
            }
        }

        return $cases;
    }

    /**
     * The other pure pieces: transliteration alone, composing affixes and collision suffixes,
     * truncation, the URL-segment and normalisation checks, and index names.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function slugger(): array
    {
        $ascii = [];

        foreach (['en', 'de', 'zh', 'pt_BR', ''] as $language) {
            foreach (self::corpus() as $input) {
                $ascii[] = ['input' => $input, 'language' => $language, 'expected' => Str::ascii($input, $language)];
            }
        }

        $compose = [];

        foreach ([
            ['body' => 'hello-world', 'prefix' => '', 'suffix' => '', 'collision' => null, 'separator' => '-', 'maxLength' => 255],
            ['body' => 'hello-world', 'prefix' => 'news', 'suffix' => '2026', 'collision' => '2', 'separator' => '-', 'maxLength' => 255],
            ['body' => 'a-very-long-body-that-will-not-fit', 'prefix' => 'pre', 'suffix' => '', 'collision' => '12', 'separator' => '-', 'maxLength' => 20],
            ['body' => 'abcdefghijklmnopqrstuvwxyz', 'prefix' => '', 'suffix' => '', 'collision' => 'x7k2', 'separator' => '_', 'maxLength' => 12],
            ['body' => 'hello', 'prefix' => 'pre', 'suffix' => 'suf', 'collision' => null, 'separator' => '-.', 'maxLength' => 12],
            ['body' => 'hello', 'prefix' => 'prefix', 'suffix' => '', 'collision' => '99', 'separator' => '-', 'maxLength' => 10],
            ['body' => 'hello', 'prefix' => 'prefixx', 'suffix' => '', 'collision' => null, 'separator' => '-', 'maxLength' => 8],
            ['body' => 'žltý-kôň', 'prefix' => '', 'suffix' => '', 'collision' => '3', 'separator' => '-', 'maxLength' => 8],
        ] as $case) {
            try {
                $expected = Slugger::compose(
                    $case['body'],
                    new SlugFormat(separator: $case['separator'], maxLength: $case['maxLength']),
                    $case['prefix'],
                    $case['suffix'],
                    $case['collision'],
                );
                $compose[] = [...self::snake($case), 'expected' => $expected, 'error' => null];
            } catch (SluggableException $exception) {
                $compose[] = [...self::snake($case), 'expected' => null, 'error' => $exception->getMessage()];
            }
        }

        $truncate = [];

        foreach ([
            ['hello-world-foo', 11, '-'], ['hello-world-foo', 12, '-'], ['hello-world-foo', 5, '-'],
            ['helloworldfoo-bar', 10, '-'], ['a-b-c-d-e-f', 4, '-'], ['žltý-kôň-úpel', 9, '-'],
            ['one_two_three', 8, '_'], ['one.-two.-three', 9, '.-'], ['short', 10, '-'], ['abc', 0, '-'],
            ['-leading-', 5, '-'], ['ab-cdefghij', 6, '-'], ['abcd-efghij', 6, '-'],
        ] as [$value, $limit, $separator]) {
            $truncate[] = ['value' => $value, 'limit' => $limit, 'separator' => $separator, 'expected' => Truncator::truncate($value, $limit, $separator)];
        }

        $segments = [];

        foreach (['hello', 'hello world', 'a/b', 'a?b', 'a#b', '50%', '.', '..', '...', "a\tb", "a\u{200B}b", "a\u{202E}b", 'žltý', 'a.b', '', "a\u{0085}b", "a\u{00A0}b"] as $value) {
            $segments[] = ['value' => $value, 'expected' => Slugger::isSafeSegment($value)];
        }

        $normalized = [];

        foreach ([
            ['hello-world', '-', 255, false, true], ['Hello-World', '-', 255, false, true], ['Hello-World', '-', 255, false, false],
            ['hello--world', '-', 255, false, true], ['-hello', '-', 255, false, true], ['hello_world', '_', 255, false, true],
            ['žltý-kôň', '-', 255, false, true], ['žltý-kôň', '-', 255, true, true], ['hello-world', '-', 5, false, true],
            ['a.b.c', '.', 255, false, true], ['hello world', '-', 255, false, true], ['', '-', 255, false, true],
        ] as [$value, $separator, $maxLength, $unicode, $lowercase]) {
            $format = new SlugFormat(separator: $separator, maxLength: $maxLength, dictionary: [], lowercase: $lowercase, unicode: $unicode);
            $normalized[] = [
                'value' => $value, 'separator' => $separator, 'max_length' => $maxLength, 'unicode' => $unicode,
                'lowercase' => $lowercase, 'expected' => Slugger::isNormalized($value, $format),
            ];
        }

        $names = [];

        foreach ([
            ['posts', 'slug', null], ['posts', 'slug', 'en'], ['Posts', 'Slug', 'pt-BR'], ['posts', 'slug', 'zh_Hant_TW'],
            ['a_very_long_table_name_for_products_in_the_shop', 'localized_slug', 'en'],
            ['a_very_long_table_name_for_products_in_the_shop', 'localized_slug', null],
        ] as [$table, $column, $locale]) {
            $names[] = [
                'table' => $table, 'column' => $column, 'locale' => $locale,
                'index' => IndexNames::index($table, $column, $locale),
                'locale_column' => $locale === null ? null : IndexNames::localeColumn($column, $locale),
                'live_column' => IndexNames::liveColumn($column),
            ];
        }

        return [
            'ascii' => $ascii,
            'compose' => $compose,
            'truncate' => $truncate,
            'safe_segment' => $segments,
            'normalized' => $normalized,
            'index_names' => $names,
        ];
    }

    /**
     * The unique-index DDL per engine. The drivers are called directly so no database is needed
     * (the deleted-at column check of `SlugIndexes::ensure()` is the only thing it skips).
     *
     * @return list<array<string, mixed>>
     */
    public static function indexes(): array
    {
        $specs = [
            new SlugIndexSpec('posts', 'slug'),
            new SlugIndexSpec('posts', 'slug', scope: ['team_id']),
            new SlugIndexSpec('posts', 'slug', includeTrashed: false),
            new SlugIndexSpec('posts', 'slug', scope: ['team_id', 'shop_id'], includeTrashed: false),
            new SlugIndexSpec('topics', 'slug', SlugStorage::LocaleMap, locales: ['en', 'sk', 'pt-BR']),
            new SlugIndexSpec('topics', 'slug', SlugStorage::LocaleMap, scope: ['shop_id'], includeTrashed: false, locales: ['en', 'sk']),
            new SlugIndexSpec('a_very_long_table_name_for_products_in_the_shop', 'localized_slug', SlugStorage::LocaleMap, locales: ['en']),
        ];

        $drivers = [
            'sqlite' => [new SqliteSlugIndexes, self::connection('sqlite')],
            'pgsql' => [new PostgresSlugIndexes, self::connection('pgsql')],
            'mysql' => [new MysqlSlugIndexes, self::connection('mysql')],
        ];

        $plans = [];

        foreach ($drivers as $name => [$driver, $connection]) {
            foreach ($specs as $spec) {
                // MySQL's locale and exclude-trashed plans read the live schema and quote with PDO.
                if ($name === 'mysql' && ($spec->storage === SlugStorage::LocaleMap || ! $spec->includeTrashed)) {
                    continue;
                }

                $plans[] = [
                    'driver' => $name,
                    'table' => $spec->table,
                    'column' => $spec->column,
                    'storage' => $spec->storage->value,
                    'scope' => $spec->scope,
                    'include_trashed' => $spec->includeTrashed,
                    'locales' => $spec->locales ?? [],
                    'indexes' => self::plan($driver, $spec, $connection),
                ];
            }
        }

        return $plans;
    }

    /**
     * The SQLite schema of the package's own tables after migrating, in the shape the Rust twin's
     * `testing_for_rust_laravel::schema::dump()` produces: columns in table order, indexes sorted
     * by name, foreign keys sorted by their columns.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $schema = Schema::connection(null);
        $tables = [];

        foreach (['slug_history'] as $table) {
            $indexes = $schema->getIndexes($table);
            usort($indexes, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
            $keys = $schema->getForeignKeys($table);
            usort($keys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

            $tables[$table] = [
                'columns' => array_map(static fn (array $column): array => [
                    'name' => $column['name'],
                    'type' => strtolower((string) $column['type_name']),
                    'nullable' => $column['nullable'],
                    'default' => $column['default'],
                    'auto_increment' => $column['auto_increment'],
                ], $schema->getColumns($table)),
                'indexes' => array_map(static fn (array $index): array => [
                    'name' => $index['name'],
                    'columns' => $index['columns'],
                    'unique' => $index['unique'],
                    'primary' => $index['primary'],
                ], $indexes),
                'foreign_keys' => array_map(static fn (array $key): array => [
                    'columns' => $key['columns'],
                    'foreign_table' => $key['foreign_table'],
                    'foreign_columns' => $key['foreign_columns'],
                    'on_update' => strtolower((string) $key['on_update']),
                    'on_delete' => strtolower((string) $key['on_delete']),
                ], $keys),
            ];
        }

        return $tables;
    }

    /** @return list<string> */
    public static function corpus(): array
    {
        return [
            'Hello World', 'hello world', '  padded  ', 'MiXeD CaSe', 'Title: With, Punctuation!', '123 456', '100% pure',
            'Price: $5.00', 'x/y?z#w', 'a_b-c d', '--leading and trailing--', 'multiple   spaces', 'dots.and.dots',
            'under_score', 'tilde~tilde', 'a--b__c..d~~e', '-_-', ' - ', '@home', 'me@example.com', 'Tom & Jerry',
            'C++ & C#', "rock'n'roll", '"quoted"', '(parens) [brackets] {braces}', '###', '', '   ', '-', '_',
            'Žltý kôň úpel ďábelské ódy', 'Červená stolička', 'Ľudovít Štúr', 'Dĺžeň a mäkčeň', 'Príliš žluťoučký kůň',
            'Łódź Gdańsk Kraków', 'Árvíztűrő tükörfúrógép', 'Grüße aus Köln', 'Straße', 'Äpfel Öl Übel äöüß',
            'Ålesund Ørsted Æble', 'Émile Zola', 'naïve café', 'Crème brûlée', 'São Paulo', 'İstanbul ığdır',
            'Đorđe Čačak', 'Țară și șosea', 'Ąžuolas ėglė', 'Rīga Ķemeri', 'Привет мир', 'Съешь же ещё этих мягких булок',
            'Київ Ґанок їжак', 'Ελληνικά', 'ΟΔΟΣ οδός', 'Ψυχή ευχή', 'Здраво Србијо', 'Ђорђе Шћепан',
            '北京 Beijing', '日本語のテキスト', '東京タワー', 'カタカナ ひらがな', '한국어 텍스트', '中文 汉字 漢字',
            'عربي النص', 'שלום עולם', 'ภาษาไทย', 'हिन्दी पाठ', 'Tiếng Việt có dấu', 'Հայերեն', 'ქართული',
            '😀 smile ❤', '👍', '👍🏽 thumbs', '🇸🇰 flag', '😀👍🏽🇸🇰', '€ £ ¥ © ® ™', '½ pint ¾ ²³', 'x²³½',
            'ﬁnancial ﬂow', '① ② ③', 'Ｆｕｌｌｗｉｄｔｈ', '㍻ ㌀', 'Ⅻ roman', '١٢٣ digits', 'ǅ ǈ ǋ', 'ß ẞ ĳ Ĳ',
            "e\u{0301}cole", "J\u{0308}ohn", "zero\u{200B}width", "bidi\u{202E}reversed", "\u{FEFF}bom", "soft\u{00AD}hyphen",
            "no\u{00A0}break", "ideographic\u{3000}space", "line\u{2028}separator", "tab\tseparated", "new\nline",
            "carriage\r\nreturn", "vertical\x0Btab", "form\x0Cfeed", "control\x01char", "nel\u{0085}char",
            "\u{201C}smart quotes\u{201D}", "en\u{2013}dash em\u{2014}dash", "ellipsis\u{2026}", 'a.b-c_d~e',
        ];
    }

    /**
     * Inputs past the length bounds: the source cap (2000), the slug cap (255) and word cuts.
     *
     * @return list<string>
     */
    public static function longCorpus(): array
    {
        return [
            str_repeat('lorem ipsum dolor sit amet ', 90),
            str_repeat('a', 300),
            str_repeat('Žltý kôň ', 260),
            str_repeat('word-', 120).'end',
            str_repeat('北京 ', 100),
        ];
    }

    /**
     * @param  array<string, mixed>  $variant
     * @return array<string, mixed>
     */
    private static function slugCase(string $input, array $variant, string $language): array
    {
        /** @var array<string, string> $dictionary */
        $dictionary = $variant['dictionary'] ?? ['@' => 'at'];

        $format = new SlugFormat(
            separator: (string) ($variant['separator'] ?? '-'),
            maxLength: (int) ($variant['maxLength'] ?? 255),
            maxWords: isset($variant['maxWords']) ? (int) $variant['maxWords'] : null,
            dictionary: $dictionary,
            lowercase: (bool) ($variant['lowercase'] ?? true),
            unicode: (bool) ($variant['unicode'] ?? false),
            maxSourceLength: (int) ($variant['maxSourceLength'] ?? 2000),
        );

        return [
            'input' => $input,
            'language' => $language,
            'separator' => $format->separator,
            'max_length' => $format->maxLength,
            'max_words' => $format->maxWords,
            'dictionary' => self::pairs($format->dictionary),
            'lowercase' => $format->lowercase,
            'unicode' => $format->unicode,
            'max_source_length' => $format->maxSourceLength,
            'expected' => Slugger::slugify($input, $format, $language),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function plan(SlugIndexDriver $driver, SlugIndexSpec $spec, Connection $connection): array
    {
        $planned = [];

        foreach ($driver->plan($spec, $connection, $spec->locales ?? []) as $index) {
            $planned[] = [
                'name' => $index->name,
                'statements' => $index->ddl(),
            ];
        }

        return $planned;
    }

    private static function connection(string $driver): Connection
    {
        config(["database.connections.contract_{$driver}" => [
            'driver' => $driver,
            'database' => $driver === 'sqlite' ? ':memory:' : 'contract',
            'host' => '127.0.0.1',
            'username' => 'contract',
            'password' => '',
            'prefix' => '',
        ]]);

        /** @var Connection */
        return DB::connection("contract_{$driver}");
    }

    /**
     * An ordered map as `[[key, value], …]`: JSON objects lose their order in some decoders, and
     * replacement order matters.
     *
     * @param  array<array-key, mixed>  $map
     * @return list<array{0: string, 1: string}>
     */
    private static function pairs(array $map): array
    {
        $pairs = [];

        foreach ($map as $key => $value) {
            $pairs[] = [(string) $key, is_scalar($value) ? (string) $value : ''];
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private static function snake(array $case): array
    {
        $snake = [];

        foreach ($case as $key => $value) {
            $snake[Str::snake($key)] = $value;
        }

        return $snake;
    }

    private static function encode(mixed $data, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        return json_encode($data, $pretty ? $flags | JSON_PRETTY_PRINT : $flags)."\n";
    }
}
