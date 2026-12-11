<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Middleware;
use OCA\PlanCheck\Exception\AppAccessDeniedException;
use OCA\PlanCheck\Exception\ForbiddenRoleException;
use OCA\PlanCheck\Exception\NotFoundException;
use OCA\PlanCheck\Exception\RevisionConflictException;
use OCA\PlanCheck\Exception\SessionCsrfException;
use OCA\PlanCheck\Exception\ValidationException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
/** Catch-all JSON envelope for PlanCheck API surfaces (ticketcheck pattern). Registered FIRST. */
class ApiExceptionMiddleware extends Middleware {
 public function __construct(private readonly IRequest $request, private readonly IFactory $l10nFactory, private readonly LoggerInterface $logger) {}
 public function afterException($controller,$methodName,\Exception $exception): JSONResponse {
   if (!$this->isJsonSurface()) throw $exception;
   $l=$this->l10nFactory->get('plancheck');
   if ($exception instanceof NotFoundException || $exception instanceof AppAccessDeniedException) {
     return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>'not_found','message'=>$l->t('Not found.')],'error_code'=>'not_found','message'=>$l->t('Not found.')], Http::STATUS_NOT_FOUND);
   }
   if ($exception instanceof ForbiddenRoleException) {
     return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>'forbidden_role','message'=>$l->t('Insufficient board role.')],'error_code'=>'forbidden_role','message'=>$l->t('Insufficient board role.')], Http::STATUS_FORBIDDEN);
   }
   if ($exception instanceof RevisionConflictException) {
     return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>'revision_conflict','message'=>$l->t('This card was changed. Please review the latest version.')],'error_code'=>'revision_conflict','message'=>$l->t('This card was changed.'),'card'=>$exception->getFreshCard()], Http::STATUS_CONFLICT);
   }
   if ($exception instanceof ValidationException) {
     $code=$exception->getErrorCode(); $status=$code==='rate_limited'?Http::STATUS_TOO_MANY_REQUESTS:Http::STATUS_UNPROCESSABLE_ENTITY;
     if ($code==='idempotency_payload_mismatch') $status=Http::STATUS_UNPROCESSABLE_ENTITY;
     return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>$code,'message'=>$l->t('Please check your input.'),'fields'=>$exception->getErrors()],'error_code'=>$code,'message'=>$l->t('Please check your input.'),'fields'=>$exception->getErrors()], $status);
   }
   if ($exception instanceof SessionCsrfException) {
     return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>'CSRF_FAILED'],'error_code'=>'CSRF_FAILED'], Http::STATUS_PRECONDITION_FAILED);
   }
   $this->logger->error('PlanCheck API request failed',['app'=>'plancheck','exception'=>$exception]);
   $msg=$l->t('An error occurred.'); if (method_exists($l,'t')) {}
   return new JSONResponse(['ok'=>false,'success'=>false,'error'=>['code'=>'internal_error','type'=>'internal','message'=>$msg],'error_code'=>'internal_error','message'=>$msg], Http::STATUS_INTERNAL_SERVER_ERROR);
 }
 private function isJsonSurface(): bool {
   $path=(string)$this->request->getPathInfo();
   if (str_contains($path,'/api/')||str_contains($path,'/api/v1/')||str_contains($path,'/apps/plancheck/api')||str_ends_with($path,'/guest/exchange')) return true;
   $a=strtolower((string)$this->request->getHeader('Accept'));
   return str_contains($a,'application/json')||str_contains($a,'+json');
 }
}
