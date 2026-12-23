<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Controller;

use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Service\BoardTemplateService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\RateLimitService;
use OCA\PlanCheck\Service\TemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * S8 (FM-DP-02): personal templates.
 * GET/POST /api/templates · POST /api/templates/{id}/apply-card|apply-board · DELETE /api/templates/{id}.
 * Every id is uid-scoped (uniform 404). Board templates are a per-board
 * subset of the config-transfer payload (Q5) - no second serializer.
 */
#[NoAdminRequired]
class TemplateController extends Controller
{
	use ApiTrait;

	public function __construct(
		IRequest $request,
		private readonly PermissionService $perms,
		private readonly TemplateService $templates,
		private readonly BoardTemplateService $boardTemplates,
		private readonly RateLimitService $rate,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		$uid = $this->uid($this->perms);
		return $this->ok(['templates' => $this->templates->listFor($uid)]);
	}

	#[NoAdminRequired]
	public function create(): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		$b = $this->body($this->request);
		$kind = (string)($b['kind'] ?? 'card');
		if (!in_array($kind, ['card', 'board'], true)) {
			throw new ValidationException(['kind' => 'kind_invalid']);
		}
		if ($kind === 'board') {
			return $this->ok(['template' => $this->boardTemplates->createFromBoard($uid, (int)($b['sourceId'] ?? 0), $b['name'] ?? null)]);
		}
		return $this->ok(['template' => $this->templates->createFromCard($uid, (int)($b['sourceId'] ?? 0), $b['name'] ?? null)]);
	}

	#[NoAdminRequired]
	public function applyCard(int $id): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		$b = $this->body($this->request);
		return $this->ok($this->templates->applyCard($uid, $id, $b['boardId'] ?? null, $b['columnId'] ?? null));
	}

	#[NoAdminRequired]
	public function applyBoard(int $id): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		return $this->ok($this->boardTemplates->applyBoard($uid, $id));
	}

	#[NoAdminRequired]
	public function destroy(int $id): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->mutations($uid);
		$this->templates->delete($uid, $id);
		return $this->ok(['deleted' => true]);
	}
}
