<?php

namespace Rushing\Doctor;

/**
 * One consumer package's audit registration in a host doctor manifest. Carries the audit class to
 * resolve and run, an ordering hint (core-first), and the gate/advisory flag: a `gate` audit's
 * {@see DoctorStatus::Fail} turns the doctor command red, an advisory one renders Pass/Warn/Fail but
 * never fails the exit code.
 *
 * `$with` is the audit's constructor arguments, so one audit class can be registered once per subject
 * instead of being subclassed once per subject. `splicewire/laravel-beam`'s stub-migrations check is
 * the first: each package declares its own package and provider, where it used to ship a two-method
 * subclass naming them (make-surface 04). Anything that resolves a registration must pass them to the
 * container's `make($audit, $with)`, as {@see DoctorRunner} does, and must not treat two registrations of
 * one class as duplicates. With none, resolution is exactly what it was. `rushing/laravel-surgeon`'s
 * conformance sweep reads these registrations too, keyed and resolved by class alone, so it needs the
 * same change before a `$with` registration reaches it.
 */
class DoctorRegistration
{
    /**
     * @param  string  $package  the registering package's name (operator output only — the host never branches on it)
     * @param  class-string<DoctorAudit>  $audit  the audit to resolve from the container and run
     * @param  bool  $gate  whether a Fail from this audit blocks the exit code (default advisory)
     * @param  int  $order  lower runs first; core audits render first, consumers default to 100
     * @param  array<string, scalar|null>  $with  constructor arguments, by parameter name, for resolving $audit
     */
    public function __construct(
        public string $package,
        public string $audit,
        public bool $gate = false,
        public int $order = 100,
        public array $with = [],
    ) {}
}
