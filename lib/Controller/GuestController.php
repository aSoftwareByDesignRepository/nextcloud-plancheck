<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application; use OCA\PlanCheck\Db\{GuestTokenMapper,BoardMapper,ColumnEntityMapper,CardMapper,PlcCommentMapper};
use OCA\PlanCheck\Exception\{NotFoundException,ValidationException};
use OCA\PlanCheck\Service\{PermissionService,GuestTokenService,CommentService,CardService,RateLimitService,LicenseService,BoardService,ActivityService};
use OCP\AppFramework\Controller; use OCP\AppFramework\Http\Attribute\{NoAdminRequired,PublicPage,NoCSRFRequired}; use OCP\AppFramework\Http\{DataResponse,TemplateResponse,RedirectResponse};
use OCP\IRequest; use OCP\ISession; use OCP\IURLGenerator; use OCP\IL10N; use OCP\AppFramework\Http;
#[NoAdminRequired]
class GuestController extends Controller { use ApiTrait;
 #[NoAdminRequired] public function __construct(IRequest $r, private readonly PermissionService $perms, private readonly GuestTokenService $tokens, private readonly GuestTokenMapper $tokenMapper, private readonly BoardMapper $boards, private readonly ColumnEntityMapper $cols, private readonly CardMapper $cards, private readonly PlcCommentMapper $comments, private readonly CommentService $commentSvc, private readonly CardService $cardSvc, private readonly RateLimitService $rate, private readonly LicenseService $license, private readonly BoardService $boardSvc, private readonly ActivityService $activitySvc, private readonly ISession $session, private readonly IURLGenerator $url, private readonly IL10N $l) { parent::__construct(Application::APP_ID,$r); }
 // --- member token lifecycle ---
 #[NoAdminRequired] public function listTokens(int $boardId): DataResponse { $uid=$this->uid($this->perms); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); return $this->ok(['tokens'=>array_map(fn($t)=>$this->tokens->serialize($t),$this->tokenMapper->findByBoard($boardId)),'portalEnabled'=>$this->tokens->portalEnabled(),'licensed'=>$this->license->canUseGuestPortal()]); }
 #[NoAdminRequired] public function createToken(int $boardId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $b=$this->body($this->request); $r=$this->tokens->create($board,$uid,$this->str($b,'label'),$this->intOrNull($b,'expiresDays')); return $this->ok(['token'=>$this->tokens->serialize($r['token']),'plainToken'=>$r['plain']]); }
 #[NoAdminRequired] public function revokeToken(int $boardId,int $tokenId): DataResponse { $uid=$this->uid($this->perms); $this->rate->mutations($uid); $board=$this->perms->boardOrUniform404($boardId,$uid); $this->perms->requireBoardRole($uid,$board,'manager'); $t=$this->tokens->tokenOr404($tokenId,$boardId); $this->tokens->revoke($t,$board,$uid); return $this->ok(['revoked'=>true]); }
 // --- guest portal (token via POST exchange or X-PlanCheck-Guest header; never query string) ---
 #[PublicPage] #[NoCSRFRequired]
 #[NoAdminRequired] public function exchange(): DataResponse { $b=$this->body($this->request); $plain=$this->str($b,'token')?:(string)$this->request->getHeader('X-PlanCheck-Guest'); $this->rate->assertWithin('guest_validate','guest:'.($this->request->getRemoteAddress()??'anon'),30,60); $t=$this->tokens->resolve($plain); if($t===null) throw new NotFoundException(); $this->session->set('plc_guest_board',(int)$t->getBoardId()); $this->session->set('plc_guest_hash',(string)$t->getTokenHash()); return $this->ok(['boardId'=>(int)$t->getBoardId(),'label'=>(string)$t->getLabel()]); }
 private function guestBoard(): array { $bid=(int)($this->session->get('plc_guest_board')??0); $hash=(string)($this->session->get('plc_guest_hash')??''); $header=(string)$this->request->getHeader('X-PlanCheck-Guest'); $t=null; if($header!=='') $t=$this->tokens->resolve($header); elseif($hash!==''){ $cand=$this->tokenMapper->findByHash($hash); if($cand!==null&&$cand->getRevokedAt()===null&&($cand->getExpiresAt()===null||$cand->getExpiresAt()>=gmdate('Y-m-d H:i:s'))&&$this->tokens->portalEnabled()&&$this->license->canUseGuestPortal()) $t=$cand; } if($t===null||(int)$t->getBoardId()!==$bid) throw new NotFoundException(); $board=$this->boards->findNotDeleted($bid); if($board===null) throw new NotFoundException(); return [$board,$t]; }
 #[PublicPage] #[NoCSRFRequired]
 #[NoAdminRequired] public function guestBoardData(): DataResponse { [$board]= $this->guestBoard(); $allCols=$this->cols->findByBoard((int)$board->getId()); $colCards=[]; $allCards=[]; foreach($allCols as $col){ $cc=$this->cards->findByColumn((int)$col->getId()); $colCards[(int)$col->getId()]=$cc; foreach($cc as $c) $allCards[]=$c; } $serById=[]; foreach($this->cardSvc->serializeMany($allCards,$board) as $s) $serById[$s['id']]=$s; $cols=[]; foreach($allCols as $col){ $cards=[]; foreach($colCards[(int)$col->getId()] as $c){ $s=$serById[(int)$c->getId()]; $s['comments']=array_map(fn($cm)=>['id'=>(int)$cm->getId(),'authorUid'=>(string)$cm->getAuthorUid(),'body'=>(string)$cm->getBody(),'createdAt'=>$cm->getCreatedAt()],$this->comments->findByCard((int)$c->getId())); unset($s['descriptionMd']); $cards[]=$s; } $cols[]=['id'=>(int)$col->getId(),'title'=>(string)$col->getTitle(),'cards'=>$cards]; } // §12 guest activity subset: moves/done toggles ONLY — never comments,
    // diffs or member payloads. Actor uids are omitted (privacy minimization).
    $safeVerbs=['card_moved','checkitem_done','checkitem_reopened'];
    $activity=[];
    foreach($this->activitySvc->forBoard((int)$board->getId(),100) as $a){
      if(!in_array((string)$a->getVerb(),$safeVerbs,true)) continue;
      $activity[]=['verb'=>(string)$a->getVerb(),'cardId'=>$a->getCardId()!==null?(int)$a->getCardId():null,'createdAt'=>(string)$a->getCreatedAt()];
      if(count($activity)>=20) break;
    }
    return $this->ok(['board'=>$this->boardSvc->serialize($board,'guest'),'columns'=>$cols,'activity'=>$activity]); }
 #[PublicPage] #[NoCSRFRequired]
 #[NoAdminRequired] public function guestComment(int $cardId): DataResponse { [$board]=$this->guestBoard(); $card=$this->cardSvc->cardOr404($cardId); if((int)$card->getBoardId()!==(int)$board->getId()) throw new NotFoundException(); $b=$this->body($this->request); $c=$this->commentSvc->add($card,$board,'guest',$this->str($b,'body')); return $this->ok(['comment'=>$this->commentSvc->serialize($c)]); }
 #[PublicPage] #[NoCSRFRequired]
 #[NoAdminRequired] public function guestPage(): TemplateResponse { \OCA\PlanCheck\Support\AssetRegistrar::registerPublic('guest'); return new TemplateResponse(Application::APP_ID,'guest',['pageTitle'=>$this->l->t('Guest board')],'guest'); }
 #[PublicPage] #[NoCSRFRequired]
 #[NoAdminRequired] public function guestLanding(): TemplateResponse { \OCA\PlanCheck\Support\AssetRegistrar::registerPublic('guest'); return new TemplateResponse(Application::APP_ID,'guest',['pageTitle'=>$this->l->t('Guest board')],'guest'); }
}
