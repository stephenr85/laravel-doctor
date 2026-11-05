<?php

use Illuminate\Filesystem\Filesystem;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorRegistration;
use Rushing\Doctor\DoctorRunner;
use Rushing\Doctor\Finding;

/**
 * `doctor:make:audit` writes into a composer root it reads, so every case builds one in a fresh temp
 * directory: a package (for --package-path) or an app (the default target, via the app's base path).
 * The beam-manifest branch of the printed line needs splicewire/laravel-beam installed, which this
 * package cannot require; it is proved at a beam host, not here.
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
