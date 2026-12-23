<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\{OverviewService,PermissionService};
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * GET /api/overview (FM-OV-01) — read-only, permission-scoped via
 * PermissionService (NN-OV-10: no licence check on the web overview).
 * requireUid() is the transport seam: session user today; an armed
 * AgentContext (FM-OV-10) consults first here when that slice lands.
 */
#[NoAdminRequired]
class OverviewController extends Controller { use ApiTrait;
	public function __construct(
		IRequest $r,
		private readonly PermissionService $perms,
		private readonly OverviewService $overview,
	) { parent::__construct(Application::APP_ID, $r); }

	private function requireUid(): string { return $this->uid($this->perms); }

	/** @return array{view:string,personUid:?string,windowDays:int,boardId:?int} */
	public static function parseParams(mixed $view, mixed $personUid, mixed $windowDays, mixed $boardId, bool $myOnly = false): array {
		$view = $view === null || $view === '' ? 'my' : $view;
		if (!is_string($view) || !in_array($view, ['my', 'person', 'boards', 'progress'], true) || ($myOnly && $view !== 'my')) {
			throw new ValidationException(['view' => 'view_invalid']);
		}
		$wd = 14;
		if ($windowDays !== null && $windowDays !== '') {
			if (is_int($windowDays) && in_array($windowDays, [7, 14, 30], true)) $wd = $windowDays;
			elseif (is_string($windowDays) && preg_match('/^\d+$/', $windowDays) && in_array((int)$windowDays, [7, 14, 30], true)) $wd = (int)$windowDays;
			else throw new ValidationException(['windowDays' => 'window_invalid']);
		}
		$bid = null;
		if ($boardId !== null && $boardId !== '') {
			if (is_int($boardId) && $boardId > 0) $bid = $boardId;
			elseif (is_string($boardId) && preg_match('/^\d+$/', $boardId)) $bid = (int)$boardId;
			else throw new ValidationException(['boardId' => 'board_invalid']);
		}
		if ($personUid !== null && !is_string($personUid)) {
			throw new ValidationException(['personUid' => 'must_be_string']);
		}
		return ['view' => $view, 'personUid' => $personUid, 'windowDays' => $wd, 'boardId' => $bid];
	}

	#[NoAdminRequired]
	public function index(): DataResponse {
		$uid = $this->requireUid();
		$p = self::parseParams(
			$this->request->getParam('view'),
			$this->request->getParam('personUid'),
			$this->request->getParam('windowDays'),
			$this->request->getParam('boardId'),
		);
		return $this->ok($this->overview->overview($uid, $p['view'], $p['personUid'], $p['windowDays'], $p['boardId']));
	}
}
