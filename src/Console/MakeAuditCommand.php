<?php

namespace Rushing\Doctor\Console;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorRegistration;

/**
 * `doctor:make:audit {name}` mints a {@see DoctorAudit}: the audit class, its test, and the line that
 * registers it. The line is printed, not written, because it belongs in a provider this command must
 * not edit.
 *
 * ## Why here, on Laravel's GeneratorCommand
 * The family's other generators ride `splicewire/laravel-beam`'s `ParticleGeneratorCommand`. A
 * `rushing/*` package cannot depend on beam, so this one extends the framework's chassis directly and
 * takes the bare rushing prefix, as `surgeon:` and `popcorn:` do. Emission is text: nothing here needs
 * beam (or surgeon, for `--suggests-operations`) installed to write the files.
 *
 * ## Where it writes
 * The target is a composer root, the app by default or `--package-path`, and its composer.json decides
 * the rest, so a package is written the way the package is laid out rather than the way an app is:
 *  - the class goes under `Doctor\` in its PSR-4 namespace (107 of the family's 154 audit classes sit
 *    in `src/Doctor/`, measured 2026-11-05);
 *  - the test goes under a directory its phpunit.xml collects, in the runner it declares: Pest when it
 *    requires `pestphp/pest`, else PHPUnit (16 family packages are PHPUnit-only). An emitted test the
 *    suite never collects would be green by not running;
 *  - the check is `<package>.<audit>`, the dotted shape 79 of the family's 94 `CHECK` constants use.
 *
 * ## The register line
 * `splicewire:beam:doctor` aggregates every audit registered into beam's `BeamDoctorManifest`. When that
 * class exists here, the printed line registers into it, behind the `bound()` guard a package uses.
 * Otherwise the line is the {@see DoctorRegistration} a package's own doctor command lists, or, when the
 * audit needs surgeon's interface and the root may not load it, the statement that adds it to that list
 * conditionally ({@see self::registrationSnippet()}).
 */
class MakeAuditCommand extends GeneratorCommand
{
    private const BEAM_MANIFEST = 'Splicewire\\Beam\\Doctor\\BeamDoctorManifest';

    private const SUGGESTS_OPERATIONS = 'Rushing\\Surgeon\\Operation\\SuggestsOperations';

    protected $signature = 'doctor:make:audit
        {name : The audit class, e.g. PublishGateCoverage (an Audit suffix is added when absent)}
        {--package-path= : Write into this package root instead of the app; its composer.json names the namespace}
        {--suggests-operations : Also implement rushing/laravel-surgeon\'s SuggestsOperations, pairing each finding with its fix}
        {--force : Overwrite an existing audit and test}';

    protected $description = 'Scaffold a doctor audit (Rushing\Doctor\DoctorAudit), its test, and the line that registers it.';

    protected $type = 'Doctor audit';

    /**
     * @var array{root: string, package: string, namespace: string, source: string, testsNamespace: string, testsDir: string, pest: bool, composer: array<string, mixed>}
     */
    private array $target;

    public function handle(): int
    {
        $target = $this->resolveTarget();

        if ($target === null) {
            return self::FAILURE;
        }

        $this->target = $target;

        if ($this->option('suggests-operations') && ! $this->targetRequires('rushing/laravel-surgeon', dev: true)) {
            $this->components->warn(
                $target['package'].' does not require rushing/laravel-surgeon. The audit is written anyway, but PHP '
                .'resolves an interface when the class is declared, so it cannot load until surgeon is required.',
            );
        }

        if (parent::handle() === false) {
            return self::FAILURE;
        }

        $audit = $this->qualifyClass($this->getNameInput());

        $this->writeTest($audit);
        $this->printRegistration($audit);

        return self::SUCCESS;
    }

    protected function getStub(): string
    {
        return $this->resolveStubPath($this->option('suggests-operations')
            ? 'stubs/doctor-audit.suggests-operations.stub'
            : 'stubs/doctor-audit.stub');
    }

    protected function getNameInput(): string
    {
        $name = parent::getNameInput();

        return Str::endsWith($name, 'Audit') ? $name : $name.'Audit';
    }

    protected function rootNamespace(): string
    {
        return $this->target['namespace'];
    }

    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\\Doctor';
    }

    protected function getPath($name): string
    {
        $relative = Str::replaceFirst($this->rootNamespace(), '', $name);

        return $this->target['source'].'/'.str_replace('\\', '/', $relative).'.php';
    }

    protected function buildClass($name): string
    {
        return str_replace(
            ['{{ check }}', '{{ empty }}'],
            [$this->checkName($name), 'Nothing here to check: replace this with the population that came back empty.'],
            parent::buildClass($name),
        );
    }

    /**
     * The package stub, unless the host has published its own at the same relative path under its base
     * path, the framework's convention for customizing a generator's stubs.
     */
    protected function resolveStubPath(string $stub): string
    {
        $custom = $this->laravel->basePath(trim($stub, '/'));

        return file_exists($custom) ? $custom : dirname(__DIR__, 2).'/'.trim($stub, '/');
    }

    /**
     * @return array{root: string, package: string, namespace: string, source: string, testsNamespace: string, testsDir: string, pest: bool, composer: array<string, mixed>}|null
     */
    private function resolveTarget(): ?array
    {
        $option = $this->option('package-path');

        if (is_string($option) && $option !== '') {
            $root = str_starts_with($option, '/') ? $option : getcwd().'/'.$option;

            if (! is_dir($root)) {
                $this->components->error("--package-path [{$option}] is not a directory.");

                return null;
            }
        } else {
            $root = $this->laravel->basePath();
        }

        $root = rtrim(realpath($root) ?: $root, '/');
        $composer = is_file($root.'/composer.json') ? json_decode((string) file_get_contents($root.'/composer.json'), true) : null;

        if (! is_array($composer)) {
            $this->components->error("No readable composer.json at [{$root}]; its autoload decides where the audit goes. Pass --package-path to target a package.");

            return null;
        }

        $autoload = $this->psr4($composer['autoload']['psr-4'] ?? [], ['src', 'app']);

        if ($autoload === null) {
            $this->components->error("The composer.json at [{$root}] declares no PSR-4 autoload namespace to place the audit in.");

            return null;
        }

        [$namespace, $source] = $autoload;
        $tests = $this->psr4($composer['autoload-dev']['psr-4'] ?? [], ['tests']);
        $pest = isset($composer['require-dev']['pestphp/pest']) || isset($composer['require']['pestphp/pest']);

        return [
            'root' => $root,
            'package' => is_string($composer['name'] ?? null) ? $composer['name'] : basename($root),
            'namespace' => $namespace,
            'source' => $root.'/'.$source,
            'testsNamespace' => $tests[0] ?? $namespace.'Tests\\',
            'testsDir' => $this->testDirectory($root),
            'pest' => $pest,
            'composer' => $composer,
        ];
    }

    /**
     * The PSR-4 mapping whose directory is one of $preferred, else the first one: `[namespace, dir]`, the
     * namespace ending in `\` and the dir without a trailing slash.
     *
     * @param  array<string, string|list<string>>  $mappings
     * @param  list<string>  $preferred
     * @return array{0: string, 1: string}|null
     */
    private function psr4(mixed $mappings, array $preferred): ?array
    {
        if (! is_array($mappings) || $mappings === []) {
            return null;
        }

        $normalized = [];

        foreach ($mappings as $namespace => $dirs) {
            $dir = trim((string) (is_array($dirs) ? ($dirs[0] ?? '') : $dirs), '/');
            $normalized[] = [rtrim((string) $namespace, '\\').'\\', str_starts_with($dir, './') ? substr($dir, 2) : $dir];
        }

        foreach ($normalized as $mapping) {
            if (in_array($mapping[1], $preferred, true)) {
                return $mapping;
            }
        }

        return $normalized[0];
    }

    /**
     * Where the test goes, relative to the root: under `tests/Doctor` when the suite collects all of
     * `tests`, else under its Feature directory, else under the first directory it collects.
     */
    private function testDirectory(string $root): string
    {
        foreach (['phpunit.xml', 'phpunit.xml.dist'] as $file) {
            if (! is_file($root.'/'.$file)) {
                continue;
            }

            $xml = (string) file_get_contents($root.'/'.$file);
            $suites = preg_match('#<testsuites>(.*?)</testsuites>#s', $xml, $block) ? $block[1] : '';
            preg_match_all('#<directory[^>]*>\s*([^<]+?)\s*</directory>#', $suites, $matches);

            $dirs = array_map(fn (string $dir): string => trim(Str::after($dir, './'), '/'), $matches[1]);

            if (in_array('tests', $dirs, true)) {
                return 'tests/Doctor';
            }

            if (in_array('tests/Feature', $dirs, true)) {
                return 'tests/Feature/Doctor';
            }

            if ($dirs !== []) {
                return $dirs[0].'/Doctor';
            }
        }

        return 'tests/Doctor';
    }

    private function writeTest(string $audit): void
    {
        $relative = Str::replaceFirst($this->rootNamespace(), '', $audit);
        $relative = Str::startsWith($relative, 'Doctor\\') ? Str::after($relative, 'Doctor\\') : $relative;
        $path = $this->target['testsDir'].'/'.str_replace('\\', '/', $relative).'Test.php';
        $absolute = $this->target['root'].'/'.$path;

        if ($this->files->exists($absolute) && ! $this->option('force')) {
            $this->components->twoColumnDetail($path, '<fg=yellow>exists, kept</>');

            return;
        }

        $testsDirInTests = Str::after($this->target['testsDir'], 'tests');
        $namespace = rtrim($this->target['testsNamespace'].str_replace('/', '\\', trim($testsDirInTests, '/')), '\\');
        $subNamespace = trim(str_replace('/', '\\', dirname(str_replace('\\', '/', $relative))), '.\\');
        $namespace = $subNamespace === '' ? $namespace : $namespace.'\\'.$subNamespace;

        $stub = $this->files->get($this->resolveStubPath($this->target['pest']
            ? 'stubs/doctor-audit-test.pest.stub'
            : 'stubs/doctor-audit-test.phpunit.stub'));

        $this->makeDirectory($absolute);
        $this->files->put($absolute, $this->sortImports(str_replace(
            ['{{ namespace }}', '{{ audit }}', '{{ class }}', '{{ test }}'],
            [$namespace, $audit, class_basename($audit), class_basename($audit).'Test'],
            $stub,
        )));

        $this->components->twoColumnDetail($path, '<fg=green>created</>');
    }

    private function printRegistration(string $audit): void
    {
        $snippet = self::registrationSnippet(
            $audit,
            $this->target['package'],
            beam: class_exists(self::BEAM_MANIFEST),
            inPackage: is_string($this->option('package-path')) && $this->option('package-path') !== '',
            guardSurgeon: $this->option('suggests-operations') && ! $this->targetRequires('rushing/laravel-surgeon', dev: false),
        );

        $this->newLine();
        $this->components->info($snippet['intro']);

        foreach ($snippet['lines'] as $line) {
            $this->line($line === '' ? '' : '    '.$line);
        }

        $this->newLine();
        $this->line('    It is advisory by default. Pass gate: true only for a declaration error its author could fix without');
        $this->line('    knowing the host (rushing/laravel-doctor docs/agents/gate-or-advisory.convention.md).');
    }

    /**
     * The register snippet this command prints, and the place it is pasted, each form PHP in that place:
     *  - `boot`: beam installed. A statement for a provider's boot(), behind `bound()` in a package.
     *  - `array`: no beam. An entry of the registrations array a doctor command passes to
     *    {@see \Rushing\Doctor\DoctorRunner::run()}, the shape the family's doctor commands write.
     *  - `list`: no beam, and the audit needs surgeon's interface that this root may not load. One audit
     *    is added conditionally, so it is a statement where the command builds `$registrations`, not an
     *    entry: an `if` cannot sit inside an array literal, and an entry's trailing comma is not a statement
     *    (make-surface 04 amend, codex REVISE).
     *
     * @return array{intro: string, lines: list<string>, place: 'boot'|'array'|'list'}
     */
    public static function registrationSnippet(string $audit, string $package, bool $beam, bool $inPackage, bool $guardSurgeon): array
    {
        $short = class_basename($audit);
        $guards = [];
        $imports = [$audit];

        if ($beam) {
            $imports[] = self::BEAM_MANIFEST;
            $call = "\$this->app->make(BeamDoctorManifest::class)->register('{$package}', {$short}::class);";

            if ($inPackage) {
                $guards[] = '$this->app->bound(BeamDoctorManifest::class)';
            }

            $intro = 'Register it from a provider\'s boot(); splicewire:beam:doctor runs what is registered:';
            $place = 'boot';
        } elseif ($guardSurgeon) {
            $imports[] = DoctorRegistration::class;
            $call = "\$registrations[] = new DoctorRegistration('{$package}', {$short}::class);";
            $intro = 'Add it where your doctor command builds the $registrations it passes to DoctorRunner::run():';
            $place = 'list';
        } else {
            $imports[] = DoctorRegistration::class;
            $call = "new DoctorRegistration('{$package}', {$short}::class),";
            $intro = 'Add it to the registrations your doctor command runs:';
            $place = 'array';
        }

        if ($guardSurgeon) {
            $imports[] = self::SUGGESTS_OPERATIONS;
            $guards[] = 'interface_exists(SuggestsOperations::class)';
        }

        sort($imports);

        $lines = array_map(fn (string $import): string => "use {$import};", $imports);
        $lines[] = '';

        if ($guards === []) {
            $lines[] = $call;
        } else {
            $lines[] = 'if ('.implode(' && ', $guards).') {';
            $lines[] = '    '.$call;
            $lines[] = '}';
        }

        return ['intro' => $intro, 'lines' => $lines, 'place' => $place];
    }

    /**
     * `<package>.<audit>`: the composer package name without its vendor or `laravel-` prefix, then the
     * audit's base name without `Audit`, kebab-cased.
     */
    private function checkName(string $audit): string
    {
        $package = Str::after($this->target['package'], '/');
        $package = Str::startsWith($package, 'laravel-') ? Str::after($package, 'laravel-') : $package;

        return $package.'.'.Str::kebab(Str::replaceLast('Audit', '', class_basename($audit)));
    }

    private function targetRequires(string $package, bool $dev): bool
    {
        $composer = $this->target['composer'];

        return isset($composer['require'][$package]) || ($dev && isset($composer['require-dev'][$package]));
    }
}
