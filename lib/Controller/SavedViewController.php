<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Controller;

use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\RateLimitService;
use OCA\PlanCheck\Service\SavedViewService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * S6 (FM-SV-01/FM-SV-02): personal saved views.
 * GET /api/saved-views?boardId={id} · POST · PATCH/DELETE /api/saved-views/{id}.
 * Every operation is uid-scoped; a foreign id is the uniform 404.
 */
#[NoAdminRequired]
class SavedViewController extends Controller
{
	use ApiTrait;

	public function __construct(
		IRequest $request,
		private readonly PermissionService $perms,
		private readonly SavedViewService $views,
		private readonly RateLimitService $rate,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		$uid = $this->uid($this->perms);
		$boardId = $this->request->getParam('boardId');
		return $this->ok(['views' => $this->views->listFor($uid, ($boardId === null || $boardId === '') ? null : (int)$boardId)]);
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		$b = $this->body($this->request);
		return $this->ok(['view' => $this->views->create($uid, $b['name'] ?? null, $b['boardId'] ?? null, $b['filter'] ?? null)]);
	}

	#[NoAdminRequired]
	public function update(int $id): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		return $this->ok(['view' => $this->views->update($uid, $id, $this->body($this->request))]);
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		$this->views->delete($uid, $id);
		return $this->ok(['deleted' => true]);
	}
}
