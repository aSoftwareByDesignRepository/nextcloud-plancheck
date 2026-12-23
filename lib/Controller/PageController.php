<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\AppInfo\Application;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Service\NavigationContextService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Service\SettingsSectionCatalog;
use OCA\PlanCheck\Support\AssetRegistrar;
use OCA\PlanCheck\Support\SupportUsLinks;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\{NoAdminRequired,NoCSRFRequired};
use OCP\AppFramework\Http\{TemplateResponse,DataResponse,RedirectResponse};
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IL10N;
use OCP\IConfig;
use OCP\IInitialStateService;
use OCA\PlanCheck\ConfigTransfer\TransferReceiptStore;

class PageController extends Controller {
 public function __construct(IRequest $r, private readonly IURLGenerator $url, private readonly IL10N $l, private readonly PermissionService $perms, private readonly IConfig $config, private readonly IInitialStateService $initialState, private readonly TransferReceiptStore $transferReceipts, private readonly NavigationContextService $nav, private readonly SettingsSectionCatalog $catalog, private readonly \OCA\PlanCheck\Agent\AgentSettingsPayload $agentSettings) { parent::__construct(Application::APP_ID,$r); }
 #[NoAdminRequired] #[NoCSRFRequired] public function index(): RedirectResponse { return new RedirectResponse($this->url->linkToRoute('plancheck.page.dashboard')); }
 #[NoAdminRequired] #[NoCSRFRequired] public function dashboard(): TemplateResponse { return $this->page('dashboard',$this->l->t('Dashboard'),'dashboard','home','',null,null,$this->l->t('Your boards, and the cards assigned to you.')); }
 #[NoAdminRequired] #[NoCSRFRequired] public function overview(): TemplateResponse { return $this->page('overview',$this->l->t('My tasks'),'overview','inbox','',null,null,$this->l->t('Everything assigned to you, across all your boards.')); }
 #[NoAdminRequired] #[NoCSRFRequired] public function board(int $boardId): TemplateResponse { return $this->page('board',$this->boardTitleOr($boardId,$this->l->t('Board')),'board','layout-grid','',$boardId); }
 #[NoAdminRequired] #[NoCSRFRequired] public function timeline(int $boardId): TemplateResponse { return $this->page('timeline',$this->boardTitleOr($boardId,$this->l->t('Timeline')),'timeline','calendar','',$boardId); }
 #[NoAdminRequired] #[NoCSRFRequired] public function calendar(int $boardId): TemplateResponse { return $this->page('calendar',$this->boardTitleOr($boardId,$this->l->t('Calendar')),'calendar','calendar','',$boardId); }
 /** Real board title in the header when the user may see the board; generic fallback otherwise (no existence oracle in the title). */
 private function boardTitleOr(int $boardId, string $fallback): string { $uid=$this->perms->currentUid(); if($uid===null) return $fallback; try{ $title=trim((string)$this->perms->boardOrUniform404($boardId,$uid)->getTitle()); return $title!==''?$title:$fallback; }catch(\Throwable){ return $fallback; } }
 #[NoAdminRequired] #[NoCSRFRequired] public function settings(): RedirectResponse {
   $uid=$this->perms->currentUid(); $isAdmin=$uid!==null&&$this->perms->canManageSettings($uid);
   return new RedirectResponse($this->url->linkToRoute('plancheck.page.settingsSection',['section'=>SettingsSectionCatalog::defaultSectionFor($isAdmin)]));
 }
 #[NoAdminRequired] #[NoCSRFRequired] public function settingsSection(string $section): TemplateResponse {
   if(!$this->catalog->isSection($section)) throw new NotFoundException();
   \OCP\Util::addStyle('plancheck','common/file-drop'); \OCP\Util::addScript('plancheck','common/file-drop');
   $uid=$this->perms->currentUid(); $isAdmin=$uid!==null&&$this->perms->canManageSettings($uid);
   $denied=$this->catalog->isAdminSection($section)&&!$isAdmin;
   // Literal slug→partial allowlist map (request input never concatenated into a path).
   $partialMap=['access'=>'access','boards'=>'boards','license'=>'license','agent'=>'agent','import'=>'import','administration'=>'administration','personal'=>'personal','support'=>'support'];
   if($section==='agent'&&!$denied){
     \OCP\Util::addScript('plancheck','agent-access');
     \OCP\Util::addStyle('plancheck','agent-access');
   }
   $extra=[
     'settingsSection'=>$section,
     'settingsDenied'=>$denied,
     'settingsPartial'=>$denied?null:($partialMap[$section]??null),
     'settingsSections'=>SettingsSectionCatalog::visibleSections($isAdmin),
     'supportUsLinks'=>$section==='support'&&!$denied?new SupportUsLinks('PlanCheck'):null,
     'agentAccess'=>$section==='agent'&&!$denied&&$uid!==null?$this->agentSettings->payload($uid):[],
   ];
   return $this->page('settings',$this->catalog->label($this->l,$section),'settings','settings',$this->catalog->help($this->l,$section),null,$section,'',$extra);
 }
 #[NoAdminRequired] #[NoCSRFRequired] public function accessDenied(): TemplateResponse { return $this->page('denied',$this->l->t('No access'),'denied','denied'); }
 #[NoAdminRequired] #[NoCSRFRequired] public function getTranslations(string $locale='en'): DataResponse { return new DataResponse(['locale'=>$locale]); }
 private function page(string $pageId,string $title,string $template,string $icon,string $help='',?int $boardId=null,?string $settingsSection=null,string $helpOverride='',array $extra=[]): TemplateResponse {
   AssetRegistrar::register($pageId==='denied'?'':$pageId);
   $uid=$this->perms->currentUid(); $isAdmin=$uid!==null&&$this->perms->canManageSettings($uid);
   try{ $this->initialState->provideInitialState('plancheck','boot',['apiBase'=>'/api','role'=>['label'=>$isAdmin?$this->l->t('App admin'):$this->l->t('Member')],'userId'=>$uid,'isAdmin'=>$isAdmin,'shortcutsEnabled'=>$uid!==null&&(string)$this->config->getUserValue($uid,'plancheck','shortcuts_enabled','1')!=='0','historyVerbsHidden'=>$uid!==null?\OCA\PlanCheck\Support\HistoryVerbCatalog::prune(json_decode((string)$this->config->getUserValue($uid,'plancheck','history_verbs_hidden','[]'),true)):[],'boardPrefs'=>$uid!==null?\OCA\PlanCheck\Support\BoardPrefs::prune(json_decode((string)$this->config->getUserValue($uid,'plancheck','board_prefs','{}'),true)):[]]); }catch(\Throwable){}
   $nav=$this->nav->build($pageId,$boardId,$uid,$isAdmin,$settingsSection);
   $locale=$this->l->getLanguageCode()?:'en'; $lang=str_replace('_','-',$locale);
   $params=[
     'pageId'=>$pageId,'pageTemplate'=>$template,'pageTitle'=>$title,'pageHelp'=>$helpOverride!==''?$helpOverride:$help,'pageIcon'=>$icon,
     'roleLabel'=>$isAdmin?$this->l->t('App admin'):$this->l->t('Member'),'brandIcon'=>'layout-grid','brandTitle'=>$this->l->t('PlanCheck'),'brandSubtitle'=>$this->l->t('Boards, time and proof'),
     'navGroups'=>$nav['navGroups'],'settingsNav'=>$nav['settingsNav'],'boardId'=>$boardId,'settingsSection'=>$settingsSection??'',
     'urls'=>['home'=>$this->url->linkToRoute('plancheck.page.dashboard'),'overview'=>$this->url->linkToRoute('plancheck.page.overview'),'settings'=>$this->url->linkToRoute('plancheck.page.settings'),'settingsPersonal'=>$this->url->linkToRoute('plancheck.page.settingsSection',['section'=>'personal']),'boardView'=>$boardId!==null?$this->url->linkToRoute('plancheck.page.board',['boardId'=>$boardId]):'','boardTimeline'=>$boardId!==null?$this->url->linkToRoute('plancheck.page.timeline',['boardId'=>$boardId]):'','boardCalendar'=>$boardId!==null?$this->url->linkToRoute('plancheck.page.calendar',['boardId'=>$boardId]):''],
     'clientHints'=>['locale'=>$lang,'htmlLang'=>$lang,'timezone'=>'UTC'],
     'hideScopeStrip'=>false,'teacherDismissed'=>$uid!==null&&(string)$this->config->getUserValue($uid,'plancheck','teacher_dismissed','0')==='1','isSystemAdmin'=>$uid!==null&&$this->perms->isSystemAdmin($uid),'isAppAdmin'=>$isAdmin,'transferLastReceipt'=>$this->transferReceipts->lastReceipt(),
   ];
   return new TemplateResponse(Application::APP_ID,'main',array_merge($params,$extra));
 }
}
