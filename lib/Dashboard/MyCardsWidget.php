<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Dashboard;
use OCA\PlanCheck\Db\CardAssigneeMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Service\PermissionService; use OCP\Dashboard\IWidget; use OCP\IL10N; use OCP\IURLGenerator; use OCP\Util;
/** FM-13 dashboard widget (my assigned / due cards). */
class MyCardsWidget implements IWidget {
 public function __construct(private readonly IL10N $l, private readonly IURLGenerator $url, private readonly PermissionService $perms, private readonly CardAssigneeMapper $assignees, private readonly CardMapper $cards) {}
 public function getId(): string { return 'plancheck-mycards'; }
 public function getTitle(): string { return $this->l->t('My PlanCheck cards'); }
 public function getOrder(): int { return 45; }
 public function getIconClass(): string { return 'icon-category-organization'; }
 /** FM-OV-06 behaviour change (SPEC §FM-OV-06(3)): widget title lands on the planner queue /overview; item links stay board#card anchors. */
 public function getUrl(): ?string { return $this->url->linkToRouteAbsolute('plancheck.page.overview'); }
 public function load(): void { Util::addStyle('plancheck','app'); }
 public function getItems(string $userId,?string $since=null,int $limit=7): array {
   if(!$this->perms->canAccessApp($userId)) return [];
   $limit=max(1,min(20,$limit)); $boards=[]; foreach($this->perms->boardsForUser($userId) as $b) $boards[(int)$b->getId()]=$b;
   $items=[];
   foreach($this->assignees->findByUid($userId) as $a){ $c=$this->cards->findActive((int)$a->getCardId()); if($c===null||!isset($boards[(int)$c->getBoardId()])) continue; $b=$boards[(int)$c->getBoardId()]; $items[]=['title'=>(string)$c->getTitle(),'subtitle'=>(string)$b->getTitle().($c->getDueAt()?' · '.$this->l->t('Due %s',[$c->getDueAt()]):''),'link'=>$this->url->linkToRouteAbsolute('plancheck.page.board',['boardId'=>(int)$b->getId()]).'#card-'.(int)$c->getId(),'icon'=>'icon-plancheck','id'=>'card-'.(int)$c->getId()]; if(count($items)>=$limit) break; }
   return $items;
 }
}
