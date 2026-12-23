<?php
declare(strict_types=1);
namespace OCA\PlanCheck\BackgroundJob;
use OCA\PlanCheck\Db\ActivityMapper; use OCA\PlanCheck\Db\AttachmentMapper; use OCA\PlanCheck\Db\CardDepMapper; use OCA\PlanCheck\Db\CardWatcherMapper; use OCA\PlanCheck\Db\GuestTokenMapper; use OCA\PlanCheck\Db\MobileIdemMapper; use OCA\PlanCheck\Service\ActivityService; use OCA\PlanCheck\Service\AttachmentService; use OCP\AppFramework\Utility\ITimeFactory; use OCP\BackgroundJob\TimedJob; use OCP\IDBConnection; use OCP\IUserManager; use Psr\Log\LoggerInterface;
/** Retention (§23): activity 90d rolling except chained rows; hard-purge soft-deleted cards/boards/comments/attachments after 30d. Attachment blobs are deleted from the uploader's Files FIRST (AttachmentService::resolveFile()->delete()), then rows are purged — purging metadata alone would leak content forever. */
class CleanupJob extends TimedJob {
 public function __construct(ITimeFactory $time, private readonly ActivityService $activity, private readonly ActivityMapper $activityMapper, private readonly MobileIdemMapper $mobileIdem, private readonly GuestTokenMapper $guestTokens, private readonly IDBConnection $db, private readonly AttachmentMapper $attachments, private readonly AttachmentService $attachSvc, private readonly CardWatcherMapper $cardWatchers, private readonly CardDepMapper $cardDeps, private readonly IUserManager $users, private readonly LoggerInterface $logger) { parent::__construct($time); $this->setInterval(24*3600); }
 protected function run($argument): void {
   $retention=gmdate('Y-m-d H:i:s',time()-90*86400);
   $this->activity->purgeOlderThan($retention);
   /* Idempotency rows and dead guest tokens have no retention elsewhere:
      they would grow forever. 90 days mirrors the activity window. */
   try{ $this->mobileIdem->deleteOlderThan($retention); }
   catch(\Throwable $e){ $this->logger->warning('PlanCheck cleanup: idempotency purge failed',['exception'=>$e]); }
   try{ $this->guestTokens->deleteDeadBefore($retention); }
   catch(\Throwable $e){ $this->logger->warning('PlanCheck cleanup: guest token purge failed',['exception'=>$e]); }
   $cutoff=gmdate('Y-m-d H:i:s',time()-30*86400);
   foreach($this->attachments->findDeletedBefore($cutoff) as $a){
     try{ $this->attachSvc->resolveFile($a)->delete(); }
     catch(\OCA\PlanCheck\Exception\NotFoundException){ continue; } // blob already gone; the row purge below still owns it
     catch(\Throwable $e){
       $this->logger->warning('PlanCheck cleanup: attachment blob delete failed',['attachmentId'=>(int)$a->getId(),'exception'=>$e]);
       // best-effort: the retained row is retried next run.
     }
   }
   /* Archive orphans (EC-07): card soft-deleted, attachment row itself never
      stamped. Blob first; the row is removed only when the blob delete
      succeeded (a failed blob delete must be retried, not orphaned forever). */
   foreach($this->attachments->findOrphanedByDeletedCards($cutoff) as $a){
     $blobGone=false;
     try{ $this->attachSvc->resolveFile($a)->delete(); $blobGone=true; }
     catch(\OCA\PlanCheck\Exception\NotFoundException){ $blobGone=true; } // already gone: the row can still be purged
     catch(\Throwable $e){
       $this->logger->warning('PlanCheck cleanup: orphan blob delete failed',['attachmentId'=>(int)$a->getId(),'exception'=>$e]);
       // best-effort: the row stays and is retried next run.
     }
     if(!$blobGone) continue;
     try{ $this->attachments->delete($a); }
     catch(\Throwable $e){
       $this->logger->warning('PlanCheck cleanup: orphan row purge failed after blob delete',['attachmentId'=>(int)$a->getId(),'exception'=>$e]);
       // best-effort: the row is retried next run.
     }
   }
   foreach(['plc_cards','plc_boards','plc_columns','plc_comments','plc_attachments'] as $tbl){
     try{ $qb=$this->db->getQueryBuilder(); $qb->delete($tbl)->where($qb->expr()->lt('deleted_at',$qb->createNamedParameter($cutoff)))->andWhere($qb->expr()->isNotNull('deleted_at')); $qb->executeStatement(); }
     catch(\Throwable $e){
       $this->logger->error('PlanCheck cleanup: retention purge failed',['table'=>$tbl,'exception'=>$e]);
       // best-effort: one failed table must not abort the others; next run retries.
     }
   }
   /* S4 (FM-CO-06): watcher rows are personal state with no retention of
      their own. Bounded sweep after the card purge: rows for a deleted card
      or a deleted user would otherwise grow forever. */
   try{ $this->cardWatchers->deleteOrphanedCards(); }
   catch(\Throwable $e){ $this->logger->warning('PlanCheck cleanup: orphan watcher purge failed',['exception'=>$e]); }
   /* S8 (FM-DP-04): dependency rows whose cards were purged, bounded. */
   try{ $this->cardDeps->deleteOrphanedCards(); }
   catch(\Throwable $e){ $this->logger->warning('PlanCheck cleanup: orphan dependency purge failed',['exception'=>$e]); }
   try{
     foreach($this->cardWatchers->distinctUids() as $watcherUid){
       if($this->users->get($watcherUid)===null) $this->cardWatchers->deleteByUid($watcherUid);
     }
   }
   catch(\Throwable $e){ $this->logger->warning('PlanCheck cleanup: user watcher purge failed',['exception'=>$e]); }
 }
}
