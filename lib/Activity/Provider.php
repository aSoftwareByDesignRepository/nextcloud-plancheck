<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Activity;
use OCP\Activity\Exceptions\UnknownActivityException; use OCP\Activity\IEvent; use OCP\Activity\IProvider; use OCP\IL10N; use OCP\IURLGenerator; use OCP\IUserManager;
/** FM-17 NC Activity app provider. */
class Provider implements IProvider {
 public function __construct(private readonly IL10N $l, private readonly IURLGenerator $url, private readonly IUserManager $users) {}
 public function parse($language,IEvent $event,?IEvent $previousEvent=null): IEvent {
   if($event->getApp()!=='plancheck') throw new UnknownActivityException();
   $p=$event->getSubjectParameters(); $actor=(string)($p['actor']??''); $u=$actor!==''?$this->users->get($actor):null;
   $verbs=['card_assigned'=>'{actor} was assigned to card {card}','card_due'=>'Card {card} is due','card_due_soon'=>'Card {card} is due soon','card_created'=>'{actor} created card {card}','card_moved'=>'{actor} moved card {card}'];
   $subj=$event->getSubject(); if(!isset($verbs[$subj])) throw new UnknownActivityException();
   $event->setParsedSubject($this->l->t($verbs[$subj],['actor'=>$u?$u->getDisplayName():$actor,'card'=>(string)($p['cardTitle']??'card')]))->setIcon($this->url->imagePath('plancheck','app-dark.svg'));
   if(isset($p['cardId'])) $event->setLink($this->url->linkToRouteAbsolute('plancheck.page.board',['boardId'=>(int)($p['boardId']??0)]).'#card-'.(int)$p['cardId']);
   return $event;
 }
}
