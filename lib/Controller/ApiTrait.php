<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Controller;
use OCA\PlanCheck\Exception\NotFoundException; use OCA\PlanCheck\Service\PermissionService; use OCP\AppFramework\Http\DataResponse; use OCP\AppFramework\Http; use OCP\IRequest;
/** Shared API helpers. Envelope {ok,success,data} / {ok:false,error_code,...} (ApiExceptionMiddleware). */
trait ApiTrait {
 protected function ok(array|object $data=null,int $status=200): DataResponse { return new DataResponse(['ok'=>true,'success'=>true,'data'=>$data],$status); }
 protected function uid(PermissionService $p): string { $u=$p->currentUid(); if($u===null) throw new NotFoundException(); $p->requireAppAccess($u); return $u; }
 protected function body(IRequest $r): array { $p=$r->getParams(); $raw=file_get_contents('php://input')?:''; if($raw){ $j=json_decode($raw,true); if(is_array($j)) $p=array_merge($p,$j); } return is_array($p)?$p:[]; }
 protected function str(array $b,string $k,string $def=''): string { return isset($b[$k])&&is_string($b[$k])?$b[$k]:$def; }
 protected function intOrNull(array $b,string $k): ?int { return isset($b[$k])&&$b[$k]!==null&&$b[$k]!==''?(int)$b[$k]:null; }
 protected function strParam(string $name,string $default=''): string { $v=$this->request->getParam($name,$default); if(!is_string($v)) throw new \OCA\PlanCheck\Exception\ValidationException([$name=>'must_be_string']); return $v; }
 protected function boolVal(mixed $v): bool { if(is_bool($v)) return $v; if(is_int($v)||is_float($v)) return $v!=0; if(is_string($v)){ $f=filter_var(trim($v),FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE); return $f??false; } return $v!==null&&$v!==''; }
 protected function boolOrNull(array $b,string $k): ?bool { return array_key_exists($k,$b)?$this->boolVal($b[$k]):null; }
}
