<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\Board; use OCA\PlanCheck\Db\Card; use OCA\PlanCheck\Exception\ValidationException; use OCP\App\IAppManager; use OCP\IUserManager; use OCP\Server;
/** FM-12: escalate card -> ticketcheck via EscalationTicketWriteFacade; store plc_links ticket ref. */
class EscalationService {
 public function __construct(private readonly LinkService $links, private readonly IAppManager $apps, private readonly IUserManager $users, private readonly ActivityService $activity) {}
 public function availableFor(string $uid): bool { $u=$this->users->get($uid); if($u===null) return false; try{return $this->apps->isEnabledForUser('ticketcheck',$u)&&class_exists(\OCA\Ticketcheck\Public\EscalationTicketWriteFacade::class)&&class_exists(\OCA\Ticketcheck\Public\EscalationTicketWriteRequest::class);}catch(\Throwable){return false;} }
 public function escalate(Card $card,Board $board,string $actorUid,string $title,string $description,string $idemKey): array {
   if(!$this->availableFor($actorUid)) throw new ValidationException(['ticket'=>'ticketcheck_unavailable']);
   $title=trim($title)!==''?trim($title):(string)$card->getTitle();
   $desc=trim($description)!==''?trim($description):(string)($card->getDescriptionMd()??$title);
   $req=\OCA\Ticketcheck\Public\EscalationTicketWriteRequest::fromArray(['actorUid'=>$actorUid,'title'=>mb_substr($title,0,200),'description'=>mb_substr($desc,0,20000),'category'=>'general','priority'=>'normal','idempotencyKey'=>$idemKey!==''?$idemKey:null]);
   $facade=Server::get(\OCA\Ticketcheck\Public\EscalationTicketWriteFacade::class);
   $res=$facade->createTicket($req);
   if(!$res->ok) throw new ValidationException(['ticket'=>'facade_'.($res->code??'unavailable')]);
   $ticketId=(string)(($res->data??[])['ticketId']??'');
   if($ticketId==='') throw new ValidationException(['ticket'=>'facade_missing_id']);
   $link=$this->links->create($card,$board,$actorUid,'ticketcheck','ticket',$ticketId);
   $this->activity->record($board,(int)$card->getId(),$actorUid,'ticket_escalated',['ticketId'=>$ticketId,'linkId'=>(int)$link->getId()]);
   return ['ticketId'=>$ticketId,'link'=>$this->links->serialize($link,$actorUid),'data'=>$res->data];
 }
}
