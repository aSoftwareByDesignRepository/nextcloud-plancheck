<?php
declare(strict_types=1);
namespace OCA\PlanCheck\BackgroundJob;
use OCA\PlanCheck\Db\CardAssigneeMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Db\BoardMapper; use OCA\PlanCheck\Service\NotificationService; use OCP\AppFramework\Utility\ITimeFactory; use OCP\BackgroundJob\TimedJob; use OCP\IDBConnection;
/** FM-13 due reminders: notify assignees of cards due within 24h. This hourly job scans a 24h window, so it must send at most once per (card, due instant, recipient). Dedupe is DB-backed against oc_notifications itself: an APCu marker does not survive between cron processes (proven live — run 2 re-notified). A changed dueAt starts a new window and may notify again. Lookup failure fails open (send), matching NotificationService cache-outage behaviour. */
class DueReminderJob extends TimedJob {
 public function __construct(ITimeFactory $time, private readonly CardMapper $cards, private readonly BoardMapper $boards, private readonly CardAssigneeMapper $assignees, private readonly NotificationService $notif, private readonly IDBConnection $db) { parent::__construct($time); $this->setInterval(3600); }
 protected function run($argument): void {
   $now=gmdate('Y-m-d H:i:s'); $until=gmdate('Y-m-d H:i:s',time()+86400);
   foreach($this->cards->findDueBetween($now,$until) as $c){ $b=$this->boards->findNotDeleted((int)$c->getBoardId()); if($b===null) continue; foreach($this->assignees->findByCard((int)$c->getId()) as $a){ $uid=(string)$a->getUid(); if($this->alreadyNotified((int)$c->getId(),$uid,(string)$c->getDueAt())) continue; $this->notif->cardDueSoon($b,$c,'system',$uid); } }
 }
 private function alreadyNotified(int $cardId, string $uid, string $dueAt): bool {
   try {
     $dueTs=strtotime($dueAt);
     $since=$dueTs===false?0:$dueTs-86400;
     $qb=$this->db->getQueryBuilder();
     $qb->select($qb->func()->count('*','n'))->from('notifications')
       ->where($qb->expr()->eq('app',$qb->createNamedParameter('plancheck')))
       ->andWhere($qb->expr()->eq('user',$qb->createNamedParameter($uid)))
       ->andWhere($qb->expr()->eq('object_type',$qb->createNamedParameter('card')))
       ->andWhere($qb->expr()->eq('object_id',$qb->createNamedParameter((string)$cardId)))
       ->andWhere($qb->expr()->eq('subject',$qb->createNamedParameter('card_due_soon')))
       ->andWhere($qb->expr()->gte('timestamp',$qb->createNamedParameter($since,\OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
     return (int)$qb->executeQuery()->fetchOne() > 0;
   } catch (\Throwable) {
     return false;
   }
 }
}
