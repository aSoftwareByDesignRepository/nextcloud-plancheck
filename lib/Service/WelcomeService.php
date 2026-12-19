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
   $cols=[$this->l->t('To do'),$this->l->t('Doing'),$this->l->t('Done')];
   $board=$this->boards->create($uid,$this->l->t('Welcome to PlanCheck'),null,$cols);
   $columns=$this->cols->forBoard((int)$board->getId());
   /* Seeded content goes through the user's own catalog: hardcoded EN/DE
      arrays silently fell back to English for every other shipped locale. */
   $seed=[
     [0,$this->l->t('Drag a card to another column'),$this->l->t('Move me to Doing — or press Enter on a card and use "Move card".')],
     [0,$this->l->t('Add your first card'),$this->l->t('Title is enough. Everything else lives in card detail.')],
     [1,$this->l->t('Book time from a card'),$this->l->t('Link a project on a card and book time — it lands directly in ProjectCheck.')],
     [1,$this->l->t('Add labels and assignees'),$this->l->t('Labels make status visible, assignees make ownership clear.')],
     [2,$this->l->t('Tick off checklist items'),$this->l->t('Open a card and work through its checklist.')],
     [2,$this->l->t('Share this board with your team'),$this->l->t('Via the board menu: invite users or groups.')],
   ];
   foreach($seed as [$ci,$title,$desc]){ if(isset($columns[$ci])) $this->cards->create($board,$columns[$ci],$uid,$title,$desc); }
   $this->mark($uid);
   return $board;
 }
 public function mark(string $uid): void { $this->config->setUserValue($uid,'plancheck','welcome_seeded','1'); }
}
