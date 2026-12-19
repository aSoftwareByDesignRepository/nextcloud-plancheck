<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\Board; use OCA\PlanCheck\Db\Card; use OCA\PlanCheck\Db\MobileIdem; use OCA\PlanCheck\Db\MobileIdemMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Db\ColumnEntityMapper;
use OCA\PlanCheck\Exception\ValidationException; use OCP\AppFramework\Utility\ITimeFactory;
use OCA\PlanCheck\Support\DbError; use Psr\Log\LoggerInterface;
/** FM-16 companion contract: Basic app-password auth at NC layer; PLC2 seat gate; offline idempotency via plc_mobile_idem (same key+different payload=422). */
class CompanionService {
 public function __construct(private readonly MobileIdemMapper $idem, private readonly CardMapper $cards, private readonly ColumnEntityMapper $cols, private readonly CardService $cardSvc, private readonly PermissionService $perms, private readonly BoardService $boards, private readonly LicenseService $license, private readonly ITimeFactory $time, private readonly LoggerInterface $logger) {}
 public function assertLicensed(): void { if(!$this->license->canUseCompanion()) throw new ValidationException(['license'=>'companion_unlicensed'],'companion_unlicensed'); }
 public static function requestHash(array $payload): string { ksort($payload); return hash('sha256', json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:''); }
 /** @return array{mycards:array, replayed?:bool} */
 public function myCards(string $uid): array {
   $this->assertLicensed(); $out=[];
   foreach($this->perms->boardsForUser($uid) as $b){
     foreach($this->cards->findByBoard((int)$b->getId()) as $c){
       $assignees=[]; // light: serialize includes assignees via CardService
       $s=$this->cardSvc->serialize($c,$b);
       if(in_array($uid,$s['assignees']??[],true)||$b->getOwnerUid()===$uid) $out[]=$s;
     }
   }
   usort($out, fn($a,$b)=>strcmp((string)($a['dueAt']??'9999'),(string)($b['dueAt']??'9999')));
   return ['mycards'=>array_slice($out,0,200)];
 }
 /** Quick-add with idempotency. $payload canonical for hash. */
 public function quickAdd(string $uid,string $idemKey,array $payload): array {
   $this->assertLicensed();
   $idemKey=trim($idemKey); if($idemKey===''||mb_strlen($idemKey)>64||!preg_match('/^[A-Za-z0-9._\-:]+$/',$idemKey)) throw new ValidationException(['idempotency_key'=>'idempotency_key_invalid']);
   // Scalar-validate BEFORE hashing/claiming and canonicalize (hash stays
   // byte-compatible with the old controller-cast payload for valid input).
   // bool is_scalar but never a valid id — reject it explicitly.
   $boardIdRaw=$payload['boardId']??0; $columnIdRaw=$payload['columnId']??0; $titleRaw=$payload['title']??'';
   if(is_bool($boardIdRaw)||!is_scalar($boardIdRaw)||is_bool($columnIdRaw)||!is_scalar($columnIdRaw)) throw new ValidationException(['board_id'=>'board_id_invalid'],'board_id_invalid');
   if(is_bool($titleRaw)||!is_scalar($titleRaw)) throw new ValidationException(['title'=>'title_invalid'],'title_invalid');
   if(isset($payload['descriptionMd'])&&(is_bool($payload['descriptionMd'])||!is_scalar($payload['descriptionMd']))) throw new ValidationException(['descriptionMd'=>'description_invalid'],'description_invalid');
   $description=isset($payload['descriptionMd'])?(string)$payload['descriptionMd']:null;
   // Hash canonical form must match the pre-guard controller-cast wire
   // payload (all four keys, descriptionMd '' when absent) so idempotency
   // rows stored before this guard still replay instead of mismatching.
   $canonical=['boardId'=>(int)$boardIdRaw,'columnId'=>(int)$columnIdRaw,'title'=>(string)$titleRaw,'descriptionMd'=>$description??''];
   $hash=self::requestHash($canonical);
   $existing=$this->idem->findByUidKey($uid,$idemKey);
   if($existing!==null){ if(!hash_equals((string)$existing->getRequestHash(),$hash)) throw new ValidationException(['idempotency_key'=>'idempotency_payload_mismatch'],'idempotency_payload_mismatch'); $d=json_decode((string)($existing->getResponseJson()??'{}'),true); if(!is_array($d)||$d===[]) throw new ValidationException(['idempotency_key'=>'idempotency_in_progress'],'idempotency_in_progress'); return array_merge($d,['replayed'=>true]); }
   $boardId=(int)$boardIdRaw; $columnId=(int)$columnIdRaw; $title=trim((string)$titleRaw);
   if($title===''||$boardId<=0) throw new ValidationException(['title'=>'title_invalid']);
   // Claim-first: insert the idempotency row BEFORE creating the card, so
   // concurrent same-key calls cannot both create (insert-after-create
   // raced: the loser had already written its card before failing here).
   $row=new MobileIdem(); $row->setUid($uid); $row->setIdemKey($idemKey); $row->setRequestHash($hash); // pending placeholder: '' equals the entity default, so QBMapper would
// omit the column and MariaDB rejects the NOT NULL insert (live-caught).
$row->setResponseHash(hash('sha256',''));
$row->setResponseJson('{}');
$row->setCreatedAt($this->time->getDateTime()->format('Y-m-d H:i:s'));
   try{$this->idem->insert($row);}catch(\Throwable $e){ if(!DbError::isUniqueConstraint($e)) throw $e; $again=$this->idem->findByUidKey($uid,$idemKey); if($again!==null&&!hash_equals((string)$again->getRequestHash(),$hash)) throw new ValidationException(['idempotency_key'=>'idempotency_payload_mismatch'],'idempotency_payload_mismatch'); if($again!==null){ $d=json_decode((string)($again->getResponseJson()??'{}'),true); if(is_array($d)&&$d!==[]) return array_merge($d,['replayed'=>true]); } throw new ValidationException(['idempotency_key'=>'idempotency_in_progress'],'idempotency_in_progress'); }
   try{
     $board=$this->perms->boardOrUniform404($boardId,$uid);
     $this->perms->requireBoardRole($uid,$board,'editor');
     $cols=$this->cols->findByBoard($boardId); if($cols===[]) throw new ValidationException(['column_id'=>'no_column']);
     $column=$columnId>0? (function()use($cols,$columnId){foreach($cols as $c)if((int)$c->getId()===$columnId)return $c; return null;})() : $cols[0];
     if($column===null) throw new ValidationException(['column_id'=>'column_not_on_board']);
     $card=$this->cardSvc->create($board,$column,$uid,$title, $description);
     $resp=['card'=>$this->cardSvc->serialize($card,$board),'replayed'=>false];
     // best-effort: the card already exists; losing the replay cache must not
     // turn a successful create into an error the client would retry.
     try{ $row->setResponseHash(hash('sha256',json_encode($resp)?:'')); $row->setResponseJson(json_encode($resp)?:'{}'); $this->idem->update($row); }
     catch(\Throwable $finalize){
       $race=DbError::isUniqueConstraint($finalize);
       $this->logger->warning($race?'PlanCheck companion claim finalized by a twin':'PlanCheck companion claim finalize failed',['cardId'=>(int)$card->getId(),'exception'=>$finalize]);
       // best-effort: the card exists; the replay cache is secondary.
     }
     return $resp;
   }catch(\Throwable $e){
     // best-effort: release the claim so a retry can proceed; the original
     // failure is rethrown below and is what the caller must see.
     try{$this->idem->delete($row);}
     catch(\Throwable $cleanup){
       $this->logger->warning('PlanCheck companion claim release failed',['exception'=>$cleanup]);
       // best-effort: the claim is only a replay cache.
     }
     throw $e;
   }
 }
}
