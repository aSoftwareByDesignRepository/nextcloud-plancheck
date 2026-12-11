<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application; use OCA\PlanCheck\Exception\NotFoundException; use OCA\PlanCheck\Service\{CompanionService,OverviewService,PermissionService,LicenseService,RateLimitService}; use OCP\AppFramework\Controller; use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired,CORS}; use OCP\AppFramework\Http\DataResponse; use OCP\IRequest;
#[NoAdminRequired] #[NoCSRFRequired] #[CORS]
class CompanionController extends Controller { use ApiTrait;
 #[NoAdminRequired] #[NoCSRFRequired] public function __construct(IRequest $r, private readonly PermissionService $perms, private readonly CompanionService $companion, private readonly LicenseService $license, private readonly RateLimitService $rate, private readonly OverviewService $overview) { parent::__construct(Application::APP_ID,$r); }
 private function authUid(): string { $u=$this->perms->currentUid(); if($u===null) throw new NotFoundException(); return $u; }
 #[NoAdminRequired] #[NoCSRFRequired] public function health(): DataResponse { return $this->ok(['app'=>'plancheck','version'=>'0.1.0','licensed'=>$this->license->isLicensed(),'companion'=>$this->license->canUseCompanion()]); }
 #[NoAdminRequired] #[NoCSRFRequired] public function myCards(): DataResponse { return $this->ok($this->companion->myCards($this->authUid())); }
 /** FM-OV-11: companion overview = FM-OV-01 envelope verbatim, view=my only, PLC2 seat identical to myCards(). myCards() above stays frozen (ADR-OV-4). */
 #[NoAdminRequired] #[NoCSRFRequired] public function overview(): DataResponse { $uid=$this->authUid(); $this->companion->assertLicensed(); $p=OverviewController::parseParams($this->request->getParam('view'),null,$this->request->getParam('windowDays'),$this->request->getParam('boardId'),true); return $this->ok($this->overview->overview($uid,'my',null,$p['windowDays'],$p['boardId'])); }
 #[NoAdminRequired] #[NoCSRFRequired] public function quickAdd(): DataResponse { $uid=$this->authUid(); $this->rate->mutations($uid); $b=$this->body($this->request); $idem=$this->str($b,'idempotencyKey')?:(string)$this->request->getHeader('Idempotency-Key'); // Raw values pass through: CompanionService owns scalar validation + canonical casts (pre-casting here turned array boardId into 1 and silently dropped array descriptionMd before the guard could 422).
    $payload=['boardId'=>$b['boardId']??0,'columnId'=>$b['columnId']??0,'title'=>$b['title']??'','descriptionMd'=>$b['descriptionMd']??null]; return $this->ok($this->companion->quickAdd($uid,$idem,$payload)); }
}
