<?php
declare(strict_types=1);
namespace OCA\PlanCheck\Settings;
use OCA\PlanCheck\Service\PermissionService; use OCP\AppFramework\Http\TemplateResponse; use OCP\IConfig; use OCP\Settings\ISettings; use OCP\IURLGenerator; use OCP\IL10N;
class AdminSettings implements ISettings {
 public function __construct(private readonly IConfig $config, private readonly PermissionService $perms, private readonly IURLGenerator $url, private readonly IL10N $l) {}
 public function getForm(): TemplateResponse { return new TemplateResponse('plancheck','settings/admin',['section'=>'access','accessMode'=>(string)$this->config->getAppValue('plancheck','access_mode','open'),'allowedUsers'=>json_decode((string)$this->config->getAppValue('plancheck','access_allowed_users','[]'),true)?:[],'allowedGroups'=>json_decode((string)$this->config->getAppValue('plancheck','access_allowed_groups','[]'),true)?:[],'appAdminUsers'=>json_decode((string)$this->config->getAppValue('plancheck','app_admin_users','[]'),true)?:[],'appAdminGroup'=>(string)$this->config->getAppValue('plancheck','app_admin_group',''),'guestEnabled'=>(int)$this->config->getAppValue('plancheck','guest_portal_enabled','0')===1,'chainDefault'=>(int)$this->config->getAppValue('plancheck','evidence_chain_default','0')===1,'attachmentMb'=>(int)$this->config->getAppValue('plancheck','attachment_max_mb','25')]); }
 public function getSection(): string { return 'plancheck'; }
 public function getPriority(): int { return 50; }
}
