<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Public;
/** @psalm-immutable */
final class FacadeResult { public function __construct(public readonly bool $ok, public readonly ?string $code=null, public readonly ?string $message=null, public readonly ?array $data=null) {}
 public static function success(array $data): self { return new self(true,null,null,$data); }
 public static function failure(string $code,?string $message=null,?array $data=null): self { return new self(false,$code,$message,$data); } }
