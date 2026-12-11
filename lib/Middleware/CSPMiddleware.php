<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Middleware;
use OCA\PlanCheck\Service\CSPService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Middleware; use OCP\IRequest;
class CSPMiddleware extends Middleware {
 public function __construct(private readonly CSPService $csp, private readonly IRequest $request){}
 public function afterController($controller,$methodName,$response){
   $path=(string)$this->request->getPathInfo();
   if(!str_contains($path,'plancheck')) return $response;
   if(!($response instanceof TemplateResponse)) return $response;
   $p=$response->getParams(); $n=$p['cspNonce']??$p['csp_nonce']??'';
   if(is_string($n)&&$n!=='') return $response;
   $ctx=str_contains($path,'/guest')?'guest':'main';
   return $this->csp->applyPolicyWithNonce($response,$ctx);
 }
}
