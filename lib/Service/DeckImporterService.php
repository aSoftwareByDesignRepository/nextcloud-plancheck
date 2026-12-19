<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\ImportRecord; use OCA\PlanCheck\Db\ImportRecordMapper; use OCA\PlanCheck\Db\PlcComment; use OCA\PlanCheck\Db\PlcCommentMapper; use OCA\PlanCheck\Exception\ValidationException; use OCA\PlanCheck\Service\HtmlSanitizerService; use OCA\PlanCheck\Service\PermissionService; use OCP\IUserManager; use OCP\AppFramework\Utility\ITimeFactory; use OCP\IDBConnection;
/** FM-15 Deck importer: JSON (real Deck export shape: stacks + assignedUsers[].participant.uid + hex label colors; legacy lists shape kept), atomic parse-first, ceilings, no URL fetch (NN-13), sanitizer parity, file-hash dedupe; notifications suppressed during import (EC-14 via setAssignees notify=false). Live-verified 2026-12-10 against a real Deck 1.19.3 export generated in-instance (Deck board 5); evidence: plc-deck-import.log + matrix FM-15 row. */
class DeckImporterService {
 public const MAX_BYTES=20*1024*1024; public const MAX_CARDS=5000; public const MAX_COLS=50; public const MAX_DESC_TOTAL=8*1024*1024;
 public function __construct(private readonly ImportRecordMapper $imports, private readonly BoardService $boards, private readonly ColumnService $cols, private readonly CardService $cards, private readonly LabelService $labels, private readonly HtmlSanitizerService $san, private readonly IUserManager $users, private readonly ITimeFactory $time, private readonly IDBConnection $db, private readonly PermissionService $perms, private readonly PlcCommentMapper $commentMapper) {}
 /** @param array{tmp_name:string,name?:string,size?:int} $file */
 public function importFile(array $file,string $actorUid,string $boardTitle): array {
   $tmp=(string)($file['tmp_name']??''); $size=(int)($file['size']??0);
   if($tmp===''||!is_uploaded_file($tmp)) throw new ValidationException(['file'=>'upload_missing']);
   if($size<=0||$size>self::MAX_BYTES) throw new ValidationException(['file'=>'file_too_large']);
   $raw=file_get_contents($tmp); if($raw===false||$raw==='') throw new ValidationException(['file'=>'file_unreadable']);
   $hash=hash('sha256',$raw);
   $existing=$this->imports->findByHash($hash);
   if($existing!==null) return ['alreadyImported'=>true,'boardId'=>$existing->getBoardId(),'report'=>json_decode((string)($existing->getReportJson()??'[]'),true)?:[],'duplicate'=>true];
   $data=json_decode($raw,true);
   $report=['mapped'=>[],'skipped'=>[],'failed'=>[],'unresolvedAssignees'=>[],'skippedReferences'=>[],'grantedShares'=>[]];
   if(!is_array($data)) throw new ValidationException(['file'=>'parse_error'], 'parse_error');
   // Deck export shapes: real Deck export {title,stacks:[{title,cards:[...]}]} (assignedUsers[].participant.uid), legacy {title,lists:[...]}, or plain list of lists.
   $lists=$data['lists']??$data['stacks']??$data;
   if(!is_array($lists)||$lists===[]) throw new ValidationException(['file'=>'parse_error'],'parse_error');
   // Validate fully before any write (atomic).
   $totalCards=0;$descBytes=0;$plan=[];
   $colNo=0; foreach($lists as $li){ $colNo++; if(!is_array($li)) throw new ValidationException(['file'=>'parse_error'],'parse_error'); $lcards=$li['cards']??[]; if(!is_array($lcards)) $lcards=[]; $totalCards+=count($lcards); foreach($lcards as $c){ if(is_array($c)&&is_scalar($c['description']??'')) $descBytes+=strlen((string)($c['description']??'')); } $plan[]=['title'=>is_scalar($li['title']??null)?(string)$li['title']:('Column '.$colNo),'cards'=>$lcards,'isDone'=>!empty($li['isDoneColumn'])]; }
   if(count($plan)>self::MAX_COLS){ $report['skipped'][]='columns_over_ceiling:'.(count($plan)-self::MAX_COLS); $plan=array_slice($plan,0,self::MAX_COLS); }
   if($totalCards>self::MAX_CARDS||$descBytes>self::MAX_DESC_TOTAL){ throw new ValidationException(['file'=>'ceiling_exceeded'],'ceiling_exceeded'); }
   // Attacker-controlled JSON: never cast a non-scalar title (array → "Array").
 $rawTitle=$data['title']??null;
 $titleBase=trim($boardTitle)!==''?trim($boardTitle):(is_scalar($rawTitle)?trim((string)$rawTitle):'Imported board');
 if($titleBase==='') $titleBase='Imported board';
   $board=null;
   try{
     $this->db->beginTransaction();
     $board=$this->boards->create($actorUid,mb_substr($titleBase,0,190),null,array_column($plan,'title')?:['To do']);
     // create() seeded default columns named plan titles; reuse them in order if count matches else create remaining.
     $createdCols=$this->cols->forBoard((int)$board->getId());
     $labelCache=[];
     foreach($plan as $idx=>$p){
       $column=$createdCols[$idx]??$this->cols->create($board,$actorUid,mb_substr($p['title'],0,190),null,!empty($p['isDone']));
       if(!empty($createdCols[$idx]) && (int)$column->getIsDone()!==(!empty($p['isDone'])?1:0)){ $column=$this->cols->update($column,$board,$actorUid,null,null,!empty($p['isDone']),false); }
       foreach($p['cards'] as $c){
         if(!is_array($c)||!is_scalar($c['title']??null)||trim((string)$c['title'])===''){ $report['skipped'][]='card_without_title'; continue; }
         $desc=$this->san->sanitize(is_scalar($c['description']??null)?(string)$c['description']:'');
         // attachment/url refs: record, never fetch (NN-13)
         foreach((array)($c['attachments']??[]) as $att){ $report['skippedReferences'][]=is_array($att)?(string)($att['name']??$att['url']??'attachment'):'attachment'; }
         $due=null; if(is_scalar($c['duedate']??null)&&!empty($c['duedate'])) $due=date('Y-m-d H:i:s',strtotime((string)$c['duedate'])?:time());
         $start=null; if(is_scalar($c['startdate']??null)&&!empty($c['startdate'])){ $sts=strtotime((string)$c['startdate']); $start=$sts===false?null:date('Y-m-d H:i:s',$sts); }
         $card=$this->cards->create($board,$column,$actorUid,mb_substr(trim((string)$c['title']),0,500),$desc!==''?$desc:null,null,$start,$due);
         // checklist from description lines - [ ] (already sanitized desc kept as text; also create items)
         if(preg_match_all('/^- \[([ xX])\]\s+(.+)$/m',is_scalar($c['description']??null)?(string)$c['description']:'',$m,PREG_SET_ORDER)){ foreach($m as $item) $this->cards->addCheckItem($card,$board,$actorUid,mb_substr(trim($item[2]),0,500),strtolower($item[1])==='x'); }
         // labels by name
         $cardLabelIds=[];
         foreach((array)($c['labels']??[]) as $lab){ $lname=is_array($lab)?(string)($lab['title']??''):(string)$lab; if($lname==='')continue; $key=strtolower(ltrim((string)(is_array($lab)?($lab['color']??'blue'):'blue'),'#')); $hexMap=['e53935'=>'red','ff7a66'=>'red','fb8c00'=>'orange','fdd835'=>'yellow','f1db50'=>'yellow','43a047'=>'green','31cc7c'=>'green','0082c9'=>'blue','317ccc'=>'blue','00acc1'=>'blue','5e35b1'=>'purple','d81b60'=>'purple','757575'=>'gray','000000'=>'gray','ffffff'=>'gray']; if(isset($hexMap[$key])) $key=$hexMap[$key]; if(!in_array($key,LabelService::COLOR_KEYS,true)) $key='blue'; $cacheKey=mb_strtolower($lname).'|'.$key; if(!isset($labelCache[$cacheKey])){ $lo=$this->labels->create($board,$actorUid,mb_substr($lname,0,100),$key); $labelCache[$cacheKey]=(int)$lo->getId(); } $cardLabelIds[]=$labelCache[$cacheKey]; }
         if($cardLabelIds!==[]) $this->cards->setLabels($card,$board,$actorUid,array_values(array_unique($cardLabelIds)));
         // assignees by uid match only
         $uids=[]; foreach((array)($c['assignees']??($c['assignedUsers']??[])) as $a){ $au=''; if(is_array($a)){ if(isset($a['participant'])&&is_array($a['participant'])) $au=(string)($a['participant']['uid']??''); elseif(isset($a['participant'])) $au=(string)$a['participant']; elseif(isset($a['uid'])) $au=(string)$a['uid']; elseif(isset($a['id'])&&is_string($a['id'])&&!is_numeric($a['id'])) $au=(string)$a['id']; } else { $au=(string)$a; } if($au!==''&&$this->users->get($au)!==null) $uids[]=$au; else $report['unresolvedAssignees'][]=$au; }
         if($uids!==[]){ foreach($uids as $u){ try{ if($this->perms->effectiveRole($u,$board)===null){ $this->boards->share($board,$actorUid,'owner','user',$u,'viewer'); $report['grantedShares'][]=$u; } }catch(\Throwable){} } try{$this->cards->setAssignees($card,$board,$actorUid,$uids,$this->perms,false);}catch(\Throwable){ foreach($uids as $u)$report['unresolvedAssignees'][]=$u; } }
         foreach((array)($c['comments']??[]) as $cm){ if(!is_array($cm)) continue; $cbody=$this->san->sanitize((string)($cm['message']??$cm['body']??$cm['comment']??'')); if(trim($cbody)==='') continue; $cau=(string)($cm['authorUid']??($cm['actorId']??($cm['author']['primaryKey']??($cm['author']['id']??'')))); if($cau===''||$this->users->get($cau)===null) $cau=$actorUid; $cats=$cm['createdAt']??($cm['creationDateTime']??null); $catStr=is_numeric($cats)?gmdate('Y-m-d H:i:s',(int)$cats):(is_string($cats)&&strtotime($cats)!==false?date('Y-m-d H:i:s',strtotime($cats)):$this->time->getDateTime()->format('Y-m-d H:i:s')); $pc=new PlcComment(); $pc->setCardId((int)$card->getId()); $pc->setAuthorUid($cau); $pc->setBody($cbody); $pc->setCreatedAt($catStr); $this->commentMapper->insert($pc); }
         if(!empty($c['archived'])) $this->cards->archive($card,$board,$actorUid,(int)$card->getRevision());
         $report['mapped'][]=(string)$c['title'];
         if(count($report['mapped'])>=self::MAX_CARDS) break 2;
       }
     }
     $rec=new ImportRecord(); $rec->setFileHash($hash); $rec->setBoardId((int)$board->getId()); $rec->setStatus('done'); $rec->setReportJson(json_encode($report,JSON_UNESCAPED_UNICODE)?:'{}'); $rec->setCreatedBy($actorUid); $rec->setCreatedAt($this->time->getDateTime()->format('Y-m-d H:i:s')); $this->imports->insert($rec);
     $this->db->commit();
     return ['boardId'=>(int)$board->getId(),'report'=>$report,'alreadyImported'=>false];
   }catch(\Throwable $e){ try{$this->db->rollback();}catch(\Throwable){} if($e instanceof ValidationException) throw $e; throw new ValidationException(['file'=>'import_failed: '.$e->getMessage()]); }
 }
}
