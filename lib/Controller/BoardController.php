<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application; use OCA\PlanCheck\Db\BoardMapper; use OCA\PlanCheck\Db\BoardShareMapper; use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Db\ColumnEntityMapper; use OCA\PlanCheck\Db\LabelMapper; use OCA\PlanCheck\Exception\ValidationException; use OCP\AppFramework\Http\DataDownloadResponse;
use OCA\PlanCheck\Service\{BoardService,BoardVersionService,CardService,ColumnService,DependencyService,PermissionService,RateLimitService,WelcomeService,LicenseService,DuplicateService};
use OCP\AppFramework\Controller; use OCP\AppFramework\Http\Attribute\NoAdminRequired; use OCP\AppFramework\Http\DataResponse; use OCP\IRequest; use OCP\IL10N; use OCP\IUserManager; use OCP\IGroupManager;
#[NoAdminRequired]
class BoardController extends Controller { use ApiTrait;
 #[NoAdminRequired] public function __construct(IRequest $r, private readonly PermissionService $perms, private readonly BoardService $boards, private readonly ColumnService $cols, private readonly CardService $cards, private readonly BoardMapper $boardMapper, private readonly BoardShareMapper $shares, private readonly ColumnEntityMapper $colMapper, private readonly CardMapper $cardMapper, private readonly RateLimitService $rate, private readonly WelcomeService $welcome, private readonly LicenseService $license, private readonly IL10N $l, private readonly IUserManager $users, private readonly IGroupManager $groups, private readonly LabelMapper $labelMapper, private readonly DuplicateService $duplicates, private readonly BoardVersionService $versions, private readonly DependencyService $deps) { parent::__construct(Application::APP_ID,$r); }
 #[NoAdminRequired] public function index(): DataResponse { $uid=$this->uid($this->perms); $this->welcome->ensureWelcome($uid); $out=[]; foreach($this->perms->boardsForUser($uid) as $b) $out[]=$this->boards->serialize($b,$this->perms->effectiveRole($uid,$b)); return $this->ok(['boards'=>$out]); }
 #[NoAdminRequired] public function dashboard(): DataResponse { $uid=$this->uid($this->perms); $this->welcome->ensureWelcome($uid); $boards=$this->perms->boardsForUser($uid); $my=[]; $dueSoon=0; foreach($boards as $b){ $bcards=$this->cardMapper->findByBoard((int)$b->getId()); foreach($this->cards->serializeMany($bcards,$b) as $s){ if(in_array($uid,$s['assignees'],true)) $my[]=$s; } foreach($bcards as $c){ if($c->getDueAt()!==null&&$c->getDueAt()<=gmdate('Y-m-d H:i:s',time()+7*86400)) $dueSoon++; } } return $this->ok(['stats'=>[['label'=>$this->l->t('Boards'),'value'=>count($boards)],['label'=>$this->l->t('My cards'),'value'=>count($my)],['label'=>$this->l->t('Due within 7 days'),'value'=>$dueSoon]],'boards'=>array_map(fn($b)=>$this->boards->serialize($b,$this->perms->effectiveRole($uid,$b)),$boards),'mycards'=>$my]); }
 #[NoAdminRequired] public function create(): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $b=$this->body($this->request); $cols=[$this->l->t('To do'),$this->l->t('Doing'),$this->l->t('Done')]; $board=$this->boards->create($uid,$this->str($b,'title'),$this->str($b,'colorKey')?:null,$cols); return $this->ok(['board'=>$this->boards->serialize($board,'owner')]); }
 #[NoAdminRequired] public function show(int $boardId): DataResponse { $uid=$this->uid($this->perms); $board=$this->perms->boardOrUniform404($boardId,$uid); $role=$this->perms->effectiveRole($uid,$board); $allCols=$this->cols->forBoard($boardId); $colCards=[]; $allCards=[]; foreach($allCols as $col){ $cc=$this->cardMapper->findByColumn((int)$col->getId()); $colCards[(int)$col->getId()]=$cc; foreach($cc as $c) $allCards[]=$c; } $serById=[]; foreach($this->cards->serializeMany($allCards,$board) as $s) $serById[$s['id']]=$s; $colsOut=[]; foreach($allCols as $col){ $cards=[]; foreach($colCards[(int)$col->getId()] as $c) $cards[]=$serById[(int)$c->getId()]; $colsOut[]=$this->cols->serialize($col,$this->cols->wipState($col,$colCards[(int)$col->getId()]))+['cards'=>$cards]; } $shares=[]; foreach($this->shares->findByBoard($boardId) as $s){ $pid=(string)$s->getParticipantId(); if((string)$s->getPtype()==='group'){ $grp=$this->groups->get($pid); $plabel=$grp!==null?((string)$grp->getDisplayName()?:$pid):$pid; } else { $usr=$this->users->get($pid); $plabel=$usr!==null?((string)$usr->getDisplayName()?:$pid):$pid; } $shares[]=['id'=>(int)$s->getId(),'ptype'=>(string)$s->getPtype(),'participantId'=>$pid,'participantLabel'=>$plabel,'role'=>(string)$s->getRole()]; } $depsOut=$this->deps->payloadForBoard($boardId); return $this->ok(['board'=>$this->boards->serialize($board,$role),'columns'=>$colsOut,'shares'=>$shares,'licensed'=>$this->license->isLicensed(),'version'=>$this->versions->version($boardId),'deps'=>$depsOut['deps'],'depsTruncated'=>$depsOut['truncated']]); }
 #[NoAdminRequired] public function timeline(int $boardId): DataResponse { $uid=$this->uid($this->perms); $board=$this->perms->boardOrUniform404($boardId,$uid); $allCols=$this->cols->forBoard($boardId); $dated=[]; $allCards=[]; $undated=0; foreach($allCols as $col){ $keep=[]; foreach($this->cardMapper->findByColumn((int)$col->getId()) as $c){ if($c->getStartAt()||$c->getDueAt()){ $keep[]=$c; $allCards[]=$c; } else { $undated++; } } $dated[(int)$col->getId()]=$keep; } $serById=[]; foreach($this->cards->serializeMany($allCards,$board) as $s) $serById[$s['id']]=$s; $lanes=[]; foreach($allCols as $col){ $cards=[]; foreach($dated[(int)$col->getId()] as $c) $cards[]=$serById[(int)$c->getId()]; $lanes[]=['column'=>$this->cols->serialize($col,$this->cols->wipState($col,[])),'cards'=>$cards]; } $depsOut=$this->deps->payloadForBoard($boardId); return $this->ok(['board'=>$this->boards->serialize($board,$this->perms->effectiveRole($uid,$board)),'lanes'=>$lanes,'undated'=>$undated,'deps'=>$depsOut['deps'],'depsTruncated'=>$depsOut['truncated']]); }
 #[NoAdminRequired] public function update(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $b=$this->body($this->request); if(isset($b['evidenceChain'])) $board=$this->boards->setEvidenceChain($board,$uid,$this->boolVal($b['evidenceChain'])); if(isset($b['archived'])) $board=$this->boards->setArchived($board,$uid,$this->boolVal($b['archived'])); if(isset($b['title'])) $board=$this->boards->rename($board,$uid,$this->str($b,'title'),isset($b['colorKey'])?($b['colorKey']?:null):$board->getColorKey()); return $this->ok(['board'=>$this->boards->serialize($board,$this->perms->effectiveRole($uid,$board))]); }
 #[NoAdminRequired] public function destroy(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'owner'); $this->boards->delete($board,$uid); return $this->ok(['deleted'=>true]); }
 #[NoAdminRequired] public function share(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $role=$this->perms->requireBoardRole($uid,$board,'viewer'); $b=$this->body($this->request); $s=$this->boards->share($board,$uid,$role,$this->str($b,'ptype'),$this->str($b,'participantId'),$this->str($b,'role','viewer')); return $this->ok(['share'=>['id'=>(int)$s->getId(),'ptype'=>(string)$s->getPtype(),'participantId'=>(string)$s->getParticipantId(),'role'=>(string)$s->getRole()]]); }
 #[NoAdminRequired] public function unshare(int $boardId,int $shareId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $role=$this->perms->requireBoardRole($uid,$board,'viewer'); $this->boards->unshare($board,$uid,$role,$shareId); return $this->ok(['removed'=>true]); }
 #[NoAdminRequired] public function searchUsers(): DataResponse { $uid=$this->uid($this->perms); $q=trim($this->strParam('q','')); $out=[]; if(mb_strlen($q)>=1){ $merged=[]; foreach([$this->users->search($q,20,0),$this->users->searchDisplayName($q,20,0)] as $batch){ foreach((array)$batch as $u){ if($u instanceof \OCP\IUser && $u->isEnabled()) $merged[$u->getUID()]=$u; } } foreach(array_slice(array_values($merged),0,20) as $u) $out[]=['id'=>(string)$u->getUID(),'label'=>$u->getDisplayName()?:$u->getUID()]; } return $this->ok(['users'=>$out]); }
 #[NoAdminRequired] public function searchGroups(): DataResponse { $uid=$this->uid($this->perms); $q=trim($this->strParam('q','')); $out=[]; if(mb_strlen($q)>=1){ foreach(array_slice(array_values((array)$this->groups->search($q,20,0)),0,20) as $g) $out[]=['id'=>$g->getGID(),'label'=>$g->getDisplayName()??$g->getGID()]; } return $this->ok(['groups'=>$out]); }

 /** S6 (FM-SV-04): export the FILTERED board as CSV or ODS (viewer+; read rate limit).
  *  The same whitelisted filter params as the board URL are re-applied server-side;
  *  invalid values are ignored exactly like the board, never trusted as SQL/HTML. */
 /** S8 (FM-DP-01): opaque board version for the 30s visible-tab poll. */
 #[NoAdminRequired]
 public function version(int $boardId): DataResponse {
  $uid=$this->uid($this->perms);
  $this->perms->boardOrUniform404($boardId,$uid);
  return $this->ok(['version'=>$this->versions->version($boardId)]);
 }

 /** S7 (FM-PV-06): keyset-paginated archive browser data (viewer+). */
 #[NoAdminRequired]
 public function archive(int $boardId): DataResponse {
  $uid=$this->uid($this->perms);
  $this->perms->boardOrUniform404($boardId,$uid);
  $limit=(int)$this->request->getParam('limit',25);
  $limit=max(1,min(100,$limit));
  $beforeDeletedAt=null; $beforeId=null;
  $cursor=(string)$this->request->getParam('before','');
  if($cursor!==''){
   $parts=explode(',',$cursor);
   if(count($parts)!==2||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',$parts[0])||!ctype_digit($parts[1])) throw new ValidationException(['before'=>'cursor_invalid']);
   $beforeDeletedAt=$parts[0]; $beforeId=(int)$parts[1];
  }
  $rows=$this->cardMapper->findArchivedForBoard($boardId,$beforeDeletedAt,$beforeId,$limit+1);
  $hasMore=count($rows)>$limit; if($hasMore) array_pop($rows);
  $colTitles=[]; foreach($this->colMapper->findByBoard($boardId,true) as $col){ $colTitles[(int)$col->getId()]=(string)$col->getTitle(); }
  $entries=[];
  foreach($rows as $card){ $entries[]=['id'=>(int)$card->getId(),'title'=>(string)$card->getTitle(),'columnTitle'=>$colTitles[(int)$card->getColumnId()]??'','deletedAt'=>(string)$card->getDeletedAt()]; }
  $last=$entries?$entries[count($entries)-1]:null;
  return $this->ok(['entries'=>$entries,'nextCursor'=>$hasMore&&$last!==null?$last['deletedAt'].','.$last['id']:null]);
 }

 #[NoAdminRequired]
 public function duplicate(int $boardId): DataResponse {
  $uid=$this->uid($this->perms);
  $this->rate->mutations($uid);
  $board=$this->perms->boardOrUniform404($boardId,$uid);
  $this->perms->requireBoardRole($uid,$board,'owner');
  $copy=$this->duplicates->duplicateBoard($board,$uid);
  return $this->ok(['board'=>$this->boards->serialize($copy,'owner')]);
 }

 #[NoAdminRequired]
 public function export(int $boardId): DataResponse|DataDownloadResponse {
  $uid=$this->uid($this->perms);
  $board=$this->perms->boardOrUniform404($boardId,$uid);
  $this->rate->assertWithin('export',$uid,30,60);
  $format=(string)$this->request->getParam('format','csv');
  if(!in_array($format,['csv','ods'],true)) throw new ValidationException(['format'=>'format_invalid']);
  $rows=$this->exportRows($board,$uid);
  $slug=trim(preg_replace('/[^a-z0-9]+/','-',strtolower((string)$board->getTitle())),'-');
  $filename='plancheck-'.($slug!==''?$slug:'board').'-'.date('Ymd').'.'.$format;
  if($format==='csv'){
   $lines=[];
   foreach($rows as $row){ $lines[]=implode(',',array_map([$this,'csvCell'],$row)); }
   $content="\xEF\xBB\xBF".implode("\r\n",$lines)."\r\n";
   return new DataDownloadResponse($content,$filename,'text/csv; charset=UTF-8');
  }
  if(!class_exists(\ZipArchive::class)) throw new ValidationException(['format'=>'format_unavailable'],'format_unavailable');
  return new DataDownloadResponse($this->odsContent($rows),$filename,'application/vnd.oasis.opendocument.spreadsheet');
 }

 /** @return list<list<string>> header + visible cards */
 private function exportRows(\OCA\PlanCheck\Db\Board $board,string $uid): array {
  $boardId=(int)$board->getId();
  $fl=$this->csvList('fl'); $fa=$this->csvList('fa'); $fd=$this->csvList('fd'); $fq=$this->csvList('fq');
  $labels=[]; foreach($this->labelMapper->findByBoard($boardId) as $lab){ $labels[(int)$lab->getId()]=(string)$lab->getTitle(); }
  $colTitle=[]; $all=[]; $colOf=[];
  foreach($this->cols->forBoard($boardId) as $col){ $colTitle[(int)$col->getId()]=(string)$col->getTitle(); foreach($this->cardMapper->findByColumn((int)$col->getId()) as $c){ $all[]=$c; $colOf[(int)$c->getId()]=(int)$col->getId(); } }
  $serById=[]; foreach($this->cards->serializeMany($all,$board) as $row){ $serById[(int)$row['id']]=$row; }
  $rows=[['Title','Column','Assignees','Labels','Due','Start','Estimate (min)','Blocked','Created']];
  $today=date('Y-m-d');
  foreach($all as $card){
   $row=$serById[(int)$card->getId()]??null; if($row===null) continue;
   $bucket=$this->exportDueBucket($row['dueAt'],$today);
   if($fl!==[]&&!array_intersect(array_map('strval',$row['labelIds']),$fl)) continue;
   if($fa!==[]&&!array_intersect($row['assignees'],$fa)) continue;
   if($fd!==[]&&!$this->inList($bucket,$fd)&&!($this->inList('today',$fd)&&$bucket==='week')) continue;
   if($fq!==[]){
    $hit=false;
    foreach($fq as $q){
     if($q==='mine'&&in_array($uid,$row['assignees'],true)) $hit=true;
     elseif($q==='recent'){ $ts=strtotime(str_replace('T',' ',(string)$row['updatedAt'])); if($ts!==false&&$ts>=time()-86400) $hit=true; }
     elseif($q==='blocked'&&!empty($row['blocked'])) $hit=true;
    }
    if(!$hit) continue;
   }
   $rows[]=[
    (string)$row['title'],
    $colTitle[$colOf[(int)$card->getId()]]??'',
    implode(', ',is_array($row['assigneeNames']??null)?array_values($row['assigneeNames']):[]),
    implode(', ',array_map(fn($id)=>$labels[(int)$id]??('#'.$id),$row['labelIds']??[])),
    substr((string)($row['dueAt']??''),0,10),
    substr((string)($row['startAt']??''),0,10),
    $row['estMinutes']===null?'':(string)$row['estMinutes'],
    !empty($row['blocked'])?'yes':'no',
    (string)($row['createdAt']??''),
   ];
  }
  return $rows;
 }

 /** @return list<string> */
 private function csvList(string $name): array {
  $raw=(string)$this->request->getParam($name,'');
  return $raw===''?[]:array_values(array_filter(array_map('trim',explode(',',$raw)),fn($v)=>$v!==''));
 }
 private function inList(string $v,array $list): bool { return in_array($v,$list,true); }
 private function exportDueBucket(?string $dueAt,string $today): string {
  if($dueAt===null||$dueAt==='') return 'none';
  $d=substr($dueAt,0,10); if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)) return 'none';
  if($d<$today) return 'overdue';
  if($d===$today) return 'today';
  if(strtotime($d.' 00:00:00')<=strtotime($today.' 00:00:00')+7*86400) return 'week';
  return 'later';
 }
 /** RFC 4180 quoting + formula-injection guard (= + - @ tab CR). */
 private function csvCell(string $value): string {
  $value=str_replace(["\r\n","\r"],"\n",$value);
  if($value!==''&&preg_match('/^[=+\-@\t\x0B]/',$value)) $value="'".$value;
  return '"'.str_replace('"','""',$value).'"';
 }
 /** @param list<list<string>> $rows minimal text-only ODF spreadsheet */
 private function odsContent(array $rows): string {
  $esc=fn(string $v)=>htmlspecialchars($v,ENT_QUOTES|ENT_XML1,'UTF-8');
  $table='';
  foreach($rows as $row){
   $cells='';
   foreach($row as $cell){ $cells.='<table:table-cell office:value-type="string"><text:p>'.$esc((string)$cell).'</text:p></table:table-cell>'; }
   $table.='<table:table-row>'.$cells.'</table:table-row>';
  }
  $content='<?xml version="1.0" encoding="UTF-8"?>'
   .'<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.2">'
   .'<office:body><office:spreadsheet><table:table table:name="PlanCheck">'.$table.'</table:table></office:spreadsheet></office:body></office:document-content>';
  $manifest='<?xml version="1.0" encoding="UTF-8"?><manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2"><manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/><manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/></manifest:manifest>';
  $tmp=tempnam(sys_get_temp_dir(),'plc-ods');
  $zip=new \ZipArchive();
  try{
   if($zip->open($tmp,\ZipArchive::OVERWRITE)!==true) throw new \RuntimeException('ods open failed');
   $zip->addFromString('mimetype','application/vnd.oasis.opendocument.spreadsheet');
   $zip->setCompressionName('mimetype',\ZipArchive::CM_STORE);
   $zip->addFromString('content.xml',$content);
   $zip->addFromString('META-INF/manifest.xml',$manifest);
   $zip->close();
   $out=(string)file_get_contents($tmp);
  } finally { @unlink($tmp); }
  return $out;
 }
}
