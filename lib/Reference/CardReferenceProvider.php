<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Reference;
use OCA\PlanCheck\Db\BoardMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Service\PermissionService; use OCP\Collaboration\Reference\ADiscoverableReferenceProvider; use OCP\Collaboration\Reference\IReference; use OCP\Collaboration\Reference\IReferenceProvider; use OCP\Collaboration\Reference\Reference; use OCP\IL10N; use OCP\IURLGenerator; use OCP\IUserSession;

/** FM-17 smart-picker reference: generic label when no access (NN-12). NC35 shape: matchReference(): bool + resolveReference(): ?IReference. */
class CardReferenceProvider extends ADiscoverableReferenceProvider implements IReferenceProvider {
 public function __construct(private readonly CardMapper $cards, private readonly BoardMapper $boards, private readonly PermissionService $perms, private readonly IURLGenerator $url, private readonly IUserSession $session, private readonly IL10N $l) {}
 public function getId(): string { return 'plancheck-card'; }
 public function getTitle(): string { return $this->l->t('PlanCheck card'); }
 public function getOrder(): int { return 12; }
 public function getIconUrl(): string { return $this->url->imagePath('plancheck','app.svg'); }
 public function getCachePrefix(string $referenceId): string { return 'plancheck-card'; }
 public function getCacheKey(string $referenceId): ?string { return $this->session->getUser()?->getUID(); }
 public function matchReference(string $referenceText): bool { return (bool)preg_match('#/apps/plancheck/boards/(\d+)#',$referenceText); }
 public function resolveReference(string $referenceText): ?IReference {
   if(!preg_match('#/apps/plancheck/boards/(\d+)#',$referenceText,$m)) return null;
   $boardId=(int)$m[1]; $uid=$this->session->getUser()?->getUID();
   $board=$this->boards->findNotDeleted($boardId);
   $accessible=$uid!==null&&$board!==null&&$this->perms->canAccessApp($uid)&&$this->perms->effectiveRole($uid,$board)!==null;
   $ref=new Reference($referenceText);
   $called=preg_match('#card-(\d+)#',$referenceText,$cm)?(int)$cm[1]:null;
   $label=$this->l->t('PlanCheck board');
   if($accessible){ $label=(string)$board->getTitle(); if($called){ $c=$this->cards->findActive($called); if($c!==null&&(int)$c->getBoardId()===$boardId) $label=(string)$c->getTitle(); } }
   $ref->setTitle($label); $ref->setDescription($accessible?(string)$board->getTitle():'');
   return $ref;
 }
}
