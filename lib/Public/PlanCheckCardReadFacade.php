<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Public;
use OCA\PlanCheck\Db\BoardMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Db\ColumnEntityMapper; use OCA\PlanCheck\Service\CardService; use OCA\PlanCheck\Service\PermissionService; use OCP\IURLGenerator; use OCP\IUserManager;
/** Expose (FM-10): siblings read card summaries, role-filtered (NN-12). Never throws. */
final class PlanCheckCardReadFacade {
 public const FACADE_VERSION=1;
 public function __construct(private readonly CardMapper $cards, private readonly BoardMapper $boards, private readonly ColumnEntityMapper $cols, private readonly PermissionService $perms, private readonly CardService $cardSvc, private readonly IURLGenerator $url, private readonly IUserManager $users) {}
 public function getCardSummary(string $actorUid,int $cardId): FacadeResult {
   if($this->users->get($actorUid)===null) return FacadeResult::failure('permission_denied','Unknown actor');
   $card=$this->cards->findActive($cardId); if($card===null) return FacadeResult::failure('not_found','Card not found');
   $board=$this->boards->findNotDeleted((int)$card->getBoardId()); if($board===null||$this->perms->effectiveRole($actorUid,$board)===null) return FacadeResult::failure('not_found','Card not found');
   $col=null; try{$col=$this->cols->find((int)$card->getColumnId());}catch(\Throwable){}
   $s=$this->cardSvc->serialize($card,$board);
   return FacadeResult::success(['id'=>(int)$card->getId(),'title'=>(string)$card->getTitle(),'boardTitle'=>(string)$board->getTitle(),'columnTitle'=>$col?(string)$col->getTitle():null,'due'=>$card->getDueAt(),'assignees'=>$s['assignees'],'linkUrl'=>$this->url->linkToRouteAbsolute('plancheck.page.board',['boardId'=>(int)$board->getId()]).'#card-'.(int)$card->getId()]);
 }
 /** @param list<int> $cardIds */
 public function getCardSummaries(string $actorUid,array $cardIds): FacadeResult { $out=[]; foreach(array_slice(array_unique(array_map('intval',$cardIds)),0,200) as $id){ $r=$this->getCardSummary($actorUid,$id); $out[$id]=$r->ok?$r->data:['state'=>'unavailable']; } return FacadeResult::success(['cards'=>$out]); }
}
