<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Settings;
use OCP\IL10N; use OCP\Settings\IIconSection;
class Section implements IIconSection {
 public function __construct(private readonly IL10N $l) {}
 public function getID(): string { return 'plancheck'; }
 public function getName(): string { return $this->l->t('PlanCheck'); }
 public function getPriority(): int { return 50; }
 public function getIcon(): string { return 'plancheck'; }
}
