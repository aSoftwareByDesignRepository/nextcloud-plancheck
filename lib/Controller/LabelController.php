<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application; use OCA\PlanCheck\Db\LabelMapper; use OCA\PlanCheck\Service\{LabelService,PermissionService,RateLimitService}; use OCP\AppFramework\Controller; use OCP\AppFramework\Http\Attribute\NoAdminRequired; use OCP\AppFramework\Http\DataResponse; use OCP\IRequest;
#[NoAdminRequired]
class LabelController extends Controller { use ApiTrait;
 #[NoAdminRequired] public function __construct(IRequest $r, private readonly PermissionService $perms, private readonly LabelService $labels, private readonly LabelMapper $mapper, private readonly RateLimitService $rate) { parent::__construct(Application::APP_ID,$r); }
 #[NoAdminRequired] public function index(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->perms->boardOrUniform404($boardId,$uid); return $this->ok(['labels'=>array_map(fn($l)=>$this->labels->serialize($l),$this->mapper->findByBoard($boardId))]); }
 #[NoAdminRequired] public function create(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $b=$this->body($this->request); $l=$this->labels->create($board,$uid,$this->str($b,'title'),$this->str($b,'colorKey','blue')); return $this->ok(['label'=>$this->labels->serialize($l)]); }
 #[NoAdminRequired] public function update(int $boardId,int $labelId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $b=$this->body($this->request); $l=$this->labels->update($labelId,$board,$uid,isset($b['title'])?$this->str($b,'title'):null,isset($b['colorKey'])?$this->str($b,'colorKey'):null); return $this->ok(['label'=>$this->labels->serialize($l)]); }
 #[NoAdminRequired] public function destroy(int $boardId,int $labelId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $this->labels->delete($labelId,$board,$uid); return $this->ok(['deleted'=>true]); }
}
