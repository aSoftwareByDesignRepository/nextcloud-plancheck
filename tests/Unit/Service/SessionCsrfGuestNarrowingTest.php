<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Tests\Unit\Service;

use OCA\PlanCheck\Controller\GuestController;
use OCA\PlanCheck\Exception\SessionCsrfException;
use OCA\PlanCheck\Middleware\SessionCsrfMiddleware;
use OCA\PlanCheck\Service\CsrfTokenValidator;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Pin: the old blanket `/guest/` exemption let a LOGGED-IN user's session
 * cookie ride guest POSTs without a requesttoken (session-cookie-authenticated
 * guestComment). Now: logged-in ⇒ token required on every mutating path;
 * anonymous (real guest portal) and Basic auth remain exempt by design.
 */
final class SessionCsrfGuestNarrowingTest extends TestCase {
	private function mw(?IUser $user, ?string $paramToken, string $authHeader = '', bool $tokenValid = false): SessionCsrfMiddleware {
		$req = $this->createMock(IRequest::class);
		$req->method('getMethod')->willReturn('POST');
		$req->method('getHeader')->willReturnCallback(fn($n) => $n === 'Authorization' ? $authHeader : ($n === 'requesttoken' ? ($paramToken ?? '') : ''));
		$req->method('getParam')->willReturnCallback(fn($n) => $n === 'requesttoken' ? $paramToken : null);
		$req->method('getPathInfo')->willReturn('/apps/plancheck/guest/api/cards/1/comments');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$csrf = $this->createMock(CsrfTokenValidator::class);
		$csrf->method('isValid')->willReturn($tokenValid);
		return new SessionCsrfMiddleware($req, $session, $csrf);
	}
	private function controller(): object {
		// Real instance (no constructor): a PHPUnit mock's generated class
		// name would fail the middleware's namespace prefix check.
		$ref = new \ReflectionClass(GuestController::class);
		return $ref->newInstanceWithoutConstructor();
	}

	public function testLoggedInGuestPostWithoutTokenIsRejected(): void {
		$mw = $this->mw($this->createMock(IUser::class), null);
		try {
			$mw->beforeController($this->controller(), 'guestComment');
			$this->fail('expected SessionCsrfException for logged-in session without requesttoken');
		} catch (SessionCsrfException) {
			$this->addToAssertionCount(1);
		}
		$resp = $mw->afterException($this->controller(), 'guestComment', new SessionCsrfException());
		$this->assertSame(412, $resp->getStatus());
	}

	public function testLoggedInGuestPostWithInvalidTokenIsRejected(): void {
		$mw = $this->mw($this->createMock(IUser::class), 'bogus');
		$this->expectException(SessionCsrfException::class);
		$mw->beforeController($this->controller(), 'guestComment');
	}

	public function testAnonymousGuestPostStillExempt(): void {
		$mw = $this->mw(null, null);
		$mw->beforeController($this->controller(), 'guestComment');
		$this->addToAssertionCount(1);
	}

	public function testBasicAuthExemptByDesign(): void {
		$mw = $this->mw($this->createMock(IUser::class), null, 'Basic abc');
		$mw->beforeController($this->controller(), 'guestComment');
		$this->addToAssertionCount(1);
	}

	public function testLoggedInWithValidTokenPasses(): void {
		$mw = $this->mw($this->createMock(IUser::class), 'good', '', true);
		$mw->beforeController($this->controller(), 'guestComment');
		$this->addToAssertionCount(1);
	}
}
