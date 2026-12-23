<?php
declare(strict_types=1);
namespace OCA\PlanCheck\AppInfo;
use OCA\PlanCheck\Service\CsrfTokenValidator; use OCA\PlanCheck\Support\NavGate;
use OCA\PlanCheck\Repair\VerifyDeployedTree;
use OCP\AppFramework\App; use OCP\AppFramework\Bootstrap\{IBootContext,IBootstrap,IRegistrationContext};
class Application extends App implements IBootstrap {
 public const APP_ID='plancheck';
 public function __construct(array $urlParams=[]){ parent::__construct(self::APP_ID,$urlParams); }
 public function register(IRegistrationContext $ctx): void {
   // Deployed-tree guard: verify the uploaded file tree before migrations run.
   $ctx->registerService(VerifyDeployedTree::class, fn($c)=>new VerifyDeployedTree());
   // Middleware order: ApiException FIRST (consulted last in afterException).
   $ctx->registerMiddleware(\OCA\PlanCheck\Middleware\ApiExceptionMiddleware::class);
   $ctx->registerMiddleware(\OCA\PlanCheck\Middleware\AppAccessMiddleware::class);
   $ctx->registerMiddleware(\OCA\PlanCheck\Middleware\CSPMiddleware::class);
   $ctx->registerService(CsrfTokenValidator::class, fn($c)=>new CsrfTokenValidator($c->get(\OC\Security\CSRF\CsrfTokenManager::class)));
   $ctx->registerMiddleware(\OCA\PlanCheck\Middleware\SessionCsrfMiddleware::class);
   $ctx->registerService(\OCA\PlanCheck\ConfigTransfer\TransferPendingStore::class, fn($c)=>new \OCA\PlanCheck\ConfigTransfer\TransferPendingStore($c->get(\OCP\Files\IRootFolder::class), $c->get(\OCP\IConfig::class), 'plancheck', $c->get(\Psr\Log\LoggerInterface::class)));
   $ctx->registerService(\OCA\PlanCheck\ConfigTransfer\TransferReceiptStore::class, fn($c)=>new \OCA\PlanCheck\ConfigTransfer\TransferReceiptStore($c->get(\OCP\IConfig::class), 'plancheck'));
   $ctx->registerService(\OCA\PlanCheck\ConfigTransfer\TransferService::class, fn($c)=>new \OCA\PlanCheck\ConfigTransfer\TransferService($c->get(\OCP\IDBConnection::class), $c->get(\OCP\IConfig::class), $c->get(\OCP\IUserManager::class), $c->get(\OCP\IGroupManager::class), $c->get(\OCP\Files\IRootFolder::class), $c->get(\OCP\App\IAppManager::class), $c->get(\OCP\Lock\ILockingProvider::class), $c->get(\OCP\IURLGenerator::class), $c->get(\Psr\Log\LoggerInterface::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferManifest::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferHooks::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferPendingStore::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferReceiptStore::class), 'plancheck', $c->get(\OCP\IAppConfig::class)));
   $ctx->registerService(\OCA\PlanCheck\BackgroundJob\TransferApplyJob::class, fn($c)=>new \OCA\PlanCheck\BackgroundJob\TransferApplyJob($c->get(\OCP\AppFramework\Utility\ITimeFactory::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferService::class), $c->get(\OCP\Lock\ILockingProvider::class), $c->get(\OCP\BackgroundJob\IJobList::class), $c->get(\Psr\Log\LoggerInterface::class)));
   $ctx->registerService(\OCA\PlanCheck\Controller\TransferApiController::class, fn($c)=>new \OCA\PlanCheck\Controller\TransferApiController(self::APP_ID, $c->get(\OCP\IRequest::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferHooks::class), $c->get(\OCA\PlanCheck\ConfigTransfer\TransferService::class), $c->get(\OCP\BackgroundJob\IJobList::class), $c->get(\OCP\Security\Bruteforce\IThrottler::class), $c->get(\OCP\IGroupManager::class), $c->get(\OCP\IUserSession::class), $c->get(\OCP\L10N\IFactory::class)));
   $ctx->registerDashboardWidget(\OCA\PlanCheck\Dashboard\MyCardsWidget::class);
   $ctx->registerNotifierService(\OCA\PlanCheck\Notification\Notifier::class);
   if(method_exists($ctx,'registerReferenceProvider')) $ctx->registerReferenceProvider(\OCA\PlanCheck\Reference\CardReferenceProvider::class);
   if(method_exists($ctx,'registerSearchProvider')) $ctx->registerSearchProvider(\OCA\PlanCheck\Search\CardSearchProvider::class);
   // _shared/agent-auth pack — scoped AI-agent tokens (FM-OV-10, suite MCP
   // contract). The middleware verifies token, seat, scope, confirm gate
   // and mutation budget before a tool route runs.
   $ctx->registerService(\OCA\PlanCheck\Repair\EnsureAgentTables::class, fn($c)=>new \OCA\PlanCheck\Repair\EnsureAgentTables($c->get(\OCP\IDBConnection::class)));
   $ctx->registerService(\OCA\PlanCheck\Repair\UninstallAgentTables::class, fn($c)=>new \OCA\PlanCheck\Repair\UninstallAgentTables($c->get(\OCP\IDBConnection::class)));
   $ctx->registerService(\OCA\PlanCheck\Agent\AgentManifest::class, fn($c)=>new \OCA\PlanCheck\Agent\AgentManifest(self::APP_ID,\dirname(__DIR__,2).'/appinfo/agent-manifest.json'));
   $ctx->registerService(\OCA\PlanCheck\Agent\AgentSeatGate::class, fn($c)=>new \OCA\PlanCheck\Agent\PlanCheckAgentSeatGate($c->get(\OCA\PlanCheck\Service\LicenseService::class)));
   $ctx->registerService(\OCA\PlanCheck\Agent\AgentAccessGate::class, fn($c)=>new \OCA\PlanCheck\Agent\PlanCheckAgentAccessGate($c->get(\OCA\PlanCheck\Service\PermissionService::class)));
   $ctx->registerService(\OCA\PlanCheck\Middleware\AgentAuthMiddleware::class, fn($c)=>new \OCA\PlanCheck\Middleware\AgentAuthMiddleware(
     $c->get(\OCP\IRequest::class),
     $c->get(\OCA\PlanCheck\Agent\AgentContext::class),
     $c->get(\OCA\PlanCheck\Agent\AgentTokenService::class),
     $c->get(\OCA\PlanCheck\Agent\AgentManifest::class),
     $c->get(\OCA\PlanCheck\Agent\AgentSeatGate::class),
     $c->get(\OCA\PlanCheck\Agent\AgentAuditMapper::class),
     $c->get(\Psr\Log\LoggerInterface::class),
     self::APP_ID,
     $c->get(\OCA\PlanCheck\Agent\AgentWebhookDispatcher::class),
     $c->get(\OCA\PlanCheck\Agent\AgentAccessGate::class),
     $c->get(\OCP\L10N\IFactory::class),
   ));
   $ctx->registerMiddleware(\OCA\PlanCheck\Middleware\AgentAuthMiddleware::class);
   $ctx->registerEventListener(\OCP\User\Events\UserDeletedEvent::class, \OCA\PlanCheck\Listener\AgentUserDeletedListener::class);
   $ctx->registerEventListener(\OCP\User\Events\UserDeletedEvent::class, \OCA\PlanCheck\Listener\SavedViewUserDeletedListener::class);
   $ctx->registerEventListener(\OCP\User\Events\UserDeletedEvent::class, \OCA\PlanCheck\Listener\TemplateUserDeletedListener::class);
 }
 public function boot(IBootContext $ctx): void {
   $c=$ctx->getAppContainer();
   NavGate::register($c,'plancheck.page.dashboard','app.svg','PlanCheck',80,function(string $uid,$cont): bool {
     try{ return $cont->get(\OCA\PlanCheck\Service\PermissionService::class)->canAccessApp($uid); }catch(\Throwable){ return false; }
   });
   // Ensure settings section icon discovery (IIconSection auto-discovered via info.xml <settings>).
 }
}
