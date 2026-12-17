<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Controller;

use OCA\PlanCheck\Agent\AgentContext;
use OCA\PlanCheck\Agent\AgentException;
use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Service\OverviewService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * FM-OV-10 R0 agent tools — read-only overview reads over the exact same
 * read model as GET /api/overview (one read model, three transports).
 *
 * PublicPage is required: agent tokens never establish a session (NN-10),
 * so the framework login gate would 401 before the AgentAuthMiddleware
 * resolves the token. With PublicPage, uid() stays the sole auth gate —
 * armed AgentContext OR session user; anonymous still 401s.
 */
class AgentToolsController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly OverviewService $overview,
		private readonly AgentContext $agentContext,
		private readonly IUserSession $userSession,
		private readonly ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string
	{
		// Scoped agent tokens carry a verified uid — the middleware arms the
		// context only after token, seat and scope checks pass.
		if ($this->agentContext->isArmed()) {
			return (string)$this->agentContext->uid();
		}
		$sessionUid = $this->userSession->getUser()?->getUID() ?? $this->userId;
		if ($sessionUid === null || $sessionUid === '') {
			throw new AgentException('unauthenticated', 'Authentication required.', 401);
		}
		return $sessionUid;
	}

	/**
	 * plc_list_my_overview — the token owner's queue (or a named teammate's
	 * within shared boards; scope still governs, AC-3.2 semantics).
	 */
	#[PublicPage]
	#[NoAdminRequired]
	public function myOverview(): DataResponse
	{
		$uid = $this->uid();
		$p = OverviewController::parseParams(
			'my',
			$this->request->getParam('personUid'),
			$this->request->getParam('windowDays'),
			$this->request->getParam('boardId'),
		);
		$view = ($p['personUid'] !== null && $p['personUid'] !== '') ? 'person' : 'my';
		return new DataResponse(
			$this->overview->overview($uid, $view, $p['personUid'], $p['windowDays'], $p['boardId'])
		);
	}

	/**
	 * plc_list_board_rollup — per-board rollup over boards the token owner
	 * can open (view=boards).
	 */
	#[PublicPage]
	#[NoAdminRequired]
	public function boardRollup(): DataResponse
	{
		$uid = $this->uid();
		$p = OverviewController::parseParams(
			'boards',
			null,
			null,
			$this->request->getParam('boardId'),
		);
		return new DataResponse(
			$this->overview->overview($uid, 'boards', null, $p['windowDays'], $p['boardId'])
		);
	}
}
