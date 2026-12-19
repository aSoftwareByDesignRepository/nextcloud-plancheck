<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Public;
use OCA\PlanCheck\Db\MobileIdem;
use OCA\PlanCheck\Db\MobileIdemMapper;
use OCA\PlanCheck\Service\CardService;
use OCA\PlanCheck\Service\ColumnService;
use OCA\PlanCheck\Service\PermissionService;
use OCA\PlanCheck\Support\DbError;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
/**
 * Expose (FM-10): siblings create cards. Idempotent per (actor,idempotencyKey)
 * via the plc_mobile_idem store (namespaced 'facade:' keys, companion-style
 * request-hash mismatch). Dedup applies to EVERY non-empty key: short safe
 * keys are stored raw; long/unsafe keys are stored as
 * 'facade:' . sha256(key) truncated to the 64-char column. Claim-first:
 * the idempotency row is inserted BEFORE the card is created, so concurrent
 * same-key calls cannot both create (a loser whose twin is still in flight
 * gets 'unavailable' and retries into a replay). Never throws.
 */
final class PlanCheckBoardWriteFacade {
 public const FACADE_VERSION = 1;
 public function __construct(
  private readonly CardService $cards,
  private readonly ColumnService $cols,
  private readonly PermissionService $perms,
  private readonly IUserManager $users,
  private readonly IUserSession $session,
  private readonly IDBConnection $db,
  private readonly MobileIdemMapper $idem,
  private readonly LoggerInterface $logger,
 ) {}
 public function createCard(PlanCheckBoardWriteRequest $req): FacadeResult {
   if ($req->title === '' || mb_strlen($req->title) > 500) return FacadeResult::failure('validation_failed', 'Title required', ['fields' => ['title']]);
   $sessionUid = $this->session->getUser()?->getUID();
   if ($sessionUid !== null && $sessionUid !== $req->actorUid) return FacadeResult::failure('permission_denied', 'Actor does not match session user');
   $user = $this->users->get($req->actorUid);
   if ($user === null || !$user->isEnabled()) return FacadeResult::failure('permission_denied', 'Unknown or disabled actor');
   if ($req->boardId === null) return FacadeResult::failure('validation_failed', 'boardId required', ['fields' => ['boardId']]);

   $idemKey = trim((string)($req->idempotencyKey ?? ''));
   $storeKey = null;
   if ($idemKey !== '') {
     $storeKey = (mb_strlen($idemKey) <= 57 && preg_match('/^[A-Za-z0-9._\-:]+$/', $idemKey))
       ? 'facade:' . $idemKey
       : 'facade:' . substr(hash('sha256', $idemKey), 0, 57);
   }
   $reqHash = hash('sha256', json_encode(['boardId' => $req->boardId, 'columnId' => $req->columnId, 'title' => $req->title, 'descriptionMd' => $req->descriptionMd, 'dueAt' => $req->dueAt], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
   if ($storeKey !== null) {
     $existing = $this->idem->findByUidKey($req->actorUid, $storeKey);
     if ($existing !== null) {
       if (!hash_equals((string)$existing->getRequestHash(), $reqHash)) return FacadeResult::failure('idempotency_payload_mismatch', 'Idempotency key reused with different payload');
       $d = json_decode((string)($existing->getResponseJson() ?? '{}'), true);
       if (!is_array($d) || $d === []) return FacadeResult::failure('unavailable', 'Concurrent identical request still in progress');
       return FacadeResult::success(array_merge($d, ['replayed' => true]));
     }
   }

   $claim = null;
   if ($storeKey !== null) {
     $claim = new MobileIdem();
     $claim->setUid($req->actorUid);
     $claim->setIdemKey($storeKey);
     $claim->setRequestHash($reqHash);
     $claim->setResponseHash(hash('sha256', '')); // pending placeholder: '' equals the entity default, so QBMapper omits the column and MariaDB rejects the NOT NULL insert (live-caught)
     $claim->setResponseJson('{}');
     $claim->setCreatedAt(gmdate('Y-m-d H:i:s'));
     try {
       $this->idem->insert($claim);
     } catch (\Throwable $e) {
       if (!DbError::isUniqueConstraint($e)) return FacadeResult::failure('unavailable', 'Idempotency store unavailable');
       $again = $this->idem->findByUidKey($req->actorUid, $storeKey);
       if ($again === null) return FacadeResult::failure('unavailable', 'Idempotency store unavailable');
       if (!hash_equals((string)$again->getRequestHash(), $reqHash)) return FacadeResult::failure('idempotency_payload_mismatch', 'Idempotency key reused with different payload');
       $d = json_decode((string)($again->getResponseJson() ?? '{}'), true);
       if (!is_array($d) || $d === []) return FacadeResult::failure('unavailable', 'Concurrent identical request still in progress');
       return FacadeResult::success(array_merge($d, ['replayed' => true]));
     }
   }

   try {
     $board = $this->perms->boardOrUniform404($req->boardId, $req->actorUid);
     $this->perms->requireBoardRole($req->actorUid, $board, 'editor');
     $columns = $this->cols->forBoard((int)$board->getId());
     if ($columns === []) { $this->releaseClaim($claim); return FacadeResult::failure('validation_failed', 'Board has no columns'); }
     $column = null;
     if ($req->columnId !== null) {
       foreach ($columns as $c) if ((int)$c->getId() === $req->columnId) $column = $c;
       if ($column === null) { $this->releaseClaim($claim); return FacadeResult::failure('validation_failed', 'Column not on board'); }
     } else {
       $column = $columns[0];
     }
     $card = $this->cards->create($board, $column, $req->actorUid, $req->title, $req->descriptionMd, null, null, $req->dueAt);
     $resp = ['cardId' => (int)$card->getId(), 'boardId' => (int)$board->getId(), 'columnId' => (int)$column->getId(), 'replayed' => false];
     if ($claim !== null) {
       // best-effort: the card exists; losing the replay cache must not turn
       // a successful create into an error the client would retry.
       try {
         $claim->setResponseJson(json_encode($resp) ?: '{}');
         $claim->setResponseHash(hash('sha256', json_encode($resp) ?: ''));
         $this->idem->update($claim);
       } catch (\Throwable $finalize) {
         $race = DbError::isUniqueConstraint($finalize);
         $this->logger->warning($race ? 'PlanCheck facade claim finalized by a twin' : 'PlanCheck facade claim finalize failed', ['cardId' => (int)$card->getId(), 'exception' => $finalize]);
         // best-effort: the card exists; the replay cache is secondary.
       }
     }
     return FacadeResult::success($resp);
   } catch (\OCA\PlanCheck\Exception\NotFoundException) {
     $this->releaseClaim($claim);
     return FacadeResult::failure('not_found', 'Board not found');
   } catch (\OCA\PlanCheck\Exception\ForbiddenRoleException) {
     $this->releaseClaim($claim);
     return FacadeResult::failure('permission_denied', 'Insufficient board role');
   } catch (\Throwable $e) {
     $this->releaseClaim($claim);
     return FacadeResult::failure('unavailable', 'Could not create card');
   }
 }

 /**
  * Drop an in-flight claim after a failed create.
  * best-effort: the claim is only a replay cache and the original failure is
  * already being reported; a cleanup failure is logged, never silently ignored.
  */
 private function releaseClaim(?MobileIdem $claim): void {
   if ($claim === null) return;
   try {
     $this->idem->delete($claim);
   } catch (\Throwable $cleanup) {
     $this->logger->warning('PlanCheck facade claim release failed', ['exception' => $cleanup]);
     // best-effort: the claim is only a replay cache; a stuck one is logged.
   }
 }
}
