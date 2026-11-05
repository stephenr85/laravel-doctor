<?php

use Rushing\Doctor\AuditError;
use Rushing\Doctor\DoctorAudit;
use Rushing\Doctor\DoctorRegistration;
use Rushing\Doctor\DoctorRunner;
use Rushing\Doctor\Finding;

/**
 * make-surface 04: one audit class registered once per subject, with its constructor arguments on the
 * registration, instead of a subclass per subject. The runner passes `$with` to the container.
 */
class SubjectNamingAudit implements DoctorAudit
{
    public function __construct(private string $subject, private string $owner = 'nobody') {}

    public function run(): array
    {
        return [Finding::pass("named ({$this->subject})", "{$this->subject} is owned by {$this->owner}")];
    }
}

it('resolves each registration of one audit class with its own constructor arguments', function () {
    $report = app(DoctorRunner::class)->run([
        new DoctorRegistration('acme/one', SubjectNamingAudit::class, with: ['subject' => 'one', 'owner' => 'Acme\\One']),
        new DoctorRegistration('acme/two', SubjectNamingAudit::class, with: ['subject' => 'two']),
    ]);

    expect(array_map(fn (Finding $f): string => $f->check.': '.$f->detail, $report->findings))->toBe([
        'named (one): one is owned by Acme\\One',
        'named (two): two is owned by nobody',
    ]);
});

it('defaults to no arguments, so a registration without them resolves as before', function () {
    expect((new DoctorRegistration('acme/one', SubjectNamingAudit::class))->with)->toBe([]);
});

it('reports an audit whose required argument is missing as a resolve error, not a crash', function () {
    $report = app(DoctorRunner::class)->run([
        new DoctorRegistration('acme/one', SubjectNamingAudit::class),
    ]);

    expect($report->findings)->toHaveCount(1)
        ->and($report->findings[0]->check)->toBe(AuditError::CHECK_RESOLVE);
});
