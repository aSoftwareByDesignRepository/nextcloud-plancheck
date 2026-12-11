<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Middleware;
use OCA\PlanCheck\Exception\SessionCsrfException;
use OCA\PlanCheck\Service\CsrfTokenValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest; use OCP\IUserSession;
/** Session mutations require requesttoken; Basic/anonymous exempt (ticketcheck pattern). */
class SessionCsrfMiddleware extends Middleware {
 private const MUT=['POST','PUT','PATCH','DELETE'];
 public function __construct(private readonly IRequest $request, private readonly IUserSession $userSession, private readonly CsrfTokenValidator $csrf) {}
 public function beforeController($controller,$methodName): void {
   $class=is_object($controller)?get_class($controller):'';
   if(!str_starts_with($class,'OCA\\PlanCheck\\Controller\\')) return;
   if(!in_array($this->request->getMethod(),self::MUT,true)) return;
   $auth=strtolower((string)$this->request->getHeader('Authorization'));
   if(str_starts_with($auth,'basic ')) return;
   // Anonymous NC sessions are exempt above (guest portal carries its own
   // plc_guest session + token-hash check in the controller). A LOGGED-IN
   // user's session cookie must never ride a /guest/ path without a
   // requesttoken — no blanket guest exemption.
   if($this->userSession->getUser()===null) return;
   $token=$this->request->getParam('requesttoken');
   if(!is_string($token)||$token===''){ $h=(string)$this->request->getHeader('requesttoken'); $token=$h!==''?$h:null; }
   if($token===null||!$this->csrf->isValid($token)) throw new SessionCsrfException();
 }
 public function afterException($controller,$methodName,\Exception $e): JSONResponse {
   if(!$e instanceof SessionCsrfException) throw $e;
   return new JSONResponse(['ok'=>false,'error'=>['code'=>'CSRF_FAILED'],'error_code'=>'CSRF_FAILED'],Http::STATUS_PRECONDITION_FAILED);
 }
}
