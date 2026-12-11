<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Public;
/** @psalm-immutable */
final class PlanCheckBoardWriteRequest { public function __construct(public readonly string $actorUid, public readonly ?int $boardId, public readonly ?int $columnId, public readonly string $title, public readonly ?string $descriptionMd=null, public readonly ?string $idempotencyKey=null, public readonly ?string $dueAt=null) {}
 /** @param array<string,mixed> $i */ public static function fromArray(array $i): self { return new self(trim((string)($i['actorUid']??'')), isset($i['boardId'])?(int)$i['boardId']:null, isset($i['columnId'])?(int)$i['columnId']:null, trim((string)($i['title']??'')), isset($i['descriptionMd'])?(string)$i['descriptionMd']:null, isset($i['idempotencyKey'])?trim((string)$i['idempotencyKey']):null, isset($i['dueAt'])?(string)$i['dueAt']:null); } }
