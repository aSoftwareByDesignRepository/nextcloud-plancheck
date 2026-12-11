<?php
declare(strict_types=1);
namespace OCA\PlanCheck\BackgroundJob;
use OCA\PlanCheck\Db\ActivityMapper; use OCA\PlanCheck\Db\AttachmentMapper; use OCA\PlanCheck\Db\ChainEntryMapper; use OCA\PlanCheck\Service\ActivityService; use OCA\PlanCheck\Service\AttachmentService; use OCP\AppFramework\Utility\ITimeFactory; use OCP\BackgroundJob\TimedJob; use OCP\IDBConnection;
/** Retention (§23): activity 90d rolling except chained rows; hard-purge soft-deleted cards/boards/comments/attachments after 30d. Attachment blobs are deleted from the uploader's Files FIRST (AttachmentService::resolveFile()->delete()), then rows are purged — purging metadata alone would leak content forever. */
class CleanupJob extends TimedJob {
 public function __construct(ITimeFactory $time, private readonly ActivityService $activity, private readonly ChainEntryMapper $chain, private readonly ActivityMapper $activityMapper, private readonly IDBConnection $db, private readonly AttachmentMapper $attachments, private readonly AttachmentService $attachSvc) { parent::__construct($time); $this->setInterval(24*3600); }
 protected function run($argument): void {
   $chained=[]; foreach($this->chain->findAllActivityIds() as $id) $chained[(int)$id]=true;
   $this->activity->purgeOlderThan(gmdate('Y-m-d H:i:s',time()-90*86400),$chained);
   $cutoff=gmdate('Y-m-d H:i:s',time()-30*86400);
   foreach($this->attachments->findDeletedBefore($cutoff) as $a){ try{ $this->attachSvc->resolveFile($a)->delete(); }catch(\Throwable){} }
   foreach(['plc_cards','plc_boards','plc_columns','plc_comments','plc_attachments'] as $tbl){ try{ $qb=$this->db->getQueryBuilder(); $qb->delete($tbl)->where($qb->expr()->lt('deleted_at',$qb->createNamedParameter($cutoff)))->andWhere($qb->expr()->isNotNull('deleted_at')); $qb->executeStatement(); }catch(\Throwable){} }
 }
}
