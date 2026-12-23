<?php

declare(strict_types=1);

namespace OCA\PlanCheck\Controller;

use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\RateLimitService;
use OCA\PlanCheck\Service\WhatChangedService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * S7 (FM-PV-02): GET /api/what-changed?since=&before=&limit=
 * Role scoping lives in WhatChangedService (PermissionService join).
 */
#[NoAdminRequired]
class WhatChangedController extends Controller
{
	use ApiTrait;

	public function __construct(
		IRequest $request,
		private readonly PermissionService $perms,
		private readonly WhatChangedService $whatChanged,
		private readonly RateLimitService $rate,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function index(): DataResponse
	{
		$uid = $this->uid($this->perms);
		$this->rate->assertWithin('what-changed', $uid, 60, 60);
		return $this->ok($this->whatChanged->page(
			$uid,
			$this->request->getParam('since'),
			$this->request->getParam('before'),
			$this->request->getParam('limit'),
		));
	}
}
