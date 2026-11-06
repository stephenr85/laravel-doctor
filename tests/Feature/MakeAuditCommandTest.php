<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Rushing\Doctor\Console\MakeAuditCommand;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorRegistration;
use Rushing\Doctor\DoctorRunner;
use Rushing\Doctor\Finding;

/**
 * `doctor:make:audit` writes into a composer root it reads, so every case builds one in a fresh temp
 * directory: a package (for --package-path) or an app (the default target, via the app's base path).
 * The beam-manifest branch of the printed line needs splicewire/laravel-beam installed, which this
 * package cannot require, so it is printed at a beam host. Its text is checked here through
 * `MakeAuditCommand::registrationSnippet()`, which every printed form comes from.
 */
function makeAuditRoot(array $composer, ?string $phpunitDirs = '<directory>tests</directory>'): string
{
    $root = sys_get_temp_dir().'/doctor-make-audit-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    file_put_contents($root.'/composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    if ($phpunitDirs !== null) {
        file_put_contents($root.'/phpunit.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit>
                <testsuites>
                    <testsuite name="Suite">
                        {$phpunitDirs}
                    </testsuite>
                </testsuites>
                <source>
                    <include>
                        <directory>src</directory>
                    </include>
                </source>
            </phpunit>
            XML);
    }

    $GLOBALS['doctorMakeAuditRoots'][] = $root;

    return $root;
}

function pestPackage(array $require = []): string
{
    return makeAuditRoot([
        'name' => 'acme/laravel-widgets',
        'require' => $require,
        'require-dev' => ['pestphp/pest' => '^3.0'],
        'autoload' => ['psr-4' => ['Acme\\Widgets\\Database\\Factories\\' => 'database/factories/', 'Acme\\Widgets\\' => 'src/']],
        'autoload-dev' => ['psr-4' => ['Acme\\Widgets\\Tests\\' => 'tests/']],
    ]);
}

/** Parse the file as PHP, which a template that emits broken source fails. */
function parses(string $path): bool
{
    token_get_all((string) file_get_contents($path), TOKEN_PARSE);

    return true;
}

/** The longest line, in characters: emitted source stays inside the estate's comment width. */
function widest(string $path): int
{
    return max(array_map('mb_strlen', explode("\n", (string) file_get_contents($path))));
}

beforeEach(function () {
    $GLOBALS['doctorMakeAuditRoots'] = [];
});

afterEach(function () {
    foreach ($GLOBALS['doctorMakeAuditRoots'] as $root) {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('writes the audit under Doctor in the package namespace, a Pest test, and the registration line', function () {
    $root = pestPackage();

    $this->artisan('doctor:make:audit', ['name' => 'PublishGateCoverage', '--package-path' => $root])
        ->expectsOutputToContain('new DoctorRegistration(\'acme/laravel-widgets\', PublishGateCoverageAudit::class),')
        ->expectsOutputToContain('use Acme\\Widgets\\Doctor\\PublishGateCoverageAudit;')
        ->assertExitCode(0);

    $audit = $root.'/src/Doctor/PublishGateCoverageAudit.php';
    $test = $root.'/tests/Doctor/PublishGateCoverageAuditTest.php';

    expect($audit)->toBeFile()
        ->and(file_get_contents($audit))
        ->toContain('namespace Acme\\Widgets\\Doctor;')
        ->toContain('class PublishGateCoverageAudit implements DoctorAudit')
        ->toContain("public const CHECK = 'widgets.publish-gate-coverage';")
        ->and(parses($audit))->toBeTrue()
        ->and(widest($audit))->toBeLessThanOrEqual(110)
        ->and($test)->toBeFile()
        ->and(file_get_contents($test))
        ->toContain('use Acme\\Widgets\\Doctor\\PublishGateCoverageAudit;')
        ->toContain("it('reports every finding under its own check'")
        ->not->toContain('{{')
        ->and(parses($test))->toBeTrue()
        ->and(widest($test))->toBeLessThanOrEqual(110);
});

it('emits an audit that loads, keeps the contract, and reports its empty population as inconclusive', function () {
    $root = pestPackage();

    $this->artisan('doctor:make:audit', ['name' => 'LoadsCleanly', '--package-path' => $root])->assertExitCode(0);

    require $root.'/src/Doctor/LoadsCleanlyAudit.php';
    $class = 'Acme\\Widgets\\Doctor\\LoadsCleanlyAudit';

    $findings = (new $class)->run();

    expect(new $class)->toBeInstanceOf(DoctorAudit::class)
        ->and($findings)->toHaveCount(1)
        ->and($findings[0])->toBeInstanceOf(Finding::class)
        ->and($findings[0]->check)->toBe('widgets.loads-cleanly')
        ->and($findings[0]->conclusive)->toBeFalse();
});

it('emits an audit the shared runner resolves and runs from a registration', function () {
    $root = pestPackage();

    $this->artisan('doctor:make:audit', ['name' => 'RunnerResolves', '--package-path' => $root])->assertExitCode(0);

    require $root.'/src/Doctor/RunnerResolvesAudit.php';

    $report = app(DoctorRunner::class)->run([
        new DoctorRegistration('acme/laravel-widgets', 'Acme\\Widgets\\Doctor\\RunnerResolvesAudit'),
    ]);

    expect($report->findings)->toHaveCount(1)
        ->and($report->findings[0]->check)->toBe('widgets.runner-resolves')
        ->and($report->inconclusive())->toHaveCount(1);
});

it('writes a PHPUnit test, under a directory the suite collects, for a package that does not declare Pest', function () {
    $root = makeAuditRoot([
        'name' => 'acme/laravel-gadgets',
        'require-dev' => ['phpunit/phpunit' => '^11.0'],
        'autoload' => ['psr-4' => ['Acme\\Gadgets\\' => 'src/']],
        'autoload-dev' => ['psr-4' => ['Acme\\Gadgets\\Tests\\' => 'tests/']],
    ], '<directory>tests/Feature</directory>');

    $this->artisan('doctor:make:audit', ['name' => 'Billing/RefundWindow', '--package-path' => $root])->assertExitCode(0);

    $audit = $root.'/src/Doctor/Billing/RefundWindowAudit.php';
    $test = $root.'/tests/Feature/Doctor/Billing/RefundWindowAuditTest.php';

    expect(file_get_contents($audit))->toContain('namespace Acme\\Gadgets\\Doctor\\Billing;')
        ->toContain("public const CHECK = 'gadgets.refund-window';")
        ->and(file_get_contents($test))
        ->toContain('namespace Acme\\Gadgets\\Tests\\Feature\\Doctor\\Billing;')
        ->toContain('class RefundWindowAuditTest extends TestCase')
        ->toContain('use Acme\\Gadgets\\Doctor\\Billing\\RefundWindowAudit;')
        ->not->toContain("it('")
        ->and(parses($test))->toBeTrue();
});

it('targets the app when no package path is given, and registers without the package guard', function () {
    $root = makeAuditRoot([
        'name' => 'acme/shop',
        'require-dev' => ['pestphp/pest' => '^3.0'],
        'autoload' => ['psr-4' => ['App\\' => 'app/', 'Database\\Seeders\\' => 'database/seeders/']],
        'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
    ], '<directory>tests/Unit</directory><directory>tests/Feature</directory>');

    $this->app->setBasePath($root);

    $this->artisan('doctor:make:audit', ['name' => 'CheckoutReadiness'])
        ->expectsOutputToContain("new DoctorRegistration('acme/shop', CheckoutReadinessAudit::class),")
        ->assertExitCode(0);

    expect(file_get_contents($root.'/app/Doctor/CheckoutReadinessAudit.php'))
        ->toContain('namespace App\\Doctor;')
        ->toContain("public const CHECK = 'shop.checkout-readiness';")
        ->and($root.'/tests/Feature/Doctor/CheckoutReadinessAuditTest.php')->toBeFile();
});

it('does not double the Audit suffix', function () {
    $root = pestPackage();

    $this->artisan('doctor:make:audit', ['name' => 'NavHrefResolvesAudit', '--package-path' => $root])->assertExitCode(0);

    expect($root.'/src/Doctor/NavHrefResolvesAudit.php')->toBeFile()
        ->and($root.'/src/Doctor/NavHrefResolvesAuditAudit.php')->not->toBeFile();
});

it('refuses with a failing exit to overwrite an existing audit, and overwrites it under --force', function () {
    $root = pestPackage();
    $audit = $root.'/src/Doctor/KeptAudit.php';

    $this->artisan('doctor:make:audit', ['name' => 'Kept', '--package-path' => $root])->assertExitCode(0);
    file_put_contents($audit, '<?php // edited by its author');

    $this->artisan('doctor:make:audit', ['name' => 'Kept', '--package-path' => $root])
        ->expectsOutputToContain('Doctor audit already exists.')
        ->assertExitCode(1);

    expect(file_get_contents($audit))->toBe('<?php // edited by its author');

    $this->artisan('doctor:make:audit', ['name' => 'Kept', '--package-path' => $root, '--force' => true])->assertExitCode(0);

    expect(file_get_contents($audit))->toContain('class KeptAudit implements DoctorAudit');
});

it('keeps an existing test rather than overwrite what its author filled in', function () {
    $root = pestPackage();
    $test = $root.'/tests/Doctor/FilledInAuditTest.php';
    mkdir(dirname($test), 0777, true);
    file_put_contents($test, '<?php // the author\'s cases');

    $this->artisan('doctor:make:audit', ['name' => 'FilledIn', '--package-path' => $root])
        ->expectsOutputToContain('exists, kept')
        ->assertExitCode(0);

    expect(file_get_contents($test))->toBe('<?php // the author\'s cases');
});

it('pairs each finding with its fix under --suggests-operations, and guards a package that lacks surgeon', function () {
    $root = pestPackage();

    $this->artisan('doctor:make:audit', ['name' => 'FixableDrift', '--package-path' => $root, '--suggests-operations' => true])
        ->expectsOutputToContain('does not require rushing/laravel-surgeon')
        ->expectsOutputToContain('if (interface_exists(SuggestsOperations::class)) {')
        ->assertExitCode(0);

    $audit = $root.'/src/Doctor/FixableDriftAudit.php';

    expect(file_get_contents($audit))
        ->toContain('class FixableDriftAudit implements DoctorAudit, SuggestsOperations')
        ->toContain('use Rushing\\Surgeon\\Operation\\SuggestsOperations;')
        ->toContain('public function suggestOperations(): array')
        ->toContain('return array_map(fn (FixableFinding $f): Finding => $f->finding, $this->suggestOperations());')
        ->and(parses($audit))->toBeTrue()
        ->and(widest($audit))->toBeLessThanOrEqual(110);
});

it('drops the surgeon guard when the package requires surgeon at runtime', function () {
    $root = pestPackage(['rushing/laravel-surgeon' => 'dev-main']);

    $this->artisan('doctor:make:audit', ['name' => 'Required', '--package-path' => $root, '--suggests-operations' => true])
        ->doesntExpectOutputToContain('does not require rushing/laravel-surgeon')
        ->doesntExpectOutputToContain('interface_exists(')
        ->assertExitCode(0);
});

/**
 * The register snippet a run printed, with the print indent removed: from its first `use` line to the
 * advisory note that follows it. Independent of the intro text, so it reads any version's output.
 *
 * @return list<string>
 */
function printedSnippet(string $output): array
{
    $lines = explode("\n", str_replace("\r", '', $output));
    $start = $end = null;

    foreach ($lines as $i => $line) {
        if ($start === null && str_starts_with($line, '    use ')) {
            $start = $i;
        }
        if ($start !== null && str_contains($line, 'It is advisory by default')) {
            $end = $i;
            break;
        }
    }

    expect($start)->not->toBeNull()->and($end)->not->toBeNull();

    $snippet = array_map(fn (string $line): string => (string) preg_replace('/^ {4}/', '', $line), array_slice($lines, $start, $end - $start));

    while ($snippet !== [] && trim((string) end($snippet)) === '') {
        array_pop($snippet);
    }

    return $snippet;
}

/** @return array{list<string>, list<string>} a snippet's `use` imports, and the code under them */
function snippetParts(array $snippet): array
{
    return [
        array_values(array_filter($snippet, fn (string $line): bool => str_starts_with($line, 'use '))),
        array_values(array_filter($snippet, fn (string $line): bool => ! str_starts_with($line, 'use ') && trim($line) !== '')),
    ];
}

/**
 * Parse a snippet, whole, in the place its instructions name, and throw a ParseError if it is not PHP there:
 *  - `boot`: a provider's boot() (the beam forms);
 *  - `array`: an entry of the registrations array a doctor command passes to DoctorRunner::run();
 *  - `list`: a statement where that command builds `$registrations` before passing it on.
 */
function parsesIn(string $place, array $snippet): bool
{
    [$uses, $code] = snippetParts($snippet);
    $body = implode("\n", $code);
    $method = match ($place) {
        'boot' => "    public function boot(): void\n    {\n{$body}\n    }",
        'array' => "    public function handle(\$runner): void\n    {\n        \$runner->run([\n{$body}\n        ]);\n    }",
        'list' => "    public function handle(\$runner): void\n    {\n        \$registrations = [];\n{$body}\n        \$runner->run(\$registrations);\n    }",
    };

    token_get_all("<?php\n".implode("\n", $uses)."\n\nfinal class SnippetHost\n{\n{$method}\n}\n", TOKEN_PARSE);

    return true;
}

/**
 * Run a printed `list` snippet in a fresh PHP process against this package's autoloader, with surgeon's
 * interface defined or not, and report what it registered: `<count>:<audit,...>`. A fresh process, because
 * an interface declared here could not be undeclared for the next case.
 */
function runListSnippet(array $snippet, bool $surgeonInterface): string
{
    [$uses, $code] = snippetParts($snippet);
    $define = <<<'PHP'
        eval('namespace Rushing\Surgeon\Operation; interface SuggestsOperations {}');
        PHP;
    $file = sys_get_temp_dir().'/doctor-make-audit-run-'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($file, "<?php\n".implode("\n", $uses)."\n"
        .'require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\n"
        .($surgeonInterface ? $define."\n" : '')
        ."\$registrations = [];\n".implode("\n", $code)."\n"
        ."echo count(\$registrations), ':', implode(',', array_map(fn (\$r) => \$r->audit, \$registrations));\n");

    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' 2>&1', $out, $rc);
    unlink($file);

    return trim(implode("\n", $out)).($rc === 0 ? '' : " [exit {$rc}]");
}

it('prints the surgeon-guarded registration as one valid statement where the doctor command builds its list', function () {
    $root = pestPackage();

    Artisan::call('doctor:make:audit', ['name' => 'GuardedPaste', '--package-path' => $root, '--suggests-operations' => true]);
    $snippet = printedSnippet(Artisan::output());

    // make-surface 04 amend (codex REVISE): this form used to be the array entry `new DoctorRegistration(…),`
    // inside `if (interface_exists(…)) { … }`, which is PHP neither as a statement nor inside the array.
    expect(implode("\n", $snippet))->toContain('if (interface_exists(SuggestsOperations::class)) {')
        ->and(parsesIn('list', $snippet))->toBeTrue();
});

it('registers the guarded audit only where surgeon\'s interface exists', function () {
    $root = pestPackage();

    Artisan::call('doctor:make:audit', ['name' => 'GuardedPaste', '--package-path' => $root, '--suggests-operations' => true]);
    $snippet = printedSnippet(Artisan::output());

    expect(runListSnippet($snippet, surgeonInterface: false))->toBe('0:')
        ->and(runListSnippet($snippet, surgeonInterface: true))->toBe('1:Acme\\Widgets\\Doctor\\GuardedPasteAudit');
});

it('prints the plain registration as an entry valid inside the registrations array, unchanged', function () {
    $root = pestPackage();

    Artisan::call('doctor:make:audit', ['name' => 'PlainEntry', '--package-path' => $root]);
    $snippet = printedSnippet(Artisan::output());

    expect($snippet)->toBe([
        'use Acme\\Widgets\\Doctor\\PlainEntryAudit;',
        'use Rushing\\Doctor\\DoctorRegistration;',
        '',
        "new DoctorRegistration('acme/laravel-widgets', PlainEntryAudit::class),",
    ])->and(parsesIn('array', $snippet))->toBeTrue();
});

it('prints every beam form as a valid boot() statement, unchanged', function (bool $inPackage, bool $guardSurgeon, array $expected) {
    $snippet = MakeAuditCommand::registrationSnippet('Acme\\Widgets\\Doctor\\WidgetAudit', 'acme/laravel-widgets', beam: true, inPackage: $inPackage, guardSurgeon: $guardSurgeon);

    expect($snippet['place'])->toBe('boot')
        ->and($snippet['intro'])->toBe('Register it from a provider\'s boot(); splicewire:beam:doctor runs what is registered:')
        ->and($snippet['lines'])->toBe($expected)
        ->and(parsesIn('boot', $snippet['lines']))->toBeTrue();
})->with([
    'app' => [false, false, [
        'use Acme\\Widgets\\Doctor\\WidgetAudit;',
        'use Splicewire\\Beam\\Doctor\\BeamDoctorManifest;',
        '',
        "\$this->app->make(BeamDoctorManifest::class)->register('acme/laravel-widgets', WidgetAudit::class);",
    ]],
    'package' => [true, false, [
        'use Acme\\Widgets\\Doctor\\WidgetAudit;',
        'use Splicewire\\Beam\\Doctor\\BeamDoctorManifest;',
        '',
        'if ($this->app->bound(BeamDoctorManifest::class)) {',
        "    \$this->app->make(BeamDoctorManifest::class)->register('acme/laravel-widgets', WidgetAudit::class);",
        '}',
    ]],
    'package, surgeon guard' => [true, true, [
        'use Acme\\Widgets\\Doctor\\WidgetAudit;',
        'use Rushing\\Surgeon\\Operation\\SuggestsOperations;',
        'use Splicewire\\Beam\\Doctor\\BeamDoctorManifest;',
        '',
        'if ($this->app->bound(BeamDoctorManifest::class) && interface_exists(SuggestsOperations::class)) {',
        "    \$this->app->make(BeamDoctorManifest::class)->register('acme/laravel-widgets', WidgetAudit::class);",
        '}',
    ]],
]);

it('refuses a package path that is not a directory, or has no composer.json to read', function () {
    $this->artisan('doctor:make:audit', ['name' => 'Nowhere', '--package-path' => sys_get_temp_dir().'/doctor-make-audit-absent-'.bin2hex(random_bytes(4))])
        ->expectsOutputToContain('is not a directory')
        ->assertExitCode(1);

    $empty = sys_get_temp_dir().'/doctor-make-audit-'.bin2hex(random_bytes(6));
    mkdir($empty);
    $GLOBALS['doctorMakeAuditRoots'][] = $empty;

    $this->artisan('doctor:make:audit', ['name' => 'Nowhere', '--package-path' => $empty])
        ->expectsOutputToContain('No readable composer.json')
        ->assertExitCode(1);
});
