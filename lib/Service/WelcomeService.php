<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\BoardMapper; use OCP\IConfig; use OCP\IL10N;
/** FM-18 welcome seeding: per-user, once (user config flag), localized. Deleted welcome never recreates (flag persists). */
class WelcomeService {
 public function __construct(private readonly IConfig $config, private readonly BoardService $boards, private readonly ColumnService $cols, private readonly CardService $cards, private readonly PermissionService $perms, private readonly BoardMapper $boardMapper, private readonly IL10N $l) {}
 public function ensureWelcome(string $uid): ?\OCA\PlanCheck\Db\Board {
   if((string)$this->config->getUserValue($uid,'plancheck','welcome_seeded','0')==='1') return null;
   // Only seed when user has no boards at all (first-run).
   if($this->perms->boardsForUser($uid)!==[]) { $this->mark($uid); return null; }
   $isDe=str_starts_with(strtolower($this->l->getLanguageCode()??'en'),'de');
   $cols=$isDe?['Zu erledigen','In Arbeit','Erledigt']:['To do','Doing','Done'];
   $board=$this->boards->create($uid,$isDe?'Willkommen bei PlanCheck':'Welcome to PlanCheck',null,$cols);
   $columns=$this->cols->forBoard((int)$board->getId());
   $seed=$isDe?[
     [0,'Ziehe eine Karte in eine andere Spalte','Verschiebe mich nach „In Arbeit“ — oder drücke Enter auf einer Karte und nutze „Karte verschieben“.'],
     [0,'Füge deine erste Karte hinzu','Titel genügt. Alles Weitere lebt in der Kartendetailansicht.'],
     [1,'Buche Zeit aus einer Karte','Verknüpfe ein Projekt aus PlanCheck-Karte und buche Zeit — sie landet direkt in ProjectCheck.'],
     [1,'Vergib Labels und Zuständige','Labels machen Status sichtbar, Zuständige machen Verantwortung klar.'],
     [2,'Hake Checklisten ab','Öffne eine Karte und arbeite die Checkliste ab.'],
     [2,'Teile dieses Board mit deinem Team','Über die drei Punkte am Board: Nutzer oder Gruppen einladen.'],
   ]:[
     [0,'Drag a card to another column','Move me to Doing — or press Enter on a card and use "Move card".'],
     [0,'Add your first card','Title is enough. Everything else lives in card detail.'],
     [1,'Book time from a card','Link a project on a card and book time — it lands directly in ProjectCheck.'],
     [1,'Add labels and assignees','Labels make status visible, assignees make ownership clear.'],
     [2,'Tick off checklist items','Open a card and work through its checklist.'],
     [2,'Share this board with your team','Via the board menu: invite users or groups.'],
   ];
   foreach($seed as [$ci,$title,$desc]){ if(isset($columns[$ci])) $this->cards->create($board,$columns[$ci],$uid,$title,$desc); }
   $this->mark($uid);
   return $board;
 }
 public function mark(string $uid): void { $this->config->setUserValue($uid,'plancheck','welcome_seeded','1'); }
}
