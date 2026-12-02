<?php

declare(strict_types=1);

namespace Mindtwo\LaravelWeclappApi\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Mindtwo\LaravelWeclappApi\Spec\MirrorBlueprint;
use Mindtwo\LaravelWeclappApi\Spec\SpecReader;
use Mindtwo\LaravelWeclappApi\Sync\SyncRegistry;

class WeclappMakeMirrorCommand extends Command
{
    protected $signature = 'weclapp:make-mirror
        {resource : Weclapp resource name, e.g. articlePrice}
        {--only= : Comma-separated API fields to keep; omit to take every scalar}
        {--force : Overwrite existing files}
        {--dry : Print what would be written without touching the filesystem}';

    protected $description = 'Scaffold a mirror migration, model and factory from the vendored OpenAPI spec.';

    public function handle(): int
    {
        // `argument()` is typed array|bool|string|null because the console component
        // cannot know an argument is single-valued. Anything but a string is not a
        // resource name, and the unknown-resource branch below is already the right
        // answer for it.
        $resource = $this->argument('resource');
        $resource = is_string($resource) ? $resource : '';

        if (! in_array($resource, SpecReader::resources(), true)) {
            $this->error("Unknown resource [{$resource}].");
            $this->line('It must be addressable as /{resource}/id/{id} in the vendored spec.');

            if ($near = $this->closest($resource)) {
                $this->line("Did you mean [{$near}]?");
            }

            return self::FAILURE;
        }

        $blueprint = MirrorBlueprint::for($resource);

        if ($blueprint->columns === []) {
            $this->error("[{$resource}] resolved to no scalar columns; nothing to mirror.");

            return self::FAILURE;
        }

        $blueprint = $this->applyOnly($blueprint);

        $migrationPath = $this->migrationPath($blueprint);

        $files = [
            $migrationPath                                                                   => $this->migration($blueprint),
            $this->packagePath('src/Models/'.$blueprint->modelClass().'.php')                => $this->model($blueprint),
            $this->packagePath('database/factories/'.$blueprint->modelClass().'Factory.php') => $this->factory($blueprint),
        ];

        // Every target is checked before any is written: a run that stops on the
        // second file would otherwise leave the first behind.
        $existing = array_filter(array_keys($files), 'file_exists');

        if ($existing !== [] && ! $this->option('force')) {
            foreach ($existing as $path) {
                $this->error("{$this->relative($path)} already exists; pass --force to overwrite.");
            }

            return self::FAILURE;
        }

        foreach ($files as $path => $contents) {
            $verb = in_array($path, $existing, true) ? 'overwrite' : 'write';

            if ($this->option('dry')) {
                $this->line("<info>would {$verb}</info> {$this->relative($path)}");

                continue;
            }

            file_put_contents($path, $contents);
            $this->line("<info>{$verb}</info> {$this->relative($path)}");
        }

        $this->reportSkipped($blueprint);
        $this->reportManualSteps($blueprint, $migrationPath);

        return self::SUCCESS;
    }

    private function applyOnly(MirrorBlueprint $blueprint): MirrorBlueprint
    {
        // As above: `--only` is declared single-valued, but the component's return type
        // allows an array or a bool. Either means no usable field list was given.
        $only = $this->option('only');
        $only = is_string($only) ? $only : '';

        if ($only === '') {
            return $blueprint;
        }

        $keep = array_map(trim(...), explode(',', $only));
        $known = array_column($blueprint->columns, 'source');

        foreach (array_diff($keep, $known) as $unknown) {
            $this->warn("--only lists [{$unknown}], which is not a scalar field of this resource; ignoring.");
        }

        return MirrorBlueprint::filtered($blueprint, $keep);
    }

    private function reportSkipped(MirrorBlueprint $blueprint): void
    {
        if ($blueprint->skipped === []) {
            return;
        }

        $this->newLine();
        $this->line('<comment>Skipped (a SyncDefinition maps flat scalars only):</comment>');

        foreach ($blueprint->skipped as $field => $reason) {
            $this->line(sprintf('  %-32s %s', $field, $reason));
        }
    }

    private function reportManualSteps(MirrorBlueprint $blueprint, string $migrationPath): void
    {
        $model = $blueprint->modelClass();
        $slug = Str::kebab(Str::pluralStudly($model));

        // A regenerated shipped mirror is registered already: pasting the
        // entries again would duplicate a MIGRATIONS key, where the last one
        // silently wins, and replace a hand-tuned SyncRegistry definition.
        if (array_key_exists($slug, SyncRegistry::all())) {
            $this->newLine();
            $this->line("<comment>{$slug} is already registered in Sync\\SyncRegistry and WeclappApiServiceProvider::MIGRATIONS;</comment>");
            $this->line('<comment>compare the generated files with those entries instead of adding new ones.</comment>');

            return;
        }

        $this->newLine();
        $this->line('<comment>Two edits are left to make by hand:</comment>');
        $this->newLine();
        $this->line('1. Add to <info>Sync\\SyncRegistry::all()</info>:');
        $this->newLine();
        $this->raw($this->registryEntry($blueprint));
        $this->newLine();
        $this->line('2. Add to <info>WeclappApiServiceProvider::MIGRATIONS</info> so it gets a publish tag:');
        $this->newLine();
        $this->raw(sprintf(
            "        '%s' => '%s',",
            $slug,
            basename($migrationPath),
        ));
        $this->newLine();
        $this->line('Then run the suite — MigrationPublishTagTest and SyncRegistryTest cover both.');
    }

    private function registryEntry(MirrorBlueprint $blueprint): string
    {
        $slug = Str::kebab(Str::pluralStudly($blueprint->modelClass()));
        $lines = [
            "            '{$slug}' => new SyncDefinition(",
            "                endpoint: '{$blueprint->resource}',",
            '                model: '.$blueprint->modelClass().'::class,',
            '                map: [',
        ];

        foreach ($blueprint->map() as $column => $field) {
            $lines[] = sprintf("                    '%s' => '%s',", $column, $field);
        }

        $lines[] = '                ],';

        if ($blueprint->dates() !== []) {
            $lines[] = '                dates: [';

            foreach ($blueprint->dates() as $column => $field) {
                $lines[] = sprintf("                    '%s' => '%s',", $column, $field);
            }

            $lines[] = '                ],';
        }

        $lines[] = '                // The mirror soft-deletes, so a full sync may archive rows Weclapp no';
        $lines[] = '                // longer returns; see EntitySynchronizer::reconcile().';
        $lines[] = '                reconciles: true,';
        $lines[] = '            ),';

        return implode(PHP_EOL, $lines);
    }

    private function migration(MirrorBlueprint $blueprint): string
    {
        $lines = [];
        $table = $blueprint->table();

        foreach ($blueprint->columns as $column) {
            $call = match ($column['migration']) {
                'decimal' => sprintf("\$table->decimal('%s', 18, 5)", $column['name']),
                'string'  => $column['max_length'] !== null
                    ? sprintf("\$table->string('%s', %d)", $column['name'], $column['max_length'])
                    : sprintf("\$table->string('%s')", $column['name']),
                default => sprintf("\$table->%s('%s')", $column['migration'], $column['name']),
            };

            // The match key is never null (the sync skips records without an id)
            // and unique, so two overlapping runs cannot insert the same record.
            if ($column['name'] === 'weclapp_id') {
                $call .= '->unique()';
            } else {
                $call .= '->nullable()';

                if ($column['is_id']) {
                    $index = "{$table}_{$column['name']}_index";

                    // MySQL refuses identifiers over 64 characters, and PostgreSQL
                    // truncates them at 63, where two long names could collide.
                    $call .= strlen($index) > 63
                        ? sprintf("->index('wc_%s_idx')", substr(md5($index), 0, 12))
                        : '->index()';
                }
            }

            $lines[] = '            '.$call.';';
        }

        $body = implode(PHP_EOL, $lines);

        return <<<PHP
        <?php

        declare(strict_types=1);

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        // Generated by `weclapp:make-mirror {$blueprint->resource}` from the vendored
        // OpenAPI spec. Trim columns you do not read before publishing.
        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('{$table}', function (Blueprint \$table) {
                    \$table->id();
        {$body}
                    \$table->timestamps();
                    // Reconciliation marks rows Weclapp no longer returns; see EntitySynchronizer.
                    \$table->softDeletes();
                });
            }

            public function down(): void
            {
                Schema::dropIfExists('{$table}');
            }
        };

        PHP;
    }

    private function model(MirrorBlueprint $blueprint): string
    {
        $class = $blueprint->modelClass();
        $fillable = [];
        $casts = [];
        $docs = [];

        foreach ($blueprint->columns as $column) {
            $fillable[] = sprintf("        '%s',", $column['name']);

            if ($column['cast'] !== null) {
                $casts[$column['name']] = $column['cast'];
            }

            $docs[] = ' * @property '.match (true) {
                $column['cast'] === 'integer'  => 'int|null',
                $column['cast'] === 'boolean'  => 'bool|null',
                $column['cast'] === 'datetime' => '\Illuminate\Support\Carbon|null',
                default                        => 'string|null',
            }.' $'.$column['name'];
        }

        sort($fillable);
        ksort($casts);

        $width = max(array_map(strlen(...), array_keys($casts) ?: ['']));
        $castLines = [];

        foreach ($casts as $column => $cast) {
            $castLines[] = sprintf("            '%s'%s => '%s',", $column, str_repeat(' ', $width - strlen($column)), $cast);
        }

        $fillableBody = implode(PHP_EOL, $fillable);
        $castsBody = implode(PHP_EOL, $castLines);
        $docBlock = implode(PHP_EOL, $docs);
        $table = $blueprint->table();

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace Mindtwo\\LaravelWeclappApi\\Models;

        use Illuminate\\Database\\Eloquent\\Factories\\HasFactory;
        use Illuminate\\Database\\Eloquent\\Model;
        use Illuminate\\Database\\Eloquent\\SoftDeletes;
        use Mindtwo\\LaravelWeclappApi\\Database\\Factories\\{$class}Factory;

        /**
         * @property int \$id
        {$docBlock}
         * @property \\Illuminate\\Support\\Carbon|null \$created_at
         * @property \\Illuminate\\Support\\Carbon|null \$updated_at
         * @property \\Illuminate\\Support\\Carbon|null \$deleted_at
         */
        class {$class} extends Model
        {
            /** @use HasFactory<{$class}Factory> */
            use HasFactory;
            use SoftDeletes;

            protected \$table = '{$table}';

            protected \$fillable = [
        {$fillableBody}
            ];

            protected static function newFactory(): {$class}Factory
            {
                return {$class}Factory::new();
            }

            /**
             * @return array<string, string>
             */
            protected function casts(): array
            {
                return [
        {$castsBody}
                ];
            }
        }

        PHP;
    }

    private function factory(MirrorBlueprint $blueprint): string
    {
        $class = $blueprint->modelClass();
        $lines = [];
        $widths = array_map(fn (array $c): int => strlen((string) $c['name']), $blueprint->columns);
        $width = $widths === [] ? 0 : max($widths);

        foreach ($blueprint->columns as $column) {
            $value = match (true) {
                $column['name'] === 'weclapp_id' => '$this->faker->unique()->numberBetween(10000, 99999)',
                // Enum values come from the spec, never from a guess.
                $column['enum'] !== null        => "'".$column['enum'][0]."'",
                $column['is_id']                => '$this->faker->numberBetween(10000, 99999)',
                $column['cast'] === 'integer'   => '$this->faker->numberBetween(1, 100)',
                $column['cast'] === 'boolean'   => '$this->faker->boolean()',
                $column['cast'] === 'datetime'  => '$this->faker->dateTime()',
                $column['cast'] === 'decimal:5' => '$this->faker->randomFloat(5, 1, 10000)',
                $column['migration'] === 'text' => '$this->faker->sentence()',
                // A bounded string gets a value that fits: MySQL and Postgres refuse
                // a longer one, SQLite does not, so the package suite would not notice.
                $column['max_length'] !== null => sprintf("\$this->faker->lexify('%s')", str_repeat('?', min((int) $column['max_length'], 10))),
                default                        => '$this->faker->word()',
            };

            $lines[] = sprintf(
                "            '%s'%s => %s,",
                $column['name'],
                str_repeat(' ', $width - strlen((string) $column['name'])),
                $value,
            );
        }

        $body = implode(PHP_EOL, $lines);

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace Mindtwo\\LaravelWeclappApi\\Database\\Factories;

        use Illuminate\\Database\\Eloquent\\Factories\\Factory;
        use Mindtwo\\LaravelWeclappApi\\Models\\{$class};

        /**
         * @extends Factory<{$class}>
         */
        class {$class}Factory extends Factory
        {
            protected \$model = {$class}::class;

            public function definition(): array
            {
                return [
        {$body}
                ];
            }
        }

        PHP;
    }

    /**
     * Write preserving leading whitespace.
     *
     * `$this->line()` goes through SymfonyStyle, which strips indentation — fine
     * for prose, useless for a snippet meant to be pasted into a nested array.
     */
    private function raw(string $text): void
    {
        $this->getOutput()->getOutput()->writeln($text);
    }

    private function closest(string $resource): ?string
    {
        $best = null;
        $distance = PHP_INT_MAX;

        foreach (SpecReader::resources() as $candidate) {
            $current = levenshtein(strtolower($resource), strtolower($candidate));

            if ($current < $distance) {
                $distance = $current;
                $best = $candidate;
            }
        }

        return $distance <= 3 ? $best : null;
    }

    /**
     * An existing create migration for the table is reused, so --force
     * regenerates in place instead of adding a second one.
     */
    private function migrationPath(MirrorBlueprint $blueprint): string
    {
        $existing = glob($this->packagePath('database/migrations/*_create_'.$blueprint->table().'_table.php')) ?: [];

        if ($existing !== []) {
            return str_replace('\\', '/', $existing[0]);
        }

        return $this->packagePath(
            'database/migrations/2026_04_20_'.$this->sequence().'_create_'.$blueprint->table().'_table.php'
        );
    }

    /**
     * Keep the 1000xx sequence the hand-written migrations use, continuing past
     * the highest one on disk so ordering stays stable.
     */
    private function sequence(): string
    {
        $highest = 100000;

        foreach (glob($this->packagePath('database/migrations/*.php')) ?: [] as $file) {
            if (preg_match('/_(\d{6})_create_/', basename($file), $matches)) {
                $highest = max($highest, (int) $matches[1]);
            }
        }

        return (string) ($highest + 1);
    }

    /**
     * The package root with forward slashes on every platform.
     *
     * realpath() returns backslashes on Windows, so anything that string-matches
     * a path has to normalise first — otherwise the root prefix never matches and
     * the command prints absolute paths.
     */
    private function packageRoot(): string
    {
        return str_replace('\\', '/', (string) realpath(__DIR__.'/../..'));
    }

    private function packagePath(string $relative): string
    {
        return $this->packageRoot().'/'.$relative;
    }

    private function relative(string $path): string
    {
        return ltrim(str_replace($this->packageRoot(), '', str_replace('\\', '/', $path)), '/');
    }
}
