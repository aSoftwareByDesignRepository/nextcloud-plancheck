<?php
/** Synced from _shared/agent-auth — do not edit app-side. */

declare(strict_types=1);

namespace OCA\PlanCheck\Tests\Unit\Agent;

use OCA\PlanCheck\Agent\AgentException;
use OCA\PlanCheck\Agent\AgentScopeChecker;
use PHPUnit\Framework\TestCase;

/**
 * Scope vocabulary is exact-match only — the checks an attacker would
 * probe first (wildcards, prefix tricks, case games) must all fail closed.
 */
class AgentScopeCheckerTest extends TestCase
{
	public function testValidFormatsAccepted(): void
	{
		$this->assertTrue(AgentScopeChecker::isValidFormat('plancheck:time_entries:read'));
		$this->assertTrue(AgentScopeChecker::isValidFormat('plancheck:invoices:write'));
		$this->assertTrue(AgentScopeChecker::isValidFormat('a1_b2:c3_d4:write'));
	}

	public function testInvalidFormatsRejected(): void
	{
		$cases = [
			'',
			'plancheck:time_entries',                 // missing action
			'plancheck:time_entries:read:extra',      // too many segments
			'plancheck:Time_Entries:READ',            // case games
			'plancheck:*:read',                       // wildcard resource
			'plancheck:time_entries:*',               // wildcard action
			'*:*:*',
			'plancheck:*',                            // app-wide wildcard
			'plancheck :time_entries:read',           // embedded space
			"plancheck:time_entries:read\n",          // control chars
			'plancheck:time-entries:read',            // dash not allowed
			'plancheck::read',                        // empty resource
			':time_entries:read',                      // empty app
			'plancheck:time_entries:delete',          // v1 action set is read|write only
		];
		foreach ($cases as $scope) {
			$this->assertFalse(
				AgentScopeChecker::isValidFormat($scope),
				"scope should be invalid: " . var_export($scope, true)
			);
		}
	}

	public function testPrefixGrantIsNotSatisfaction(): void
	{
		// granted scope that is a string-prefix of the requirement must NOT
		// satisfy — exact match is the whole security model.
		$this->assertFalse(
			AgentScopeChecker::satisfied(
				['plancheck:time_ent'],
				'plancheck:time_entries:write',
			)
		);
		$this->assertFalse(
			AgentScopeChecker::satisfied(
				['plancheck:time_entries:write_extra'],
				'plancheck:time_entries:write',
			)
		);
	}

	public function testReadDoesNotSatisfyWrite(): void
	{
		$granted = ['plancheck:time_entries:read'];
		$this->assertFalse(
			AgentScopeChecker::satisfied($granted, 'plancheck:time_entries:write'),
			'read scope must never satisfy a write requirement'
		);
		$this->assertTrue(AgentScopeChecker::satisfied($granted, 'plancheck:time_entries:read'));
	}

	public function testPrefixMatchIsNotSatisfaction(): void
	{
		$granted = ['plancheck:time_entr:write', 'plancheck:time_entries_extended:write'];
		$this->assertFalse(
			AgentScopeChecker::satisfied($granted, 'plancheck:time_entries:write'),
			'prefix/partial matches must not satisfy'
		);
	}

	public function testValidateGrantRequestDeduplicatesAndValidates(): void
	{
		$declared = ['plancheck:a:read', 'plancheck:b:write'];
		$grants = AgentScopeChecker::validateGrantRequest(
			['plancheck:a:read', ' plancheck:a:read ', 'plancheck:b:write'],
			$declared,
		);
		$this->assertSame(['plancheck:a:read', 'plancheck:b:write'], $grants);
	}

	public function testValidateGrantRequestRejectsUndeclared(): void
	{
		$this->expectException(AgentException::class);
		AgentScopeChecker::validateGrantRequest(
			['plancheck:secret:read'],
			['plancheck:a:read'],
		);
	}

	public function testValidateGrantRequestRejectsWildcard(): void
	{
		try {
			AgentScopeChecker::validateGrantRequest(['plancheck:*:read'], ['plancheck:a:read']);
			$this->fail('wildcard grant must throw');
		} catch (AgentException $e) {
			$this->assertSame('validation', $e->getErrorCode());
		}
	}

	public function testValidateGrantRequestRejectsEmpty(): void
	{
		try {
			AgentScopeChecker::validateGrantRequest(['  '], ['plancheck:a:read']);
			$this->fail('empty grant list must throw');
		} catch (AgentException $e) {
			$this->assertSame('validation', $e->getErrorCode());
		}
	}

	public function testValidateGrantRequestRejectsNonString(): void
	{
		try {
			AgentScopeChecker::validateGrantRequest([['nested']], ['plancheck:a:read']);
			$this->fail('non-string scope must throw');
		} catch (AgentException $e) {
			$this->assertSame('validation', $e->getErrorCode());
		}
	}
}
