<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Service;
use OCA\PlanCheck\Db\Board; use OCA\PlanCheck\Db\GuestToken; use OCA\PlanCheck\Db\GuestTokenMapper;
use OCA\PlanCheck\Exception\NotFoundException; use OCA\PlanCheck\Exception\ValidationException;
use OCA\PlanCheck\Support\DbError;
use OCP\AppFramework\Utility\ITimeFactory; use OCP\IConfig;
/** Guest tokens (FM-19): >=128-bit CSPRNG, SHA-256 at rest, default 90d expiry, never NULL by UI, throttled validation via RateLimitService at controller. */
class GuestTokenService {
 public function __construct(private readonly GuestTokenMapper $mapper, private readonly LicenseService $license, private readonly IConfig $config, private readonly ITimeFactory $time, private readonly PermissionService $perms, private readonly ActivityService $activity) {}
 public function portalEnabled(): bool { return (int)$this->config->getAppValue('plancheck','guest_portal_enabled','0')===1; }
 public function assertPortalUsable(): void { if(!$this->portalEnabled()||!$this->license->canUseGuestPortal()) throw new ValidationException(['license'=>'license_required']); }
 /** @return array{token:GuestToken,plain:string} */
 public function create(Board $board,string $actorUid,string $label,?int $expiryDays=null): array {
   $this->assertPortalUsable();
   $label=trim($label); if($label===''||mb_strlen($label)>191) throw new ValidationException(['label'=>'label_invalid']);
   $days=$expiryDays??90; if($days<1||$days>3650) throw new ValidationException(['expires_days'=>'expiry_invalid']);
   for($attempt=0;;$attempt++){
     $plain=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'='); // 256-bit, shown once
     $hash=hash('sha256',$plain);
     $t=new GuestToken(); $t->setBoardId((int)$board->getId()); $t->setTokenHash($hash); $t->setScope('board'); $t->setLabel($label);
     $t->setExpiresAt($this->time->getDateTime()->modify("+{$days} days")->format('Y-m-d H:i:s'));
     $t->setCreatedBy($actorUid); $t->setCreatedAt($this->time->getDateTime()->format('Y-m-d H:i:s'));
     try{ $t=$this->mapper->insert($t); break; }
     catch(\Throwable $e){
       // A hash collision is practically impossible with 256-bit CSPRNG,
       // but it (or a concurrent duplicate) must never surface as an opaque
       // 500: mint a fresh token once, then fail honestly.
       if($attempt>=1||!DbError::isUniqueConstraint($e)) throw $e;
     }
   }
   $this->activity->record($board,null,$actorUid,'guest_token_created',['label'=>$label]);
   return ['token'=>$t,'plain'=>$plain];
 }
 public function revoke(GuestToken $t,Board $board,string $actorUid): void {
   $t->setRevokedAt($this->time->getDateTime()->format('Y-m-d H:i:s'));
   try{ $this->mapper->update($t); }
   catch(\Throwable $e){
     // token_hash never changes on this update, but classify anyway so a
     // UNIQUE race surfaces as a domain error, never an opaque 500.
     if(DbError::isUniqueConstraint($e)) throw new ValidationException(['token'=>'token_conflict']);
     throw $e;
   }
   $this->activity->record($board,null,$actorUid,'guest_token_revoked',[]);
 }
 public function resolve(string $plain): ?GuestToken {
   if($plain===''||!$this->portalEnabled()||!$this->license->canUseGuestPortal()) return null;
   $t=$this->mapper->findByHash(hash('sha256',$plain)); if($t===null) return null;
   if($t->getRevokedAt()!==null) return null;
   $exp=$t->getExpiresAt(); if($exp!==null && $exp < gmdate('Y-m-d H:i:s')) return null;
   return $t;
 }
 public function tokenOr404(int $id,int $boardId): GuestToken { try{$t=$this->mapper->find($id);}catch(\Throwable){throw new NotFoundException();} if(!$t instanceof GuestToken||(int)$t->getBoardId()!==$boardId) throw new NotFoundException(); return $t; }
 public function serialize(GuestToken $t): array { return ['id'=>(int)$t->getId(),'boardId'=>(int)$t->getBoardId(),'scope'=>(string)$t->getScope(),'label'=>(string)$t->getLabel(),'expiresAt'=>$t->getExpiresAt(),'revokedAt'=>$t->getRevokedAt(),'createdBy'=>(string)$t->getCreatedBy(),'createdAt'=>$t->getCreatedAt()]; }
}
