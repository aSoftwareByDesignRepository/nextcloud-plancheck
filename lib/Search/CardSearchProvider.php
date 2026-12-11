<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Search;
use OCA\PlanCheck\Db\CardMapper; use OCA\PlanCheck\Service\PermissionService; use OCP\IL10N; use OCP\IURLGenerator; use OCP\Search\IProvider; use OCP\Search\ISearchQuery; use OCP\Search\SearchResult; use OCP\Search\SearchResultEntry; use OCP\IUser;
/** FM-17 unified search, role-filtered (NN-12). */
class CardSearchProvider implements IProvider {
 public function __construct(private readonly IL10N $l, private readonly IURLGenerator $url, private readonly CardMapper $cards, private readonly PermissionService $perms) {}
 public function getId(): string { return 'plancheck'; }
 public function getName(): string { return $this->l->t('PlanCheck cards'); }
 public function getOrder(string $route,array $routeParameters): int { return 12; }
 public function search(IUser $user,ISearchQuery $query): SearchResult {
   if(!$this->perms->canAccessApp($user->getUID())) return SearchResult::complete($this->getName(),[]);
   $term=trim($query->getTerm()); if(mb_strlen($term)<2) return SearchResult::complete($this->getName(),[]);
   $limit=max(1,min(25,$query->getLimit())); $entries=[]; $icon=$this->url->imagePath('plancheck','app.svg');
   $boards=[]; foreach($this->perms->boardsForUser($user->getUID()) as $b) $boards[(int)$b->getId()]=$b;
   foreach($boards as $bid=>$b){ foreach($this->cards->searchByTitle($bid,$term) as $c){ $entries[]=new SearchResultEntry($icon,(string)$c->getTitle(),(string)$b->getTitle(),$this->url->linkToRouteAbsolute('plancheck.page.board',['boardId'=>$bid]).'#card-'.(int)$c->getId(),'icon-plancheck',true); if(count($entries)>=$limit) break 2; } }
   return SearchResult::complete($this->getName(),$entries);
 }
}
