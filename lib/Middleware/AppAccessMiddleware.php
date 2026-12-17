<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Middleware;
use OCA\PlanCheck\Exception\AppAccessDeniedException;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Service\PermissionService;
use OCP\AppFramework\Http\JSONResponse; use OCP\AppFramework\Http;
use OCP\AppFramework\Middleware; use OCP\IRequest; use OCP\IUserSession; use OCP\L10N\IFactory;
/** Access-door gate: anonymous/guest routes exempt; logged-in without door -> uniform 404 (ApiException handles JSON). For pages, throw NotFound -> ApiException only JSON; page handling in PageController. Middleware throws AppAccessDenied; ApiExceptionMiddleware converts to 404 JSON. */
class AppAccessMiddleware extends Middleware {
 public function __construct(private readonly IUserSession $userSession, private readonly PermissionService $perms, private readonly IRequest $request, private readonly IFactory $l10nFactory){}
 public function beforeController($controller,$methodName): void {
   $class=is_object($controller)?get_class($controller):'';
   if(!str_starts_with($class,'OCA\\PlanCheck\\Controller\\')) return;
   if(str_contains($class,'GuestController')) return;
   if(str_contains($class,'CompanionController') && $methodName==='health') return;
   // Agent-credential requests are door-gated by AgentAuthMiddleware's
   // AgentAccessGate against the token owner — a foreign session cookie
   // must never veto an armed agent principal (FM-OV-10).
   if(trim((string)$this->request->getHeader('X-PlanCheck-Agent'))!=='') return;
   $user=$this->userSession->getUser(); if($user===null) return;
   if($this->perms->canAccessApp($user->getUID())) return;
   throw new AppAccessDeniedException();
 }
 public function afterException($controller,$methodName,\Exception $e){
   // Let ApiExceptionMiddleware (registered first, consulted last) render uniform 404.
   throw $e;
 }
}
